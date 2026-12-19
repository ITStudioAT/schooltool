<?php

namespace App\Services\Matura;

use App\Models\Import116;
use App\Models\MaturaAccess;
use App\Models\MaturaAdditionalStudent;
use App\Models\MaturaEvent;
use App\Models\MaturaRoom;
use App\Models\MaturaRoomPreset;
use App\Models\MaturaSession;
use App\Models\MaturaStudent;
use App\Models\MaturaVisit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaturaSetupService
{
    public function __construct(
        private MaturaWorkflowService $workflow,
        private MaturaAdditionalRoster $additionalRoster,
        private MaturaAccessService $access,
    ) {}

    /** @param array<string, mixed> $data */
    public function save(User $user, array $data, ?MaturaSession $existing = null): MaturaSession
    {
        return DB::transaction(function () use ($user, $data, $existing): MaturaSession {
            School::query()->lockForUpdate()->findOrFail($user->school_id);
            Schoolyear::query()->where('school_id', $user->school_id)->findOrFail($data['schoolyear_id']);
            $rooms = $data['rooms'] ?? [];
            $existingRooms = collect();
            $linkedStudentsByRoom = collect();
            $attributes = collect($data)->only(['schoolyear_id', 'name', 'exam_date', 'waiting_places'])->all();
            if ($existing) {
                $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
                $configuration = $session->setupConfiguration();
                abort_unless($session->status === 'draft', 409, 'Räume und Schüler können nur vor dem Start geändert werden.');
                abort_if($session->accesses()->exists(), 409, 'Vor einer Raumänderung bitte einen neuen Entwurf anlegen; vergebene Zugänge müssen ihrer Station zugeordnet bleiben.');
                abort_if($rooms === [] && $session->rooms()->exists(), 422, 'Bitte mindestens einen Raum angeben.');
                $existingRooms = $session->rooms()->get()->keyBy('id');
                $roomIds = collect($rooms)->pluck('room_id')->filter()->map(fn ($id): int => (int) $id);
                abort_if($roomIds->count() !== $roomIds->unique()->count() || $roomIds->diff($existingRooms->keys())->isNotEmpty(),
                    422, 'Mindestens ein Raum gehört nicht zu dieser Matura.');
                $linkedStudents = $session->assignedStudents()->whereNotNull('matura_additional_student_id');
                $linkedStudentsByRoom = (clone $linkedStudents)->get(['id', 'matura_room_id'])->groupBy('matura_room_id');
                $linkedStudents->update(['matura_room_id' => null]);
                $session->assignedStudents()->whereNull('matura_additional_student_id')->delete();
                $session->rooms()->delete();
                $session->update($attributes);
            } else {
                $configuration = ['selected_classes' => [], 'toilet_places' => 1, 'exam_start_time' => null, 'exam_end_time' => null];
                $session = MaturaSession::query()->create($attributes + [
                    'school_id' => $user->school_id, 'created_by' => $user->id,
                ]);
            }
            $ids = collect($rooms)->flatMap(fn (array $room): array => $room['student_ids']);
            abort_unless($ids->unique()->count() === $ids->count(), 422, 'Jeder Schüler darf nur einem Raum zugeordnet werden.');
            $students = $this->additionalRoster->imports($user->school_id, $data['schoolyear_id'], $user)
                ->whereIn('id', $ids)->get()->keyBy('id');
            abort_unless($students->count() === $ids->count(), 422, 'Mindestens ein Schüler gehört nicht zum gewählten Schuljahr.');
            $selectedClasses = $data['selected_classes'] ?? array_values(array_unique([
                ...$configuration['selected_classes'], ...$students->pluck('class')->filter()->all(),
            ]));
            $availableClasses = $this->classesForSchoolyear($user->school_id, $data['schoolyear_id']);
            abort_unless(array_diff($selectedClasses, [...$availableClasses, ...$configuration['selected_classes']]) === [], 422, 'Bitte Klassen aus dem gewählten Schuljahr auswählen.');
            abort_unless($students->every(fn (Import116 $student): bool => in_array($student->class, $selectedClasses, true)), 422, 'Die zugeordneten Schüler müssen zu den ausgewählten Klassen gehören.');
            $roomsByName = $existingRooms->keyBy('name');
            foreach ($rooms as $roomData) {
                $name = trim($roomData['name']);
                $previousRoom = array_key_exists('room_id', $roomData)
                    ? $existingRooms->get($roomData['room_id'])
                    : $roomsByName->get($name);
                $capacity = $previousRoom?->capacity;
                $room = $session->rooms()->create(['name' => $name] + ($capacity === null ? [] : ['capacity' => $capacity]));
                $this->rememberRoom($session, $room);
                if ($previousRoom !== null && $linkedStudentsByRoom->has($previousRoom->id)) {
                    $session->students()->whereKey($linkedStudentsByRoom->get($previousRoom->id)->modelKeys())
                        ->update(['matura_room_id' => $room->id]);
                }
                foreach ($roomData['student_ids'] as $id) {
                    $source = $students[$id];
                    $session->students()->create([
                        'matura_room_id' => $room->id, 'import116_id' => $id,
                        'name' => trim($source->last_name.' '.$source->first_name), 'class_name' => $source->class,
                    ]);
                }
                foreach ($roomData['manual_students'] as $student) {
                    $session->students()->create([
                        'matura_room_id' => $room->id, 'name' => trim($student['name']),
                        'class_name' => $student['class_name'] ?? null,
                    ]);
                }
            }
            if ($existing && array_diff($configuration['selected_classes'], $selectedClasses) !== []) {
                $this->removeStudentsOutsideClasses($session, $user, $selectedClasses);
            }
            $this->workflow->record($session, trim($user->first_name.' '.$user->last_name), 'configured', [
                'selected_classes' => array_values($selectedClasses),
                'toilet_places' => $data['toilet_places'] ?? $configuration['toilet_places'],
            ] + collect($data)->only(['exam_start_time', 'exam_end_time'])->all() + $configuration);

            return $session;
        }, 3);
    }

    /** @param array{name: string, exam_date: string, exam_start_time?: ?string, exam_end_time?: ?string} $data */
    public function updateMetadata(MaturaSession $existing, User $manager, array $data): void
    {
        DB::transaction(function () use ($existing, $manager, $data): void {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($session->canEditSetup(), 409, 'Prüfungsdaten können nur vor dem Start und ohne vergebene Zugänge geändert werden.');

            $previous = $session->setupConfiguration();
            $metadata = ['name' => $data['name'], 'exam_date' => $data['exam_date']];
            $configuration = array_replace($previous, array_intersect_key($data, array_flip(['exam_start_time', 'exam_end_time'])));
            $session->fill($metadata);
            if ($session->isDirty() || $configuration !== $previous) {
                $session->save();
                $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'configuration_changed', $metadata + $configuration);
            }
        }, 3);
    }

    /** @return array{classes: list<string>, selected_classes: list<string>, additional_classes: list<array{id: int, name: string}>, can_manage_additional_roster: bool, editable: bool} */
    public function classSelection(MaturaSession $session, User $viewer): array
    {
        $selectedClasses = array_values(array_diff($session->setupConfiguration()['selected_classes'], $this->archivedClassNames($session)));
        $classes = array_unique([...$this->classesForSchoolyear($session->school_id, $session->schoolyear_id), ...$selectedClasses]);
        sort($classes, SORT_NATURAL | SORT_FLAG_CASE);

        $schoolRoster = MaturaAccessService::hasSchoolRosterAccess($viewer);

        return [
            'classes' => $classes,
            'selected_classes' => $selectedClasses,
            'additional_classes' => $schoolRoster ? $this->additionalRoster->classes($session->school_id, $session->schoolyear_id)
                ->orderBy('name')->get(['id', 'name'])->toArray() : [],
            'can_manage_additional_roster' => $schoolRoster,
            'editable' => $session->canEditSetup(),
        ];
    }

    /**
     * @param  list<string>  $addedClasses
     * @param  list<string>  $removedClasses
     * @return array{selected_classes: list<string>, students_count: int}
     */
    public function updateClasses(MaturaSession $existing, User $manager, array $addedClasses, array $removedClasses): array
    {
        return DB::transaction(function () use ($existing, $manager, $addedClasses, $removedClasses): array {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($session->canEditSetup(), 409, 'Die Klassenzuordnung kann nur vor dem Start und ohne vergebene Zugänge geändert werden.');
            $addedClasses = $session->resolveClassNames($addedClasses);
            $removedClasses = $session->resolveClassNames($removedClasses);
            abort_if(array_intersect($addedClasses, $removedClasses) !== [], 422, 'Eine Klasse kann nur hinzugefügt oder entfernt werden.');
            abort_if(array_intersect([...$addedClasses, ...$removedClasses], $this->archivedClassNames($session)) !== [],
                409, 'Eine Zusatzklasse wurde zwischenzeitlich gelöscht. Bitte lade die Klassenauswahl erneut.');

            $configuration = $session->setupConfiguration();
            $currentClasses = $configuration['selected_classes'];
            $availableClasses = $this->classesForSchoolyear($session->school_id, $session->schoolyear_id);
            abort_unless(array_diff($addedClasses, [...$availableClasses, ...$currentClasses]) === [], 422, 'Bitte Klassen aus dem gewählten Schuljahr auswählen.');

            $selectedClasses = array_values(array_unique([...array_diff($currentClasses, $removedClasses), ...$addedClasses]));
            $noLongerSelected = array_diff($currentClasses, $selectedClasses);
            if ($noLongerSelected !== []) {
                $session->students()->whereNotNull('import116_id')->whereIn('class_name', $noLongerSelected)->delete();
                $this->removeStudentsOutsideClasses($session, $manager, $selectedClasses);
            }
            if ($noLongerSelected !== [] || array_diff($selectedClasses, $currentClasses) !== []) {
                $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'configuration_changed', [
                    'selected_classes' => $selectedClasses,
                ] + $configuration);
            }

            return ['selected_classes' => $selectedClasses, 'students_count' => $session->assignedStudents()->count()];
        }, 3);
    }

    /**
     * @param  list<string>|null  $selectedClasses
     * @return array<string, mixed>
     */
    public function studentSelection(MaturaSession $session, User $viewer, ?array $selectedClasses = null): array
    {
        $selectedClasses ??= $session->setupConfiguration()['selected_classes'];
        $schoolRoster = MaturaAccessService::hasSchoolRosterAccess($viewer);
        $additionalClasses = $schoolRoster
            ? $this->additionalRoster->classes($session->school_id, $session->schoolyear_id)
                ->withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at'])->keyBy('name')
            : collect();
        $activeClasses = $additionalClasses->reject(fn ($class): bool => $class->trashed());
        $classes = array_values(array_unique([...$selectedClasses, ...$activeClasses->pluck('name')->all()]));
        sort($classes, SORT_NATURAL | SORT_FLAG_CASE);
        $members = $schoolRoster
            ? $this->eligibleMembers($session, $classes, true)->get()->groupBy('matura_additional_class_id')
            : collect();
        $students = $this->eligibleStudents($session, $classes, true, $viewer)
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get(['id', 'class', 'first_name', 'last_name', 'sex']);
        $byClass = $students->groupBy('class');
        $byId = $students->keyBy('id');
        $saved = $this->savedStudentSelection($session);
        $manualIds = [];
        $importIds = [];
        $groups = [];
        foreach ($classes as $class) {
            $additional = $additionalClasses->get($class);
            $chosen = in_array($class, $selectedClasses, true);
            $groupStudents = $chosen ? $byClass->get($class, collect())->map(
                fn (Import116 $student): array => $student->only(['id', 'first_name', 'last_name', 'sex']),
            )->all() : [];
            foreach ($members->get($additional?->id, []) as $member) {
                $import = $byId->get($member->import116_id);
                if ($member->import116_id === null) {
                    $groupStudents[] = $member->only(['id', 'first_name', 'last_name']) + [
                        'manual' => true, 'member_id' => $member->id, 'sex' => $member->getRawOriginal('sex'),
                    ];
                } elseif ($import !== null) {
                    $groupStudents[] = $import->only(['id', 'first_name', 'last_name', 'sex']) + ['member_id' => $member->id];
                }
            }
            if ($additional !== null) {
                usort($groupStudents, fn (array $first, array $second): int => strnatcasecmp($first['last_name'].' '.$first['first_name'], $second['last_name'].' '.$second['first_name']));
            }
            if ($chosen) {
                foreach ($groupStudents as $student) {
                    if ($student['manual'] ?? false) {
                        $manualIds[] = $student['id'];
                    } else {
                        $importIds[] = $student['id'];
                    }
                }
            }
            $groups[] = [
                'class_name' => $class, 'students' => $groupStudents, 'selected_for_term' => $chosen,
                'selection_enabled' => $chosen && ! $additional?->trashed(),
                'additional_class_id' => $activeClasses->get($class)?->id,
            ];
        }

        return [
            'groups' => $groups,
            'additional_classes' => $activeClasses->map(fn ($class): array => $class->only(['id', 'name']))->values()->all(),
            'can_manage_additional_roster' => $schoolRoster,
            'selected_student_ids' => array_values(array_intersect($saved['selected_student_ids'] ?? $this->roomStudentIds($session), $importIds)),
            'selected_manual_student_ids' => array_values(array_intersect($saved['selected_manual_student_ids'] ?? [], $manualIds)),
            'available_students_count' => count(array_unique($importIds)) + count(array_unique($manualIds)),
            'editable' => $session->canEditSetup(),
        ];
    }

    /**
     * @param  list<int>  $addedIds
     * @param  list<int>  $removedIds
     * @param  list<int>  $addedManualIds
     * @param  list<int>  $removedManualIds
     */
    public function updateStudents(MaturaSession $existing, User $manager, array $addedIds, array $removedIds, array $addedManualIds = [], array $removedManualIds = []): void
    {
        DB::transaction(function () use ($existing, $manager, $addedIds, $removedIds, $addedManualIds, $removedManualIds): void {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($session->canEditSetup(), 409, 'Die Schülerauswahl kann nur vor dem Start und ohne vergebene Zugänge geändert werden.');
            abort_if(array_intersect($addedIds, $removedIds) !== [] || array_intersect($addedManualIds, $removedManualIds) !== [], 422, 'Ein Schüler kann nur hinzugefügt oder entfernt werden.');
            $classNames = $session->setupConfiguration()['selected_classes'];
            $changedIds = [...$addedIds, ...$removedIds];
            $changedManualIds = [...$addedManualIds, ...$removedManualIds];
            abort_if($changedManualIds !== [] && ! MaturaAccessService::hasSchoolRosterAccess($manager), 403);
            abort_unless($this->eligibleStudents($session, $classNames, viewer: $manager)->whereIn('id', $changedIds)->count() === count($changedIds)
                && $this->eligibleMembers($session, $classNames)->whereNull('import116_id')->whereIn('id', $changedManualIds)->count() === count($changedManualIds),
                422, 'Bitte Schüler aus den zugeordneten Klassen dieser Matura auswählen.');

            $saved = $this->savedStudentSelection($session);
            $currentIds = $saved['selected_student_ids'] ?? $this->roomStudentIds($session);
            $currentManualIds = $saved['selected_manual_student_ids'] ?? [];
            $nextIds = array_values(array_unique([...array_diff($currentIds, $removedIds), ...$addedIds]));
            $nextManualIds = array_values(array_unique([...array_diff($currentManualIds, $removedManualIds), ...$addedManualIds]));
            if ($nextIds !== $currentIds || $nextManualIds !== $currentManualIds) {
                $this->recordStudentSelection($session, $manager, $nextIds, $nextManualIds);
            }
        }, 3);
    }

    /** @return array<string, mixed> */
    public function roomAssignments(MaturaSession $session, User $manager): array
    {
        $candidates = $this->roomAssignmentStudents($session, $manager);

        return [
            'rooms' => $session->rooms()->orderBy('name')->get(['id', 'name', 'capacity'])->toArray(),
            'students' => collect($candidates)->map(fn (array $candidate, string $key): array => [
                'key' => $key,
                'name' => $candidate['student']->name,
                'class_name' => $candidate['student']->class_name,
                'room_id' => $candidate['student']->matura_room_id,
                'assignable' => $candidate['assignable'],
            ])->values()->all(),
            'editable' => $session->canEditSetup(),
        ];
    }

    /** @param list<array{key: string, previous_room_id: int|string|null, room_id: int|string|null}> $changes */
    public function updateRoomAssignments(MaturaSession $existing, User $manager, array $changes): void
    {
        DB::transaction(function () use ($existing, $manager, $changes): void {
            $session = $this->lockEditableRoomSetup($existing);
            $candidates = $this->roomAssignmentStudents($session, $manager);
            $rooms = $session->rooms()->withCount('students')->get()->keyBy('id');
            $occupancy = $rooms->pluck('students_count', 'id')->all();
            $pending = [];
            $movedStudentIds = [];

            foreach ($changes as $change) {
                $candidate = $candidates[$change['key']] ?? null;
                abort_if($candidate === null, 409, 'Die Schülerauswahl wurde geändert. Bitte öffne die Raumzuordnung erneut.');
                $student = $candidate['student'];
                $current = $student->matura_room_id;
                $target = $change['room_id'] === null ? null : (int) $change['room_id'];
                $previous = $change['previous_room_id'] === null ? null : (int) $change['previous_room_id'];
                if ($current === $target) {
                    continue;
                }
                abort_if($current !== $previous, 409, 'Eine Raumzuordnung wurde zwischenzeitlich geändert. Bitte öffne den Dialog erneut.');
                abort_if($target !== null && (! $rooms->has($target) || ! $candidate['assignable']), 422,
                    'Bitte wähle einen Raum dieser Matura für einen ausgewählten Schüler.');

                if ($current !== null) {
                    $occupancy[$current]--;
                    $movedStudentIds[] = $student->id;
                }
                if ($target !== null) {
                    $occupancy[$target]++;
                }
                $pending[] = [$student, $current, $target];
            }

            foreach ($rooms as $room) {
                $count = $occupancy[$room->id];
                abort_if($room->capacity !== null && $count > $room->capacity && $count > $room->students_count, 422,
                    "Raum {$room->name} hat höchstens {$room->capacity} Plätze.");
            }

            if ($pending === []) {
                return;
            }
            MaturaSeatAssignmentService::clearMovedStudents($movedStudentIds);
            $audit = [];
            foreach ($pending as [$student, $current, $target]) {
                $student->matura_room_id = $target;
                $student->save();
                $audit[] = ['student_id' => $student->id, 'previous_room_id' => $current, 'room_id' => $target];
            }
            $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'room_assignments_changed', [
                'room_assignment_changes' => $audit,
            ]);
        }, 3);
    }

    /**
     * @param  array<string, mixed>|null  $selection
     * @return array<string, array{student: MaturaStudent, assignable: bool}>
     */
    public function roomAssignmentStudents(MaturaSession $session, User $manager, ?array $selection = null): array
    {
        $selection ??= $this->studentSelection($session, $manager);
        $imports = array_fill_keys($selection['selected_student_ids'] ?? [], true);
        $additional = array_fill_keys($selection['selected_manual_student_ids'] ?? [], true);
        $candidates = [];
        foreach ($selection['groups'] ?? [] as $group) {
            if (! $group['selection_enabled']) {
                continue;
            }
            foreach ($group['students'] as $source) {
                $id = $source['id'];
                $manual = $source['manual'] ?? false;
                if (! isset(($manual ? $additional : $imports)[$id])) {
                    continue;
                }
                $key = $manual ? "additional:{$id}" : "import:{$id}";
                $candidates[$key] ??= [
                    'student' => $session->students()->make([
                        'matura_room_id' => null,
                        'import116_id' => $manual ? null : $id,
                        'matura_additional_student_id' => $manual ? $id : null,
                        'name' => trim($source['last_name'].' '.$source['first_name']),
                        'class_name' => $group['class_name'],
                    ]),
                    'assignable' => true,
                ];
            }
        }

        foreach ($session->students()->get() as $student) {
            $legacyManual = $student->import116_id === null && $student->matura_additional_student_id === null;
            $key = match (true) {
                $student->import116_id !== null => "import:{$student->import116_id}",
                $student->matura_additional_student_id !== null => "additional:{$student->matura_additional_student_id}",
                default => "manual:{$student->id}",
            };
            if ($legacyManual || isset($candidates[$key]) || $student->matura_room_id !== null) {
                $candidates[$key] = [
                    'student' => $student,
                    'assignable' => $legacyManual || isset($candidates[$key]),
                ];
            }
        }

        return $candidates;
    }

    /** @return array<string, mixed> */
    public function roomSelection(MaturaSession $session, User $manager, bool $showCapacity): array
    {
        $editable = $session->canEditSetup();

        return [
            'rooms' => $session->rooms()->withCount('students')->orderBy('id')->get()
                ->map(fn (MaturaRoom $room): array => $this->roomData($room, $showCapacity))->all(),
            'room_catalog' => $editable ? $this->roomCatalog($session->school_id, $showCapacity) : [],
            'can_delete_room_presets' => $editable && MaturaAccessService::hasSchoolRosterAccess($manager),
            'unassigned_manual_students' => $session->students()->whereNull('matura_room_id')->whereNull('import116_id')
                ->whereNull('matura_additional_student_id')
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'class_name'])->toArray(),
            'editable' => $editable,
            ...($showCapacity ? ['max_room_capacity' => MaturaRoom::MAX_CAPACITY] : []),
        ];
    }

    /**
     * @param  array{capacity?: ?int}  $capacity
     * @return array{room: array{id: int, name: string, students_count: int, capacity?: ?int}, room_catalog: list<array{id: int, name: string, capacity?: ?int}>, rooms_count: int, students_count: int}
     */
    public function saveRoom(MaturaSession $existing, User $manager, ?string $name, ?int $roomId = null, ?int $manualStudentId = null, array $capacity = [], bool $showCapacity = false): array
    {
        return DB::transaction(function () use ($existing, $manager, $name, $roomId, $manualStudentId, $capacity, $showCapacity): array {
            $session = $this->lockEditableRoomSetup($existing);

            $room = $roomId === null ? $session->rooms()->make() : $session->rooms()->findOrFail($roomId);
            abort_if(! $room->exists && $session->rooms()->count() >= 40, 422, 'Pro Matura können bis zu 40 Räume angelegt werden.');
            $name = trim($name ?? $room->name ?? '');
            abort_if($name === '', 422, 'Bitte gib einen Raumnamen an.');
            $previousName = $room->name;
            $room->name = $name;
            $room->fill($capacity);
            $changed = $room->isDirty(['name', 'capacity']);
            if ($room->isDirty('name')) {
                $otherRooms = $session->rooms()->when($room->exists, fn (Builder $query) => $query->whereKeyNot($room->id));
                $duplicate = (clone $otherRooms)->where('name', $name)->exists()
                    || $otherRooms->pluck('name')->contains(fn (string $other): bool => $this->sameRoomName($other, $name));
                abort_if($duplicate, 422, 'Dieser Raumname ist in dieser Matura bereits vergeben.');
                $this->saveRoomPreset($session, $room, $previousName, $capacity);
            } elseif ($changed) {
                $this->rememberRoom($session, $room, updateCapacity: true);
            }
            if ($changed) {
                $room->save();
            }

            if ($manualStudentId !== null) {
                $student = $session->students()->whereNull('import116_id')->whereNull('matura_additional_student_id')->findOrFail($manualStudentId);
                abort_if($student->matura_room_id !== null && $student->matura_room_id !== $room->id, 409, 'Dieser Schüler ist bereits einem anderen Raum zugeordnet.');
                if ($student->matura_room_id === null) {
                    $student->update(['matura_room_id' => $room->id]);
                    $changed = true;
                }
            }

            if ($changed) {
                $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'configuration_changed', [
                    'room_id' => $room->id, 'name' => $room->name,
                    ...$capacity,
                ] + $session->setupConfiguration());
            }

            return [
                'room' => $this->roomData($room->loadCount('students'), $showCapacity),
                'room_catalog' => $this->roomCatalog($session->school_id, $showCapacity),
                'rooms_count' => $session->rooms()->count(),
                'students_count' => $session->assignedStudents()->count(),
            ];
        }, 3);
    }

    /**
     * @param  list<int>  $addedPresetIds
     * @param  list<int>  $removedRoomIds
     * @return array<string, mixed>
     */
    public function updateRoomSelection(MaturaSession $existing, User $manager, array $addedPresetIds, array $removedRoomIds, bool $showCapacity): array
    {
        return DB::transaction(function () use ($existing, $manager, $addedPresetIds, $removedRoomIds, $showCapacity): array {
            $session = $this->lockEditableRoomSetup($existing);
            $rooms = $session->rooms()->withCount('students')->get()->keyBy('id');
            $removed = $rooms->only($removedRoomIds);
            abort_if($removed->count() !== count($removedRoomIds), 409, 'Die Raumauswahl hat sich geändert. Bitte öffne den Dialog erneut.');
            abort_if($removed->contains(fn (MaturaRoom $room): bool => $room->students_count > 0),
                409, 'Räume mit zugeordneten Schülern bleiben ausgewählt.');
            $presets = MaturaRoomPreset::query()->where('school_id', $session->school_id)->whereKey($addedPresetIds)->get();
            abort_if($presets->count() !== count($addedPresetIds), 422, 'Ein ausgewählter Raum ist im Raumkatalog dieser Schule nicht mehr verfügbar.');

            $remaining = $rooms->except($removedRoomIds);
            $added = $presets->reject(fn (MaturaRoomPreset $preset): bool => $remaining->contains(
                fn (MaturaRoom $room): bool => $this->sameRoomName($room->name, $preset->name),
            ));
            abort_if($added->unique(fn (MaturaRoomPreset $preset): string => $this->comparableRoomName($preset->name))->count() !== $added->count(),
                422, 'Bitte wähle pro Raum nur eine Schreibweise aus.');
            abort_if($remaining->count() + $added->count() > 40, 422, 'Pro Matura können bis zu 40 Räume ausgewählt werden.');
            $configuration = $session->setupConfiguration();
            if ($removed->isNotEmpty()) {
                $session->rooms()->whereKey($removedRoomIds)->delete();
            }
            $addedRooms = $session->rooms()->createMany($added->map(
                fn (MaturaRoomPreset $preset): array => $preset->only(['name', 'capacity']),
            )->all());
            if ($removed->isNotEmpty() || $addedRooms->isNotEmpty()) {
                $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'configuration_changed', [
                    'added_room_ids' => $addedRooms->modelKeys(),
                    'removed_room_ids' => $removedRoomIds,
                ] + $configuration);
            }

            return $this->roomSelection($session, $manager, $showCapacity);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function deleteRoomPreset(MaturaSession $existing, User $manager, int $presetId, bool $showCapacity): array
    {
        return DB::transaction(function () use ($existing, $manager, $presetId, $showCapacity): array {
            $session = $this->lockEditableRoomSetup($existing);
            $preset = MaturaRoomPreset::query()->where('school_id', $session->school_id)->findOrFail($presetId);
            $this->removeRoomPreset($preset, $manager);

            return $this->roomSelection($session, $manager, $showCapacity);
        }, 3);
    }

    /** @param array{capacity?: ?int} $capacity */
    public function saveCatalogRoom(User $manager, string $name, array $capacity, ?int $presetId): MaturaRoomPreset
    {
        return DB::transaction(function () use ($manager, $name, $capacity, $presetId): MaturaRoomPreset {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            $catalog = MaturaRoomPreset::query()->where('school_id', $manager->school_id);
            $preset = $presetId === null
                ? new MaturaRoomPreset(['school_id' => $manager->school_id])
                : (clone $catalog)->findOrFail($presetId);
            $name = trim($name);
            abort_if($name === '', 422, 'Bitte gib einen Raumnamen an.');
            $otherPresets = $catalog->when($preset->exists, fn (Builder $query) => $query->whereKeyNot($preset->id));
            abort_if((clone $otherPresets)->where('name', $name)->exists()
                || $otherPresets->pluck('name')->contains(fn (string $other): bool => $this->sameRoomName($other, $name)),
                422, 'Dieser Raumname ist im Raumkatalog der Schule bereits vergeben.');

            $fields = ['name' => $name, 'name_key' => MaturaRoomPreset::nameKey($name)] + $capacity;
            MaturaDeskLayout::validateCapacity($preset->desk_layout, $capacity['capacity'] ?? null);
            if ($preset->exists && ($preset->name !== $name || (array_key_exists('capacity', $capacity) && $preset->capacity !== $capacity['capacity']))) {
                $this->updateSelectedCatalogRooms($preset, $manager, $name, $capacity);
            }
            $preset->fill($fields)->save();

            return $preset->refresh();
        }, 3);
    }

    public function deleteCatalogRoom(User $manager, int $presetId): void
    {
        DB::transaction(function () use ($manager, $presetId): void {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            $preset = MaturaRoomPreset::query()->where('school_id', $manager->school_id)->findOrFail($presetId);
            $this->removeRoomPreset($preset, $manager);
        }, 3);
    }

    /** @return array{layout: array<string, mixed>, capacity: ?int} */
    public function catalogDeskLayout(User $manager, int $presetId): array
    {
        $preset = MaturaRoomPreset::query()->where('school_id', $manager->school_id)->findOrFail($presetId);

        return [
            'layout' => MaturaDeskLayout::orderedFields($preset->desk_layout ?? MaturaDeskLayout::DEFAULT_LAYOUT),
            'capacity' => $preset->capacity,
        ];
    }

    /**
     * @param  array<string, mixed>  $layout
     * @return array{layout: array<string, mixed>, capacity: ?int}
     */
    public function saveCatalogDeskLayout(User $manager, int $presetId, array $layout, string $revision): array
    {
        return DB::transaction(function () use ($manager, $presetId, $layout, $revision): array {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            $preset = MaturaRoomPreset::query()->where('school_id', $manager->school_id)->lockForUpdate()->findOrFail($presetId);
            $previous = MaturaDeskLayout::orderedFields($preset->desk_layout ?? MaturaDeskLayout::DEFAULT_LAYOUT);
            $layout = MaturaDeskLayout::orderedFields($layout);
            if ($previous !== $layout) {
                abort_unless(MaturaDeskLayout::revision($previous) === $revision, 409,
                    'Die Tischordnung wurde inzwischen geändert. Öffne sie erneut, um die aktuelle Fassung zu laden.');
                MaturaDeskLayout::validateCapacity($layout, $preset->capacity);
                $preset->update(['desk_layout' => $layout]);
                MaturaSeatAssignmentService::clearRemovedSeats($preset, $layout);
            }

            return ['layout' => $layout, 'capacity' => $preset->capacity];
        }, 3);
    }

    /** @param array{capacity?: ?int} $capacity */
    private function updateSelectedCatalogRooms(MaturaRoomPreset $preset, User $manager, string $name, array $capacity): void
    {
        ['rooms' => $rooms, 'terms' => $terms] = $this->lockedCatalogRoomSelections($preset);
        $actor = trim($manager->first_name.' '.$manager->last_name);
        foreach ($rooms as $room) {
            $term = $terms->get($room->matura_session_id);
            if ($this->catalogTermIsLocked($term)) {
                continue;
            }
            abort_unless($this->access->canManage($term, $manager), 403, 'Der Raum ist auch in einem Termin ausgewählt, den du nicht verwalten kannst.');

            $room->fill(['name' => $name] + $capacity);
            if ($room->isDirty('name')) {
                $otherRooms = $term->rooms()->whereKeyNot($room->id);
                abort_if((clone $otherRooms)->where('name', $name)->exists()
                    || $otherRooms->pluck('name')->contains(fn (string $other): bool => $this->sameRoomName($other, $name)),
                    422, 'Dieser Raumname ist in einem betroffenen Termin bereits vergeben.');
            }
            if ($room->isDirty('capacity') && $room->capacity !== null) {
                abort_if($room->students()->count() > $room->capacity, 422,
                    'Die maximale Belegung liegt unter der Zahl der bereits zugeordneten Schüler.');
            }
            if ($room->isDirty()) {
                $room->save();
                $this->workflow->record($term, $actor, 'configuration_changed', [
                    'room_id' => $room->id, 'name' => $room->name,
                ] + $capacity + $term->setupConfiguration());
            }
        }
    }

    private function removeRoomPreset(MaturaRoomPreset $preset, User $manager): void
    {
        ['rooms' => $rooms, 'terms' => $terms] = $this->lockedCatalogRoomSelections($preset);
        foreach ($rooms as $room) {
            $term = $terms->get($room->matura_session_id);
            abort_unless($this->access->canManage($term, $manager), 403, 'Der Raum ist auch in einem Termin ausgewählt, den du nicht verwalten kannst.');
            abort_if($this->catalogTermIsLocked($term) || $room->students()->lockForUpdate()->first(['id']) !== null, 409,
                'Der Raum ist in einem gesperrten Termin ausgewählt oder es sind ihm Schüler zugeordnet.');
        }
        $actor = trim($manager->first_name.' '.$manager->last_name);
        foreach ($rooms as $room) {
            $term = $terms->get($room->matura_session_id);
            $configuration = $term->setupConfiguration();
            $room->delete();
            $this->workflow->record($term, $actor, 'configuration_changed', [
                'deleted_room_id' => $room->id,
            ] + $configuration);
        }
        $preset->delete();
    }

    /** @return array{rooms: Collection<int, MaturaRoom>, terms: Collection<int, MaturaSession>} */
    private function lockedCatalogRoomSelections(MaturaRoomPreset $preset): array
    {
        $schoolSessions = MaturaSession::query()->where('school_id', $preset->school_id);
        $rooms = MaturaRoom::query()->whereIn('matura_session_id', (clone $schoolSessions)->select('id'))
            ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower($preset->name)])
            ->get()->filter(fn (MaturaRoom $room): bool => MaturaRoomPreset::nameKey($room->name) === $preset->name_key);
        $terms = $schoolSessions->whereKey($rooms->pluck('matura_session_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return ['rooms' => $rooms, 'terms' => $terms];
    }

    private function catalogTermIsLocked(MaturaSession $term): bool
    {
        return $term->status !== 'draft' || $term->accesses()->lockForUpdate()->first(['id']) !== null;
    }

    private function lockEditableRoomSetup(MaturaSession $existing): MaturaSession
    {
        School::query()->lockForUpdate()->findOrFail($existing->school_id);
        $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
        abort_unless($session->canEditSetup(), 409, 'Räume können nur vor dem Start und ohne vergebene Zugänge geändert werden.');

        return $session;
    }

    /** @return list<array{id: int, name: string, capacity?: ?int, desk_layout_preview?: ?array}> */
    public function roomCatalog(int $schoolId, bool $showCapacity, bool $showDeskLayoutPreview = false): array
    {
        $columns = $showCapacity ? ['id', 'name', 'capacity'] : ['id', 'name'];
        if ($showCapacity && $showDeskLayoutPreview) {
            $columns[] = 'desk_layout';
        }

        return MaturaRoomPreset::query()->where('school_id', $schoolId)->orderBy('name')
            ->get($columns)->map(fn (MaturaRoomPreset $room): array => $this->catalogRoomData($room, $showCapacity, $showDeskLayoutPreview))->all();
    }

    /** @return array{id: int, name: string, capacity?: ?int, desk_layout_preview?: ?array} */
    public function catalogRoomData(MaturaRoomPreset $room, bool $showCapacity, bool $showDeskLayoutPreview): array
    {
        $data = $room->only($showCapacity ? ['id', 'name', 'capacity'] : ['id', 'name']);
        if ($showCapacity && $showDeskLayoutPreview) {
            $data['desk_layout_preview'] = MaturaDeskLayout::preview($room->desk_layout, $room->capacity);
        }

        return $data;
    }

    /** @param array{capacity?: ?int} $capacity */
    private function saveRoomPreset(MaturaSession $session, MaturaRoom $room, ?string $previousName, array $capacity): void
    {
        $presets = MaturaRoomPreset::query()->where('school_id', $session->school_id)->get();
        $nameKey = MaturaRoomPreset::nameKey($room->name);
        $previousPreset = $previousName === null ? null : $presets->firstWhere('name_key', MaturaRoomPreset::nameKey($previousName));
        $collision = $presets->contains(fn (MaturaRoomPreset $preset): bool => $preset->id !== $previousPreset?->id
            && ($previousName !== null || $preset->name_key !== $nameKey)
            && $this->sameRoomName($preset->name, $room->name));
        abort_if($collision, 422, 'Dieser Raumname ist im Raumkatalog der Schule bereits vergeben.');

        if ($previousPreset) {
            MaturaDeskLayout::validateCapacity($previousPreset->desk_layout, $capacity['capacity'] ?? null);
            $previousPreset->update(['name_key' => $nameKey, 'name' => $room->name] + $capacity);

            return;
        }

        $this->rememberRoom($session, $room, array_key_exists('capacity', $capacity));
    }

    private function sameRoomName(string $first, string $second): bool
    {
        return $this->comparableRoomName($first) === $this->comparableRoomName($second);
    }

    private function comparableRoomName(string $name): string
    {
        return Str::lower(preg_replace('/\s+/u', '', $name) ?? $name);
    }

    private function rememberRoom(MaturaSession $session, MaturaRoom $room, bool $updateCapacity = false): void
    {
        $nameKey = MaturaRoomPreset::nameKey($room->name);
        if ($updateCapacity && $room->capacity !== null) {
            $preset = MaturaRoomPreset::query()->where('school_id', $session->school_id)->where('name_key', $nameKey)->first();
            MaturaDeskLayout::validateCapacity($preset?->desk_layout, $room->capacity);
        }

        MaturaRoomPreset::query()->upsert([
            'school_id' => $session->school_id,
            'name_key' => $nameKey,
            'name' => $room->name,
            'capacity' => $room->capacity,
        ], ['school_id', 'name_key'], $updateCapacity ? ['capacity'] : ['name_key']);
    }

    /** @return array{id: int, name: string, students_count: int, capacity?: ?int} */
    private function roomData(MaturaRoom $room, bool $showCapacity): array
    {
        return [
            ...$room->only(['id', 'name', 'students_count']),
            ...($showCapacity ? ['capacity' => $room->capacity] : []),
        ];
    }

    /** @param list<string> $classes */
    private function removeStudentsOutsideClasses(MaturaSession $session, User $manager, array $classes): void
    {
        $saved = $this->savedStudentSelection($session);
        if ($saved === null) {
            return;
        }

        $savedIds = $saved['selected_student_ids'] ?? [];
        $savedManualIds = $saved['selected_manual_student_ids'] ?? [];
        $selectedIds = array_values(array_intersect($savedIds, $this->eligibleStudents($session, $classes, true)->whereIn('id', $savedIds)->pluck('id')->all()));
        $selectedManualIds = array_values(array_intersect($savedManualIds, $this->eligibleMembers($session, $classes, true)
            ->whereNull('import116_id')->whereIn('id', $savedManualIds)->pluck('id')->all()));
        if ($selectedIds !== $savedIds || $selectedManualIds !== $savedManualIds) {
            $this->recordStudentSelection($session, $manager, $selectedIds, $selectedManualIds);
        }
    }

    /** @return array{selected_student_ids?: list<int>, selected_manual_student_ids?: list<int>}|null */
    private function savedStudentSelection(MaturaSession $session): ?array
    {
        return $session->events()->where('action', MaturaEvent::StudentSelectionChanged)->latest('id')->first()?->details;
    }

    /** @return list<int> */
    private function roomStudentIds(MaturaSession $session): array
    {
        return $session->students()->whereNotNull('import116_id')->pluck('import116_id')->all();
    }

    /**
     * @param  list<int>  $selectedIds
     * @param  list<int>  $selectedManualIds
     */
    private function recordStudentSelection(MaturaSession $session, User $manager, array $selectedIds, array $selectedManualIds): void
    {
        $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), MaturaEvent::StudentSelectionChanged, [
            'selected_student_ids' => $selectedIds,
            'selected_manual_student_ids' => $selectedManualIds,
        ]);
    }

    /**
     * @param  list<string>  $classes
     * @return Builder<Import116>
     */
    private function eligibleStudents(MaturaSession $session, array $classes, bool $includingArchived = false, ?User $viewer = null): Builder
    {
        $linked = $this->eligibleMembers($session, $classes, $includingArchived)->whereNotNull('import116_id')->select('import116_id');

        return $this->additionalRoster->imports($session->school_id, $session->schoolyear_id, $viewer)
            ->where(fn (Builder $query) => $query->whereIn('class', $classes)->orWhereIn('id', $linked));
    }

    /**
     * @param  list<string>  $classes
     * @return Builder<MaturaAdditionalStudent>
     */
    private function eligibleMembers(MaturaSession $session, array $classes, bool $includingArchived = false): Builder
    {
        return $this->additionalRoster->members($session, $includingArchived)->whereHas('additionalClass',
            fn (Builder $query) => $query->withTrashed($includingArchived)->whereIn('name', $classes));
    }

    /** @return list<string> */
    private function archivedClassNames(MaturaSession $session): array
    {
        return $this->additionalRoster->classes($session->school_id, $session->schoolyear_id)->onlyTrashed()->pluck('name')->all();
    }

    /** @return list<string> */
    private function classesForSchoolyear(int $schoolId, int $schoolyearId): array
    {
        $regular = $this->additionalRoster->imports($schoolId, $schoolyearId)
            ->whereNotNull('class')
            ->where('class', '<>', '')
            ->distinct()
            ->pluck('class')
            ->all();

        return [...$regular, ...$this->additionalRoster->classes($schoolId, $schoolyearId)->pluck('name')->all()];
    }

    /** @param array<string, mixed> $data
     * @return array{access: MaturaAccess, token: ?string}
     */
    public function invite(MaturaSession $existing, User $manager, array $data): array
    {
        return DB::transaction(function () use ($existing, $manager, $data): array {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_if($session->status === 'closed', 409, 'Diese Matura ist abgeschlossen.');
            abort_if($session->status === 'draft' && ! $session->rooms()->exists(), 422, 'Bitte vor der Zuordnung einer Aufsicht einen Raum anlegen.');
            $roomId = $data['room_id'] ?? null;
            if ($roomId !== null) {
                $session->rooms()->findOrFail($roomId);
            }
            $userId = $data['user_id'] ?? null;
            if ($userId !== null) {
                $user = User::query()->where('school_id', $session->school_id)->findOrFail($userId);
                abort_unless($user->is_active && $user->hasAdminShellAccess(), 422, 'Bitte eine aktive Aufsicht der eigenen Schule auswählen.');
                abort_if($session->accesses()->where('user_id', $userId)->whereNull('revoked_at')->where('expires_at', '>', now())->exists(), 409, 'Diese Person hat bereits eine Station. Bitte zuerst den bisherigen Zugang widerrufen.');
            }
            $token = $userId === null ? Str::random(48) : null;
            $access = $session->accesses()->create([
                'matura_room_id' => $roomId, 'user_id' => $userId,
                'name' => isset($user) ? trim($user->first_name.' '.$user->last_name) : trim($data['name']),
                'token_hash' => $token ? hash('sha256', $token) : null,
                'expires_at' => now()->addHours($data['hours']),
            ]);
            $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), 'access_created', ['access_id' => $access->id, 'name' => $access->name, 'room_id' => $roomId]);

            return compact('access', 'token');
        }, 3);
    }

    public function lifecycle(MaturaSession $existing, User $user, string $status, int $places, ?int $toiletPlaces = null): void
    {
        DB::transaction(function () use ($existing, $user, $status, $places, $toiletPlaces): void {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            $configuration = $session->setupConfiguration();
            $toiletPlaces ??= $configuration['toilet_places'];
            abort_if($session->status === 'closed', 409, 'Diese Matura ist abgeschlossen.');
            abort_if($places + $toiletPlaces < $session->visits()->whereIn('status', MaturaVisit::Reserved)->count(), 409, 'Die neue Kapazität ist kleiner als die bereits reservierten Plätze.');
            abort_if($toiletPlaces < $session->visits()->where('status', 'toilet')->count(), 409, 'Es sind noch mehr Personen auf der Toilette als die neue Kapazität erlaubt.');
            if ($status === 'closed') {
                abort_if($session->visits()->whereIn('status', MaturaVisit::Active)->exists(), 409, 'Bitte zuerst alle offenen Gänge abschließen oder korrigieren.');
                $session->accesses()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
            if ($status === 'active') {
                abort_unless($session->assignedStudents()->exists(), 422, 'Bitte zuerst Schüler zuordnen.');
            }
            $session->update(['status' => $status, 'waiting_places' => $places]);
            $this->workflow->record($session, trim($user->first_name.' '.$user->last_name), 'configuration_changed', [
                'to' => $status, 'toilet_places' => $toiletPlaces,
            ] + $configuration);
        }, 3);
    }

    public function revoke(MaturaSession $existing, User $user, int $accessId): void
    {
        DB::transaction(function () use ($existing, $user, $accessId): void {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            $access = $session->accesses()->findOrFail($accessId);
            if ($access->revoked_at) {
                return;
            }
            $access->update(['revoked_at' => now()]);
            $session->rooms()->where('supervisor_access_id', $accessId)->update(['supervisor_access_id' => null]);
            if ((int) $session->station_access_id === $accessId) {
                $session->update(['station_access_id' => null]);
            }
            $this->workflow->record($session, trim($user->first_name.' '.$user->last_name), 'access_revoked', ['access_id' => $accessId, 'name' => $access->name]);
        }, 3);
    }
}

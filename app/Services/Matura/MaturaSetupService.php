<?php

namespace App\Services\Matura;

use App\Models\Import116;
use App\Models\MaturaAccess;
use App\Models\MaturaAdditionalStudent;
use App\Models\MaturaEvent;
use App\Models\MaturaRoom;
use App\Models\MaturaSession;
use App\Models\MaturaVisit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaturaSetupService
{
    public function __construct(private MaturaWorkflowService $workflow, private MaturaAdditionalRoster $additionalRoster) {}

    /** @param array<string, mixed> $data */
    public function save(User $user, array $data, ?MaturaSession $existing = null): MaturaSession
    {
        return DB::transaction(function () use ($user, $data, $existing): MaturaSession {
            School::query()->lockForUpdate()->findOrFail($user->school_id);
            Schoolyear::query()->where('school_id', $user->school_id)->findOrFail($data['schoolyear_id']);
            $rooms = $data['rooms'] ?? [];
            $existingRooms = collect();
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
                $session->assignedStudents()->delete();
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

    /** @return array<string, mixed> */
    public function studentSelection(MaturaSession $session, User $viewer): array
    {
        $selectedClasses = $session->setupConfiguration()['selected_classes'];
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
                    $groupStudents[] = $member->only(['id', 'first_name', 'last_name']) + ['manual' => true, 'member_id' => $member->id, 'sex' => null];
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

    /** @return array{rooms: list<array{id: int, name: string, students_count: int, capacity?: ?int}>, unassigned_manual_students: list<array{id: int, name: string, class_name: ?string}>, editable: bool, max_room_capacity?: int} */
    public function roomSelection(MaturaSession $session, bool $showCapacity): array
    {
        return [
            'rooms' => $session->rooms()->withCount('students')->orderBy('id')->get()
                ->map(fn (MaturaRoom $room): array => $this->roomData($room, $showCapacity))->all(),
            'unassigned_manual_students' => $session->students()->whereNull('matura_room_id')->whereNull('import116_id')
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'class_name'])->toArray(),
            'editable' => $session->canEditSetup(),
            ...($showCapacity ? ['max_room_capacity' => MaturaRoom::MAX_CAPACITY] : []),
        ];
    }

    /**
     * @param  array{capacity?: ?int}  $capacity
     * @return array{room: array{id: int, name: string, students_count: int, capacity?: ?int}, rooms_count: int, students_count: int}
     */
    public function saveRoom(MaturaSession $existing, User $manager, ?string $name, ?int $roomId = null, ?int $manualStudentId = null, array $capacity = [], bool $showCapacity = false): array
    {
        return DB::transaction(function () use ($existing, $manager, $name, $roomId, $manualStudentId, $capacity, $showCapacity): array {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($session->canEditSetup(), 409, 'Räume können nur vor dem Start und ohne vergebene Zugänge geändert werden.');

            $room = $roomId === null ? $session->rooms()->make() : $session->rooms()->findOrFail($roomId);
            abort_if(! $room->exists && $session->rooms()->count() >= 40, 422, 'Pro Matura können bis zu 40 Räume angelegt werden.');
            $name = trim($name ?? $room->name ?? '');
            abort_if($name === '', 422, 'Bitte gib einen Raumnamen an.');
            $duplicate = $session->rooms()->where('name', $name)
                ->when($room->exists, fn (Builder $query) => $query->whereKeyNot($room->id))->exists();
            abort_if($duplicate, 422, 'Dieser Raumname ist in dieser Matura bereits vergeben.');

            $room->name = $name;
            $room->fill($capacity);
            $changed = $room->isDirty(['name', 'capacity']);
            if ($changed) {
                $room->save();
            }

            if ($manualStudentId !== null) {
                $student = $session->students()->whereNull('import116_id')->findOrFail($manualStudentId);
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
                'rooms_count' => $session->rooms()->count(),
                'students_count' => $session->assignedStudents()->count(),
            ];
        }, 3);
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

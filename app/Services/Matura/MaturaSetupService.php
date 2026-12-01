<?php

namespace App\Services\Matura;

use App\Models\Import116;
use App\Models\MaturaAccess;
use App\Models\MaturaEvent;
use App\Models\MaturaRoom;
use App\Models\MaturaSession;
use App\Models\MaturaVisit;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaturaSetupService
{
    public function __construct(private MaturaWorkflowService $workflow) {}

    /** @param array<string, mixed> $data */
    public function save(User $user, array $data, ?MaturaSession $existing = null): MaturaSession
    {
        return DB::transaction(function () use ($user, $data, $existing): MaturaSession {
            Schoolyear::query()->where('school_id', $user->school_id)->findOrFail($data['schoolyear_id']);
            $rooms = $data['rooms'] ?? [];
            $attributes = collect($data)->only(['schoolyear_id', 'name', 'exam_date', 'waiting_places'])->all();
            if ($existing) {
                $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
                $configuration = $session->setupConfiguration();
                abort_unless($session->status === 'draft', 409, 'Räume und Schüler können nur vor dem Start geändert werden.');
                abort_if($session->accesses()->exists(), 409, 'Vor einer Raumänderung bitte einen neuen Entwurf anlegen; vergebene Zugänge müssen ihrer Station zugeordnet bleiben.');
                abort_if($rooms === [] && $session->rooms()->exists(), 422, 'Bitte mindestens einen Raum angeben.');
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
            $students = Import116::query()->where('school_id', $user->school_id)->where('schoolyear_id', $data['schoolyear_id'])
                ->whereNotNull('exists_date')->whereIn('id', $ids)->get()->keyBy('id');
            abort_unless($students->count() === $ids->count(), 422, 'Mindestens ein Schüler gehört nicht zum gewählten Schuljahr.');
            $selectedClasses = $data['selected_classes'] ?? array_values(array_unique([
                ...$configuration['selected_classes'], ...$students->pluck('class')->filter()->all(),
            ]));
            $availableClasses = $this->classesForSchoolyear($user->school_id, $data['schoolyear_id']);
            abort_unless(array_diff($selectedClasses, [...$availableClasses, ...$configuration['selected_classes']]) === [], 422, 'Bitte Klassen aus dem gewählten Schuljahr auswählen.');
            abort_unless($students->every(fn (Import116 $student): bool => in_array($student->class, $selectedClasses, true)), 422, 'Die zugeordneten Schüler müssen zu den ausgewählten Klassen gehören.');
            foreach ($rooms as $roomData) {
                $room = $session->rooms()->create(['name' => trim($roomData['name'])]);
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

    /** @return array{classes: list<string>, selected_classes: list<string>, editable: bool} */
    public function classSelection(MaturaSession $session): array
    {
        $selectedClasses = $session->setupConfiguration()['selected_classes'];
        $classes = array_unique([...$this->classesForSchoolyear($session->school_id, $session->schoolyear_id), ...$selectedClasses]);
        sort($classes, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'classes' => $classes,
            'selected_classes' => $selectedClasses,
            'editable' => $this->canEditSetup($session),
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
            abort_unless($this->canEditSetup($session), 409, 'Die Klassenzuordnung kann nur vor dem Start und ohne vergebene Zugänge geändert werden.');
            abort_if(array_intersect($addedClasses, $removedClasses) !== [], 422, 'Eine Klasse kann nur hinzugefügt oder entfernt werden.');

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

    /** @return array{groups: list<array{class_name: string, students: list<array{id: int, first_name: string, last_name: string}>}>, selected_student_ids: list<int>, editable: bool} */
    public function studentSelection(MaturaSession $session): array
    {
        $classes = $session->setupConfiguration()['selected_classes'];
        sort($classes, SORT_NATURAL | SORT_FLAG_CASE);
        $students = $this->eligibleStudents($session, $classes)
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get(['id', 'class', 'first_name', 'last_name']);
        $byClass = $students->groupBy('class');
        $savedIds = $this->savedStudentSelection($session) ?? $this->roomStudentIds($session);

        return [
            'groups' => array_map(fn (string $class): array => [
                'class_name' => $class,
                'students' => $byClass->get($class, collect())->map(
                    fn (Import116 $student): array => $student->only(['id', 'first_name', 'last_name']),
                )->all(),
            ], $classes),
            'selected_student_ids' => array_values(array_intersect($savedIds, $students->modelKeys())),
            'editable' => $this->canEditSetup($session),
        ];
    }

    /**
     * @param  list<int>  $addedIds
     * @param  list<int>  $removedIds
     */
    public function updateStudents(MaturaSession $existing, User $manager, array $addedIds, array $removedIds): void
    {
        DB::transaction(function () use ($existing, $manager, $addedIds, $removedIds): void {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($this->canEditSetup($session), 409, 'Die Schülerauswahl kann nur vor dem Start und ohne vergebene Zugänge geändert werden.');
            abort_if(array_intersect($addedIds, $removedIds) !== [], 422, 'Ein Schüler kann nur hinzugefügt oder entfernt werden.');
            $classNames = $session->setupConfiguration()['selected_classes'];
            $changedIds = [...$addedIds, ...$removedIds];
            $eligibleStudents = $this->eligibleStudents($session, $classNames);
            abort_unless((clone $eligibleStudents)->whereIn('id', $changedIds)->count() === count($changedIds), 422, 'Bitte Schüler aus den zugeordneten Klassen dieser Matura auswählen.');

            $savedIds = $this->savedStudentSelection($session);
            $currentIds = $savedIds ?? $this->roomStudentIds($session);
            $selectedIds = array_values(array_unique([...array_diff($currentIds, $removedIds), ...$addedIds]));
            if ($selectedIds !== $currentIds) {
                $this->recordStudentSelection($session, $manager, $selectedIds);
            }
        }, 3);
    }

    /** @return array{rooms: list<array{id: int, name: string, students_count: int}>, unassigned_manual_students: list<array{id: int, name: string, class_name: ?string}>, editable: bool} */
    public function roomSelection(MaturaSession $session): array
    {
        return [
            'rooms' => $session->rooms()->withCount('students')->orderBy('id')->get()
                ->map(fn (MaturaRoom $room): array => $room->only(['id', 'name', 'students_count']))->all(),
            'unassigned_manual_students' => $session->students()->whereNull('matura_room_id')->whereNull('import116_id')
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'class_name'])->toArray(),
            'editable' => $this->canEditSetup($session),
        ];
    }

    /** @return array{room: array{id: int, name: string, students_count: int}, rooms_count: int, students_count: int} */
    public function saveRoom(MaturaSession $existing, User $manager, ?string $name, ?int $roomId = null, ?int $manualStudentId = null): array
    {
        return DB::transaction(function () use ($existing, $manager, $name, $roomId, $manualStudentId): array {
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($this->canEditSetup($session), 409, 'Räume können nur vor dem Start und ohne vergebene Zugänge geändert werden.');

            $room = $roomId === null ? $session->rooms()->make() : $session->rooms()->findOrFail($roomId);
            abort_if(! $room->exists && $session->rooms()->count() >= 40, 422, 'Pro Matura können bis zu 40 Räume angelegt werden.');
            $name = trim($name ?? $room->name ?? '');
            abort_if($name === '', 422, 'Bitte gib einen Raumnamen an.');
            $duplicate = $session->rooms()->where('name', $name)
                ->when($room->exists, fn (Builder $query) => $query->whereKeyNot($room->id))->exists();
            abort_if($duplicate, 422, 'Dieser Raumname ist in dieser Matura bereits vergeben.');

            $room->name = $name;
            $changed = $room->isDirty('name');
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
                ] + $session->setupConfiguration());
            }

            return [
                'room' => $room->loadCount('students')->only(['id', 'name', 'students_count']),
                'rooms_count' => $session->rooms()->count(),
                'students_count' => $session->assignedStudents()->count(),
            ];
        }, 3);
    }

    /** @param list<string> $classes */
    private function removeStudentsOutsideClasses(MaturaSession $session, User $manager, array $classes): void
    {
        $savedIds = $this->savedStudentSelection($session);
        if ($savedIds === null || $savedIds === []) {
            return;
        }

        $selectedIds = array_values(array_intersect($savedIds, $this->eligibleStudents($session, $classes)->whereIn('id', $savedIds)->pluck('id')->all()));
        if ($selectedIds !== $savedIds) {
            $this->recordStudentSelection($session, $manager, $selectedIds);
        }
    }

    /** @return list<int>|null */
    private function savedStudentSelection(MaturaSession $session): ?array
    {
        return $session->events()->where('action', MaturaEvent::StudentSelectionChanged)->latest('id')->first()?->details['selected_student_ids'] ?? null;
    }

    /** @return list<int> */
    private function roomStudentIds(MaturaSession $session): array
    {
        return $session->students()->whereNotNull('import116_id')->pluck('import116_id')->all();
    }

    /** @param list<int> $selectedIds */
    private function recordStudentSelection(MaturaSession $session, User $manager, array $selectedIds): void
    {
        $this->workflow->record($session, trim($manager->first_name.' '.$manager->last_name), MaturaEvent::StudentSelectionChanged, [
            'selected_student_ids' => $selectedIds,
        ]);
    }

    /**
     * @param  list<string>  $classes
     * @return Builder<Import116>
     */
    private function eligibleStudents(MaturaSession $session, array $classes): Builder
    {
        return Import116::query()
            ->where('school_id', $session->school_id)
            ->where('schoolyear_id', $session->schoolyear_id)
            ->whereNotNull('exists_date')
            ->whereIn('class', $classes);
    }

    /** @return list<string> */
    private function classesForSchoolyear(int $schoolId, int $schoolyearId): array
    {
        return Import116::query()
            ->where('school_id', $schoolId)
            ->where('schoolyear_id', $schoolyearId)
            ->whereNotNull('exists_date')
            ->whereNotNull('class')
            ->where('class', '<>', '')
            ->distinct()
            ->pluck('class')
            ->all();
    }

    private function canEditSetup(MaturaSession $session): bool
    {
        return $session->status === 'draft' && ! $session->accesses()->exists();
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

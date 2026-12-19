<?php

namespace App\Services;

use App\Http\Requests\Admin\ResolvePersonalTeachingBackupRecoveryRequest;
use App\Models\PersonalTeachingBackup;
use App\Models\User;
use App\Models\UserGroupMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PersonalTeachingBackupRecoveryService
{
    private const STUDENT_ROLES = ['student', 'studentstimetables_user'];

    private const STUDENT_TABLES = [
        'teaching_course_students', 'teaching_course_student_entries',
        'teaching_course_behaviour_entries', 'teaching_course_student_category_evaluations',
        'teaching_course_work_group_students',
    ];

    public function __construct(
        private readonly UserService $users,
        private readonly TeachingBackupStudentReferences $studentReferences,
    ) {}

    public function requestRecovery(User $user, PersonalTeachingBackup $backup): void
    {
        abort_unless((int) $backup->user_id === (int) $user->id && (int) $backup->school_id === (int) $user->school_id, 404);
        if ($this->missingIdentities($backup) === ['users' => [], 'imports' => []]) {
            $this->invalid('Diese Sicherung enthält keine fehlenden Schülerkonten oder Schülerimporte mit gesicherter Identität.');
        }
        $backup->forceFill(['recovery_requested_at' => now()])->save();
    }

    /** @return array{users:array,imports:array} */
    public function missingIdentities(PersonalTeachingBackup $backup, ?array $payload = null): array
    {
        $identities = $this->studentIdentities($payload ?? $backup->payload);
        foreach (['users' => 'users', 'imports' => 'import116'] as $key => $table) {
            $existing = DB::table($table)->whereIn('id', array_column($identities[$key], 'id'))->pluck('id')->all();
            $identities[$key] = array_values(array_filter($identities[$key], fn (array $identity): bool => ! in_array((int) $identity['id'], $existing)));
        }

        return $identities;
    }

    public function studentOptions(int $schoolId): array
    {
        return $this->studentQuery($schoolId)->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'last_name', 'first_name', 'schoolclass'])
            ->map(fn (User $user): array => ['id' => $user->id, 'label' => "{$user->last_name}, {$user->first_name} · {$user->schoolclass} · ID {$user->id}"])->all();
    }

    /** @return array{mapping_digest: string} */
    public function restoreContext(PersonalTeachingBackup $backup): array
    {
        return ['mapping_digest' => hash('sha256', json_encode($this->mappings($backup), JSON_THROW_ON_ERROR))];
    }

    /** @return array{mapping_digest: string, mappings: list<array{kind: string, source_id: int, target_id: int, source_name: string, target_name: string}>, unresolved: array{users:int,imports:int}, mapping_error: ?string, reference_error: ?string, recovery_requested_at: ?string} */
    public function restoreReview(PersonalTeachingBackup $backup): array
    {
        $payload = $backup->payload;
        $identities = $this->studentIdentities($payload);
        $missing = $this->missingIdentities($backup, $payload);
        $savedMappings = $this->mappings($backup);
        $mappingError = null;
        try {
            $this->validateMappings((int) $backup->school_id, $payload, $savedMappings['student_mappings'], $savedMappings['import_mappings'], lock: false);
        } catch (ValidationException $exception) {
            $mappingError = $exception->getMessage();
        }

        $rows = [];
        $unresolved = [];
        foreach (['student_mappings' => ['users', 'users'], 'import_mappings' => ['imports', 'import116']] as $kind => [$type, $table]) {
            $mappings = $savedMappings[$kind];
            $unresolved[$type] = count(array_diff_key(array_column($missing[$type], null, 'id'), $mappings));
            $oldIdentities = collect($identities[$type])->keyBy('id');
            $newIdentities = DB::table($table)->where('school_id', $backup->school_id)->whereIn('id', array_values($mappings))
                ->get(['id', 'first_name', 'last_name'])->keyBy('id');
            foreach ($mappings as $oldId => $newId) {
                $old = $oldIdentities->get($oldId);
                $new = $newIdentities->get($newId);
                $rows[] = [
                    'kind' => $type,
                    'source_id' => (int) $oldId,
                    'target_id' => $newId,
                    'source_name' => trim(($old['first_name'] ?? '').' '.($old['last_name'] ?? '')),
                    'target_name' => trim(($new?->first_name ?? '').' '.($new?->last_name ?? '')),
                ];
            }
        }

        $referenceError = null;
        if ($mappingError === null && array_sum($unresolved) === 0) {
            try {
                $this->remapCourseReferences($backup, $payload, $savedMappings['student_mappings'], $savedMappings['import_mappings']);
            } catch (ValidationException $exception) {
                $referenceError = $exception->getMessage();
            }
        }

        return [
            ...$this->restoreContext($backup),
            'mappings' => $rows,
            'unresolved' => $unresolved,
            'mapping_error' => $mappingError,
            'reference_error' => $referenceError,
            'recovery_requested_at' => $backup->recovery_requested_at?->toISOString(),
        ];
    }

    /** @return array{mapping_digest: string, student_mappings: array<int, int>, import_mappings: array<int, int>} */
    public function mappingActionContext(Request $request, User $admin, PersonalTeachingBackup $backup, bool $confirmation = false): array
    {
        abort_unless($admin->hasAnyRole(['admin', 'super_admin']) && (int) $backup->school_id === (int) $admin->school_id, 403);
        abort_unless($backup->recovery_requested_at, 409);
        $rules = ResolvePersonalTeachingBackupRecoveryRequest::mappingRules();
        if ($confirmation) {
            $input = $request->validate([
                'context' => ['required', 'array:student_mappings,import_mappings,confirm_identity'],
                ...collect($rules)->mapWithKeys(fn (array $rules, string $key): array => ['context.'.$key => $rules])->all(),
            ])['context'];
        } else {
            $input = $request->validate($rules);
        }

        $existing = $this->mappings($backup);
        $students = $this->normalizeMappings(array_replace($existing['student_mappings'], $input['student_mappings'] ?? []));
        $imports = $this->normalizeMappings(array_replace($existing['import_mappings'], $input['import_mappings'] ?? []));
        $this->validateMappings((int) $backup->school_id, $backup->payload, $students, $imports);
        if ($students === [] && $imports === []) {
            $this->invalid('Bitte wählen Sie mindestens eine eindeutige Zuordnung.');
        }

        return [...$this->restoreContext($backup), 'student_mappings' => $students, 'import_mappings' => $imports];
    }

    public function resolve(Request $request, User $admin, PersonalTeachingBackup $backup, ProfileSecurityConfirmation $profileSecurity): void
    {
        abort_unless($admin->hasAnyRole(['admin', 'super_admin']) && (int) $backup->school_id === (int) $admin->school_id, 403);
        DB::transaction(function () use ($request, $admin, $backup, $profileSecurity): void {
            User::query()->whereKey($backup->user_id)->lockForUpdate()->firstOrFail();
            $backup = PersonalTeachingBackup::query()->lockForUpdate()->findOrFail($backup->id);
            $context = $this->mappingActionContext($request, $admin, $backup);
            $profileSecurity->assertConfirmed($request, $admin, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING,
                (int) $backup->id, consume: true, context: $context);
            $before = $this->mappings($backup);
            $after = ['student_mappings' => $context['student_mappings'], 'import_mappings' => $context['import_mappings']];
            $backup->forceFill($after)->save();
            $this->users->recordSecurityEvent($admin, 'personal_backup_mappings_changed', (int) $backup->user_id,
                ['backup_id' => (int) $backup->id, ...$before], ['backup_id' => (int) $backup->id, ...$after], (int) $backup->school_id);
        });
    }

    /** @return array{student_mappings: array<int, int>, import_mappings: array<int, int>} */
    private function mappings(PersonalTeachingBackup $backup): array
    {
        return [
            'student_mappings' => $this->normalizeMappings($backup->student_mappings ?? []),
            'import_mappings' => $this->normalizeMappings($backup->import_mappings ?? []),
        ];
    }

    /** @param array<array-key, mixed> $mappings @return array<int, int> */
    private function normalizeMappings(array $mappings): array
    {
        foreach ($mappings as $oldId => $newId) {
            if (! is_int($oldId) || $oldId < 1 || filter_var($newId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $this->invalid('Eine Schülerzuordnung enthält eine ungültige Identität.');
            }
            $mappings[$oldId] = (int) $newId;
        }
        ksort($mappings, SORT_NUMERIC);

        return $mappings;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyMappings(User $user, PersonalTeachingBackup $backup, array $payload): array
    {
        abort_unless((int) $backup->user_id === (int) $user->id && (int) $backup->school_id === (int) $user->school_id, 404);
        $users = $backup->student_mappings ?? [];
        $imports = $backup->import_mappings ?? [];
        $this->validateMappings((int) $user->school_id, $payload, $users, $imports);
        $payload['tables'] = $this->remapCourseReferences($backup, $payload, $users, $imports, lock: true);
        $actorIds = [];
        foreach ($payload['tables'] as $rows) {
            foreach ($rows as $row) {
                foreach (['added_by_user_id', 'confirmed_by_user_id'] as $column) {
                    if (isset($row[$column])) {
                        $actorIds[] = $users[$row[$column]] ?? $row[$column];
                    }
                }
            }
        }
        $validActors = array_flip(DB::table('users')->where('school_id', $user->school_id)->whereIn('id', array_unique($actorIds))->pluck('id')->all());
        foreach ($payload['tables'] as $table => &$rows) {
            foreach ($rows as &$row) {
                foreach (['added_by_user_id', 'confirmed_by_user_id'] as $actorColumn) {
                    if (isset($row[$actorColumn])) {
                        $actorId = $users[$row[$actorColumn]] ?? $row[$actorColumn];
                        $row[$actorColumn] = isset($validActors[$actorId]) ? (int) $actorId : null;
                    }
                }
                if (in_array($table, self::STUDENT_TABLES, true) && isset($users[$row['user_id'] ?? null])) {
                    $row['user_id'] = (int) $users[$row['user_id']];
                }
                if (in_array($table, self::STUDENT_TABLES, true) && isset($imports[$row['import116_id'] ?? null])) {
                    $row['import116_id'] = (int) $imports[$row['import116_id']];
                }
                if ($table === 'teaching_course_student_entry_notifications' && isset($users[$row['confirmed_by_user_id'] ?? null])) {
                    $row['confirmed_by_user_id'] = (int) $users[$row['confirmed_by_user_id']];
                }
                if ($table === 'teaching_course_works' && isset($row['status'])) {
                    $status = $this->decode($row['status']);
                    TeachingWorkAssignmentMail::recoverReceipts($status, $users, sameSchoolAccounts: true);
                    if (isset($status['student_distribution']['student_ids'])) {
                        $status['student_distribution']['student_ids'] = array_map(fn (int $id): int => (int) ($users[$id] ?? $id), $status['student_distribution']['student_ids']);
                    }
                    foreach (['evaluation_pdfs', 'portal_submissions', 'portal_submission_reopenings', 'dispatch_notifications', 'dispatch_attempts', 'provision_events', 'provision_imports'] as $key) {
                        foreach ($status[$key] ?? [] as $index => $record) {
                            if (isset($users[$record['student_id'] ?? null])) {
                                $status[$key][$index]['student_id'] = (int) $users[$record['student_id']];
                            }
                        }
                    }
                    $row['status'] = json_encode($status, JSON_THROW_ON_ERROR);
                }
            }
            unset($row);
        }
        unset($rows);

        return $payload;
    }

    private function remapCourseReferences(PersonalTeachingBackup $backup, array $payload, array $users, array $imports, bool $lock = false): array
    {
        $existingUsers = DB::table('users')->where('school_id', $backup->school_id)->pluck('id')->all();
        $groupImports = [];
        $sourceImportIds = array_column($payload['tables']['teaching_course_students'] ?? [], 'import116_id');
        foreach ($payload['tables']['user_group_members'] ?? [] as $index => $member) {
            $metaId = filter_var($this->decode($member['meta'] ?? [])['import116_id'] ?? null,
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            if ($metaId > 0) {
                $sourceImportIds[] = $metaId;
            }
            if ($member['member_provider'] === UserGroupMember::PROVIDER_IMPORT116_STUDENT
                && preg_match('/\A(?:import116\.student:)?([1-9][0-9]*)\z/', (string) $member['member_ref'], $match)) {
                $referenceId = (int) $match[1];
                $sourceImportIds[] = $referenceId;
                $groupImports[$index] = [$referenceId, $metaId];
            }
        }
        $importRows = DB::table('import116')->whereIntegerInRaw('id', array_unique(array_filter($sourceImportIds)))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->get(['id', 'school_id', 'schoolyear_id', 'user_id'])->keyBy('id');
        $existingImports = $importRows->where('school_id', $backup->school_id)->keys()->all();
        $userIds = $users + array_combine($existingUsers, $existingUsers);
        $importIds = $imports + array_combine($existingImports, $existingImports);
        $archivedImportUsers = array_column($this->studentIdentities($payload)['imports'], 'user_id', 'id');
        $tables = $this->studentReferences->remap($payload['tables'], $userIds, $importIds, array_filter($archivedImportUsers));
        $groupKeys = [];
        foreach ($tables['user_group_members'] ?? [] as $index => $member) {
            if (isset($groupImports[$index])) {
                [$referenceId, $metaId] = $groupImports[$index];
                $member = $this->repairStaleGroupImport($member, (int) $backup->school_id, $referenceId, $metaId,
                    $importRows->get($referenceId), $importRows->get($metaId), $userIds);
            }
            $member = $this->studentReferences->groupMember($member, $userIds, $importIds);
            if (isset($groupImports[$index])) {
                $group = $member['user_group_id'];
                $reference = $member['member_ref'];
                if (isset($groupKeys[$group][$reference])) {
                    $this->invalid('Eine gespeicherte Kursgruppe enthält doppelte Schülerzuordnungen.');
                }
                $groupKeys[$group][$reference] = true;
            }
            if (isset($users[$member['linked_user_id'] ?? null])) {
                $member['linked_user_id'] = $users[$member['linked_user_id']];
            }
            $tables['user_group_members'][$index] = $member;
        }

        return $tables;
    }

    private function repairStaleGroupImport(array $member, int $schoolId, int $referenceId, int $metaId, ?object $referenceRow, ?object $metaRow, array $userIds): array
    {
        if ($metaId <= 0 || $referenceId === $metaId || ($referenceRow === null) === ($metaRow === null)) {
            return $member;
        }
        $current = $referenceRow ?? $metaRow;
        $accountId = (int) ($member['linked_user_id'] ?? 0);
        if ((int) $current->school_id !== $schoolId || (int) ($member['school_id'] ?? 0) !== $schoolId
            || (int) ($member['source_schoolyear_id'] ?? 0) <= 0 || (int) $member['source_schoolyear_id'] !== (int) $current->schoolyear_id
            || $accountId <= 0 || (int) $current->user_id !== $accountId || ($userIds[$accountId] ?? null) !== $accountId) {
            return $member;
        }

        $prefix = str_starts_with($member['member_ref'], 'import116.student:') ? 'import116.student:' : '';
        $member['member_ref'] = $prefix.$current->id;
        $meta = $this->decode($member['meta']);
        $meta['import116_id'] = (int) $current->id;
        $member['meta'] = json_encode($meta, JSON_THROW_ON_ERROR);

        return $member;
    }

    /** @param array<string, mixed> $payload
     * @return array{users:array,imports:array}
     */
    private function studentIdentities(array $payload): array
    {
        $userIds = [];
        $importIds = [];
        foreach (self::STUDENT_TABLES as $table) {
            $userIds = [...$userIds, ...array_column($payload['tables'][$table] ?? [], 'user_id')];
            $importIds = [...$importIds, ...array_column($payload['tables'][$table] ?? [], 'import116_id')];
        }

        $imports = array_values(array_filter($payload['identities']['imports'] ?? [], fn (array $row): bool => in_array($row['id'], $importIds) && (int) $row['school_id'] === (int) $payload['school_id']));
        $userIds = [...$userIds, ...array_filter(array_column($imports, 'user_id'))];

        return [
            'users' => array_values(array_filter($payload['identities']['users'] ?? [], fn (array $row): bool => in_array($row['id'], $userIds) && (int) $row['school_id'] === (int) $payload['school_id'])),
            'imports' => $imports,
        ];
    }

    /** @param array<string, mixed> $payload
     * @param  array<string, mixed>  $users
     * @param  array<string, mixed>  $imports
     */
    private function validateMappings(int $schoolId, array $payload, array $users, array $imports, bool $lock = true): void
    {
        $identities = $this->studentIdentities($payload);
        foreach (['users' => $users, 'imports' => $imports] as $kind => $mappings) {
            $table = $kind === 'users' ? 'users' : 'import116';
            $sourceRows = collect($identities[$kind])->keyBy('id');
            $destinations = [];
            foreach ($mappings as $oldId => $newId) {
                $source = $sourceRows->get($oldId);
                if (! ctype_digit((string) $oldId) || ! is_numeric($newId) || (int) $newId <= 0 || ! $source
                    || DB::table($table)->where('id', $oldId)->exists()
                    || $sourceRows->has($newId) || in_array((int) $newId, $destinations, true)) {
                    $this->invalid('Nur fehlende gesicherte Schüler dürfen eindeutig einem anderen Schülerkonto zugeordnet werden. Bestehende Konten bleiben unverändert.');
                }
                $destinations[] = (int) $newId;
                $targetQuery = $kind === 'users'
                    ? $this->studentQuery($schoolId)->whereKey($newId)
                    : DB::table('import116')->where('school_id', $schoolId)->where('schoolyear_id', $source['schoolyear_id'])->where('id', $newId);
                $target = $targetQuery->when($lock, fn ($query) => $query->lockForUpdate())->first(['id']);
                if (! $target) {
                    $this->invalid('Das Ziel muss ein aktives Schülerkonto derselben Schule oder ein Schülerimport desselben Schuljahres sein.');
                }
            }
        }
    }

    private function studentQuery(int $schoolId): Builder
    {
        return User::query()->where('school_id', $schoolId)->where('is_active', true)
            ->whereHas('roles', fn (Builder $query): Builder => $query->whereIn('name', self::STUDENT_ROLES))
            ->whereDoesntHave('roles', fn (Builder $query): Builder => $query->whereNotIn('name', self::STUDENT_ROLES));
    }

    /** @return array<mixed> */
    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        return json_decode($value ?? '[]', true, 512, JSON_THROW_ON_ERROR) ?? [];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['recovery' => $message]);
    }
}

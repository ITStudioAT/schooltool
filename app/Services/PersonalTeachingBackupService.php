<?php

namespace App\Services;

use App\Models\PersonalTeachingBackup;
use App\Models\TeachingCurriculumDocument;
use App\Models\User;
use App\Services\Materials\MaterialService;
use App\Services\Teaching\CurriculumUnitFileService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PersonalTeachingBackupService
{
    private const INLINE_ATTACHMENT_BYTES = 64 * 1024 * 1024;

    private const FILE_REFERENCE_KEYS = ['table' => true, 'id' => true, 'column' => true, 'disk' => true];

    /** @var array<string, bool> */
    private array $sharedReferenceChecks = [];

    private const SETTINGS = [
        'teaching_active_semester', 'teaching_count_for_semester_2_date',
        'teaching_behaviour', 'teaching_behaviour_by_schoolyear',
        'teaching_notifications', 'teaching_notifications_by_schoolyear',
        'teaching_show_behaviour', 'teaching_grade_columns_by_schoolyear',
        'teaching_curricula_enabled',
        'teaching_show_attendance',
        'teaching_student_grade_columns_by_schoolyear',
    ];

    private const ROOTS = [
        'teaching_entry_areas', 'teaching_entry_grading_parts', 'teaching_entry_definitions',
        'teaching_schemas', 'teaching_curricula', 'teaching_imported_curricula',
        'teaching_class_head_emails', 'teaching_holidays', 'teaching_courses',
    ];

    /** @var array<string, array{string, string}> */
    private const CHILDREN = [
        'teaching_curriculum_documents' => ['teaching_curriculum_id', 'teaching_curricula'],
        'teaching_course_dates' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_students' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_works' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_behaviour_entries' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_student_category_evaluations' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_student_entries' => ['teaching_course_id', 'teaching_courses'],
        'teaching_course_work_group_students' => ['teaching_course_work_id', 'teaching_course_works'],
        'teaching_course_student_entry_notifications' => ['teaching_course_student_entry_id', 'teaching_course_student_entries'],
        'teaching_course_date_materials' => ['teaching_course_date_id', 'teaching_course_dates'],
        'teaching_course_date_material_attachments' => ['teaching_course_date_material_id', 'teaching_course_date_materials'],
        'user_groups' => ['teaching_course_id', 'teaching_courses'],
        'user_group_members' => ['user_group_id', 'user_groups'],
    ];

    /** @var array<string, array<string, string>> */
    private const REFERENCES = [
        'teaching_entry_grading_parts' => ['teaching_entry_area_id' => 'teaching_entry_areas'],
        'teaching_entry_definitions' => ['teaching_entry_area_id' => 'teaching_entry_areas', 'teaching_entry_grading_part_id' => 'teaching_entry_grading_parts'],
        'teaching_courses' => ['teaching_entry_area_id' => 'teaching_entry_areas', 'teaching_curriculum_id' => 'teaching_curricula'],
        'teaching_imported_curricula' => ['adopted_curriculum_id' => 'teaching_curricula'],
        'teaching_course_works' => ['teaching_entry_definition_id' => 'teaching_entry_definitions'],
        'teaching_course_student_entries' => [
            'teaching_course_work_id' => 'teaching_course_works',
            'teaching_entry_definition_id' => 'teaching_entry_definitions',
        ],
        'teaching_course_work_group_students' => ['teaching_course_id' => 'teaching_courses'],
        'teaching_course_date_material_attachments' => ['source_teaching_curriculum_document_id' => 'teaching_curriculum_documents'],
    ];

    public function __construct(
        private PersonalTeachingBackupRecoveryService $recovery,
        private TeachingFileRollback $fileRollback,
        private PersonalTeachingBackupStorage $backups,
        private PersonalTeachingBackupArchive $archives,
    ) {}

    public function create(User $user): PersonalTeachingBackup
    {
        return $this->backups->create($user, function (User $owner, int $remainingBytes, int $payloadLimit): PersonalTeachingBackup {
            $payload = $this->snapshotMetadata($owner);
            $references = $this->fileReferences($payload['tables'], (int) $owner->school_id);
            $inlineBudget = min(self::INLINE_ATTACHMENT_BYTES, $this->rawInlineBudget(min($remainingBytes, $payloadLimit)));
            $payload['files'] = $this->inlineFiles($references, $inlineBudget);
            $createdAt = now();
            $backup = $payload['files'] === null ? null : new PersonalTeachingBackup(['payload' => $payload]);
            if ($backup === null || strlen($backup->getAttributes()['payload']) > $payloadLimit) {
                unset($backup);
                $payload['files'] = [];
                $payload['version'] = 2;
                $payload = $this->archives->create($payload, $references, $this->openFile(...), $createdAt->toISOString(), $remainingBytes);
                $backup = new PersonalTeachingBackup(['payload' => $payload]);
            }
            $this->validatePayload($owner, $payload, $payload['tables']);

            $backup->summary = [
                'courses' => count($payload['tables']['teaching_courses']),
                'students' => count($payload['tables']['teaching_course_students']),
                'curricula' => count($payload['tables']['teaching_curricula']),
                'records' => array_sum(array_map('count', $payload['tables'])),
                'files' => count($payload['files']),
                'schoolyears' => collect($payload['tables'])->flatten(1)->pluck('schoolyear_id')->filter()->unique()->count(),
            ] + (isset($payload['archive']) ? ['archive_bytes' => $payload['archive']['size_bytes']] : []);
            $backup->created_at = $createdAt;

            return $backup;
        });
    }

    /** @return array<string, mixed> */
    public function snapshot(User $user, ?int $remainingBytes = null): array
    {
        $payload = $this->snapshotMetadata($user);
        $payload['files'] = $this->inlineFiles($this->fileReferences($payload['tables'], (int) $user->school_id),
            $this->rawInlineBudget($remainingBytes ?? $this->backups->limits()['bytes']));
        $this->backups->ensureSpace($payload['files'] !== null);
        $this->validatePayload($user, $payload, $payload['tables']);

        return $payload;
    }

    private function snapshotMetadata(User $user): array
    {
        abort_unless($user->school_id, 403);
        $tables = $this->currentTables($user);

        return [
            'version' => 1,
            'user_id' => (int) $user->id,
            'school_id' => (int) $user->school_id,
            'settings' => (array) DB::table('users')->where('id', $user->id)->first(
                array_values(array_intersect(self::SETTINGS, Schema::getColumnListing('users'))),
            ),
            'tables' => $tables,
            'identities' => $this->identities($user, $tables),
        ];
    }

    private function rawInlineBudget(int $remainingBytes): int
    {
        // Attachment data and the encrypted snapshot are both Base64 encoded.
        return intdiv(intdiv($remainingBytes, 4) * 3, 4) * 3;
    }

    private function inlineFiles(array $references, int $remaining): ?array
    {
        $files = [];
        foreach ($references as $file) {
            [$stream, $size] = $this->openFile($file);
            try {
                if ($size > $remaining) {
                    return null;
                }
                $content = stream_get_contents($stream, $size + 1);
                if ($content === false || strlen($content) !== $size) {
                    $this->invalid('Eine Unterrichtsdatei hat sich während der Sicherung geändert. Bitte erstellen Sie die Sicherung erneut.');
                }
            } finally {
                fclose($stream);
            }
            $remaining -= $size;
            $this->assertPortalSubmissionIntegrity($file, $content);
            $files[] = array_intersect_key($file, self::FILE_REFERENCE_KEYS) + [
                'content' => base64_encode($content),
                'sha256' => hash('sha256', $content),
            ];
            unset($content);
        }

        return $files;
    }

    /** @param array<string, array<int, array<string, mixed>>> $tables
     * @return array{users:array,imports:array}
     */
    private function identities(User $user, array $tables): array
    {
        $userIds = [];
        $importIds = [];
        foreach (self::CHILDREN as $table => $relationship) {
            foreach ($tables[$table] as $row) {
                foreach (['user_id', 'linked_user_id'] as $column) {
                    if (isset($row[$column])) {
                        $userIds[] = $row[$column];
                    }
                }
                if (isset($row['import116_id'])) {
                    $importIds[] = $row['import116_id'];
                }
            }
        }

        $imports = DB::table('import116')->where('school_id', $user->school_id)->whereIn('id', array_unique($importIds))
            ->orderBy('id')->get(['id', 'school_id', 'schoolyear_id', 'student_code', 'last_name', 'first_name', 'class', 'email', 'user_id'])
            ->map(fn (object $row): array => (array) $row)->all();
        $userIds = [...$userIds, ...array_filter(array_column($imports, 'user_id'))];

        return [
            'users' => DB::table('users')->where('school_id', $user->school_id)->whereIn('id', array_unique($userIds))
                ->orderBy('id')->get(['id', 'school_id', 'last_name', 'first_name', 'email', 'schoolclass'])->map(fn (object $row): array => (array) $row)->all(),
            'imports' => $imports,
        ];
    }

    /** @param array{mapping_digest: string}|null $reviewedContext */
    public function restore(User $user, PersonalTeachingBackup $backup, ?array $reviewedContext = null): void
    {
        abort_unless((int) $backup->user_id === (int) $user->id && (int) $backup->school_id === (int) $user->school_id, 404);
        $this->fileRollback->transaction(function () use ($user, $backup, $reviewedContext): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless((int) $lockedUser->school_id === (int) $backup->school_id, 404);
            $freshBackup = PersonalTeachingBackup::query()->lockForUpdate()->findOrFail($backup->id);
            abort_unless($reviewedContext === null || $reviewedContext === $this->recovery->restoreContext($freshBackup), 409,
                'Die Schülerzuordnungen haben sich geändert. Prüfen und bestätigen Sie die Wiederherstellung erneut.');
            $source = $freshBackup->payload;
            $payload = $this->recovery->applyMappings($lockedUser, $freshBackup, $source);
            $current = $this->currentTables($lockedUser, lock: true);
            $current = $this->includeOrphanedSnapshotRows($lockedUser, $payload, $current);
            $this->bindRestoredEntryDefinitions($payload['tables']);
            $this->validatePayload($lockedUser, $payload, $current, $source['tables']);
            $tables = $payload['tables'];
            $this->assertNoExternalDependents($current, $tables);
            if ($source['version'] === 2) {
                $this->archives->restore($source, function (int $index, $stream) use (&$tables, $payload): void {
                    $this->restoreFile($tables, $payload['files'][$index], $stream);
                });
            } else {
                foreach ($payload['files'] as $file) {
                    $this->restoreFile($tables, $file, base64_decode($file['content'], true));
                }
            }
            $exportKeys = DB::table('teaching_curricula')->whereIn('id', array_column($current['teaching_curricula'], 'id'))->pluck('export_key', 'id');
            foreach (array_reverse(array_keys($current)) as $table) {
                DB::table($table)->whereIn('id', array_column($current[$table], 'id'))->delete();
            }
            foreach ($tables as $table => $rows) {
                foreach ($rows as $row) {
                    if ($table === 'teaching_curricula') {
                        $row['export_key'] = $exportKeys[$row['id']] ?? (string) Str::uuid();
                    }
                    DB::table($table)->insert($row);
                }
            }
            DB::table('users')->where('id', $lockedUser->id)->update(
                array_intersect_key($payload['settings'], array_flip(Schema::getColumnListing('users'))),
            );
            PersonalTeachingBackup::query()->whereKey($freshBackup->id)->update(['recovery_requested_at' => null]);
        });
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function currentTables(User $user, bool $lock = false): array
    {
        $tables = [];
        foreach (self::ROOTS as $table) {
            $query = DB::table($table)->where('user_id', $user->id)->where('school_id', $user->school_id);
            if ($table === 'teaching_holidays') {
                $query->where('scope', 'teacher');
            }
            if ($lock) {
                $query->lockForUpdate();
            }
            $tables[$table] = $query->orderBy('id')->get()->map(function (object $row) use ($table): array {
                $attributes = (array) $row;
                if ($table === 'teaching_curricula') {
                    unset($attributes['export_key']);
                }

                return $attributes;
            })->all();
        }
        foreach (self::CHILDREN as $table => [$column, $parent]) {
            $query = DB::table($table)->whereIn($column, array_column($tables[$parent], 'id'));
            if ($table === 'user_groups') {
                $query->where('school_id', $user->school_id)->where('created_by_user_id', $user->id);
            }
            if ($lock) {
                $query->lockForUpdate();
            }
            $tables[$table] = $query->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $tables;
    }

    /**
     * Derive definition links from restored courses and exact codes so legacy archives gain matching IDs
     * while untrusted, ambiguous or orphaned references become null instead of crossing scope.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     */
    private function bindRestoredEntryDefinitions(array &$tables): void
    {
        $bindings = [
            'teaching_course_works' => true,
            'teaching_course_student_entries' => false,
        ];
        $tablesToBind = [];
        foreach ($bindings as $table => $gradingOnly) {
            if (in_array('teaching_entry_definition_id', Schema::getColumnListing($table), true)) {
                $tablesToBind[$table] = $gradingOnly;
            }
        }
        if ($tablesToBind === []) {
            return;
        }

        $coursesById = [];
        foreach ($tables['teaching_courses'] ?? [] as $course) {
            $coursesById[(int) $course['id']] = $course;
        }
        $definitionsByArea = [];
        foreach ($tables['teaching_entry_definitions'] ?? [] as $definition) {
            $areaId = (int) ($definition['teaching_entry_area_id'] ?? 0);
            if ($areaId > 0) {
                $definitionsByArea[$areaId][] = $definition;
            }
        }

        foreach ($tablesToBind as $table => $gradingOnly) {
            foreach (array_keys($tables[$table] ?? []) as $index) {
                $row = $tables[$table][$index];
                $course = $coursesById[(int) ($row['teaching_course_id'] ?? 0)] ?? null;
                $tables[$table][$index]['teaching_entry_definition_id'] = $course === null
                    ? null
                    : $this->restoredDefinitionIdForCourse($course, $row, $definitionsByArea, $gradingOnly);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $course
     * @param  array<string, mixed>  $row
     * @param  array<int, array<int, array<string, mixed>>>  $definitionsByArea
     */
    private function restoredDefinitionIdForCourse(array $course, array $row, array $definitionsByArea, bool $gradingOnly): ?int
    {
        $areaId = (int) ($course['teaching_entry_area_id'] ?? 0);
        $shortName = $row['type'] ?? null;
        if ($areaId <= 0 || ! is_string($shortName) || $shortName === '') {
            return null;
        }

        $matches = [];
        foreach ($definitionsByArea[$areaId] ?? [] as $definition) {
            if ((int) ($definition['user_id'] ?? 0) !== (int) ($course['user_id'] ?? 0)
                || (int) ($definition['school_id'] ?? 0) !== (int) ($course['school_id'] ?? 0)
                || (int) ($definition['schoolyear_id'] ?? 0) !== (int) ($course['schoolyear_id'] ?? 0)
                || ($definition['short_name'] ?? null) !== $shortName
                || ($gradingOnly && ($definition['category'] ?? null) !== 'Benotung')) {
                continue;
            }
            $matches[(int) $definition['id']] = true;
        }

        return count($matches) === 1 ? (int) array_key_first($matches) : null;
    }

    /**
     * Legacy course deletion leaves children without foreign key constraints behind.
     * Only reclaim snapshot IDs whose parent identity still matches the authenticated snapshot.
     * Root ID collisions are rejected separately before any mutation.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<int, array<string, mixed>>>  $current
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function includeOrphanedSnapshotRows(User $user, array $payload, array $current): array
    {
        if (! is_array($payload['tables'] ?? null)) {
            $this->invalid();
        }
        foreach ($payload['tables'] as $rows) {
            if (! is_array($rows) || ! array_is_list($rows) || collect($rows)->contains(fn (mixed $row): bool => ! is_array($row))) {
                $this->invalid();
            }
        }
        foreach (self::CHILDREN as $table => [$column, $parent]) {
            foreach ($payload['tables'][$table] ?? [] as $saved) {
                if (! is_array($saved) || ! isset($saved['id'], $saved[$column]) || in_array($saved['id'], array_column($current[$table], 'id'))) {
                    continue;
                }
                $row = DB::table($table)->where('id', $saved['id'])->where($column, $saved[$column])->lockForUpdate()->first();
                if (! $row || ! in_array($saved[$column], array_column($payload['tables'][$parent] ?? [], 'id'))) {
                    continue;
                }
                if ($table === 'user_groups' && ((int) $row->school_id !== (int) $user->school_id || (int) $row->created_by_user_id !== (int) $user->id)) {
                    continue;
                }
                $current[$table][] = (array) $row;
            }
        }

        return $current;
    }

    /** @param array<string, mixed> $payload
     * @param  array<string, array<int, array<string, mixed>>>  $current
     */
    private function validatePayload(User $user, array $payload, array $current, ?array $sourceTables = null): void
    {
        $this->sharedReferenceChecks = [];
        $requiredSettings = array_diff(self::SETTINGS, ['teaching_curricula_enabled', 'teaching_show_attendance']);
        if (! in_array($payload['version'] ?? null, [1, 2], true) || ($payload['user_id'] ?? null) !== (int) $user->id || ($payload['school_id'] ?? null) !== (int) $user->school_id
            || ! is_array($payload['tables'] ?? null) || array_keys($payload['tables']) !== array_keys($current)
            || ! is_array($payload['settings'] ?? null) || array_diff(array_keys($payload['settings']), self::SETTINGS) !== [] || array_diff($requiredSettings, array_keys($payload['settings'])) !== []
            || ! is_array($payload['files'] ?? null)) {
            $this->invalid();
        }
        $tables = $payload['tables'];
        foreach ($tables as $table => $rows) {
            if (! is_array($rows) || ! array_is_list($rows)) {
                $this->invalid();
            }
            $ids = [];
            $columns = Schema::getColumnListing($table);
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_numeric($row['id'] ?? null) || (int) $row['id'] <= 0 || in_array($row['id'], $ids)
                    || array_diff(array_keys($row), $columns) !== [] || array_key_exists('export_key', $row)) {
                    $this->invalid();
                }
                $ids[] = $row['id'];
                if (in_array($table, self::ROOTS, true) && ((int) ($row['user_id'] ?? 0) !== (int) $user->id || (int) ($row['school_id'] ?? 0) !== (int) $user->school_id)) {
                    $this->invalid();
                }
                if ($table === 'teaching_holidays' && ($row['scope'] ?? null) !== 'teacher') {
                    $this->invalid();
                }
                if ($table === 'user_groups' && ((int) ($row['school_id'] ?? 0) !== (int) $user->school_id || (int) ($row['created_by_user_id'] ?? 0) !== (int) $user->id)) {
                    $this->invalid();
                }
                if (isset(self::CHILDREN[$table])) {
                    [$column, $parent] = self::CHILDREN[$table];
                    if (! in_array($row[$column] ?? null, array_column($tables[$parent], 'id'))) {
                        $this->invalid();
                    }
                }
                foreach (self::REFERENCES[$table] ?? [] as $column => $parent) {
                    if (isset($row[$column]) && ! in_array($row[$column], array_column($tables[$parent], 'id'))) {
                        $this->invalid('Eine zugehörige persönliche Unterrichtseinstellung fehlt in der Sicherung.');
                    }
                }
                $this->validateSharedReferences($user, $table, $row, $tables);
            }
            if (DB::table($table)->whereIn('id', array_diff($ids, array_column($current[$table], 'id')))->exists()) {
                $this->invalid('Eine gespeicherte Kennung gehört inzwischen zu anderen Daten. Es wurde nichts wiederhergestellt.');
            }
        }
        $expectedFiles = $this->fileReferences($sourceTables ?? $tables, (int) $user->school_id);
        if (count($expectedFiles) !== count($payload['files'])) {
            $this->invalid('Die Sicherung enthält nicht alle benötigten Dateien.');
        }
        foreach ($expectedFiles as $index => $expected) {
            $file = $payload['files'][$index] ?? [];
            if (array_intersect_key($file, self::FILE_REFERENCE_KEYS) !== array_intersect_key($expected, self::FILE_REFERENCE_KEYS)) {
                $this->invalid('Die Sicherung enthält eine unvollständige oder beschädigte Datei.');
            }
            if ($payload['version'] === 2) {
                if (! is_int($file['size_bytes'] ?? null) || $file['size_bytes'] < 0 || ! is_string($file['sha256'] ?? null)
                    || preg_match('/\A[0-9a-f]{64}\z/', $file['sha256']) !== 1
                    || ! TeachingWorkSubmissions::matchesIntegrity([
                        'sha256' => $expected['_expected_sha256'] ?? null,
                        'size' => $expected['_expected_size'] ?? null,
                    ], $file['size_bytes'], $file['sha256'])) {
                    $this->invalid('Die Sicherung enthält eine unvollständige oder beschädigte Datei.');
                }

                continue;
            }
            $content = is_string($file['content'] ?? null) ? base64_decode($file['content'], true) : false;
            if ($content === false || ! hash_equals(hash('sha256', $content), (string) ($file['sha256'] ?? ''))) {
                $this->invalid('Die Sicherung enthält eine unvollständige oder beschädigte Datei.');
            }
            $this->assertPortalSubmissionIntegrity($expected, $content);
        }
    }

    /** @param array<string, mixed> $row
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     */
    private function validateSharedReferences(User $user, string $table, array $row, array $tables): void
    {
        foreach (['schoolyear_id' => 'schoolyears', 'source_schoolyear_id' => 'schoolyears', 'import116_id' => 'import116'] as $column => $target) {
            if (isset($row[$column]) && ! $this->rememberReference("{$target}:{$user->school_id}:{$row[$column]}", fn (): bool => DB::table($target)->where('id', $row[$column])->where('school_id', $user->school_id)->sharedLock()->first(['id']) !== null)) {
                $this->invalid('Ein benötigtes Schuljahr oder ein Schülerimport fehlt.');
            }
        }
        $userColumns = in_array($table, self::ROOTS, true) ? [] : ['user_id', 'linked_user_id', 'added_by_user_id', 'confirmed_by_user_id'];
        foreach ($userColumns as $column) {
            if (isset($row[$column]) && ! $this->rememberReference("users:{$user->school_id}:{$row[$column]}", fn (): bool => DB::table('users')->where('id', $row[$column])->where('school_id', $user->school_id)->sharedLock()->first(['id']) !== null)) {
                $this->invalid('Ein benötigtes Benutzer- oder Schülerkonto fehlt. Konten werden durch diese Sicherung nicht verändert.');
            }
        }
        if (isset($row['material_card_id']) && ! $this->rememberReference("material:{$user->id}:{$row['material_card_id']}", fn (): bool => app(MaterialService::class)->loadMaterialCardForCurriculumUse($user, (int) $row['material_card_id']) !== null)) {
            $this->invalid('Ein verknüpftes Material fehlt oder ist nicht mehr freigegeben.');
        }
        if (isset($row['material_card_attachment_id']) && (! isset($row['material_card_id']) || ! $this->rememberReference("attachment:{$row['material_card_id']}:{$row['material_card_attachment_id']}", fn (): bool => DB::table('material_card_attachments')->where('id', $row['material_card_attachment_id'])->where('material_card_id', $row['material_card_id'])->exists()))) {
            $this->invalid('Ein verknüpfter Materialanhang ist nicht mehr vorhanden.');
        }
        if ($table === 'teaching_courses' && isset($row['teaching_schema_id'])) {
            $ownSchema = collect($tables['teaching_schemas'])->contains(fn (array $schema): bool => $schema['schema_id'] === $row['teaching_schema_id'] && $schema['schoolyear_id'] == $row['schoolyear_id']);
            if (! $ownSchema && ! $this->rememberReference("schema:{$user->school_id}:{$row['teaching_schema_id']}", fn (): bool => DB::table('teaching_schemas')->where('schema_id', $row['teaching_schema_id'])->whereNull('user_id')->where(fn ($query) => $query->whereNull('school_id')->orWhere('school_id', $user->school_id))->exists())) {
                $this->invalid('Ein benötigtes Bewertungsschema fehlt.');
            }
        }
    }

    private function rememberReference(string $key, Closure $check): bool
    {
        return $this->sharedReferenceChecks[$key] ??= $check();
    }

    /** @param array<string, array<int, array<string, mixed>>> $current
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     */
    private function assertNoExternalDependents(array $current, array $tables): void
    {
        $edges = self::REFERENCES;
        foreach (self::CHILDREN as $table => [$column, $parent]) {
            $edges[$table][$column] = $parent;
        }
        $edges['material_share_targets']['user_group_id'] = 'user_groups';
        foreach ($edges as $dependent => $references) {
            foreach ($references as $column => $parent) {
                $affected = array_unique(array_merge(array_column($current[$parent], 'id'), array_column($tables[$parent], 'id')));
                if (DB::table($dependent)->whereIn($column, $affected)->whereNotIn('id', array_column($current[$dependent] ?? [], 'id'))->lockForUpdate()->first(['id'])) {
                    $this->invalid('Andere Daten oder Materialfreigaben verwenden einen zu entfernenden Datensatz. Die Wiederherstellung wurde abgebrochen.');
                }
            }
        }
    }

    /** @param array<string, array<int, array<string, mixed>>> $tables
     * @return array<int, array{table:string,id:int,column:string,disk:string,path:string,_canonical_local?:true}>
     */
    private function fileReferences(array $tables, int $schoolId): array
    {
        $files = [];
        foreach ($tables['teaching_course_works'] ?? [] as $row) {
            $status = is_array($row['status'] ?? null) ? $row['status'] : json_decode($row['status'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $course = collect($tables['teaching_courses'])->firstWhere('id', $row['teaching_course_id']);
            foreach (TeachingWorkAssignmentMail::artifactReferences($status) as $key => $file) {
                $this->assertSafeFilePath('teaching_course_works', $row + ['school_id' => $course['school_id']], $file['file_path'], $file['storage_disk']);
                $files[] = ['table' => 'teaching_course_works', 'id' => (int) $row['id'], 'column' => "status.{$key}.file_path", 'disk' => 'local', 'path' => $file['file_path']];
            }
            foreach (['evaluation_pdfs', 'dispatch_logs', 'student_task_files', 'portal_submissions'] as $key) {
                foreach ($status[$key] ?? [] as $index => $file) {
                    $reference = ['table' => 'teaching_course_works', 'id' => (int) $row['id'], 'column' => "status.{$key}.{$index}.file_path"];
                    if ($key === 'portal_submissions') {
                        $portal = TeachingWorkSubmissions::storageReferenceFor((int) $course['school_id'], (int) $row['id'], $file);
                        if ($portal === null) {
                            $this->invalid('Eine Portalabgabe hat einen ungültigen Speicherort.');
                        }
                        $reference += $portal + ['_expected_sha256' => $file['sha256'] ?? null, '_expected_size' => $file['size'] ?? null];
                    } else {
                        $this->assertSafeFilePath('teaching_course_works', $row + ['school_id' => $course['school_id']], $file['file_path'], $file['storage_disk']);
                        $reference += ['disk' => 'local', 'path' => $file['file_path']];
                    }
                    $files[] = $reference;
                }
            }
        }
        foreach ($tables['teaching_course_student_entries'] ?? [] as $row) {
            if (! array_key_exists('sokrates_pdf_disk', $row) || empty($row['sokrates_pdf_path'])) {
                continue;
            }
            $course = collect($tables['teaching_courses'])->firstWhere('id', $row['teaching_course_id']);
            $reference = TeachingSokratesPdf::storageReferenceFor((int) $course['school_id'], (int) $row['user_id'],
                (int) $row['teaching_course_id'], (int) $row['id'], $row['sokrates_pdf_path'], $row['sokrates_pdf_disk']);
            if ($reference === null) {
                $this->invalid('Eine Sokrates-Original-PDF hat eine ungültige Dateireferenz.');
            }
            $files[] = ['table' => 'teaching_course_student_entries', 'id' => (int) $row['id'], 'column' => 'sokrates_pdf_path'] + $reference;
        }
        foreach (['teaching_curriculum_documents', 'teaching_course_date_material_attachments', 'teaching_imported_curricula'] as $table) {
            foreach ($tables[$table] as $row) {
                $column = 'file_path';
                $disk = (string) ($row['storage_disk'] ?? '');
                $path = $row['file_path'] ?? null;
                if ($table === 'teaching_curriculum_documents' && ! in_array($row['source_type'], ['upload', 'unit_file'], true)) {
                    continue;
                }
                if ($table === 'teaching_imported_curricula') {
                    $archive = json_decode($row['materials'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
                    $path = $archive['archive_path'] ?? null;
                    $column = 'materials.archive_path';
                    $disk = 'local';
                    if ($path !== null && ! preg_match('~^teaching/imported_curricula/[a-f0-9-]{36}\.zip$~D', $path)) {
                        $this->invalid('Ein Curriculum-Archiv hat einen ungültigen Pfad.');
                    }
                }
                if (! is_string($path) || $path === '') {
                    continue;
                }
                $canonicalLocal = $this->isSynchronisedOrSchoolRestoredFile($table, $row, $schoolId, $path, $disk);
                if ($canonicalLocal) {
                    $disk = 'local';
                } else {
                    if ($table === 'teaching_curriculum_documents' && $row['source_type'] === 'unit_file' && $disk === 's3') {
                        $disk = app(CurriculumUnitFileService::class)->diskName(new TeachingCurriculumDocument(['storage_disk' => $disk]));
                    }
                    $this->assertSafeFilePath($table, $row + ['school_id' => $schoolId], $path, $disk);
                }
                $files[] = ['table' => $table, 'id' => (int) $row['id'], 'column' => $column, 'disk' => $disk, 'path' => $path]
                    + ($canonicalLocal ? ['_canonical_local' => true] : []);
            }
        }

        return $files;
    }

    /** @param array<string, mixed> $row */
    private function isSynchronisedOrSchoolRestoredFile(string $table, array $row, int $schoolId, string $path, string $disk): bool
    {
        if (! in_array($disk, ['', 'local'], true)
            || ! in_array($table, ['teaching_curriculum_documents', 'teaching_course_date_material_attachments'], true)) {
            return false;
        }

        $syncPrefix = "teaching/synchronisation/{$schoolId}/";
        if (str_starts_with($path, $syncPrefix)) {
            return preg_match('~\A[a-f0-9]{64}(?:-sync-[1-9][0-9]*)?(?:\.[a-z0-9]{1,12})?\z~', substr($path, strlen($syncPrefix))) === 1;
        }

        if ($table !== 'teaching_curriculum_documents') {
            return false;
        }

        $restorePrefix = "teaching/curriculum_documents/{$row['teaching_curriculum_id']}/";
        if (! str_starts_with($path, $restorePrefix) || str_contains($path, '..')) {
            return false;
        }

        $basename = substr($path, strlen($restorePrefix));
        $uuid = substr($basename, 0, 36);
        $filename = substr($basename, 36);

        return Str::isUuid($uuid) && preg_match('~\A-[^/\\\\:\x00-\x1f\x7f]+\z~u', $filename) === 1;
    }

    /** @param array<string, mixed> $row */
    private function assertSafeFilePath(string $table, array $row, string $path, string $disk): void
    {
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, ':') || str_contains($path, "\0") || str_starts_with($path, '/')) {
            $this->invalid('Eine Unterrichtsdatei hat einen ungültigen Pfad.');
        }
        $relative = $disk === '' && str_starts_with($path, 'app/private/') ? substr($path, 12) : $path;
        $allowed = match ($table) {
            'teaching_course_works' => ['teaching/work_evaluations/'.$row['school_id'].'/', 'teaching/work_dispatches/'.$row['school_id'].'/', 'teaching/work_tasks/'.$row['school_id'].'/', 'teaching/work_submissions/'.$row['school_id'].'/', 'teaching/assignment-mail/'.$row['id'].'/', 'teaching/assignment-mail/'.$row['school_id'].'/restored/', 'teaching/synchronisation/'.$row['school_id'].'/', 'teaching/personal_restores/'],
            'teaching_course_date_material_attachments' => ['teaching/course_date_materials/'.$row['teaching_course_date_material_id'].'/', 'teaching/personal_restores/'],
            'teaching_curriculum_documents' => [$row['school_id'].'/curricula/'.$row['teaching_curriculum_id'].'/', 'teaching/curriculum_unit_files/'.$row['teaching_curriculum_id'].'/', 'teaching/curriculum_imports/', 'teaching/personal_restores/'],
            default => ['teaching/imported_curricula/'],
        };
        if (! collect($allowed)->contains(fn (string $prefix): bool => str_starts_with($relative, $prefix))) {
            $this->invalid('Eine Unterrichtsdatei liegt außerhalb des zulässigen Speicherbereichs.');
        }
    }

    private function assertPortalSubmissionIntegrity(array $file, string $content): void
    {
        if (! TeachingWorkSubmissions::matchesIntegrity(
            ['sha256' => $file['_expected_sha256'] ?? null, 'size' => $file['_expected_size'] ?? null],
            strlen($content),
            hash('sha256', $content),
        )) {
            $this->invalid('Eine Portalabgabe ist beschädigt oder unvollständig.');
        }
    }

    /** @return array{resource, int} */
    private function openFile(array $file): array
    {
        $path = $file['path'];
        if ($file['disk'] === '' && str_starts_with($path, 'app/private/')) {
            $path = substr($path, 12);
        }
        $disks = $file['disk'] !== '' ? [$file['disk']] : array_unique([config('filesystems.default'), 'local', 's3']);
        foreach ($disks as $disk) {
            if (! is_string($disk) || ! is_array(config("filesystems.disks.{$disk}"))) {
                continue;
            }
            try {
                $storage = Storage::disk($disk);
                if ($storage->exists($path)) {
                    if ($file['_canonical_local'] ?? false) {
                        app(TeachingSynchronisationFiles::class)->assertCanonicalFile($storage->path($path), $storage->path(''));
                    }
                    $fileSize = $storage->size($path);
                    $stream = $storage->readStream($path);
                    if (is_resource($stream)) {
                        return [$stream, $fileSize];
                    }
                }
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (Throwable) {
                continue;
            }
        }
        $this->invalid('Eine Unterrichtsdatei fehlt oder kann nicht gelesen werden. Es wurde keine unvollständige Sicherung angelegt.');
    }

    /** @param resource|string $content */
    private function restoreFile(array &$tables, array $file, $content): void
    {
        $isPortal = $file['table'] === 'teaching_course_works' && str_starts_with($file['column'], 'status.portal_submissions.');
        $isSokrates = $file['table'] === 'teaching_course_student_entries' && $file['column'] === 'sokrates_pdf_path';
        $disk = ($isPortal || $isSokrates) ? TeachingWorkSubmissions::writeDisk() : 'local';
        $directory = 'teaching/personal_restores/';
        if ($isPortal) {
            $work = collect($tables['teaching_course_works'])->firstWhere('id', $file['id']);
            $course = collect($tables['teaching_courses'])->firstWhere('id', $work['teaching_course_id']);
            $status = is_array($work['status']) ? $work['status'] : json_decode($work['status'], true, flags: JSON_THROW_ON_ERROR);
            $studentId = (int) data_get($status, substr($file['column'], strlen('status.'), -strlen('.file_path')).'.student_id');
            $directory = $studentId > 0 ? TeachingStudentFiles::submissionDirectory((int) $course['school_id'], $studentId, (int) $work['id']).'/'
                : "teaching/work_submissions/{$course['school_id']}/restored/";
        }
        if ($isSokrates) {
            $entry = collect($tables['teaching_course_student_entries'])->firstWhere('id', $file['id']);
            $course = collect($tables['teaching_courses'])->firstWhere('id', $entry['teaching_course_id']);
            $directory = TeachingSokratesPdf::directory((int) $course['school_id'], (int) $entry['user_id'], (int) $entry['id'], $entry['type'] ?? null).'/';
        }
        $path = $file['column'] === 'materials.archive_path' ? 'teaching/imported_curricula/'.Str::uuid().'.zip'
            : $directory.Str::uuid().($isSokrates ? '.pdf' : '');
        $this->fileRollback->track($disk, $path);
        if (! Storage::disk($disk)->put($path, $content, ['visibility' => 'private'])) {
            $this->invalid('Eine Datei konnte nicht wiederhergestellt werden.');
        }
        foreach ($tables[$file['table']] as &$row) {
            if ((int) $row['id'] !== $file['id']) {
                continue;
            }
            if ($isSokrates) {
                $row['sokrates_pdf_path'] = $path;
                $row['sokrates_pdf_disk'] = $disk;
            } elseif ($file['column'] === 'materials.archive_path') {
                $materials = json_decode($row['materials'], true, 512, JSON_THROW_ON_ERROR);
                $materials['archive_path'] = $path;
                $row['materials'] = json_encode($materials, JSON_THROW_ON_ERROR);
            } elseif ($file['table'] === 'teaching_course_works' && str_starts_with($file['column'], 'status.assignment_mail.')) {
                $status = is_array($row['status']) ? $row['status'] : json_decode($row['status'], true, 512, JSON_THROW_ON_ERROR);
                $refs = TeachingWorkAssignmentMail::artifactReferences($status);
                $key = substr($file['column'], strlen('status.'), -strlen('.file_path'));
                if (! isset($refs[$key])) {
                    $this->invalid('Unbekannte Dateizuordnung der E-Mail-Vorbereitung.');
                }
                data_set($status, $key.'.file_path', $path);
                $row['status'] = json_encode($status, JSON_THROW_ON_ERROR);
            } elseif ($file['table'] === 'teaching_course_works' && preg_match('/\Astatus\.(evaluation_pdfs|dispatch_logs|student_task_files|portal_submissions)\.(\d+)\.file_path\z/', $file['column'], $match)) {
                $status = is_array($row['status']) ? $row['status'] : json_decode($row['status'], true, 512, JSON_THROW_ON_ERROR);
                $status[$match[1]][(int) $match[2]]['file_path'] = $path;
                $status[$match[1]][(int) $match[2]]['storage_disk'] = $disk;
                $row['status'] = json_encode($status, JSON_THROW_ON_ERROR);
            } else {
                $row['file_path'] = $path;
                if ($file['table'] === 'teaching_curriculum_documents') {
                    $row['storage_disk'] = 'local';
                }
            }
        }
        unset($row);
    }

    private function invalid(string $message = 'Die Sicherung ist ungültig oder gehört nicht zu diesem Benutzer und dieser Schule.'): never
    {
        throw ValidationException::withMessages(['backup' => $message]);
    }
}

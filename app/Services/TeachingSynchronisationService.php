<?php

namespace App\Services;

use App\Casts\Import116HistorySnapshot;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class TeachingSynchronisationService
{
    private const string APPLY_LOCK = 'teaching-sync-apply';

    private const array DROPBOX_BINDINGS = [
        'teaching_work_dropbox_folders' => 'dropbox_folders',
        'teaching_work_module_links' => 'dropbox_module_links',
    ];

    public function __construct(
        private TeachingLiveSource $source,
        private TeachingSynchronisationGraph $graph,
        private TeachingSynchronisationFiles $files,
        private TeachingSynchronisationBackup $backups,
    ) {}

    public static function available(): bool
    {
        return app(RestaurantSynchronisationService::class)::available()
            && in_array(config('filesystems.default'), ['local', 'public'], true)
            && empty(DB::connection()->getConfig('url')) && empty(DB::connection()->getConfig('unix_socket'))
            && empty(DB::connection()->getConfig('prefix'));
    }

    public static function oneStepAvailable(): bool
    {
        return static::available() && config('schooltool.teaching_sync_one_step') === true;
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->hasRole('super_admin'), 403, 'Nur Superadmins dürfen Unterrichtsdaten synchronisieren.');
        abort_unless(static::available(), 403, 'Die Synchronisation ist ausschließlich lokal unter Windows verfügbar.');
    }

    public function preview(User $actor): array
    {
        return $this->preparePreview($actor);
    }

    public function run(User $actor): array
    {
        $this->authorize($actor);
        abort_unless(static::oneStepAvailable(), 403, 'Der Direktstart ist für diese Installation nicht aktiviert.');
        $preview = $this->preparePreview($actor, repairMissingFiles: true);
        if ($preview['conflicts'] !== []) {
            throw ValidationException::withMessages(['synchronisation' => $preview['conflicts']]);
        }

        return $this->apply($actor, $preview['token']) + [
            'repaired_files' => $preview['repaired_files'],
            'file_warning_count' => count($preview['file_warnings']),
        ];
    }

    private function preparePreview(User $actor, bool $repairMissingFiles = false): array
    {
        $this->authorize($actor);
        $school = School::query()->findOrFail($actor->school_id);
        $source = $this->source->snapshot($school, includeFileContents: false);
        if (($source['school'] ?? null) !== ['id' => $school->id, 'short_name' => $school->short_name, 'long_name' => $school->long_name]
            || array_keys($source['tables'] ?? []) !== array_keys(TeachingSynchronisationGraph::TABLES)) {
            throw new RuntimeException('Schulidentität oder Unterrichtsumfang stimmt nicht überein.');
        }
        $local = DB::transaction(fn (): array => $this->localState((int) $actor->school_id));
        $repairedFiles = $repairMissingFiles ? $this->repairMissingFiles($school, $source, $local['files']) : null;
        if ($repairedFiles !== null) {
            unset($local);
            $local = DB::transaction(fn (): array => $this->localState((int) $actor->school_id));
        }
        $plan = $this->checkedPlan($source, $local, (int) $actor->school_id, preview: true);
        $summary = [];
        foreach (TeachingSynchronisationGraph::TABLES as $table => $scope) {
            $summary[] = ['table' => $table, 'live' => count($source['tables'][$table]),
                'local' => count($local['tables'][$table]), 'replaced' => count($local['tables'][$table]),
                'bytes' => strlen(json_encode($source['tables'][$table], JSON_THROW_ON_ERROR))];
        }
        $token = null;
        if ($plan['conflicts'] === []) {
            $token = Str::random(64);
            Cache::store('file')->put('teaching-sync:'.$token, Crypt::encryptString(json_encode([
                'actor' => $actor->id, 'school' => $actor->school_id, 'local_hash' => $this->fingerprint($local),
                'source_hash' => $this->fingerprint($this->sourceContent($source, metadataOnly: true)),
                'source_files_metadata_only' => true,
                'file_targets_hash' => $this->fingerprint($plan['file_targets']),
                'reused_file_hashes' => $plan['reused_file_hashes'],
            ], JSON_THROW_ON_ERROR)), now()->addMinutes(15));
        }

        return ['token' => $token, 'school' => $school->long_name, 'captured_at' => $source['captured_at'],
            'expires_in_minutes' => 15, 'summary' => $summary, 'schoolyears' => array_map(fn (array $year): array => array_intersect_key($year, array_flip(['name', 'from', 'until'])), $source['schoolyears']),
            'files' => count(array_filter($source['files'], fn (array $file): bool => ! isset($file['warning']))),
            'file_warnings' => array_values(array_column($source['files'], 'warning')),
            'relocated_files' => $plan['relocated_files'],
            'reused_files' => $plan['reused_files'],
            'repaired_files' => $repairedFiles ?? 0,
            'file_bytes' => array_sum(array_column($source['files'], 'size')),
            'local_files' => count(array_filter($local['files'], fn (array $file): bool => ! isset($file['warning']))),
            'new_schoolyears' => count($plan['new_years']),
            'new_accounts' => count($plan['new_users']), 'new_students' => count($plan['new_imports']),
            'new_teachers' => count($plan['new_teachers']), 'updated_teachers' => count($plan['updated_teachers']),
            'skipped_notification_reads' => $plan['skipped_notification_reads'],
            'changed_teachers' => array_map(function (array $teacher) use ($local): array {
                $existing = array_values(array_filter($local['teachers'], fn (array $row): bool => $row['id'] === $teacher['id']))[0];
                $changes = array_diff_assoc(array_diff_key($teacher, ['id' => true]), $existing);

                return ['id' => $teacher['id'], 'email' => $teacher['email'],
                    'changes' => array_map(fn (string $field): array => ['field' => $field,
                        'before' => $existing[$field] ?? null, 'after' => $teacher[$field]], array_keys($changes))];
            }, $plan['updated_teachers']),
            'updated_schoolyears' => $plan['updated_years'],
            'changed_contacts' => $plan['changed_contacts'], 'conflicts' => $plan['conflicts'],
            'dropbox_notices' => $plan['dropbox_notices'],
            'dropbox_warnings' => $plan['dropbox_warnings'],
            'shared' => ['users' => count($source['users']), 'import116' => count($source['import116']),
                'settings' => count($source['school_tools'][0] ?? []),
                'teachers' => count($source['teachers']),
                'bytes' => strlen(json_encode([$source['users'], $source['import116'], $source['schoolyears'], $source['school_tools'], $source['teachers']], JSON_THROW_ON_ERROR))]];
    }

    public function apply(User $actor, string $token): array
    {
        $this->authorize($actor);

        return Cache::store('file')->lock(self::APPLY_LOCK, 900)->block(3, function () use ($actor, $token): array {
            $encrypted = Cache::store('file')->get('teaching-sync:'.$token);
            if (! is_string($encrypted)) {
                throw new RuntimeException('Vorschau abgelaufen oder bereits übernommen; bitte erneut prüfen.');
            }
            $preview = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
            if ($preview['actor'] !== $actor->id || $preview['school'] !== $actor->school_id) {
                throw new RuntimeException('Vorschau gehört nicht zu diesem Benutzer und Schulkontext.');
            }
            $reusedFileHashes = $preview['reused_file_hashes'] ?? [];
            $currentSource = $this->source->snapshot(School::query()->findOrFail($actor->school_id), reusedFileHashes: $reusedFileHashes);
            $metadataOnly = isset($preview['source_hash']) && ($preview['source_files_metadata_only'] ?? false) === true;
            $sourceHash = $preview['source_hash'] ?? $this->fingerprint($this->sourceContent($preview['source']));
            if (! hash_equals($sourceHash, $this->fingerprint($this->sourceContent($currentSource, $metadataOnly)))) {
                Cache::store('file')->forget('teaching-sync:'.$token);
                throw new RuntimeException('Der Cloud-Unterrichtsstand oder seine Dateien wurden seit der Vorschau geändert. Bitte den aktuellen Umfang erneut prüfen.');
            }
            $preview['source'] = $currentSource;
            unset($currentSource);
            $created = [];
            $backup = null;
            $dropboxWarnings = [];
            try {
                DB::transaction(function () use ($actor, $preview, $reusedFileHashes, &$created, &$backup, &$dropboxWarnings): void {
                    $local = $this->localState((int) $actor->school_id, true);
                    if (! hash_equals($preview['local_hash'], $this->fingerprint($local))) {
                        throw new RuntimeException('Lokale Daten oder Dateien wurden seit der Vorschau geändert. Bitte erneut prüfen.');
                    }
                    $plan = $this->checkedPlan($preview['source'], $local, (int) $actor->school_id, reusedFileHashes: $reusedFileHashes);
                    if ($plan['conflicts'] !== []) {
                        throw ValidationException::withMessages(['synchronisation' => $plan['conflicts']]);
                    }
                    if (isset($preview['file_targets_hash']) && ! hash_equals($preview['file_targets_hash'], $this->fingerprint($plan['file_targets']))) {
                        throw new RuntimeException('Lokale Dateiziele wurden seit der Vorschau geändert. Bitte erneut prüfen.');
                    }
                    $dropboxWarnings = $plan['dropbox_warnings'];
                    // The complete encrypted, private recovery copy must be persisted and verified before any replacement.
                    $backup = Str::random(64);
                    $backupPath = $this->backupPath($actor, $backup);
                    $this->assertTargetParents(Storage::disk('local')->path($backupPath));
                    $this->backups->write(['format' => 'schooltool-teaching-sync-safety-v2',
                        'school' => $actor->school_id, 'actor' => $actor->id, 'created_at' => now()->toISOString(), 'state' => $local,
                        'dropbox_recovery' => $plan['dropbox_recovery'],
                        'dropbox_module_recovery' => $plan['dropbox_module_recovery'],
                    ], $backupPath);
                    $this->files->assertCanonicalFile(Storage::disk('local')->path($backupPath), config('filesystems.disks.local.root'));
                    foreach ($plan['files'] as $file) {
                        $this->writeFile($file, $created);
                    }
                    foreach ($plan['new_years'] as $row) {
                        DB::table('schoolyears')->insert($row);
                    }
                    foreach ($plan['updated_years'] as $year) {
                        DB::table('schoolyears')->where('id', $year['id'])->where('school_id', $actor->school_id)->update($year['values']);
                    }
                    foreach ($plan['new_users'] as $id => $row) {
                        // No LIVE passwords, 2FA secrets, active status or privileged roles are copied.
                        DB::table('users')->insert([...$row, 'id' => $id, 'school_id' => $actor->school_id,
                            'is_active' => false, 'password' => Hash::make(Str::random(64)),
                            'created_at' => now(), 'updated_at' => now()]);
                    }
                    foreach ($plan['new_teachers'] as $row) {
                        DB::table('teachers')->insert([...$row, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    foreach ($plan['updated_teachers'] as $row) {
                        DB::table('teachers')->where('id', $row['id'])->where('school_id', $actor->school_id)
                            ->update(array_diff_key($row, ['id' => true]));
                    }
                    foreach ($plan['new_imports'] as $row) {
                        DB::table('import116')->insert($row);
                    }
                    foreach ($plan['updated_imports'] as $row) {
                        DB::table('import116')->where('id', $row['id'])->where('school_id', $actor->school_id)
                            ->update(array_diff_key($row, array_flip(['id', 'created_at'])));
                    }
                    foreach ($plan['users'] as $id => $settings) {
                        DB::table('users')->where('id', $id)->where('school_id', $actor->school_id)->update($settings);
                    }
                    foreach (array_reverse(array_keys(TeachingSynchronisationGraph::TABLES)) as $table) {
                        TeachingSynchronisationGraph::query(DB::connection(), $table, $local['tables'], (int) $actor->school_id)->delete();
                    }
                    foreach ($plan['tables'] as $table => $rows) {
                        foreach (array_chunk($rows, 100) as $chunk) {
                            if ($table === 'import116_run_changes') {
                                $chunk = array_map(Import116HistorySnapshot::encryptRow(...), $chunk);
                            }
                            DB::table($table)->insert($chunk);
                        }
                    }
                    foreach (self::DROPBOX_BINDINGS as $table => $key) {
                        foreach ($plan[$key] as $binding) {
                            DB::table($table)->insert($binding);
                        }
                    }
                    DB::table('school_tools')->where('school_id', $actor->school_id)->update($preview['source']['school_tools'][0]);
                });
            } catch (\Throwable $exception) {
                // Old files were never overwritten or deleted. Remove only files exclusively created by this attempt.
                $this->removeCreatedFiles($created);
                throw $exception;
            }
            Cache::store('file')->forget('teaching-sync:'.$token);

            return ['backup' => $backup, 'dropbox_warnings' => $dropboxWarnings,
                'message' => 'Der geprüfte Cloud-Unterrichtsstand einschließlich Unterricht Tools wurde lokal übernommen. Sicherheitsbackup gespeichert. Bitte Unterricht neu laden.'];
        });
    }

    public function backupPath(User $actor, string $backup): string
    {
        $this->authorize($actor);
        if (! preg_match('/\A[a-zA-Z0-9]{64}\z/', $backup)) {
            abort(404);
        }

        return "teaching/synchronisation-backups/{$actor->school_id}/{$backup}.enc";
    }

    private function localState(int $schoolId, bool $lock = false): array
    {
        $state = $this->graph->capture(DB::connection(), $schoolId, $lock, true);
        foreach (self::DROPBOX_BINDINGS as $table => $key) {
            $bindings = DB::table($table)
                ->whereIn('teaching_course_work_id', array_column($state['tables']['teaching_course_works'], 'id'))
                ->orderBy('id');
            if ($lock) {
                $bindings->lockForUpdate();
            }
            $state[$key] = $bindings->get()->map(fn (object $row): array => (array) $row)->all();
        }
        $localBindings = [...$state['dropbox_folders'], ...$state['dropbox_module_links']];
        $state['files'] = $this->files->capture($state['tables'], config('filesystems'), false, true);
        $state['conflicts'] = [];
        $ownedConnections = DB::table('dropbox_connections')
            ->join('users', 'users.id', '=', 'dropbox_connections.user_id')
            ->where('users.school_id', $schoolId)
            ->whereIn('dropbox_connections.id', array_column($localBindings, 'dropbox_connection_id'))
            ->pluck('dropbox_connections.id')->all();
        foreach ($localBindings as $folder) {
            if (! in_array($folder['dropbox_connection_id'], $ownedConnections, true)) {
                $state['conflicts'][] = 'Lokale Dropbox-Ordnerzuordnung gehört zu einem Konto außerhalb der Schule.';
            }
        }
        foreach ($state['tables'] as $table => $rows) {
            foreach ($rows as $row) {
                if (isset($row['school_id']) && (int) $row['school_id'] !== $schoolId) {
                    $state['conflicts'][] = "Lokale Daten aus einer anderen Schule sind in {$table} mit dem Unterricht verknüpft.";
                }
                foreach (TeachingSynchronisationGraph::references($table) as $column => $parent) {
                    if (! isset($row[$column])) {
                        continue;
                    }
                    $parents = $state['tables'][$parent] ?? $state[$parent] ?? [];
                    if (! in_array($row[$column], array_column($parents, 'id'), true)) {
                        $state['conflicts'][] = "Lokale Beziehung {$table}.{$column} fehlt oder liegt außerhalb der Schule.";
                    }
                }
            }
        }
        foreach ($state['files'] as $file) {
            if (isset($file['error'])) {
                $state['conflicts'][] = 'Lokale Datei '.$file['path'].': '.$file['error'];
            }
        }
        $tables = [...array_keys(TeachingSynchronisationGraph::TABLES), ...array_keys(self::DROPBOX_BINDINGS), 'users', 'schoolyears', 'import116', 'school_tools', 'teachers'];
        $engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->whereIn('TABLE_NAME', $tables)->pluck('ENGINE');
        if ($engines->count() !== count($tables) || $engines->contains(fn ($engine): bool => strcasecmp((string) $engine, 'InnoDB') !== 0)) {
            $state['conflicts'][] = 'Alle betroffenen Tabellen müssen transaktionale InnoDB-Tabellen sein.';
        }
        if (DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())->whereIn('EVENT_OBJECT_TABLE', $tables)->exists()) {
            $state['conflicts'][] = 'Datenbank-Trigger könnten fremde Module verändern; Synchronisation gesperrt.';
        }
        // Catch foreign-school, orphan and non-scoped references, including cascades in other modules.
        $replacementTables = $state['tables'];
        foreach (self::DROPBOX_BINDINGS as $table => $key) {
            $replacementTables[$table] = $state[$key];
        }
        $references = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('REFERENCED_TABLE_NAME', array_keys($replacementTables))
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']);
        foreach ($references as $reference) {
            if ($reference->REFERENCED_COLUMN_NAME !== 'id') {
                $state['conflicts'][] = 'Unbekannte Beziehung zu einer Unterrichtstabelle.';

                continue;
            }
            $query = DB::table($reference->TABLE_NAME)->whereIn($reference->COLUMN_NAME,
                array_column($replacementTables[$reference->REFERENCED_TABLE_NAME], 'id'));
            if (isset($replacementTables[$reference->TABLE_NAME])) {
                if ($reference->TABLE_NAME === TeachingSynchronisationGraph::NOTIFICATION_READS) {
                    $query->whereNotIn('teaching_course_id', array_column($replacementTables['teaching_courses'], 'id'));
                } else {
                    $query->whereNotIn('id', array_column($replacementTables[$reference->TABLE_NAME], 'id'));
                }
            }
            if ($query->exists()) {
                $state['conflicts'][] = "Fremde Daten in {$reference->TABLE_NAME} referenzieren zu ersetzende Unterrichtsdaten.";
            }
        }

        return $state;
    }

    /** @param  list<string>  $reusedFileHashes */
    private function checkedPlan(array $source, array $local, int $schoolId, bool $preview = false, array $reusedFileHashes = []): array
    {
        $plan = $this->graph->plan($source, $local, $schoolId);
        $plan['conflicts'] = [...$plan['conflicts'], ...($local['conflicts'] ?? [])];
        $plan = $this->planLocalDropboxFolders($plan, $local);
        $plan = $this->planLocalDropboxFolders($plan, $local, 'dropbox_module_links', 'dropbox_module_recovery');
        foreach ($source['files'] as $file) {
            if (isset($file['error'])) {
                $plan['conflicts'][] = 'Cloud-Datei '.$file['path'].': '.$file['error'];
            }
        }
        if (count($source['school_tools']) !== 1 || count($local['school_tools']) !== 1) {
            $plan['conflicts'][] = 'Schuleinstellungen fehlen oder sind mehrdeutig.';
        }
        foreach (TeachingSynchronisationGraph::TABLES as $table => $scope) {
            $isNotificationReads = $table === TeachingSynchronisationGraph::NOTIFICATION_READS;
            $owned = array_column($local['tables'][$table], 'id');
            $mappedIds = array_column($plan['tables'][$table], 'id');
            if (! $isNotificationReads && DB::table($table)->whereIn('id', $mappedIds)->whereNotIn('id', $owned)->exists()) {
                $plan['conflicts'][] = "ID-Kollision mit fremden Daten in {$table}.";
            }
            $sourceIndexes = $source['unique_indexes'][$table] ?? [];
            $localIndexes = $local['unique_indexes'][$table] ?? [];
            sort($sourceIndexes);
            sort($localIndexes);
            if ($sourceIndexes !== $localIndexes || ($isNotificationReads && ($localIndexes !== []
                || ($source['primary_keys'][$table] ?? []) !== TeachingSynchronisationGraph::NOTIFICATION_READ_KEY
                || ($local['primary_keys'][$table] ?? []) !== TeachingSynchronisationGraph::NOTIFICATION_READ_KEY))) {
                $plan['conflicts'][] = "Eindeutigkeitsschema unterscheidet sich: {$table}.";
            }
            foreach ($isNotificationReads ? [] : $localIndexes as $columns) {
                $rows = array_values(array_filter($plan['tables'][$table],
                    fn (array $row): bool => ! in_array(null, array_map(fn (string $column): mixed => $row[$column] ?? null, $columns), true)));
                foreach (array_chunk($rows, 100) as $chunk) {
                    $collision = DB::table($table)->whereNotIn('id', $owned)->where(function ($query) use ($chunk, $columns): void {
                        foreach ($chunk as $row) {
                            $query->orWhere(fn ($query) => $query->where(array_intersect_key($row, array_flip($columns))));
                        }
                    })->exists();
                    if ($collision) {
                        $plan['conflicts'][] = "Eindeutiger Wert kollidiert mit fremden Daten in {$table}: ".implode(', ', $columns).'.';
                        break;
                    }
                }
            }
            $normalize = function (array $keys): array {
                $keys = array_map(function (array $key): array {
                    $key = array_diff_key($key, array_flip(['foreign_schema', 'name']));
                    foreach (['on_update', 'on_delete'] as $action) {
                        $key[$action] = strtolower($key[$action]);
                        if ($key[$action] === 'restrict') {
                            $key[$action] = 'no action';
                        }
                    }

                    return $key;
                }, $keys);
                usort($keys, fn (array $left, array $right): int => strcmp(json_encode($left), json_encode($right)));

                return $keys;
            };
            if ($normalize($source['foreign_keys'][$table] ?? []) !== $normalize($local['foreign_keys'][$table] ?? [])) {
                $plan['conflicts'][] = "Beziehungsschema unterscheidet sich: {$table}.";
            }
            foreach ($source['foreign_keys'][$table] ?? [] as $key) {
                $parent = $key['foreign_table'];
                foreach ($source['tables'][$table] as $row) {
                    if (count($key['columns']) !== 1 || $key['foreign_columns'] !== ['id']) {
                        $plan['conflicts'][] = "Unbekannte zusammengesetzte Beziehung in {$table}.";

                        continue;
                    }
                    $column = $key['columns'][0];
                    if (! isset($row[$column]) || $parent === 'schools') {
                        continue;
                    }
                    $rows = $source['tables'][$parent] ?? $source[$parent] ?? $source['external'][$parent] ?? [];
                    if (! in_array($row[$column], array_column($rows, 'id'), true)) {
                        $plan['conflicts'][] = "Unvollständige Beziehung {$table}.{$column}.";
                    }
                }
            }
            foreach ($source['tables'][$table] as $row) {
                foreach ($local['columns'][$table] as $column) {
                    if (! $column['nullable'] && ! $column['auto_increment'] && $column['generation'] === null
                        && ($row[$column['name']] ?? null) === null) {
                        $plan['conflicts'][] = "Fehlende Pflichtangabe in {$table}.{$column['name']}.";
                    }
                }
            }
        }
        $attemptSourceIds = array_flip($plan['maps']['mc_attempts'] ?? []);
        foreach ($plan['tables']['mc_attempts'] as &$attempt) {
            $sourceId = $attemptSourceIds[$attempt['id']];
            $token = $source['mc_access_tokens'][$sourceId] ?? null;
            if (! is_string($token) || $token === '' || ! hash_equals($attempt['access_token_hash'], hash('sha256', $token))) {
                $plan['conflicts'][] = 'Ein Multiple-Choice-Zugangslink fehlt oder stimmt nicht mit dem geprüften Versuch überein.';

                continue;
            }
            $attempt['access_token'] = Crypt::encryptString($token);
        }
        unset($attempt);
        $runs = array_column($source['tables']['number_system_game_runs'], null, 'id');
        foreach ($source['tables']['number_system_game_members'] as $member) {
            if (($runs[$member['run_id']]['session_id'] ?? null) !== $member['session_id']) {
                $plan['conflicts'][] = 'Eine Zahlensystem-Teamteilnahme verweist auf eine andere Spielrunde.';
            }
        }
        foreach ($source['tables']['number_system_game_guests'] ?? [] as $guest) {
            if ($guest['run_id'] !== null && ($runs[$guest['run_id']]['session_id'] ?? null) !== $guest['session_id']) {
                $plan['conflicts'][] = 'Eine Zahlensystem-Gastteilnahme verweist auf eine andere Spielrunde.';
            }
        }
        foreach ($source['external'] ?? [] as $table => $rows) {
            if (! in_array($table, ['material_cards', 'material_card_attachments'], true)) {
                $plan['conflicts'][] = 'Unbekannte Beziehung zu einem fremden Modul.';

                continue;
            }
            foreach ($rows as $row) {
                $existing = (array) DB::table($table)->where('id', $row['id'])->first();
                if (isset($row['user_id'], $plan['maps']['users'][$row['user_id']])) {
                    $row['user_id'] = $plan['maps']['users'][$row['user_id']];
                }
                if (array_diff_key($existing, array_flip(['created_at', 'updated_at']))
                    !== array_diff_key($row, array_flip(['created_at', 'updated_at']))) {
                    $plan['conflicts'][] = "Materialbeziehung {$table} #{$row['id']} unterscheidet sich. Materialdaten werden nicht überschrieben.";
                }
            }
        }
        $relocated = [];
        $existing = [];
        $missingHashes = [];
        $reusedHashes = [];
        $plan['file_targets'] = [];
        try {
            $rewritten = $this->files->rewrite($plan['tables'], $source['files'], $schoolId, allowMetadataOnly: $preview || $reusedFileHashes !== [],
                resolveTarget: function (string $target, string $sha256, int $size) use (&$relocated, &$existing, &$missingHashes, &$reusedHashes): string {
                    ['path' => $path, 'existing' => $matches] = $this->availableFileTarget($target, $sha256, $size);
                    if ($path !== $target) {
                        $relocated[$path] = true;
                    }
                    if ($matches) {
                        $existing[$path] = true;
                        $reusedHashes[$sha256] = true;
                    } else {
                        $missingHashes[$sha256] = true;
                    }

                    return $path;
                });
            $plan['tables'] = $rewritten['tables'];
            $plan['files'] = $rewritten['files'];
            $plan['file_targets'] = array_column($plan['files'], 'sha256', 'path');
            if (! $preview && collect($plan['files'])->contains(fn (array $file): bool => $file['content'] === null && ! isset($existing[$file['path']]))) {
                $plan['conflicts'][] = 'Eine bereits geprüfte lokale Datei fehlt oder wurde geändert. Bitte erneut prüfen.';
            }
        } catch (RuntimeException $exception) {
            $plan['conflicts'][] = $exception->getMessage();
            $plan['files'] = [];
        }
        $plan['relocated_files'] = count($relocated);
        $plan['reused_files'] = count($existing);
        $plan['reused_file_hashes'] = array_keys(array_diff_key($reusedHashes, $missingHashes));
        $plan['conflicts'] = array_values(array_unique($plan['conflicts']));

        return $plan;
    }

    private function planLocalDropboxFolders(array $plan, array $local, string $key = 'dropbox_folders', string $recoveryKey = 'dropbox_recovery'): array
    {
        $plan[$key] = [];
        $plan[$recoveryKey] = [];
        $plan['dropbox_notices'] ??= [];
        $plan['dropbox_warnings'] ??= [];
        $moduleLinks = $key === 'dropbox_module_links';
        $label = $moduleLinks ? 'Modulverknüpfung' : 'Ordnerzuordnung';
        $localWorks = array_column($local['tables']['teaching_course_works'], null, 'id');
        $localFolders = array_column($local[$key], null, 'id');
        $localCourses = array_column($local['tables']['teaching_courses'], null, 'id');
        $mappedCourses = array_column($plan['tables']['teaching_courses'], null, 'id');
        $candidates = [];
        foreach ($plan['tables']['teaching_course_works'] as $work) {
            if (! isset($mappedCourses[$work['teaching_course_id']])) {
                continue;
            }
            $identity = $this->dropboxWorkIdentity($work, $mappedCourses[$work['teaching_course_id']]);
            $candidates[$identity][] = $work['id'];
        }
        $targets = [];
        foreach ($local[$key] as $folder) {
            $work = $localWorks[$folder['teaching_course_work_id']];
            $identity = $this->dropboxWorkIdentity($work, $localCourses[$work['teaching_course_id']]);
            $matches = $candidates[$identity] ?? [];
            if (count($matches) !== 1) {
                $plan[$recoveryKey][] = $folder;

                continue;
            }
            $target = $moduleLinks ? (string) $matches[0] : $folder['dropbox_connection_id'].'/'.$matches[0];
            $targets[$target][] = [...$folder, 'teaching_course_work_id' => $matches[0]];
        }
        foreach ($targets as $folders) {
            if (count($folders) !== 1) {
                foreach ($folders as $folder) {
                    $plan[$recoveryKey][] = $localFolders[$folder['id']];
                }

                continue;
            }
            $folder = $folders[0];
            $plan[$key][] = $folder;
            $original = $localFolders[$folder['id']];
            if ($original['teaching_course_work_id'] !== $folder['teaching_course_work_id']) {
                $plan['dropbox_notices'][] = "Lokale Dropbox-{$label}: Arbeit #{$original['teaching_course_work_id']} → #{$folder['teaching_course_work_id']}. Arbeit, Kurs, Schuljahr und Besitzer stimmen eindeutig überein.";
            }
        }
        foreach ($plan[$recoveryKey] as $folder) {
            $followUp = $moduleLinks ? 'Die Modulverknüpfung muss danach erneut hergestellt werden.' : 'Quick-Import erfordert danach eine erneute Ordnerauswahl.';
            $plan['dropbox_warnings'][] = "Lokale Dropbox-{$label} für Arbeit #{$folder['teaching_course_work_id']} hat kein eindeutiges Gegenstück. Sie wird im verschlüsselten Sicherheitsbackup aufbewahrt und keiner anderen Arbeit zugeordnet. {$followUp}";
        }

        return $plan;
    }

    private function dropboxWorkIdentity(array $work, array $course): string
    {
        $classes = is_array($course['classes']) ? $course['classes'] : json_decode($course['classes'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        sort($classes);

        return json_encode([
            'owner' => $course['user_id'], 'year' => $course['schoolyear_id'],
            'course' => $course['title'], 'classes' => $classes,
            'type' => $work['type'], 'title' => $work['title'], 'date' => $work['date_for_all_groups'],
        ], JSON_THROW_ON_ERROR);
    }

    private function sourceContent(array $source, bool $metadataOnly = false): array
    {
        if ($metadataOnly) {
            $source['files'] = array_map(fn (array $file): array => array_diff_key($file, ['content' => true]), $source['files']);
        }

        return array_diff_key($source, array_flip(['captured_at', 'max_ids']));
    }

    private function fingerprint(array $state): string
    {
        return $this->backups->fingerprint($state);
    }

    private function repairMissingFiles(School $school, array $source, array $localFiles): ?int
    {
        $targets = [];
        $disk = Storage::disk('local');
        foreach ($localFiles as $file) {
            if (! isset($file['error']) || $file['disk'] !== 'local'
                || ! preg_match("~\\Ateaching/synchronisation/{$school->id}/([a-f0-9]{64})(?:-sync-(?:[1-9]|1[0-9]))?(?:\\.[a-z0-9]{1,12})?\\z~", $file['path'], $match)) {
                continue;
            }
            $absolute = $disk->path($file['path']);
            if (! file_exists($absolute) && ! is_link($absolute)) {
                $targets[$file['path']] = $match[1];
            }
        }
        if ($targets === []) {
            return null;
        }

        $copies = array_column(array_filter($localFiles, fn (array $file): bool => isset($file['sha256'])), null, 'sha256');
        $sourceHashes = array_column($source['files'], 'sha256');
        $fetch = array_intersect(array_diff($targets, array_keys($copies)), $sourceHashes);
        if ($fetch !== []) {
            $download = $this->source->snapshot($school, reusedFileHashes: array_values(array_unique(array_diff($sourceHashes, $fetch))));
            if (! hash_equals($this->fingerprint($this->sourceContent($source, metadataOnly: true)),
                $this->fingerprint($this->sourceContent($download, metadataOnly: true)))) {
                throw new RuntimeException('Der Cloud-Stand hat sich während der Dateiwiederherstellung geändert. Bitte erneut starten.');
            }
            $copies += array_column(array_filter($download['files'], fn (array $file): bool => isset($file['content'])), null, 'sha256');
        }

        return Cache::store('file')->lock(self::APPLY_LOCK, 900)->block(3, function () use ($targets, $copies): int {
            $created = [];
            try {
                foreach ($targets as $path => $hash) {
                    if (! isset($copies[$hash]['content'])) {
                        continue;
                    }
                    $copy = $copies[$hash];
                    $bytes = base64_decode($copy['content'], true);
                    if ($bytes === false || strlen($bytes) !== $copy['size'] || ! hash_equals($hash, hash('sha256', $bytes))) {
                        throw new RuntimeException('Die geprüfte Ersatzdatei hat eine abweichende Prüfsumme.');
                    }
                    unset($bytes);
                    $this->writeFile([...$copy, 'path' => $path], $created);
                }
            } catch (\Throwable $exception) {
                $this->removeCreatedFiles($created);
                throw $exception;
            }

            return count($created);
        });
    }

    /** @param  list<string>  $paths */
    private function removeCreatedFiles(array $paths): void
    {
        foreach ($paths as $path) {
            $absolute = Storage::disk('local')->path($path);
            $this->files->assertCanonicalFile($absolute, config('filesystems.disks.local.root'));
            unlink($absolute);
        }
    }

    /** @return array{path: string, existing: bool} */
    private function availableFileTarget(string $target, string $sha256, int $size): array
    {
        $disk = Storage::disk('local');
        $root = config('filesystems.disks.local.root');
        $absolute = $disk->path($target);
        $this->assertTargetParents($absolute);
        $extension = pathinfo($target, PATHINFO_EXTENSION);
        $name = pathinfo($target, PATHINFO_FILENAME);
        $path = $target;

        for ($number = 1; $number <= 20; $number++) {
            $absolute = $disk->path($path);
            if (is_link($absolute) || (file_exists($absolute) && ! is_file($absolute))) {
                throw new RuntimeException('Unsicheres lokales Dateiziel.');
            }
            if (! file_exists($absolute)) {
                return ['path' => $path, 'existing' => false];
            }

            $this->files->assertCanonicalFile($absolute, $root);
            if (filesize($absolute) === $size && hash_file('sha256', $absolute) === $sha256) {
                return ['path' => $path, 'existing' => true];
            }

            $replacement = Str::isUuid($name)
                ? (string) Uuid::uuid5(Uuid::NAMESPACE_URL, "{$target}/synchronisation/{$number}")
                : "{$name}-sync-{$number}";
            $path = dirname($target).'/'.$replacement.($extension === '' ? '' : '.'.$extension);
        }

        throw new RuntimeException('Kein freies lokales Dateiziel für eine Unterrichtsdatei gefunden.');
    }

    private function writeFile(array $file, array &$created): void
    {
        $disk = Storage::disk('local');
        $path = $file['path'];
        TeachingSynchronisationFiles::assertPath($path);
        $absolute = $disk->path($path);
        $root = config('filesystems.disks.local.root');
        $directory = dirname($absolute);
        $this->assertTargetParents($absolute);
        if (is_file($absolute)) {
            $this->files->assertCanonicalFile($absolute, $root);
            if (! hash_equals($file['sha256'], hash_file('sha256', $absolute))) {
                throw new RuntimeException('Lokales Dateiziel enthält abweichende Daten.');
            }

            return;
        }
        $bytes = is_string($file['content'] ?? null) ? base64_decode($file['content'], true) : false;
        if ($bytes === false) {
            throw new RuntimeException('Eine bereits geprüfte lokale Datei fehlt. Bitte erneut prüfen.');
        }
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Lokales Dateiverzeichnis konnte nicht erstellt werden.');
        }
        $stream = fopen($absolute, 'x+b');
        if ($stream === false) {
            throw new RuntimeException('Lokale Datei konnte nicht exklusiv erstellt werden.');
        }
        $created[] = $path;
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream) || ! fsync($stream)) {
                throw new RuntimeException('Datei konnte nicht vollständig gespeichert werden.');
            }
        } finally {
            fclose($stream);
        }
        $this->files->assertCanonicalFile($absolute, $root);
        if (! hash_equals($file['sha256'], hash_file('sha256', $absolute))) {
            throw new RuntimeException('Lokale Dateiprüfsumme stimmt nicht.');
        }
    }

    private function assertTargetParents(string $absolute): void
    {
        $root = rtrim(config('filesystems.disks.local.root'), '/\\');
        $normalize = fn (string $path): string => strtolower(str_replace('\\', '/', $path));
        if (! str_starts_with($normalize($absolute), $normalize($root).'/')) {
            throw new RuntimeException('Dateiziel liegt außerhalb des privaten lokalen Speichers.');
        }
        $directory = dirname($absolute);
        $current = $directory;
        while (! is_dir($current)) {
            $current = dirname($current);
        }
        // Verify every existing parent, so junctions cannot escape the private root.
        $probe = $current;
        while (strlen($probe) >= strlen($root)) {
            if (is_link($probe) || strcasecmp(str_replace('\\', '/', (string) realpath($probe)), str_replace('\\', '/', $probe)) !== 0) {
                throw new RuntimeException('Unsicheres lokales Dateiziel.');
            }
            $probe = dirname($probe);
        }
    }
}

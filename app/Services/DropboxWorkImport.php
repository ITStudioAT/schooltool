<?php

namespace App\Services;

use App\Exceptions\DropboxExerciseRequestFailed;
use App\Exceptions\DropboxFolderCreationFailed;
use App\Exceptions\TeachingWorkDeletionConflict;
use App\Models\DropboxConnection;
use App\Models\McTest;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\TeachingWorkDropboxFolder;
use App\Models\User;
use App\Services\MultipleChoice\McTemplateWriteRejected;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

class DropboxWorkImport
{
    public const SCOPES = ['files.metadata.read', 'files.content.read'];

    private const MAX_BYTES = 6 * 1024 * 1024;

    public const MAX_EXERCISE_STATUS_BYTES = self::MAX_BYTES;

    private const ModuleReadEndpoints = ['files/search_v2', 'files/search/continue_v2', 'files/get_metadata',
        'files/download', 'files/list_folder', 'files/list_folder/continue'];

    /** @var array<int, string> */
    private array $accessTokens = [];

    public function configured(): bool
    {
        $url = rtrim((string) config('app.url'), '/');
        $secure = parse_url($url, PHP_URL_SCHEME) === 'https'
            || (parse_url($url, PHP_URL_SCHEME) === 'http' && in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true));

        return $secure
            && filled(config('services.dropbox.client_id')) && filled(config('services.dropbox.client_secret'))
            && config('services.dropbox.redirect_uri') === $url.route('teaching.dropbox.callback', [], false);
    }

    public function installed(): bool
    {
        return Schema::hasTable('dropbox_connections') && Schema::hasTable('teaching_work_dropbox_folders');
    }

    public function requireReady(): void
    {
        if (! $this->configured() || ! $this->installed()) {
            $this->fail('Dropbox ist noch nicht eingerichtet. Bitte den normalen Ordnerupload verwenden.');
        }
    }

    public function connection(User $user): DropboxConnection
    {
        $this->requireReady();
        $connection = DropboxConnection::query()->where('user_id', $user->id)->first();
        if (! $connection || $connection->revoked_at) {
            $this->fail('Bitte Dropbox erneut mit Schooltool verbinden.');
        }

        return $connection;
    }

    public function authorizationUrl(string $state, bool $write = false): string
    {
        $this->requireReady();

        return 'https://www.dropbox.com/oauth2/authorize?'.http_build_query([
            'client_id' => config('services.dropbox.client_id'),
            'redirect_uri' => config('services.dropbox.redirect_uri'),
            'response_type' => 'code', 'token_access_type' => 'offline',
            'scope' => implode(' ', $write ? [...self::SCOPES, 'files.content.write'] : self::SCOPES), 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(User $user, string $code, bool $write = false): void
    {
        $this->requireReady();
        $data = $this->token(['grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => config('services.dropbox.redirect_uri')]);
        if (! is_string($data['refresh_token'] ?? null) || blank($data['refresh_token'])
            || ! is_string($data['account_id'] ?? null) || blank($data['account_id'])) {
            $this->fail('Dropbox hat keine dauerhafte Benutzerfreigabe geliefert. Bitte erneut verbinden.');
        }
        $scopes = preg_split('/\s+/', trim((string) ($data['scope'] ?? '')));
        $required = $write ? [...self::SCOPES, 'files.content.write'] : self::SCOPES;
        if (array_diff($required, $scopes) !== [] || array_diff($scopes, $required) !== []) {
            $this->fail('Die Dropbox-Freigabe enthält nicht die für diesen Vorgang benötigten Dateirechte.');
        }
        DB::transaction(function () use ($user, $data, $scopes): void {
            // Serialize initial grants too, when there is no connection row to lock yet.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail(['id']);
            $connection = DropboxConnection::query()->lockForUpdate()->firstOrNew(['user_id' => $user->id]);
            abort_if($connection->exists && $connection->account_id !== $data['account_id'], 403,
                'Für dieses Schooltool-Konto ist ein anderer Dropbox-Arbeitsbereich verknüpft. Bitte bei Dropbox den bereits verknüpften Arbeitsbereich wählen.');
            $connection->fill([
                'account_id' => $data['account_id'], 'credentials' => ['refresh_token' => $data['refresh_token'], 'scopes' => $scopes], 'revoked_at' => null,
            ])->save();
        });
    }

    public function canWrite(DropboxConnection $connection): bool
    {
        return in_array('files.content.write', $connection->credentials['scopes'] ?? [], true);
    }

    /** @return array<string, mixed>|null */
    public function findFolderById(DropboxConnection $connection, string $folderId): ?array
    {
        abort_unless(preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folderId) === 1, 409, 'Die Ordnerkennung ist ungültig.');
        try {
            $response = $this->retryReads($this->dropboxClient()->withToken($this->accessToken($connection)))
                ->post('https://api.dropboxapi.com/2/files/get_metadata', ['path' => $folderId, 'include_has_explicit_shared_members' => true]);
        } catch (ConnectionException) {
            $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut versuchen.');
        }
        if ($response->status() === 409 && str_starts_with((string) $response->json('error_summary'), 'path/not_found/')) {
            return null;
        }
        $entry = $this->checkResponse($connection, $response)->json();
        abort_unless(($entry['.tag'] ?? null) === 'folder' && ($entry['id'] ?? null) === $folderId
            && is_string($entry['path_lower'] ?? null), 409, 'Der zugeordnete Ordner konnte nicht bestätigt werden.');

        return $entry;
    }

    /**
     * Reuse a recursive content check only when the caller has just verified this exact folder.
     *
     * @param  array{id: string, rev: string}|null  $expectedStatus
     */
    public function deleteExamFolder(DropboxConnection $connection, string $folderId, string $expectedPath, ?array $expectedStatus = null, bool $contentsVerified = false): void
    {
        abort_unless($this->canWrite($connection), 409, 'Für das Löschen fehlt die Dropbox-Schreibfreigabe.');
        $current = $this->findFolderById($connection, $folderId);
        if ($current === null) {
            return;
        }
        abort_unless($current['path_lower'] === mb_strtolower($expectedPath)
            && in_array(basename(dirname($current['path_lower'])), ['leistungsfeststellung', 'leistungsfeststellungen'], true),
            409, 'Der Prüfungsordner wurde verschoben. Bitte die Zuordnung erneut prüfen.');
        $this->assertExamFolderUnshared($current);
        if (! $contentsVerified || $expectedStatus !== null) {
            $this->examFolderContents($connection, $folderId, $expectedPath, $expectedStatus);
        }
        $this->api($connection, 'files/delete_v2', ['path' => $folderId]);
        abort_unless($this->findFolderById($connection, $folderId) === null, 409, 'Das Löschen des Prüfungsordners konnte nicht bestätigt werden.');
    }

    /**
     * @param  array{id: string, rev: string}|null  $expectedStatus
     * @return list<string>
     */
    public function examFolderContents(DropboxConnection $connection, string $folderId, string $expectedPath, ?array $expectedStatus = null): array
    {
        $entries = $this->examFolderEntries($connection, $folderId, $expectedPath);
        if ($expectedStatus !== null) {
            abort_unless(count($entries) === 1 && $entries[0]['.tag'] === 'file'
                && $entries[0]['path_lower'] === mb_strtolower($expectedPath).'/status.json'
                && $entries[0]['id'] === $expectedStatus['id'] && ($entries[0]['rev'] ?? null) === $expectedStatus['rev'],
                409, 'Der Prüfungsordner wurde inzwischen verändert. Bitte den LF-Stand erneut prüfen.');
        }

        return [$folderId, ...array_column($entries, 'id')];
    }

    /** @return list<array<string, mixed>>|null */
    public function examFolderInventory(DropboxConnection $connection, string $folderId, string $expectedPath): ?array
    {
        $root = $this->findFolderById($connection, $folderId);

        return $root === null ? null : $this->examFolderEntries($connection, $folderId, $expectedPath, $root);
    }

    public function clearExamFolder(DropboxConnection $connection, string $folderId, string $expectedPath, string $statusRevision, ?Closure $onProgress = null): void
    {
        $path = mb_strtolower($expectedPath);
        abort_unless($this->canWrite($connection) && basename(dirname($path)) === 'leistungsfeststellungen',
            409, 'Der Prüfungsordner kann nicht zurückgesetzt werden.');
        $statusPath = $path.'/status.json';
        $isStatus = fn (array $entry): bool => $entry['path_lower'] === $statusPath && $entry['.tag'] === 'file'
            && ($entry['rev'] ?? null) === $statusRevision;
        $entries = $this->examFolderEntries($connection, $folderId, $expectedPath);
        abort_unless(count(array_filter($entries, $isStatus)) === 1, 409, 'Die Statusdatei wurde inzwischen geändert.');
        $children = array_values(array_filter($entries, fn (array $entry): bool => dirname($entry['path_lower']) === $path && ! $isStatus($entry)));
        $total = count($children);
        if ($total > 0) {
            $onProgress?->__invoke(0, $total);
        }
        foreach ($children as $index => $entry) {
            $current = $this->api($connection, 'files/get_metadata', ['path' => $entry['id'], 'include_has_explicit_shared_members' => true])->json();
            abort_unless(($current['id'] ?? null) === $entry['id'] && ($current['path_lower'] ?? null) === $entry['path_lower']
                && ($current['.tag'] ?? null) === $entry['.tag'] && empty($current['sharing_info'])
                && ! ($current['has_explicit_shared_members'] ?? false)
                && ($entry['.tag'] !== 'file' || (filled($entry['rev'] ?? null) && ($current['rev'] ?? null) === $entry['rev'])),
                409, 'Ein Prüfungsinhalt wurde inzwischen verändert, verschoben oder geteilt.');
            $this->api($connection, 'files/delete_v2', ['path' => $entry['id']]
                + ($entry['.tag'] === 'file' ? ['parent_rev' => $entry['rev']] : []));
            $onProgress?->__invoke($index + 1, $total);
        }
        $remaining = $this->examFolderEntries($connection, $folderId, $expectedPath);
        abort_unless(count($remaining) === 1 && $isStatus($remaining[0]), 409, 'Der Prüfungsordner enthält noch Einträge oder seine Statusdatei wurde geändert.');
    }

    /** @return list<array<string, mixed>> */
    private function examFolderEntries(DropboxConnection $connection, string $folderId, string $expectedPath, ?array $root = null): array
    {
        $root ??= $this->findFolderById($connection, $folderId);
        abort_unless($root && $root['path_lower'] === mb_strtolower($expectedPath), 409, 'Der Prüfungsordner wurde verschoben.');
        $this->assertExamFolderUnshared($root);
        $listing = $this->api($connection, 'files/list_folder', ['path' => $folderId, 'recursive' => true,
            'include_deleted' => false, 'include_mounted_folders' => true, 'include_has_explicit_shared_members' => true, 'limit' => 200])->json();
        $entries = [];
        for ($page = 0; ; $page++) {
            abort_unless(is_array($listing['entries'] ?? null) && is_bool($listing['has_more'] ?? null), 409,
                'Der Inhalt des Prüfungsordners konnte nicht vollständig geprüft werden.');
            foreach ($listing['entries'] as $entry) {
                $isRoot = ($entry['.tag'] ?? null) === 'folder' && ($entry['id'] ?? null) === $folderId
                    && ($entry['path_lower'] ?? null) === $root['path_lower'] && ($entry['name'] ?? null) === $root['name'];
                $isChild = in_array($entry['.tag'] ?? null, ['file', 'folder'], true) && is_string($entry['id'] ?? null)
                    && $entry['id'] !== $folderId && is_string($entry['path_lower'] ?? null)
                    && str_starts_with($entry['path_lower'], $root['path_lower'].'/');
                abort_unless($isRoot || $isChild,
                    409, 'Ein Eintrag im Prüfungsordner ist nicht eindeutig.');
                if (isset($entry['sharing_info']['shared_folder_id']) || isset($entry['sharing_info']['parent_shared_folder_id'])
                    || ($entry['has_explicit_shared_members'] ?? false) === true) {
                    throw new TeachingWorkDeletionConflict('Der Prüfungsordner enthält geteilte Daten.');
                }
                if ($isChild) {
                    $entries[] = $entry;
                }
            }
            if (! $listing['has_more']) {
                return $entries;
            }
            abort_if($page >= 49 || ! is_string($listing['cursor'] ?? null), 409,
                'Der Inhalt des Prüfungsordners konnte nicht vollständig geprüft werden.');
            $listing = $this->api($connection, 'files/list_folder/continue', ['cursor' => $listing['cursor']])->json();
        }
    }

    private function assertExamFolderUnshared(array $folder): void
    {
        if (isset($folder['sharing_info']['shared_folder_id']) || isset($folder['sharing_info']['parent_shared_folder_id'])
            || ($folder['has_explicit_shared_members'] ?? false) === true) {
            throw new TeachingWorkDeletionConflict('Der Prüfungsordner ist geteilt.');
        }
    }

    /** @return array<string, mixed> */
    public function moveExamFolder(DropboxConnection $connection, string $folderId, string $expectedPath, string $targetPath): array
    {
        abort_unless($this->canWrite($connection), 409, 'Für die Umbenennung fehlt die Dropbox-Schreibfreigabe.');
        abort_unless(preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folderId) === 1
            && str_starts_with($expectedPath, '/') && str_starts_with($targetPath, '/')
            && dirname(mb_strtolower($expectedPath)) === dirname(mb_strtolower($targetPath))
            && mb_strtolower($expectedPath) !== mb_strtolower($targetPath), 409, 'Die Ordnerumbenennung ist nicht eindeutig.');
        $before = $this->metadata($connection, $folderId);
        abort_unless(($before['id'] ?? null) === $folderId
            && $before['path_lower'] === mb_strtolower($expectedPath)
            && $before['name'] === basename($expectedPath), 409,
            'Der Prüfungsordner wurde inzwischen verschoben. Bitte erneut prüfen.');
        $parent = $this->metadata($connection, dirname($before['path_lower']));
        $moveException = null;
        try {
            $this->api($connection, 'files/move_v2', ['from_path' => $folderId, 'to_path' => $targetPath,
                'autorename' => false, 'allow_shared_folder' => false, 'allow_ownership_transfer' => false], moveErrors: true);
        } catch (Throwable $exception) {
            // A lost response can follow a successful move; the stable folder ID resolves the actual outcome.
            $moveException = $exception;
        }
        $after = $this->metadata($connection, $folderId);
        $afterParent = $this->metadata($connection, dirname($after['path_lower']));
        if (($after['id'] ?? null) !== $folderId || $after['path_lower'] !== mb_strtolower($targetPath)
            || $after['name'] !== basename($targetPath) || $afterParent['id'] !== $parent['id']) {
            if ($moveException instanceof DropboxMoveException) {
                throw $moveException;
            }
            abort(409, 'Der Prüfungsordner konnte nicht sicher umbenannt werden. Bitte erneut speichern und den Dropbox-Stand prüfen.');
        }

        return $after;
    }

    public function connectionStatus(User $user, bool $verify = false): array
    {
        $installed = $this->installed();
        $connection = $installed ? DropboxConnection::where('user_id', $user->id)->first() : null;
        $cacheKey = $connection ? $this->statusCacheKey($connection) : null;
        $checks = $cacheKey ? Cache::store('file')->get($cacheKey, []) : [];
        if ($verify && $connection && ! $connection->revoked_at && $this->configured()) {
            try {
                $listing = $this->api($connection, 'files/list_folder', ['path' => '', 'recursive' => false, 'limit' => 1])->json();
                if (! is_array($listing['entries'] ?? null) || ! is_bool($listing['has_more'] ?? null)) {
                    $this->fail('Dropbox hat den Ordnerzugriff nicht bestätigt.');
                }
                $checks['read_checked_at'] = now()->toISOString();
                unset($checks['error']);
            } catch (ValidationException) {
                unset($checks['read_checked_at']);
                $checks['error'] = 'Die Dropbox-Verbindung konnte nicht bestätigt werden. Bitte erneut freigeben oder später prüfen.';
            }
            Cache::store('file')->put($cacheKey, $checks, now()->addDays(30));
        }

        return ['configured' => $this->configured(), 'installed' => $installed,
            'connected' => $connection !== null && $connection->revoked_at === null,
            'read_granted' => $connection && in_array('files.content.read', $connection->credentials['scopes'] ?? [], true),
            'write_granted' => $connection && $this->canWrite($connection),
            'read_checked_at' => $checks['read_checked_at'] ?? null, 'write_checked_at' => $checks['write_checked_at'] ?? null,
            'cleanup_complete' => $checks['cleanup_complete'] ?? null, 'error' => $checks['error'] ?? null];
    }

    public function verifyWrite(DropboxConnection $connection, string $folderId, bool $temporaryFolder = false): array
    {
        $filename = 'Schooltool-Schreibtest-'.bin2hex(random_bytes(16)).'.txt';
        $contents = "Schooltool Dropbox-Schreibtest\n".bin2hex(random_bytes(16))."\n";
        $revision = $this->writeDocument($connection, $folderId, $filename, $contents, null);
        try {
            $file = $this->readDocument($connection, $folderId, $filename);
            if ($file === null || $file['rev'] !== $revision || ! hash_equals($contents, $file['contents'])) {
                $this->fail('Die eigene Prüfdatei konnte nicht unverändert zurückgelesen werden.');
            }
        } finally {
            $this->api($connection, 'files/delete_v2', ['path' => $this->documentPath($folderId, $filename), 'parent_rev' => $revision]);
        }
        $key = $this->statusCacheKey($connection);
        $checks = Cache::store('file')->get($key, []);
        $checks['write_checked_at'] = now()->toISOString();
        $checks['read_checked_at'] = $checks['write_checked_at'];
        $checks['cleanup_complete'] = ! $temporaryFolder;
        Cache::store('file')->put($key, $checks, now()->addDays(30));

        return ['checked_at' => $checks['write_checked_at'], 'created_read_removed' => true];
    }

    public function verifyTemporaryWrite(User $user): array
    {
        $connection = $this->connection($user);
        if (! $this->canWrite($connection)) {
            $this->fail('Die zusätzliche Dropbox-Schreibfreigabe fehlt noch.');
        }
        $name = 'Schooltool-Schreibtest-'.bin2hex(random_bytes(16));
        $created = $this->api($connection, 'files/create_folder_v2', ['path' => '/'.$name, 'autorename' => false])->json('metadata');
        if (! is_array($created) || ($created['name'] ?? null) !== $name || ! is_string($created['id'] ?? null)) {
            $this->fail('Dropbox hat den eigenen temporären Testordner nicht eindeutig bestätigt.');
        }
        try {
            $result = $this->verifyWrite($connection, $created['id'], true);
        } finally {
            $listing = $this->api($connection, 'files/list_folder', ['path' => $created['id'], 'recursive' => false, 'limit' => 1])->json();
            if (($listing['entries'] ?? null) !== [] || ($listing['has_more'] ?? true)) {
                $this->fail('Der eigene Testordner ist nicht leer und wurde deshalb nicht entfernt: '.$name);
            }
            $this->api($connection, 'files/delete_v2', ['path' => $created['id']]);
        }

        $key = $this->statusCacheKey($connection);
        $checks = Cache::store('file')->get($key, []);
        $checks['cleanup_complete'] = true;
        Cache::store('file')->put($key, $checks, now()->addDays(30));

        return $result + ['temporary_folder_removed' => true];
    }

    private function statusCacheKey(DropboxConnection $connection): string
    {
        return 'dropbox-check:'.$connection->user_id.':'.hash('sha256', $connection->account_id.':'.$connection->credentials['refresh_token']);
    }

    /** @return array{contents: string, rev: string}|null */
    public function readDocument(DropboxConnection $connection, string $folderId, string $filename): ?array
    {
        return $this->readBoundDocument($connection, $folderId, $this->documentPath($folderId, $filename));
    }

    /** @return array{contents: string, rev: string}|null */
    public function readExerciseDocument(DropboxConnection $connection, string $folderId, string $filename): ?array
    {
        $path = $this->exerciseDocumentPath($folderId, $filename);
        $this->exerciseFolderMetadata($connection, $folderId, 'document_parent_metadata');
        $response = $this->exerciseRequest($connection, 'document_metadata', ['path' => $path], allowMissing: true);
        if ($this->exerciseNotFound($response)) {
            return null;
        }

        $entry = $response->json();
        if (($entry['.tag'] ?? null) !== 'file' || ! is_int($entry['size'] ?? null) || $entry['size'] < 0
            || $entry['size'] > self::MAX_BYTES || ! is_string($entry['rev'] ?? null) || $entry['rev'] === '') {
            throw new DropboxExerciseRequestFailed('document_metadata', 'malformed_response');
        }
        $contents = $this->exerciseRequest($connection, 'document_download', ['path' => 'rev:'.$entry['rev']])->body();
        if (strlen($contents) !== $entry['size']) {
            throw new DropboxExerciseRequestFailed('document_download', 'malformed_response');
        }

        return ['contents' => $contents, 'rev' => $entry['rev']];
    }

    /** @return array{contents: string, rev: string}|null */
    private function readBoundDocument(DropboxConnection $connection, string $folderId, string $path): ?array
    {
        $this->metadata($connection, $folderId);
        try {
            $metadata = $this->retryReads($this->dropboxClient()->withToken($this->accessToken($connection)))
                ->post('https://api.dropboxapi.com/2/files/get_metadata', ['path' => $path]);
        } catch (ConnectionException) {
            $this->fail('Die Dropbox-Datei konnte nicht gelesen werden.');
        }
        if ($metadata->status() === 409 && str_starts_with((string) $metadata->json('error_summary'), 'path/not_found/')) {
            return null;
        }
        $entry = $this->checkResponse($connection, $metadata)->json();
        if (($entry['.tag'] ?? null) !== 'file') {
            $this->fail('Das Dropbox-Ziel ist keine Datei.');
        }
        $this->checkDownloadSize($entry, self::MAX_BYTES, 0);
        $response = $this->api($connection, 'files/download', ['path' => 'rev:'.$entry['rev']], true);
        $contents = $response->body();
        if (strlen($contents) !== $entry['size']) {
            $this->fail('Die Dropbox-Datei wurde nicht vollständig gelesen.');
        }

        return ['contents' => $contents, 'rev' => $entry['rev']];
    }

    /** @return array<string, mixed>|null */
    public function findExerciseChildFolder(DropboxConnection $connection, array $parent, string $name): ?array
    {
        $response = $this->exerciseRequest($connection, 'folder_parent_metadata',
            ['path' => $parent['id'].'/'.$name, 'include_has_explicit_shared_members' => true], allowMissing: true);
        if ($this->exerciseNotFound($response)) {
            return null;
        }
        $folder = $response->json();
        abort_unless($this->validFolderMetadata($folder) && preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folder['id']) === 1
            && $folder['path_lower'] === $parent['path_lower'].'/'.mb_strtolower($name)
            && empty($folder['sharing_info']) && ($folder['has_explicit_shared_members'] ?? false) !== true,
            409, 'Der Prüfungsordner oder sein Überordner ist geteilt oder nicht eindeutig.');

        return $folder;
    }

    /** @return array<string, mixed> */
    public function createExerciseChildFolder(DropboxConnection $connection, string $parentId, string $name, string $expectedParentPath, bool $verifyCreated = true): array
    {
        abort_unless($this->canWrite($connection) && $name !== '' && mb_strlen($name) <= 200
            && ! preg_match('/[\/\\\\\x00-\x1f]/u', $name) && ! in_array($name, ['.', '..'], true), 422,
            'Dropbox-Schreibfreigabe oder gültiger neuer Ordnername fehlt.');
        $parent = $this->exerciseFolderMetadata($connection, $parentId, 'folder_parent_metadata');
        abort_unless(strcasecmp($parent['path_lower'], $expectedParentPath) === 0, 409, 'Der Zielordner wurde inzwischen verschoben.');
        abort_if(! $verifyCreated && ! empty($parent['sharing_info']), 409, 'Der Zielordner ist geteilt.');
        $path = rtrim($parent['path_display'] ?? $parent['path_lower'], '/').'/'.$name;
        $created = $this->exerciseRequest($connection, 'folder_create', ['path' => $path, 'autorename' => false])->json('metadata');
        if (! is_array($created) || ! is_string($created['id'] ?? null) || ! preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $created['id'])) {
            throw new DropboxFolderCreationFailed('malformed_response');
        }
        // create_folder_v2 returns concrete FolderMetadata, so Dropbox can omit the subtype tag.
        $created += ['.tag' => 'folder'];
        if (! $verifyCreated && $created['.tag'] !== 'folder') {
            throw new DropboxExerciseRequestFailed('folder_child_metadata', 'malformed_response');
        }
        $confirmed = $verifyCreated || ! isset($created['path_lower'], $created['name'])
            ? $this->exerciseFolderMetadata($connection, $created['id'], 'folder_child_metadata') : $created;
        if (! $this->validFolderMetadata($confirmed) || $confirmed['path_lower'] !== mb_strtolower($path) || $confirmed['name'] !== $name) {
            throw new DropboxExerciseRequestFailed('folder_child_metadata', 'malformed_response');
        }
        abort_if(! $verifyCreated && (! empty($confirmed['sharing_info']) || ($confirmed['has_explicit_shared_members'] ?? false) === true),
            409, 'Der neu angelegte Ordner ist geteilt.');

        return $confirmed;
    }

    public function writeDocument(DropboxConnection $connection, string $folderId, string $filename, string $contents, ?string $revision): string
    {
        return $this->writeBoundDocument($connection, $folderId, $this->documentPath($folderId, $filename), $contents, $revision);
    }

    public function writeExerciseDocument(DropboxConnection $connection, string $folderId, string $filename, string $contents, ?string $revision, ?string $expectedFolderPath = null): string
    {
        $path = $this->exerciseDocumentPath($folderId, $filename);
        if (! $this->canWrite($connection)) {
            throw new DropboxExerciseRequestFailed('document_upload', 'no_write_permission');
        }
        if (strlen($contents) > self::MAX_BYTES) {
            throw new DropboxExerciseRequestFailed('document_upload', 'document_too_large');
        }
        $parent = $this->exerciseFolderMetadata($connection, $folderId, 'document_parent_metadata');
        abort_if($expectedFolderPath !== null && ($parent['path_lower'] !== $expectedFolderPath || ! empty($parent['sharing_info'])),
            409, 'Der Prüfungsordner wurde verschoben oder geteilt.');
        $parameters = ['path' => $path, 'mode' => $revision === null ? 'add' : ['.tag' => 'update', 'update' => $revision],
            'autorename' => false, 'strict_conflict' => true];
        $data = $this->exerciseRequest($connection, 'document_upload', $parameters, $contents)->json();
        if (! is_string($data['rev'] ?? null) || $data['rev'] === '' || ($data['size'] ?? null) !== strlen($contents)) {
            throw new DropboxExerciseRequestFailed('document_upload', 'malformed_response');
        }

        return $data['rev'];
    }

    /** @return 'copied'|'existing' */
    public function copyPortalOriginal(DropboxConnection $connection, array $folder, string $name, string $contents): string
    {
        abort_unless($this->canWrite($connection), 409, 'Bitte Dropbox mit Schreibzugriff verbinden.');
        $existing = $this->checkPortalOriginal($connection, $folder, $name, $contents);
        $conflict = 'Im Abgabeordner gibt es einen Namenskonflikt. Die vorhandene Datei bleibt erhalten.';
        if ($existing['state'] !== 'missing') {
            abort_unless($existing['state'] === 'confirmed', 409, $conflict);

            return 'existing';
        }

        try {
            $uploaded = $this->exerciseRequest($connection, 'document_upload',
                ['path' => $folder['id'].'/'.$name, 'mode' => 'add', 'autorename' => false, 'strict_conflict' => true], $contents)->json();
        } catch (DropboxExerciseRequestFailed $failure) {
            if (! in_array($failure->diagnostic()['category'], ['conflict', 'network', 'provider_unavailable'], true)) {
                throw $failure;
            }
            $confirmed = $this->checkPortalOriginal($connection, $folder, $name, $contents);
            if ($confirmed['state'] === 'missing') {
                throw $failure;
            }
            abort_unless($confirmed['state'] === 'confirmed', 409, $conflict);

            return 'existing';
        }
        // Upload responses carry FileMetadata fields without the get_metadata union tag.
        $confirmed = $this->checkPortalOriginal($connection, $folder, $name, $contents);
        abort_unless($confirmed['state'] === 'confirmed' && ($uploaded['id'] ?? null) === $confirmed['proof']['id']
            && ($uploaded['rev'] ?? null) === $confirmed['proof']['rev'], 409, 'Dropbox hat die Kopie nicht vollständig bestätigt. Bitte erneut prüfen.');

        return 'copied';
    }

    /** @return array{state: 'confirmed'|'missing'|'different'|'unverifiable', proof?: array} */
    public function checkPortalOriginal(DropboxConnection $connection, array $folder, string $name, string $contents): array
    {
        abort_unless($name !== '' && mb_strlen($name) <= 220 && preg_match('~[/\\\\\x00-\x1f\x7f]~u', $name) === 0
            && rtrim($name, ' .') === $name, 409, 'Der Originaldateiname ist für Dropbox ungültig.');
        $file = $this->portalOriginalMetadata($connection, $folder, $name);
        if ($file === null) {
            return ['state' => 'missing'];
        }
        if ($file === []) {
            return ['state' => 'unverifiable'];
        }
        $blocks = '';
        $size = strlen($contents);
        $blockSize = 4 * 1024 * 1024;
        for ($offset = 0; $offset < $size; $offset += $blockSize) {
            $blocks .= hash('sha256', substr($contents, $offset, $blockSize), true);
        }

        return $file['size'] === $size && hash_equals($file['content_hash'], hash('sha256', $blocks))
            ? ['state' => 'confirmed', 'proof' => $file] : ['state' => 'different'];
    }

    public function portalOriginalUnchanged(DropboxConnection $connection, array $folder, string $name, array $proof): bool
    {
        return $this->portalOriginalMetadata($connection, $folder, $name) === $proof;
    }

    private function portalOriginalMetadata(DropboxConnection $connection, array $folder, string $name): ?array
    {
        $response = $this->exerciseRequest($connection, 'document_metadata',
            ['path' => $folder['id'].'/'.$name, 'include_has_explicit_shared_members' => true], allowMissing: true);
        if ($this->exerciseNotFound($response)) {
            return null;
        }
        $file = $response->json();
        if (($file['.tag'] ?? null) !== 'file' || ($file['path_lower'] ?? null) !== $folder['path_lower'].'/'.mb_strtolower($name)
            || ! is_int($file['size'] ?? null) || ! is_string($file['content_hash'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $file['content_hash']) !== 1 || ! is_string($file['rev'] ?? null) || $file['rev'] === ''
            || ! is_string($file['id'] ?? null) || preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $file['id']) !== 1
            || ! empty($file['sharing_info']) || ($file['has_explicit_shared_members'] ?? false) === true) {
            return [];
        }

        return ['id' => $file['id'], 'rev' => $file['rev'], 'size' => $file['size'], 'content_hash' => $file['content_hash']];
    }

    private function writeBoundDocument(DropboxConnection $connection, string $folderId, string $path, string $contents, ?string $revision): string
    {
        if (! $this->canWrite($connection) || strlen($contents) > self::MAX_BYTES) {
            $this->fail('Bitte Dropbox für das Lesen und Schreiben dieses Testordners erneut verbinden.');
        }
        $this->metadata($connection, $folderId);
        $parameters = ['path' => $path,
            'mode' => $revision === null ? 'add' : ['.tag' => 'update', 'update' => $revision],
            'autorename' => false, 'strict_conflict' => true];
        try {
            $response = Http::withToken($this->accessToken($connection))->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR)])
                ->withBody($contents, 'application/octet-stream')->post('https://content.dropboxapi.com/2/files/upload');
        } catch (ConnectionException) {
            $this->fail('Dropbox hat das Speichern nicht bestätigt. Bitte den Ordner neu lesen, bevor Sie erneut speichern.');
        }
        $data = $this->checkResponse($connection, $response)->json();
        if (! is_string($data['rev'] ?? null) || ($data['size'] ?? null) !== strlen($contents)) {
            $this->fail('Dropbox hat die gespeicherte Datei nicht vollständig bestätigt.');
        }

        return $data['rev'];
    }

    public function replaceModuleTemplate(DropboxConnection $connection, string $fileId, string $revision, string $contents, string $expectedPath): array
    {
        abort_unless($this->canWrite($connection), 422, 'Für die Synchronisierung fehlt die Dropbox-Schreibfreigabe.');
        abort_unless(preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $fileId) && $revision !== '' && strlen($contents) <= 1024 * 1024,
            422, 'Die gebundene Fragenvorlage ist ungültig oder zu groß.');
        $before = $this->readModuleApi($connection, 'files/get_metadata', ['path' => $fileId])->json();
        if (($before['.tag'] ?? null) !== 'file' || ($before['id'] ?? null) !== $fileId
            || ($before['rev'] ?? null) !== $revision || ($before['path_display'] ?? $before['path_lower'] ?? null) !== $expectedPath
            || ! in_array(strtolower(pathinfo($before['name'] ?? '', PATHINFO_EXTENSION)), ['md', 'txt', 'json'], true)) {
            throw new McTemplateWriteRejected('Die Fragenvorlage wurde inzwischen geändert. Bitte erneut vergleichen.');
        }
        $parameters = ['path' => $fileId, 'mode' => ['.tag' => 'update', 'update' => $revision], 'autorename' => false, 'strict_conflict' => true];
        try {
            $response = Http::withToken($this->accessToken($connection))->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR)])
                ->withBody($contents, 'application/octet-stream')->post('https://content.dropboxapi.com/2/files/upload');
        } catch (ConnectionException) {
            $this->fail('Dropbox hat die Synchronisierung nicht bestätigt. Der Vorgang bleibt zur sicheren Wiederaufnahme gespeichert.');
        }
        if ($response->status() === 409) {
            throw new McTemplateWriteRejected('Dropbox hat das Schreiben wegen eines Konflikts abgelehnt. Bitte erneut vergleichen.');
        }
        $saved = $this->checkResponse($connection, $response)->json();
        abort_unless(($saved['id'] ?? null) === $fileId && is_string($saved['rev'] ?? null) && ($saved['size'] ?? null) === strlen($contents),
            409, 'Dropbox hat die geschriebene Vorlage nicht eindeutig bestätigt.');
        $verified = $this->readModuleApi($connection, 'files/download', ['path' => 'rev:'.$saved['rev']])->body();
        $after = $this->readModuleApi($connection, 'files/get_metadata', ['path' => $fileId])->json();
        abort_unless(hash_equals($contents, $verified) && ($after['rev'] ?? null) === $saved['rev']
            && ($after['path_lower'] ?? null) === ($before['path_lower'] ?? null), 409, 'Die gespeicherte Vorlage konnte nicht unverändert zurückgelesen werden.');

        return $after;
    }

    /** @return array<string, mixed>|null */
    public function findModuleEntry(DropboxConnection $connection, string $path): ?array
    {
        abort_unless(str_starts_with($path, '/') && strlen($path) <= 4096 && ! str_contains($path, "\0"), 422);
        try {
            $response = $this->retryReads($this->dropboxClient()->withToken($this->accessToken($connection)))
                ->post('https://api.dropboxapi.com/2/files/get_metadata', ['path' => $path]);
        } catch (ConnectionException) {
            $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut prüfen.');
        }
        if ($response->status() === 409 && str_starts_with((string) $response->json('error_summary'), 'path/not_found/')) {
            return null;
        }

        return $this->checkResponse($connection, $response)->json();
    }

    /**
     * @param  array<string, mixed>  $sourceFolder
     * @return array<string, mixed>
     */
    public function ensureQuestionSummaryFolder(DropboxConnection $connection, array $sourceFolder): array
    {
        abort_unless($this->canWrite($connection) && preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $sourceFolder['id'] ?? '')
            && in_array(mb_strtolower($sourceFolder['name'] ?? ''), ['multiple choice fragen', 'fragenkatalog'], true), 422);
        $parent = $this->metadata($connection, $sourceFolder['id']);
        abort_unless(($parent['path_lower'] ?? null) === ($sourceFolder['path_lower'] ?? null), 409,
            'Der Fragenordner wurde seit der Vorschau verschoben.');
        $path = rtrim($parent['path_display'] ?? $parent['path_lower'], '/').'/Question Summary';
        $entry = $this->findModuleEntry($connection, $path);
        if ($entry === null) {
            try {
                $response = Http::withToken($this->accessToken($connection))->connectTimeout(5)->timeout(20)
                    ->withOptions(['allow_redirects' => false])->post('https://api.dropboxapi.com/2/files/create_folder_v2',
                        ['path' => $path, 'autorename' => false]);
            } catch (ConnectionException) {
                $response = null;
            }
            if ($response !== null && $response->status() !== 409) {
                $this->checkResponse($connection, $response);
            }
            $entry = $this->findModuleEntry($connection, $path);
        }
        abort_unless(($entry['.tag'] ?? null) === 'folder' && preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $entry['id'] ?? '')
            && ($entry['path_display'] ?? $entry['path_lower'] ?? null) === $path, 409,
            'Der Dropbox-Ordner für die Question Summary konnte nicht eindeutig bestätigt werden.');

        return $entry;
    }

    /** @return array<string, mixed> */
    public function writeQuestionSummary(DropboxConnection $connection, string $folderId, string $filename,
        string $contents, ?string $expectedRevision, string $expectedPath): array
    {
        abort_unless($this->canWrite($connection) && preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folderId)
            && preg_match('/\AQuestion Summary_Katalog-[1-9][0-9]*\.md\z/', $filename)
            && strlen($contents) <= 1024 * 1024, 422, 'Die Question Summary kann so nicht gespeichert werden.');
        $folder = $this->metadata($connection, $folderId);
        abort_unless($folder['name'] === 'Question Summary', 409, 'Der Zielordner passt nicht zur Question Summary.');
        $path = rtrim($folder['path_display'] ?? $folder['path_lower'], '/').'/'.$filename;
        abort_unless($path === $expectedPath, 409, 'Der Zielordner wurde seit der Vorschau verschoben. Bitte erneut prüfen.');
        $before = $this->findModuleEntry($connection, $path);
        abort_unless(($expectedRevision === null && $before === null)
            || ($expectedRevision !== null && ($before['.tag'] ?? null) === 'file'
                && ($before['rev'] ?? null) === $expectedRevision), 409,
            'Die Question Summary wurde inzwischen geändert. Bitte erneut prüfen.');
        $parameters = ['path' => $path, 'mode' => $expectedRevision === null ? 'add' : ['.tag' => 'update', 'update' => $expectedRevision],
            'autorename' => false, 'strict_conflict' => true];
        try {
            $response = Http::withToken($this->accessToken($connection))->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR)])
                ->withBody($contents, 'application/octet-stream')->post('https://content.dropboxapi.com/2/files/upload');
        } catch (ConnectionException) {
            $response = null;
        }
        if ($response !== null && $response->status() === 409) {
            abort(409, 'Dropbox hat das Speichern wegen einer gleichzeitigen Änderung abgelehnt. Bitte erneut prüfen.');
        }
        if ($response !== null) {
            $saved = $this->checkResponse($connection, $response)->json();
            abort_unless(($saved['path_display'] ?? $saved['path_lower'] ?? null) === $path
                && is_string($saved['rev'] ?? null) && ($saved['size'] ?? null) === strlen($contents), 409,
                'Dropbox hat die Question Summary nicht eindeutig bestätigt.');
        }
        $after = $this->findModuleEntry($connection, $path);
        abort_unless(($after['.tag'] ?? null) === 'file' && is_string($after['rev'] ?? null)
            && ($after['size'] ?? null) === strlen($contents), 409,
            'Die Speicherung konnte nicht bestätigt werden. Bitte vor einem neuen Versuch den Dropbox-Ordner prüfen.');
        $verified = $this->readModuleApi($connection, 'files/download', ['path' => 'rev:'.$after['rev']])->body();
        $latest = $this->findModuleEntry($connection, $path);
        abort_unless(hash_equals($contents, $verified) && ($latest['rev'] ?? null) === $after['rev'], 409,
            'Die gespeicherte Question Summary konnte nicht unverändert zurückgelesen werden.');

        return $after;
    }

    private function documentPath(string $folderId, string $filename): string
    {
        if (! preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folderId)
            || ! preg_match('/\A(?:MC-Test_(?:[0-9]+|[a-f0-9]{24})\.json|Schooltool-Schreibtest-[a-f0-9]{32}\.txt)\z/', $filename)) {
            $this->fail('Der Testordner oder Dateiname ist ungültig.');
        }

        return $folderId.'/'.$filename;
    }

    private function exerciseDocumentPath(string $folderId, string $filename): string
    {
        $assignment = mb_strlen($filename) <= 200
            && preg_match('/\A(?:LF|Leistungsfeststellung)_.+\.pdf\z/iu', $filename) === 1
            && ! str_contains($filename, '/') && ! str_contains($filename, '\\')
            && preg_match('/[\x00-\x1f\x7f]/', $filename) === 0;
        $allowed = in_array($filename, ['status.json', 'Beurteilung.md', 'Beurteilung.pdf'], true) || $assignment;
        if (! preg_match('/\Aid:[A-Za-z0-9_-]+\z/', $folderId) || ! $allowed) {
            $this->fail('Der Prüfungsordner oder Dateiname ist ungültig.');
        }

        return $folderId.'/'.$filename;
    }

    /** @return array<string, mixed> */
    private function token(array $parameters, ?DropboxConnection $connection = null): array
    {
        try {
            $client = $this->dropboxClient()->asForm();
            if (($parameters['grant_type'] ?? null) === 'refresh_token') {
                $client = $this->retryReads($client);
            }
            $response = $client->post('https://api.dropboxapi.com/oauth2/token', $parameters + [
                'client_id' => config('services.dropbox.client_id'), 'client_secret' => config('services.dropbox.client_secret'),
            ]);
        } catch (ConnectionException $exception) {
            $this->logConnectionFailure('oauth2/token', $exception);
            $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut versuchen oder einen Ordner hochladen.');
        }
        if ($connection && ($response->status() === 401 || $response->json('error') === 'invalid_grant')) {
            $connection->update(['revoked_at' => now()]);
        }
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            $this->fail('Dropbox-Freigabe konnte nicht erneuert werden. Bitte die Verbindung prüfen oder erneut herstellen.');
        }

        return $response->json();
    }

    private function accessToken(DropboxConnection $connection): string
    {
        if (! isset($this->accessTokens[$connection->id])) {
            $data = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $connection->credentials['refresh_token']], $connection);
            $this->accessTokens[$connection->id] = $data['access_token'];
        }

        return $this->accessTokens[$connection->id];
    }

    /** @return array<string, mixed> */
    public function metadata(DropboxConnection $connection, string $id): array
    {
        $data = $this->api($connection, 'files/get_metadata', ['path' => $id])->json();
        if (! $this->validFolderMetadata($data)) {
            $this->fail('Der zugeordnete Dropbox-Ordner ist nicht verfügbar. Bitte einen Ordner neu zuordnen.');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function exerciseFolderMetadata(DropboxConnection $connection, string $id, string $operation): array
    {
        $data = $this->exerciseRequest($connection, $operation, ['path' => $id])->json();
        if (! $this->validFolderMetadata($data) || $data['id'] !== $id) {
            throw new DropboxExerciseRequestFailed($operation, 'malformed_response');
        }

        return $data;
    }

    private function validFolderMetadata(mixed $data): bool
    {
        return is_array($data) && ($data['.tag'] ?? null) === 'folder' && is_string($data['id'] ?? null)
            && is_string($data['name'] ?? null) && is_string($data['path_lower'] ?? null)
            && strlen($data['name']) <= 255 && preg_match('/[\/\\\\\x00-\x1f]/u', $data['name']) === 0;
    }

    /** @return array{status: string, message: string} */
    public function folderPlausibility(TeachingCourseWork $work, string $name): array
    {
        return $this->checkFolderContext($this->workFolderContext($work), $name);
    }

    public function isTemporaryFolderPath(string $path): bool
    {
        return preg_match('#/(?:tmp|temp|inventory)(?:/|\z)#ui', $path) === 1;
    }

    /** @return array{module: array, exercise: ?array} */
    public function legacyFolderContext(DropboxConnection $connection, string $folderId): array
    {
        $folder = $this->metadata($connection, $folderId);
        abort_if($this->isTemporaryFolderPath($folder['path_lower']), 409,
            'Die gespeicherte Zuordnung zeigt auf eine temporäre Arbeitskopie. Bitte den Originalordner verknüpfen.');
        $present = fn (array $entry): array => ['id' => $entry['id'], 'name' => $entry['name'],
            'path' => $entry['path_display'] ?? $entry['path_lower']];
        if (basename(dirname($folder['path_lower'])) !== 'leistungsfeststellung') {
            return ['module' => $present($folder), 'exercise' => null];
        }
        $modulePath = dirname(dirname($folder['path_lower']));
        abort_unless($modulePath !== '/' && $modulePath !== '.', 422, 'Der Lernmodulordner konnte nicht bestimmt werden.');
        $module = $this->metadata($connection, $modulePath);
        abort_unless($module['path_lower'] === $modulePath
            && $this->metadata($connection, $folderId)['path_lower'] === $folder['path_lower'],
            409, 'Der Leistungsfeststellungsordner wurde während des Lesens verschoben. Bitte erneut öffnen.');

        return ['module' => $present($module), 'exercise' => $present($folder)];
    }

    public function testFolderPlausibility(McTest $test, string $name): array
    {
        return $this->checkFolderContext($this->testFolderContext($test), $name);
    }

    private function workFolderContext(TeachingCourseWork $work): array
    {
        return ['title' => (string) $work->title, 'classes' => $work->teachingCourse->classes ?? [],
            'course_title' => (string) $work->teachingCourse->title, 'course_ids' => [$work->teaching_course_id], 'work_id' => $work->id,
            'dates' => array_filter([$work->date_for_all_groups?->format('Y-m-d'), ...array_column($work->groups ?? [], 'date')])];
    }

    private function testFolderContext(McTest $test): array
    {
        $ids = $test->attempts()->pluck('student_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $students = User::where('school_id', $test->school_id)->whereIn('id', $ids)->get(['id', 'schoolclass', 'schoolyear_id']);
        if ($students->count() !== count($ids)) {
            $this->fail('Die Testteilnahmen gehören nicht eindeutig zur aktuellen Schule.');
        }
        $courses = $ids === [] || $test->schoolyear_id === null ? collect() : TeachingCourse::where('school_id', $test->school_id)
            ->where('user_id', $test->owner_id)->where('schoolyear_id', $test->schoolyear_id)
            ->whereHas('teachingCourseStudents', fn ($query) => $query->whereIn('user_id', $ids)->whereNull('canceled_at'))
            ->with(['teachingCourseStudents' => fn ($query) => $query->whereNull('canceled_at')->select('id', 'teaching_course_id', 'user_id')])
            ->get(['id', 'title', 'classes'])->filter(fn (TeachingCourse $course): bool => $course->teachingCourseStudents
            ->pluck('user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all() === $ids);
        $course = $courses->count() === 1 ? $courses->first() : null;
        $knownClasses = $students->every(fn (User $student): bool => $test->schoolyear_id !== null
            && (int) $student->schoolyear_id === (int) $test->schoolyear_id && trim((string) $student->schoolclass) !== '');
        $classes = $course?->classes ?? ($knownClasses ? $students->pluck('schoolclass')->unique()->values()->all() : []);
        $catalog = $test->catalog;
        $catalogTitle = $catalog && (int) $catalog->school_id === (int) $test->school_id && (int) $catalog->owner_id === (int) $test->owner_id
            ? $this->folderWords($catalog->title) : '';
        $excluded = ['test', 'tests', 'katalog', 'fragenkatalog', ...array_map($this->folderWords(...), $classes)];
        if ($course && preg_match('/\s+-\s+([1-9][0-9]*)\z/u', $course->title, $match)) {
            foreach ($classes as $class) {
                $excluded[] = $this->folderWords($class.$match[1]);
            }
        }
        $testWords = array_values(array_diff(explode(' ', $this->folderWords($test->title)), $excluded));
        $catalogWords = array_values(array_diff(explode(' ', $catalogTitle), $excluded));
        $common = array_values(array_intersect($testWords, $catalogWords));

        return ['title' => implode(' ', $common ?: ($testWords ?: $catalogWords)), 'classes' => $classes,
            'course_title' => $course?->title ?? '', 'course_ids' => $courses->pluck('id')->all(), 'work_id' => null,
            'dates' => array_filter([$test->starts_at?->format('Y-m-d')])];
    }

    private function checkFolderContext(array $context, string $name): array
    {
        $classes = array_map(fn (string $class): string => mb_strtoupper(trim($class)), $context['classes']);
        $group = null;
        if (count($classes) === 1 && preg_match('/\A.+?\s+-\s+(.+?)\s+-\s+([1-9][0-9]*)\z/u', trim($context['course_title']), $parts) === 1
            && mb_strtoupper(trim($parts[1])) === $classes[0]) {
            $group = (int) $parts[2];
        }
        $recognized = preg_match('/(?:\A|_)([0-9]+[A-Z][A-Z0-9]*(?:[-_][0-9]+[A-Z][A-Z0-9]*)*)(?:_Gruppe-([1-9][0-9]*))?(?:_(?:Tag|Abend))?(?:_[A-Z][A-Z0-9]*)?\z/ui', $name, $parts) === 1;
        if (! $recognized) {
            $recognized = preg_match('/(?:\A|_)[A-Z][A-Z0-9]*-([0-9]+[A-Z][A-Z0-9]*)-([1-9][0-9]*)(?:_(?:Tag|Abend))?\z/ui', $name, $parts) === 1;
        }
        if (! $recognized || $classes === []) {
            return ['status' => 'unknown', 'message' => 'Der Ordnername enthält keine eindeutige Kursangabe. Die Zuordnung wird anhand der Importdateien geprüft.'];
        }
        $folderClasses = preg_split('/[-_]/u', mb_strtoupper($parts[1]));
        $folderGroup = isset($parts[2]) && $parts[2] !== '' ? (int) $parts[2] : null;
        if (array_diff($classes, $folderClasses) === [] && array_diff($folderClasses, $classes) !== []
            && ! ($group !== null && $folderGroup !== null && $folderGroup !== $group)) {
            return ['status' => 'unknown', 'message' => 'Der Ordner nennt zusätzliche Klassen. Die genaue Arbeits- und Personenzuordnung wird anhand der Importdateien geprüft.'];
        }
        if (array_diff($folderClasses, $classes) !== [] || ($group !== null && $folderGroup !== null && $folderGroup !== $group)) {
            $target = $context['work_id'] !== null ? 'zum Kurs '.$context['course_title'] : 'zur aktuellen Kurs-/Teilnehmergruppe';

            return ['status' => 'mismatch', 'message' => "Ordner passt nicht {$target}: {$name}. Bitte den passenden Dropbox-Ordner wählen!"];
        }
        if ($group !== null && $folderGroup === null) {
            return ['status' => 'unknown', 'message' => "Die Kursgruppe {$group} fehlt im Ordnernamen. Bitte den Inhalt beim Import prüfen."];
        }

        return ['status' => 'match', 'message' => $group === null
            ? 'Die Klassenangaben passen zum aktuellen Kurs.'
            : 'Klasse und Kursgruppe passen zum aktuellen Kurs.'];
    }

    /** @return array{suggested_folder: ?array, suggestions: list<array>, start_folder: ?array, message: string} */
    public function suggestFolders(DropboxConnection $connection, TeachingCourseWork $work): array
    {
        return $this->suggestFolderContext($connection, $this->workFolderContext($work));
    }

    public function suggestTestFolders(DropboxConnection $connection, McTest $test): array
    {
        return $this->suggestFolderContext($connection, $this->testFolderContext($test));
    }

    private function suggestFolderContext(DropboxConnection $connection, array $context): array
    {
        $budget = 16;
        $partial = false;
        $read = function (string $endpoint, array $parameters, bool $download = false) use ($connection, &$budget, &$partial): mixed {
            if ($budget-- <= 0) {
                $partial = true;

                return $download ? '' : [];
            }
            $response = $this->api($connection, $endpoint, $parameters, $download);
            if ($download) {
                return $response->body();
            }

            return $response->json();
        };
        $search = function (string $query, string $path = '') use ($read, &$partial, &$budget): array {
            $data = $read('files/search_v2', ['query' => $query, 'options' => [
                'filename_only' => true, 'max_results' => 50, 'file_status' => 'active', 'file_categories' => ['folder'],
            ] + ($path !== '' ? ['path' => $path] : [])]);
            $matches = $data['matches'] ?? [];
            for ($page = 1; ($data['has_more'] ?? false) && is_string($data['cursor'] ?? null) && $page < 3 && $budget > 5; $page++) {
                $data = $read('files/search/continue_v2', ['cursor' => $data['cursor']]);
                $matches = array_merge($matches, $data['matches'] ?? []);
            }
            $partial = $partial || ($data['has_more'] ?? false);

            return array_values(array_filter(array_map(fn (array $match): array => $match['metadata']['metadata'] ?? [], $matches),
                fn (array $entry): bool => ($entry['.tag'] ?? null) === 'folder' && is_string($entry['id'] ?? null)
                    && is_string($entry['name'] ?? null) && is_string($entry['path_lower'] ?? null)
                    && ! $this->isTemporaryFolderPath($entry['path_lower'])));
        };
        $list = function (string $id) use ($read, &$partial, &$budget): array {
            $data = $read('files/list_folder', ['path' => $id, 'recursive' => false, 'limit' => 200]);
            $entries = $data['entries'] ?? [];
            if (($data['has_more'] ?? false) && is_string($data['cursor'] ?? null) && $budget > 5) {
                $data = $read('files/list_folder/continue', ['cursor' => $data['cursor']]);
                $entries = array_merge($entries, $data['entries'] ?? []);
            }
            $partial = $partial || ($data['has_more'] ?? false);

            return $entries;
        };
        $roots = array_values(array_filter($search('Lerninhalte'), fn (array $entry): bool => preg_match('#/materialien/lerninhalte\z#u', $entry['path_lower']) === 1
                && ! preg_match('#/(?:archiv|archive|papierkorb)/#u', $entry['path_lower'])));
        usort($roots, fn (array $first, array $second): int => strcmp($first['path_lower'], $second['path_lower']));
        $start = isset($roots[0]) ? $this->suggestionFolder($roots[0]) : null;
        $tokens = array_values(array_filter(explode(' ', $this->folderWords($context['title'])), fn (string $word): bool => strlen($word) >= 3
            && ! in_array($word, ['leistungsfeststellung', 'uebung', 'ubung', 'arbeit', 'teil', 'praktische', 'pruefung', 'prufung'], true)));
        $candidates = [];
        if ($tokens !== []) {
            usort($tokens, fn (string $first, string $second): int => strlen($second) <=> strlen($first));
            $partial = $partial || count($roots) > 2;
            foreach (array_slice($roots, 0, 2) as $root) {
                $topics = array_values(array_filter($search($tokens[0], $root['path_lower']), fn (array $entry): bool => str_starts_with($entry['path_lower'], $root['path_lower'].'/')
                        && $this->matchesFolderTopic($entry['name'], $tokens)));
                if ($topics === []) {
                    $queue = [[$root, 0]];
                    $visited = [];
                    while ($queue !== [] && count($visited) < 8 && $budget > 5) {
                        [$parent, $depth] = array_shift($queue);
                        if (isset($visited[$parent['id']])) {
                            continue;
                        }
                        $visited[$parent['id']] = true;
                        foreach ($list($parent['id']) as $entry) {
                            if (($entry['.tag'] ?? null) !== 'folder' || ! is_string($entry['id'] ?? null)
                                || ! is_string($entry['name'] ?? null) || ! is_string($entry['path_lower'] ?? null)
                                || ! str_starts_with($entry['path_lower'], $root['path_lower'].'/')
                                || preg_match('/\A(?:\.|pdfs?(?:_|\z)|assets\z|images\z|archiv\z|archive\z|papierkorb\z)/iu', $entry['name'])) {
                                continue;
                            }
                            if ($this->matchesFolderTopic($entry['name'], $tokens)) {
                                $topics[$entry['id']] = $entry;
                            } elseif ($depth < 2) {
                                $queue[] = [$entry, $depth + 1];
                            } else {
                                $partial = true;
                            }
                        }
                    }
                    $partial = $partial || $queue !== [];
                    $topics = array_values($topics);
                }
                usort($topics, fn (array $first, array $second): int => substr_count($first['path_lower'], '/') <=> substr_count($second['path_lower'], '/'));
                $partial = $partial || count($topics) > 3;
                foreach (array_slice($topics, 0, 3) as $topic) {
                    if (preg_match('#/(?:leistungsfeststellung|uebungen|übungen)/[^/]+\z#u', $topic['path_lower'])) {
                        $candidates[$topic['id']] = $topic;

                        continue;
                    }
                    foreach ($list($topic['id']) as $collection) {
                        if (($collection['.tag'] ?? null) !== 'folder'
                            || ! in_array($this->folderWords($collection['name']), ['leistungsfeststellung', 'uebungen', 'ubungen', 'uebung', 'ubung'], true)) {
                            continue;
                        }
                        foreach ($list($collection['id']) as $candidate) {
                            if (($candidate['.tag'] ?? null) === 'folder' && is_string($candidate['id'] ?? null)
                                && is_string($candidate['name'] ?? null) && is_string($candidate['path_lower'] ?? null)
                                && str_starts_with($candidate['path_lower'], $root['path_lower'].'/')) {
                                $candidates[$candidate['id']] = $candidate;
                            }
                        }
                    }
                }
            }
        }
        $ranked = [];
        foreach ($candidates as $candidate) {
            $score = $this->scoreFolderSuggestion($context, $candidate);
            if ($score !== null) {
                $ranked[] = $candidate + $score;
            }
        }
        usort($ranked, fn (array $first, array $second): int => $second['score'] <=> $first['score'] ?: strcmp($first['path_lower'], $second['path_lower']));
        $partial = $partial || count($ranked) > 5;
        $checked = [];
        foreach (array_slice($ranked, 0, 5) as $candidate) {
            try {
                $metadataFile = collect($list($candidate['id']))->first(fn (array $entry): bool => ($entry['.tag'] ?? null) === 'file'
                    && mb_strtolower($entry['name'] ?? '') === 'anlage_und_quellen.json');
                if ($metadataFile !== null) {
                    $candidate['strong'] = false;
                    if (is_int($metadataFile['size'] ?? null) && $metadataFile['size'] <= 262144 && is_string($metadataFile['rev'] ?? null)) {
                        $text = $read('files/download', ['path' => 'rev:'.$metadataFile['rev']], true);
                        $metadata = json_decode(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text, true, 32, JSON_THROW_ON_ERROR);
                        $workId = $metadata['Schooltool_Arbeit_ID'] ?? null;
                        $courseId = $metadata['Schooltool_Kurs_ID'] ?? null;
                        if (($context['work_id'] !== null && $workId !== null && $workId !== $context['work_id'])
                            || ($courseId !== null && ! in_array($courseId, $context['course_ids'], true))) {
                            continue;
                        }
                        if ($context['work_id'] !== null && $workId === $context['work_id'] && in_array($courseId, $context['course_ids'], true)) {
                            $candidate['score'] += 200;
                            $candidate['strong'] = true;
                            $candidate['reason'] = 'Arbeits- und Kurskennung stimmen mit dieser Arbeit überein.';
                        }
                    }
                }
            } catch (ValidationException|JsonException) {
                $candidate['strong'] = false;
                $candidate['reason'] .= ' Importmetadaten konnten nicht geprüft werden.';
            }
            $checked[] = $candidate;
        }
        usort($checked, fn (array $first, array $second): int => $second['score'] <=> $first['score'] ?: strcmp($first['path_lower'], $second['path_lower']));
        $best = $checked[0] ?? null;
        $uniqueBest = $best && $best['strong'] && (! isset($checked[1]) || $best['score'] - $checked[1]['score'] >= 25);
        $clear = ! $partial && $uniqueBest;

        return ['suggested_folder' => $clear ? $this->suggestionFolder($best) : null,
            'suggestions' => array_map($this->suggestionFolder(...), $checked), 'start_folder' => $partial && $uniqueBest ? $this->suggestionFolder($best) : $start,
            'message' => $partial ? 'Begrenzte Suche: Bitte die Vorschläge prüfen oder den Ordner manuell wählen.'
                : ($checked === [] ? ($start ? 'Kein passender Arbeitsordner gefunden. Bitte im Lerninhalte-Bereich auswählen.'
                    : 'Lerninhalte-Bereich nicht gefunden. Bitte den Ordner manuell auswählen.')
                    : 'Ordner vorgeschlagen – erst mit „Diesen Ordner zuordnen“ wird die Zuordnung gespeichert.')];
    }

    /** @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function suggestionFolder(array $entry): array
    {
        return ['id' => $entry['id'], 'name' => $entry['name'], 'path' => $entry['path_display'] ?? $entry['path_lower']]
            + (isset($entry['reason']) ? ['reason' => $entry['reason']] : []);
    }

    private function folderWords(string $value): string
    {
        $value = preg_replace('/(?<![\p{L}\p{N}])e[\s_-]*mails?(?![\p{L}\p{N}])/iu', 'emails', $value);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($value))));
    }

    /** @param list<string> $tokens */
    private function matchesFolderTopic(string $name, array $tokens): bool
    {
        $words = explode(' ', $this->folderWords($name));

        return array_diff($tokens, $words) === []
            || str_replace(' ', '', $this->folderWords($name)) === implode('', $tokens);
    }

    /** @param array<string, mixed> $folder
     * @return ?array{score: int, strong: bool, reason: string}
     */
    private function scoreFolderSuggestion(array $context, array $folder): ?array
    {
        $plausibility = $this->checkFolderContext($context, $folder['name']);
        if ($plausibility['status'] === 'mismatch') {
            return null;
        }
        $words = explode(' ', $this->folderWords($folder['name']));
        $classes = array_map($this->folderWords(...), $context['classes']);
        $folderClasses = array_filter($words, fn (string $word): bool => preg_match('/\A[0-9]+[a-z][a-z0-9]*\z/', $word) === 1);
        $classMatch = $classes !== [] && array_diff($classes, $folderClasses) === [] && array_diff($folderClasses, $classes) === [];
        $dates = $context['dates'];
        $dateMatch = count(array_filter($dates, fn (string $date): bool => str_starts_with($folder['name'], $date.'_'))) > 0;
        $subject = explode(' ', $this->folderWords($context['course_title']))[0];
        $subject = ['inf' => 'informatik', 'dgb' => 'digitale', 'winf' => 'wirtschaftsinformatik', 'medi' => 'medieninformatik'][$subject] ?? $subject;
        $courseMatch = in_array($subject, $words, true);
        if (preg_match('/\A(?:\.|pdfs?(?:_|\z)|assets\z|images\z|archiv\z|archive\z|papierkorb\z)/iu', $folder['name'])) {
            return null;
        }

        return ['score' => 40 + ($classMatch ? 40 : 0) + ($dateMatch ? 60 : 0) + ($courseMatch ? 15 : 0)
                + ($plausibility['status'] === 'match' ? 20 : 0),
            'strong' => $classMatch && $dateMatch && $plausibility['status'] === 'match'
                && ($context['work_id'] !== null || count($context['course_ids']) === 1),
            'reason' => 'Thema passt'.($classMatch ? ', Klassen passen' : '').($courseMatch ? ', Kurs passt' : '').($dateMatch ? ', Termin passt' : '').'. Bitte bestätigen.'
                .($plausibility['status'] === 'unknown' ? ' '.$plausibility['message'] : '')];
    }

    /** @return array{folders: list<array>, cursor: ?string, parent: ?array, current: ?array} */
    public function folders(DropboxConnection $connection, string $id = '', ?string $cursor = null): array
    {
        $data = $this->api($connection, $cursor ? 'files/list_folder/continue' : 'files/list_folder',
            $cursor ? ['cursor' => $cursor] : ['path' => $id, 'recursive' => false, 'limit' => 200])->json();
        $parent = null;
        $currentFolder = null;
        if ($id !== '') {
            $current = $this->metadata($connection, $id);
            $currentFolder = $this->suggestionFolder($current);
            $parentPath = Str::beforeLast($current['path_lower'], '/');
            if ($parentPath !== '') {
                $parentFolder = $this->metadata($connection, $parentPath);
                $parent = $this->suggestionFolder($parentFolder);
            }
        }

        return ['folders' => collect($data['entries'] ?? [])->filter(fn (array $entry): bool => ($entry['.tag'] ?? null) === 'folder')
            ->map(fn (array $entry): array => ['id' => $entry['id'], 'name' => $entry['name']]
                + (isset($entry['path_lower']) ? ['path' => $entry['path_display'] ?? $entry['path_lower']] : []))->values()->all(),
            'cursor' => ($data['has_more'] ?? false) ? ($data['cursor'] ?? null) : null, 'parent' => $parent, 'current' => $currentFolder];
    }

    /** @param array<string, mixed> $parameters */
    public function readModuleApi(DropboxConnection $connection, string $endpoint, array $parameters): Response
    {
        abort_unless(in_array($endpoint, self::ModuleReadEndpoints, true), 422);

        return $this->api($connection, $endpoint, $parameters, $endpoint === 'files/download');
    }

    public function readExerciseInventory(DropboxConnection $connection, string $folderId, bool $includeSharing = false): Response
    {
        $parameters = ['path' => $folderId, 'recursive' => false, 'limit' => 200];
        if ($includeSharing) {
            $parameters['include_has_explicit_shared_members'] = true;
        }

        return $this->exerciseRequest($connection, 'folder_inventory', $parameters);
    }

    /**
     * @param  array<string, array{endpoint: string, parameters: array<string, mixed>}>  $requests
     * @return array<string, Response>
     */
    public function readModuleBatch(DropboxConnection $connection, array $requests, int $concurrency = 4): array
    {
        foreach ($requests as $request) {
            abort_unless(in_array($request['endpoint'], ['files/download', 'files/get_metadata', 'files/list_folder', 'files/list_folder/continue'], true), 422);
        }
        if ($requests === []) {
            return [];
        }
        $token = $this->accessToken($connection);
        $responses = Http::pool(function (Pool $pool) use ($requests, $token): void {
            foreach ($requests as $key => $request) {
                $client = $this->retryReads($this->dropboxClient($pool->as($key))->withToken($token));
                if ($request['endpoint'] === 'files/download') {
                    $client->withHeaders(['Dropbox-API-Arg' => json_encode($request['parameters'], JSON_THROW_ON_ERROR), 'Content-Type' => ''])
                        ->withBody('', '')->post('https://content.dropboxapi.com/2/files/download');
                } else {
                    $client->post('https://api.dropboxapi.com/2/'.$request['endpoint'], $request['parameters']);
                }
            }
        }, concurrency: $concurrency);
        foreach ($requests as $key => $request) {
            $response = $responses[$key] ?? null;
            if (! $response instanceof Response) {
                $this->logConnectionFailure($request['endpoint'], $response);
                $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut versuchen.');
            }
            $this->checkResponse($connection, $response);
        }

        return $responses;
    }

    private function api(DropboxConnection $connection, string $endpoint, array $parameters, bool $download = false, bool $moveErrors = false): Response
    {
        try {
            $client = $this->dropboxClient()->withToken($this->accessToken($connection));
            if (in_array($endpoint, self::ModuleReadEndpoints, true)) {
                $client = $this->retryReads($client);
            }
            $response = $download
                ? $client->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR), 'Content-Type' => ''])
                    ->withBody('', '')->post('https://content.dropboxapi.com/2/'.$endpoint)
                : $client->post('https://api.dropboxapi.com/2/'.$endpoint, $parameters);
        } catch (ConnectionException $exception) {
            $this->logConnectionFailure($endpoint, $exception);
            $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut versuchen oder einen Ordner hochladen.');
        }

        if ($moveErrors && ! $response->successful() && $response->status() !== 401 && $response->status() !== 429) {
            $summary = $response->json('error_summary');
            $code = is_string($summary) && strlen($summary) <= 120 && preg_match('/\A[a-z_]+(?:\/[a-z_]+)*\/?\z/', $summary) === 1
                ? ' ('.rtrim($summary, '/').')' : '';
            throw new DropboxMoveException('Dropbox hat die Ordnerumbenennung abgelehnt'.$code.'.');
        }

        return $this->checkResponse($connection, $response);
    }

    private function dropboxClient(?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::connectTimeout(5))->connectTimeout(5)->timeout(20)->withOptions(['allow_redirects' => false]);
    }

    private function retryReads(PendingRequest $client): PendingRequest
    {
        return $client->retry([500, 1500], when: static fn (Throwable $exception): bool => $exception instanceof ConnectionException
            || ($exception instanceof RequestException && in_array($exception->response->status(), [500, 502, 503, 504], true)), throw: false);
    }

    private function logConnectionFailure(string $endpoint, mixed $exception): void
    {
        $errorNumber = $exception instanceof Throwable && preg_match('/\bcURL error (\d+)\b/i', $exception->getMessage(), $parts)
            ? (int) $parts[1] : null;
        logger()->warning('Dropbox transport failed.', [
            'endpoint' => $endpoint,
            'curl_errno' => $errorNumber,
        ]);
    }

    /** @param array<string, mixed> $parameters */
    private function exerciseRequest(DropboxConnection $connection, string $operation, array $parameters, ?string $contents = null, bool $allowMissing = false): Response
    {
        $endpoint = DropboxExerciseRequestFailed::ENDPOINTS[$operation];
        $writes = in_array($operation, ['folder_create', 'document_upload'], true);
        try {
            $token = $this->accessToken($connection);
        } catch (ValidationException) {
            throw new DropboxExerciseRequestFailed('authorization', 'authorization_unconfirmed');
        }

        $waited = 0;
        for ($attempt = 1; ; $attempt++) {
            try {
                $client = Http::withToken($token)->connectTimeout(5)->timeout(20)->withOptions(['allow_redirects' => false]);
                $response = match ($operation) {
                    'document_download' => $client->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR), 'Content-Type' => ''])
                        ->withBody('', '')->post('https://content.dropboxapi.com/2/'.$endpoint),
                    'document_upload' => $client->withHeaders(['Dropbox-API-Arg' => json_encode($parameters, JSON_THROW_ON_ERROR)])
                        ->withBody($contents, 'application/octet-stream')->post('https://content.dropboxapi.com/2/'.$endpoint),
                    default => $client->post('https://api.dropboxapi.com/2/'.$endpoint, $parameters),
                };
            } catch (ConnectionException) {
                if ($writes || $attempt >= 3 || $waited + $attempt > 20) {
                    $this->failExerciseRequest($operation, 'network');
                }
                Sleep::sleep($attempt);
                $waited += $attempt;

                continue;
            }

            if ($response->successful() || ($allowMissing && $this->exerciseNotFound($response))) {
                return $response;
            }
            $status = $response->status();
            $transientRead = ! $writes && (in_array($status, [500, 502, 503, 504], true)
                || ($operation === 'folder_child_metadata' && $this->exerciseNotFound($response)));
            $rateLimited = $status === 429 || ($status === 409 && $this->exerciseErrorTag($response) === 'too_many_write_operations');
            $retryAfter = trim($response->header('Retry-After'));
            $providerDelay = preg_match('/\A[0-9]+\z/', $retryAfter) === 1 ? (int) $retryAfter : null;
            // Rate-limited writes were rejected. Reuse the exact add-only or revision-bound request.
            $delay = $rateLimited ? max($providerDelay ?? 0, 2 ** min($attempt - 1, 4)) : ($providerDelay ?? $attempt);
            if ($attempt < ($rateLimited ? 6 : 3)
                && ($rateLimited || ($transientRead && ($retryAfter === '' || $providerDelay !== null)))
                && $waited + $delay <= ($rateLimited ? 120 : 20)) {
                if ($delay > 0) {
                    Sleep::sleep($delay);
                }
                $waited += $delay;

                continue;
            }

            if ($status === 401 && $connection->exists) {
                $connection->update(['revoked_at' => now()]);
            }
            $this->failExerciseRequest($operation, $this->exerciseFailureCategory($response), $status);
        }
    }

    private function exerciseNotFound(Response $response): bool
    {
        return $response->status() === 409 && ($this->exerciseErrorTag($response) === 'not_found'
            || str_starts_with((string) $response->json('error_summary'), 'path/not_found/'));
    }

    private function exerciseErrorTag(Response $response): ?string
    {
        $error = $response->json('error');
        $tag = is_array($error) ? ($error['.tag'] ?? null) : null;
        if (in_array($tag, ['path', 'path_lookup', 'path_write'], true)) {
            $details = $error[$tag] ?? null;
            $tag = is_array($details) ? ($details['.tag'] ?? null) : null;
        }

        return is_string($tag) ? $tag : null;
    }

    private function exerciseFailureCategory(Response $response): string
    {
        return match ($response->status()) {
            400 => 'request_rejected',
            401 => 'authorization_denied',
            403 => 'access_restricted',
            429 => 'rate_limit',
            409 => $this->exerciseNotFound($response) ? 'not_found' : match ($this->exerciseErrorTag($response)) {
                'malformed_path', 'invalid_path' => 'invalid_path',
                'team_folder_insufficient_space', 'member_folder_insufficient_space', 'insufficient_space' => 'insufficient_space',
                'conflict', 'access_restricted', 'no_write_permission', 'disallowed_name', 'too_many_write_operations', 'operation_suppressed' => $this->exerciseErrorTag($response),
                default => 'unclassified',
            },
            default => $response->serverError() ? 'provider_unavailable' : 'unclassified',
        };
    }

    private function failExerciseRequest(string $operation, string $category, ?int $status = null): never
    {
        if ($operation === 'folder_create') {
            throw new DropboxFolderCreationFailed($category, $status);
        }
        throw new DropboxExerciseRequestFailed($operation, $category, $status);
    }

    private function checkResponse(DropboxConnection $connection, Response $response): Response
    {
        if ($response->status() === 401) {
            $connection->update(['revoked_at' => now()]);
            $this->fail('Dropbox hat die Freigabe abgelehnt. Bitte erneut verbinden.');
        }
        if (! $response->successful()) {
            if ($response->status() === 429) {
                $this->fail('Dropbox begrenzt momentan die Anfragen. Bitte kurz warten und die Vorschau erneut laden.');
            }
            $this->fail($response->status() === 409
                ? 'Der Dropbox-Ordner oder eine Importdatei ist nicht mehr verfügbar. Bitte den Ordner prüfen oder neu zuordnen.'
                : 'Dropbox-Anfrage fehlgeschlagen. Bitte später erneut versuchen oder einen Ordner hochladen.');
        }

        return $response;
    }

    /**
     * @param  array<string, array{entry: array<string, mixed>, name: string, limit: int, path?: string}>  $files
     * @return array<string, Response>
     */
    private function downloadFiles(DropboxConnection $connection, array $files, int $total): array
    {
        if ($files === []) {
            return [];
        }
        foreach ($files as $file) {
            $total = $this->checkDownloadSize($file['entry'], $file['limit'], $total);
        }
        $token = $this->accessToken($connection);
        $responses = Http::pool(function (Pool $pool) use ($files, $token): void {
            foreach ($files as $key => $file) {
                $this->retryReads($this->dropboxClient($pool->as($key))->withToken($token))
                    ->withHeaders(['Dropbox-API-Arg' => json_encode(['path' => 'rev:'.$file['entry']['rev']], JSON_THROW_ON_ERROR), 'Content-Type' => ''])
                    ->withBody('', '')->post('https://content.dropboxapi.com/2/files/download');
            }
        }, concurrency: 4);
        foreach ($files as $key => $file) {
            $response = $responses[$key] ?? null;
            if (! $response instanceof Response) {
                $this->logConnectionFailure('files/download', $response);
                $this->fail('Dropbox ist momentan nicht erreichbar. Bitte später erneut versuchen oder einen Ordner hochladen.');
            }
            $this->checkResponse($connection, $response);
        }

        return $responses;
    }

    /** @param array<string, mixed> $entry */
    private function checkDownloadSize(array $entry, int $limit, int $total): int
    {
        if (! is_int($entry['size'] ?? null) || $entry['size'] < 0 || $entry['size'] > $limit
            || $total + $entry['size'] > self::MAX_BYTES || ! is_string($entry['rev'] ?? null)) {
            $this->fail('Die Dropbox-Importdateien überschreiten die zulässige Größe.');
        }

        return $total + $entry['size'];
    }

    /** @param Closure(array<string, mixed>, array<string, mixed>): mixed $consume */
    public function resultsFolder(DropboxConnection $connection, TeachingCourseWork $work, ?string $date): array
    {
        if ($test = $work->networkTest) {
            return app(NetworkTestDropboxFolders::class)->linkedAssessmentFolder($test, $work, $connection);
        }
        $modules = app(DropboxModuleLinks::class);
        if ($link = $modules->current($work)) {
            $exercise = $modules->exercise($connection, $work, $link, $date, refresh: true);
            if (($exercise['status'] ?? null) !== 'found') {
                $this->fail($exercise['message'] ?? 'Der verknüpfte Arbeitsordner ist nicht eindeutig bestätigt. Bitte den Termin der Arbeit prüfen.');
            }

            return $this->metadata($connection, $exercise['folder']['id']);
        }
        $mapping = TeachingWorkDropboxFolder::query()->where('dropbox_connection_id', $connection->id)
            ->where('teaching_course_work_id', $work->id)->first();
        if (! $mapping) {
            $this->fail('Für diese Arbeit ist noch kein Dropbox-Ordner verknüpft.');
        }

        return $this->metadata($connection, $mapping->folder_id);
    }

    public function withImportFiles(User $user, TeachingCourseWork $work, Closure $consume, bool $resultsOnly = false, ?string $date = null): mixed
    {
        $connection = $this->connection($user);
        $mapping = $resultsOnly ? null : TeachingWorkDropboxFolder::query()->where('dropbox_connection_id', $connection->id)
            ->where('teaching_course_work_id', $work->id)->first();
        if (! $resultsOnly && ! $mapping) {
            $this->fail('Für diese Arbeit ist noch kein Dropbox-Ordner zugeordnet.');
        }
        $root = $resultsOnly ? $this->resultsFolder($connection, $work, $date) : $this->metadata($connection, $mapping->folder_id);
        if (! $work->networkTest) {
            $plausibility = $this->folderPlausibility($work, $root['name']);
            if ($plausibility['status'] === 'mismatch') {
                $this->fail($plausibility['message']);
            }
        }
        $entries = [];
        $cursor = null;
        do {
            $data = $this->api($connection, $cursor ? 'files/list_folder/continue' : 'files/list_folder',
                $cursor ? ['cursor' => $cursor] : ['path' => $root['id'], 'recursive' => true, 'limit' => 200])->json();
            foreach ($data['entries'] ?? [] as $entry) {
                if (count($entries) >= 2000) {
                    $this->fail('Dieser Dropbox-Ordner ist zu groß. Bitte den einzelnen Leistungsarbeitsordner zuordnen.');
                }
                $entries[] = $entry;
            }
            $cursor = ($data['has_more'] ?? false) ? ($data['cursor'] ?? null) : null;
        } while ($cursor);
        $files = [];
        foreach ($entries as $entry) {
            if (($entry['.tag'] ?? null) !== 'file') {
                continue;
            }
            $prefix = $root['path_lower'].'/';
            if (! str_starts_with($entry['path_lower'] ?? '', $prefix)) {
                $this->fail('Dropbox lieferte eine Datei außerhalb des zugeordneten Ordners.');
            }
            $relative = substr($entry['path_lower'], strlen($prefix));
            if (isset($files[$relative])) {
                $this->fail('Mehrdeutige Importdatei im Dropbox-Ordner.');
            }
            $files[$relative] = $entry;
        }
        $packages = array_intersect_key($files, array_flip(['schooltool-bewertungen.json', 'beurteilungen/schooltool-bewertungen.json']));
        if (count($packages) > 1) {
            $this->fail('Der Dropbox-Ordner darf nur eine Schooltool-Bewertungen.json direkt oder unter Beurteilungen enthalten.');
        }
        if ($resultsOnly && $packages === []) {
            $this->fail('Im verknüpften Arbeitsordner liegen noch keine übernehmbaren Bewertungen vor.');
        }
        $temporaryPaths = [];
        $total = 0;
        try {
            $saveDownload = function (array $entry, string $name, int $limit, string $contents) use (&$temporaryPaths, &$total): UploadedFile {
                $this->checkDownloadSize($entry, $limit, $total);
                $total += strlen($contents);
                if (strlen($contents) !== $entry['size'] || strlen($contents) > $limit || $total > self::MAX_BYTES) {
                    $this->fail('Dropbox-Dateigröße hat sich geändert oder überschreitet die Importgrenze. Bitte Vorschau erneut laden.');
                }
                $path = tempnam(sys_get_temp_dir(), 'schooltool-dropbox-');
                if ($path === false) {
                    $this->fail('Die Importdateien konnten nicht vorübergehend gespeichert werden.');
                }
                $temporaryPaths[] = $path;
                if (file_put_contents($path, $contents) !== strlen($contents)) {
                    $this->fail('Die Importdateien konnten nicht vorübergehend gespeichert werden.');
                }

                return new UploadedFile($path, $name, null, null, true);
            };
            $packagePath = array_key_first($packages);
            $package = null;
            $references = [];
            if ($packagePath !== null) {
                $this->checkDownloadSize($packages[$packagePath], 262144, $total);
                $package = $saveDownload($packages[$packagePath], 'Schooltool-Bewertungen.json', 262144,
                    $this->api($connection, 'files/download', ['path' => 'rev:'.$packages[$packagePath]['rev']], true)->body());
                try {
                    $payload = json_decode($package->get(), true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $this->fail('Schooltool-Bewertungen.json kann nicht als UTF-8-JSON gelesen werden.');
                }
                if (! is_array($payload) || ! is_array($payload['records'] ?? null)) {
                    $this->fail('Schooltool-Bewertungen.json enthält keine gültige Datensatzliste.');
                }
                $references = array_filter([$payload['overview_pdf'] ?? null, ...array_column($payload['records'], 'pdf')]);
            }
            $directory = $packagePath !== null && str_starts_with($packagePath, 'beurteilungen/') ? 'beurteilungen/' : '';
            $downloads = [];
            if (! $work->networkTest && $package !== null && isset($files['schooltool_arbeitsdaten.json'])) {
                $downloads['identity_export'] = ['entry' => $files['schooltool_arbeitsdaten.json'], 'name' => 'Schooltool_Arbeitsdaten.json', 'limit' => 1048576];
            }
            $pdfNames = [];
            foreach ($references as $reference) {
                $name = $reference['filename'] ?? null;
                if (! is_string($name) || ! preg_match('/\A[^\/\\\\\x00-\x1f]+\.pdf\z/ui', $name)) {
                    $this->fail('Ungültige PDF-Referenz im Dropbox-Paket.');
                }
                if (isset($pdfNames[$name])) {
                    continue;
                }
                $entry = $files[$directory.mb_strtolower($name)] ?? null;
                if (! $entry || count($pdfNames) >= 20) {
                    $this->fail('Referenziertes PDF fehlt oder das Paket enthält mehr als 20 PDFs.');
                }
                $pdfNames[$name] = true;
                $downloads['pdf:'.$name] = ['entry' => $entry, 'name' => $name, 'limit' => self::MAX_BYTES];
            }
            $protocolCount = 0;
            foreach ($files as $relative => $entry) {
                if ($resultsOnly) {
                    continue;
                }
                if (in_array($relative, ['anlage_und_quellen.json', 'schooltool-vorbereitung.json', 'schooltool-versandvorbereitung.json', 'schooltool-bereitstellung.json'], true)) {
                    $name = match ($relative) {
                        'anlage_und_quellen.json' => 'Anlage_und_Quellen.json',
                        'schooltool-vorbereitung.json' => 'Schooltool-Vorbereitung.json',
                        'schooltool-versandvorbereitung.json' => 'Schooltool-Versandvorbereitung.json',
                        default => 'Schooltool-Bereitstellung.json',
                    };
                    $downloads[$relative] = ['entry' => $entry, 'name' => $name, 'limit' => 1048576,
                        'path' => $root['name'].'/'.$name];

                    continue;
                }
                if (! preg_match('#\Aversand/(aufgaben|ergebnisse)/versand_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}/versandprotokoll\.txt\z#', $relative, $matches)) {
                    continue;
                }
                if ($protocolCount >= 30) {
                    $this->fail('Maximal 30 Versandprotokolle pro Ordnerimport.');
                }
                $path = 'Versand/'.($matches[1] === 'aufgaben' ? 'Aufgaben' : 'Ergebnisse').'/'.ucfirst(basename(dirname($relative))).'/Versandprotokoll.txt';
                $downloads['protocol:'.$protocolCount++] = ['entry' => $entry, 'name' => 'Versandprotokoll.txt', 'limit' => 1048576, 'path' => $root['name'].'/'.$path];
            }
            $responses = $this->downloadFiles($connection, $downloads, $total);
            $pdfs = [];
            $documents = [];
            $identityExport = null;
            foreach ($downloads as $key => $file) {
                $upload = $saveDownload($file['entry'], $file['name'], $file['limit'], $responses[$key]->body());
                if ($key === 'identity_export') {
                    $identityExport = $upload;
                } elseif (isset($file['path'])) {
                    $documents[] = ['path' => $file['path'], 'text' => $upload->get()];
                } else {
                    $pdfs[] = $upload;
                }
            }

            if ($package === null && $documents === []) {
                $this->fail('Der Dropbox-Ordner enthält weder Bewertungen noch Bereitstellungsbelege, eine Vorbereitung oder Versandprotokolle.');
            }

            return $consume($resultsOnly ? [] : ['folder' => $root['name'], 'documents' => json_encode($documents, JSON_THROW_ON_ERROR)],
                array_filter(['package' => $package, 'pdfs' => $pdfs, 'identity_export' => $identityExport]));
        } finally {
            foreach ($temporaryPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['dropbox' => $message]);
    }
}

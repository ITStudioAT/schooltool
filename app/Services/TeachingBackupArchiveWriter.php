<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;
use Throwable;
use ZipArchive;

class TeachingBackupArchiveWriter
{
    private const MAX_ENTRIES = TeachingBackupArchiveReader::MAX_ENTRIES;

    private const MAX_TABLE_BYTES = TeachingBackupArchiveReader::MAX_TABLE_BYTES;

    private const MAX_FILE_BYTES = TeachingBackupArchiveReader::MAX_FILE_BYTES;

    private const MAX_TOTAL_UNCOMPRESSED_BYTES = TeachingBackupArchiveReader::MAX_TOTAL_UNCOMPRESSED_BYTES;

    private const MAX_JSON_LINE_BYTES = TeachingBackupArchiveReader::MAX_JSON_LINE_BYTES;

    public const FORMAT_VERSION = 3;

    public const DISK_AWARE_FORMAT_VERSION = 4;

    public const LEGACY_TABLE_NAMES = [
        'schools',
        'schoolyears',
        'school_tools',
        'users',
        'teaching_courses',
        'teaching_course_students',
        'teaching_course_dates',
        'teaching_course_date_materials',
        'teaching_course_date_material_attachments',
        'teaching_course_works',
        'teaching_course_work_group_students',
        'teaching_course_student_entries',
        'teaching_course_behaviour_entries',
        'teaching_course_student_category_evaluations',
        'teaching_curricula',
        'teaching_curriculum_documents',
        'teaching_imported_curricula',
        'teaching_schemas',
        'teaching_holidays',
        'teaching_school_hours',
        'import116',
        'import116_runs',
        'import116_run_changes',
        'user_groups',
        'user_group_members',
    ];

    public const TABLE_NAMES = [
        ...self::LEGACY_TABLE_NAMES,
        'teaching_entry_areas',
        'teaching_entry_grading_parts',
        'teaching_entry_definitions',
    ];

    public const ENTRY_NOTIFICATIONS_TABLE = 'teaching_course_student_entry_notifications';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public function write(array $payload, string $diskName, string $path, bool $encrypt = false): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The ZIP extension is required to create teaching backups.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'schooltool-teaching-backup-');

        if (! is_string($temporaryPath)) {
            throw new RuntimeException('A temporary teaching backup file could not be created.');
        }

        $archive = new ZipArchive;
        $archiveIsOpen = false;
        $temporaryStreams = [];
        $partPath = "{$path}.part-".bin2hex(random_bytes(8));

        try {
            if ($archive->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The teaching backup archive could not be opened.');
            }

            $archiveIsOpen = true;
            $tableManifest = $this->addTables($archive, $payload['tables'] ?? [], $temporaryStreams);
            $tableBytes = collect($tableManifest)->sum('size_bytes');
            if ($tableBytes > TeachingBackupArchiveReader::MAX_TOTAL_TABLE_BYTES) {
                throw new RuntimeException('The teaching backup archive exceeds the configured limits.');
            }
            $fileManifest = $this->addFiles(
                $archive,
                $payload['files'] ?? [],
                $temporaryStreams,
                self::MAX_TOTAL_UNCOMPRESSED_BYTES - $tableBytes,
                self::MAX_ENTRIES - count($tableManifest) - 1,
            );
            $format = collect($fileManifest)->pluck('path')->duplicates()->isEmpty()
                ? self::FORMAT_VERSION : self::DISK_AWARE_FORMAT_VERSION;
            if ($format === self::FORMAT_VERSION) {
                $fileManifest = array_map(fn (array $file): array => array_diff_key($file, ['portal_disk' => true]), $fileManifest);
            }

            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $meta['format_version'] = $format;

            $manifest = [
                'format' => 'schooltool-teaching-backup',
                'format_version' => $format,
                'meta' => $meta,
                'tables' => $tableManifest,
                'files' => $fileManifest,
            ];
            $manifest['content_hash'] = hash(
                'sha256',
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );

            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($manifestJson) > TeachingBackupArchiveReader::MAX_MANIFEST_BYTES || ! $archive->addFromString('manifest.json', $manifestJson)) {
                throw new RuntimeException('The teaching backup manifest could not be stored within the archive limits.');
            }

            $archiveClosed = $archive->close();
            $archiveIsOpen = false;

            if (! $archiveClosed) {
                throw new RuntimeException('The teaching backup archive could not be finalized.');
            }

            $sealed = $encrypt ? app(TeachingBackupEnvelope::class)->seal($temporaryPath) : null;
            $stream = fopen($sealed['file']->path ?? $temporaryPath, 'rb');

            if ($stream === false) {
                throw new RuntimeException('The teaching backup archive could not be read.');
            }

            try {
                if (! Storage::disk($diskName)->put($partPath, $stream)) {
                    throw new RuntimeException('The teaching backup archive could not be stored.');
                }
            } finally {
                fclose($stream);
            }

            if (! Storage::disk($diskName)->move($partPath, $path)) {
                throw new RuntimeException('The teaching backup archive could not be finalized in storage.');
            }

            return [
                'format_version' => $format,
                'backup_created_at' => $meta['created_at'] ?? null,
                'scope' => $meta['scope'] ?? null,
                'content_hash' => $manifest['content_hash'],
                'validation' => [
                    'status' => collect($fileManifest)->contains(fn (array $file): bool => ! $file['exists'])
                        ? 'warning'
                        : 'valid',
                    'is_valid' => true,
                    'issues' => [],
                    'warnings' => $this->missingFileWarnings($fileManifest),
                ],
                'table_counts' => collect($tableManifest)
                    ->map(fn (array $table): int => $table['row_count'])
                    ->all(),
                'total_rows' => collect($tableManifest)->sum('row_count'),
                'file_count' => count($fileManifest),
                'missing_file_count' => collect($fileManifest)->where('exists', false)->count(),
                'container_format' => $encrypt ? 'encrypted' : 'zip',
                ...($sealed !== null ? ['archive_integrity' => $sealed['integrity']] : []),
            ];
        } catch (Throwable $exception) {
            if ($archiveIsOpen) {
                $archive->close();
            }

            Storage::disk($diskName)->delete([$partPath, $path]);

            throw $exception;
        } finally {
            foreach ($temporaryStreams as $streamPath => $temporaryStream) {
                if (is_resource($temporaryStream)) {
                    fclose($temporaryStream);
                }

                @unlink($streamPath);
            }

            @unlink($temporaryPath);
        }
    }

    /**
     * @param  array<string, mixed>  $tables
     * @param  array<string, resource|null>  $temporaryStreams
     * @return array<string, array{entry:string,row_count:int,size_bytes:int,sha256:string}>
     */
    private function addTables(ZipArchive $archive, array $tables, array &$temporaryStreams): array
    {
        $manifest = [];

        $tableNames = self::TABLE_NAMES;
        if (array_key_exists(self::ENTRY_NOTIFICATIONS_TABLE, $tables)) {
            $tableNames[] = self::ENTRY_NOTIFICATIONS_TABLE;
        }

        foreach ($tableNames as $tableName) {
            $stream = $this->createTemporaryStream($temporaryStreams);
            $hash = hash_init('sha256');
            $rowCount = 0;
            $sizeBytes = 0;

            foreach ($tables[$tableName] ?? [] as $row) {
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

                if (
                    strlen($line) > self::MAX_JSON_LINE_BYTES
                    || $sizeBytes + strlen($line) > self::MAX_TABLE_BYTES
                    || fwrite($stream, $line) !== strlen($line)
                ) {
                    throw new RuntimeException("The {$tableName} backup stream could not be written.");
                }

                hash_update($hash, $line);
                $sizeBytes += strlen($line);
                $rowCount++;
            }

            $streamPath = stream_get_meta_data($stream)['uri'] ?? null;
            $entry = "tables/{$tableName}.jsonl";

            if (! is_string($streamPath) || ! $archive->addFile($streamPath, $entry)) {
                throw new RuntimeException("The {$tableName} table could not be added to the archive.");
            }

            $manifest[$tableName] = [
                'entry' => $entry,
                'row_count' => $rowCount,
                'size_bytes' => $sizeBytes,
                'sha256' => hash_final($hash),
            ];
        }

        return $manifest;
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     * @param  array<string, resource|null>  $temporaryStreams
     * @return array<int, array<string, mixed>>
     */
    private function addFiles(ZipArchive $archive, array $files, array &$temporaryStreams, int $remainingBytes, int $remainingEntries): array
    {
        $manifest = [];
        $archiveEntries = [];
        $logicalPaths = [];

        foreach ($files as $file) {
            $logicalPath = (string) ($file['path'] ?? '');
            $this->assertSafeLogicalPath($logicalPath);
            $key = TeachingWorkSubmissions::archiveKey($file['portal_disk'] ?? null, $logicalPath);
            if (isset($logicalPaths[$key])) {
                throw new RuntimeException('The teaching backup contains duplicate file references.');
            }
            $logicalPaths[$key] = true;
            $entry = [
                'path' => $logicalPath,
                'exists' => (bool) ($file['exists'] ?? false),
                'mime_type' => $file['mime_type'] ?? null,
                'size_bytes' => $file['size_bytes'] ?? null,
                'entry' => null,
                'sha256' => null,
            ];
            if (isset($file['portal_disk'])) {
                $entry['portal_disk'] = $file['portal_disk'];
            }

            if (! $entry['exists']) {
                $manifest[] = $entry;

                continue;
            }

            $temporaryStream = $this->createTemporaryStream($temporaryStreams);
            $sourceStream = $this->sourceStream($file);

            if ($sourceStream === false) {
                throw new RuntimeException("The backup file {$logicalPath} could not be streamed.");
            }

            $hash = hash_init('sha256');
            $sizeBytes = 0;

            try {
                while (! feof($sourceStream)) {
                    $chunk = fread($sourceStream, 1024 * 1024);

                    if ($chunk === false || ($chunk === '' && ! feof($sourceStream))) {
                        throw new RuntimeException("The backup file {$logicalPath} could not be read.");
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    if (fwrite($temporaryStream, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException("The backup file {$logicalPath} could not be buffered.");
                    }

                    hash_update($hash, $chunk);
                    $sizeBytes += strlen($chunk);

                    if ($sizeBytes > self::MAX_FILE_BYTES) {
                        throw new RuntimeException("The backup file {$logicalPath} exceeds the configured size limit.");
                    }
                }
            } finally {
                fclose($sourceStream);
            }

            $sha256 = hash_final($hash);
            if (($file['_expected_sha256'] ?? null) !== null
                && (! is_string($file['_expected_sha256']) || ! hash_equals($file['_expected_sha256'], $sha256))) {
                throw new RuntimeException('Eine Portalabgabe stimmt nicht mit ihrer gespeicherten Prüfsumme überein.');
            }
            if (($file['_expected_size'] ?? null) !== null && $file['_expected_size'] !== $sizeBytes) {
                throw new RuntimeException('Eine Portalabgabe stimmt nicht mit ihrer gespeicherten Dateigröße überein.');
            }
            $archiveEntry = "files/{$sha256}";
            $temporaryPath = stream_get_meta_data($temporaryStream)['uri'] ?? null;

            if (! isset($archiveEntries[$archiveEntry])) {
                $remainingBytes -= $sizeBytes;
                $remainingEntries--;
                if ($remainingBytes < 0 || $remainingEntries < 0) {
                    throw new RuntimeException('The teaching backup archive exceeds the configured limits.');
                }
                if (! is_string($temporaryPath) || ! $archive->addFile($temporaryPath, $archiveEntry)) {
                    throw new RuntimeException("The backup file {$logicalPath} could not be added to the archive.");
                }

                $archiveEntries[$archiveEntry] = true;
            } elseif (is_string($temporaryPath)) {
                fclose($temporaryStream);
                unset($temporaryStreams[$temporaryPath]);
                @unlink($temporaryPath);
            }

            $entry['entry'] = $archiveEntry;
            $entry['sha256'] = $sha256;
            $entry['size_bytes'] = $sizeBytes;
            $manifest[] = $entry;
        }

        return $manifest;
    }

    /**
     * @param  array<string, resource|null>  $temporaryStreams
     * @return resource
     */
    private function createTemporaryStream(array &$temporaryStreams)
    {
        $path = tempnam(sys_get_temp_dir(), 'schooltool-teaching-backup-stream-');

        if (! is_string($path)) {
            throw new RuntimeException('A temporary teaching backup stream could not be created.');
        }

        $temporaryStreams[$path] = null;
        $stream = fopen($path, 'w+b');

        if ($stream === false) {
            throw new RuntimeException('A temporary teaching backup stream could not be opened.');
        }

        $temporaryStreams[$path] = $stream;

        return $stream;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return resource|false
     */
    private function sourceStream(array $file)
    {
        if (is_string($file['_absolute_path'] ?? null)) {
            return fopen($file['_absolute_path'], 'rb');
        }

        if (is_string($file['_source_disk'] ?? null) && is_string($file['_source_path'] ?? null)) {
            return Storage::disk($file['_source_disk'])->readStream($file['_source_path']);
        }

        if (is_string($file['base64'] ?? null)) {
            $decoded = base64_decode($file['base64'], true);

            if (! is_string($decoded)) {
                return false;
            }

            $stream = fopen('php://temp', 'w+b');

            if ($stream === false || fwrite($stream, $decoded) !== strlen($decoded) || ! rewind($stream)) {
                return false;
            }

            return $stream;
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     * @return array<int, string>
     */
    private function missingFileWarnings(array $files): array
    {
        $missing = collect($files)->where('exists', false)->count();

        return $missing > 0
            ? ["{$missing} referenzierte Datei(en) konnten nicht eingebettet werden."]
            : [];
    }

    private function assertSafeLogicalPath(string $path): void
    {
        if (
            trim($path) === ''
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || preg_match('/\A[A-Za-z]:/', $path) === 1
            || in_array('..', explode('/', $path), true)
        ) {
            throw new RuntimeException('Teaching backup contains an unsafe logical file path.');
        }
    }
}

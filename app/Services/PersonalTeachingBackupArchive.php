<?php

namespace App\Services;

use App\Exceptions\PersonalTeachingBackupKeyUnavailable;
use Closure;
use Generator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use Throwable;

final class PersonalTeachingBackupArchive
{
    private const FORMAT = 'personal-teaching-backup-archive';

    private const CHUNK_BYTES = 512 * 1024;

    private const MAX_MANIFEST_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly EncryptedRecordArchive $records,
        private readonly PersonalTeachingBackupEncryption $encryption,
        private readonly PersonalTeachingBackupStorage $backups,
        private readonly TeachingFileRollback $rollback,
    ) {}

    public function recognizes(string $path): bool
    {
        return $this->records->hasEnvelope($path);
    }

    /** @param Closure(array): array{resource, int} $open */
    public function create(array $payload, array $references, Closure $open, string $createdAt, int $remaining): array
    {
        $relative = $this->allocate($payload['school_id'], $payload['user_id']);
        $path = Storage::disk('local')->path($relative);
        $keyPair = $this->encryption->archiveKeyPair($this->encryption->activeKeyId());
        $failure = null;
        $files = [];

        try {
            $this->records->write($path, EncryptedRecordArchive::publicKey($keyPair), (function () use ($payload, $references, $open, $createdAt, $remaining, $path, &$files, &$failure): Generator {
                try {
                    yield ['owner' => $this->encryption->encrypt([
                        'format' => self::FORMAT,
                        'school_id' => $payload['school_id'],
                        'user_id' => $payload['user_id'],
                    ], PersonalTeachingBackupEncryption::FILE)];
                    foreach ($references as $reference) {
                        [$stream, $size] = $open($reference);
                        $hash = hash_init('sha256');
                        $received = 0;
                        try {
                            while (! feof($stream)) {
                                $bytes = fread($stream, self::CHUNK_BYTES);
                                if ($bytes === false || ($bytes === '' && ! feof($stream))) {
                                    $this->invalid('Eine Unterrichtsdatei konnte nicht vollständig gelesen werden.');
                                }
                                if ($bytes === '') {
                                    break;
                                }
                                $received += strlen($bytes);
                                $this->backups->ensureSpace($this->size($path) + strlen($bytes) <= $remaining);
                                hash_update($hash, $bytes);
                                yield ['data' => base64_encode($bytes)];
                            }
                        } finally {
                            fclose($stream);
                        }
                        $sha256 = hash_final($hash);
                        if ($size !== $received || ! TeachingWorkSubmissions::matchesIntegrity([
                            'sha256' => $reference['_expected_sha256'] ?? null,
                            'size' => $reference['_expected_size'] ?? null,
                        ], $received, $sha256)) {
                            $this->invalid('Eine Unterrichtsdatei ist beschädigt oder hat sich während der Sicherung geändert.');
                        }
                        $files[] = array_intersect_key($reference, array_flip(['table', 'id', 'column', 'disk'])) + [
                            'size_bytes' => $received,
                            'sha256' => $sha256,
                        ];
                        yield ['end_file' => true];
                    }
                    $payload['files'] = $files;
                    $metadata = $this->encryption->encrypt([
                        'format' => self::FORMAT,
                        'created_at' => $createdAt,
                        'payload' => $payload,
                    ], PersonalTeachingBackupEncryption::FILE);
                    if (strlen($metadata) > self::MAX_MANIFEST_BYTES) {
                        $this->invalid('Das Verzeichnis der Sicherungsdaten ist zu groß.');
                    }
                    for ($offset = 0; $offset < strlen($metadata); $offset += self::CHUNK_BYTES) {
                        yield ['manifest' => substr($metadata, $offset, self::CHUNK_BYTES)];
                    }
                } catch (Throwable $exception) {
                    $failure = $exception;
                    throw $exception;
                }
            })());
        } catch (RuntimeException $exception) {
            throw $failure ?? $exception;
        } finally {
            sodium_memzero($keyPair);
        }

        $payload['files'] = $files;

        return $this->withLocation($payload, $relative, $this->size($path), $remaining);
    }

    public function import(string $path, int $schoolId, int $ownerId, int $remaining): array
    {
        $size = $this->size($path);
        $this->backups->ensureSpace($size <= $remaining);
        $manifest = $this->inspect($path, $schoolId, $ownerId);
        $payload = $manifest['payload'];
        $relative = $this->allocate($schoolId, $ownerId);
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $this->invalid();
        }
        try {
            if (! Storage::disk('local')->put($relative, $stream, ['visibility' => 'private'])
                || Storage::disk('local')->size($relative) !== $size) {
                $this->invalid('Das Sicherungsarchiv konnte nicht vollständig gespeichert werden.');
            }
        } finally {
            fclose($stream);
        }
        $manifest['payload'] = $this->withLocation($payload, $relative, $size, $remaining);

        return $manifest;
    }

    /** @param Closure(int, resource): void $restore */
    public function restore(array $payload, Closure $restore): void
    {
        $path = $this->path($payload);
        unset($payload['archive']);
        $manifest = $this->inspect($path, $payload['school_id'], $payload['user_id'], $restore, $payload['files']);
        if ($manifest['payload'] !== $payload) {
            $this->invalid();
        }
    }

    public function path(array $payload): string
    {
        $archive = $payload['archive'] ?? [];
        $id = $archive['id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || ! is_int($payload['school_id'] ?? null) || ! is_int($payload['user_id'] ?? null)) {
            $this->invalid();
        }

        return Storage::disk('local')->path($this->relativePath($payload['school_id'], $payload['user_id'], $id));
    }

    public function deleteAfterCommit(array $payload): void
    {
        $this->path($payload);
        $relative = $this->relativePath($payload['school_id'], $payload['user_id'], $payload['archive']['id']);
        DB::afterCommit(fn () => TeachingWorkSubmissions::cleanupUncommittedFile('local', $relative));
    }

    /** @param (Closure(int, resource): void)|null $restore */
    private function inspect(string $path, int $schoolId, int $ownerId, ?Closure $restore = null, ?array $expectedFiles = null): array
    {
        $metadata = '';
        $files = [];
        $hash = hash_init('sha256');
        $size = 0;
        $temporary = null;
        $stream = null;
        $ownerVerified = false;

        try {
            foreach ($this->read($path) as $record) {
                if (! $ownerVerified) {
                    if (! is_string($record['owner'] ?? null)) {
                        $this->invalid();
                    }
                    $owner = $this->encryption->decrypt($record['owner'], PersonalTeachingBackupEncryption::FILE, requireDedicatedKey: true);
                    abort_unless($owner === ['format' => self::FORMAT, 'school_id' => $schoolId, 'user_id' => $ownerId],
                        403, 'Diese Sicherung gehört nicht zu Ihrem Benutzerkonto.');
                    $ownerVerified = true;

                    continue;
                }
                if (isset($record['manifest']) && is_string($record['manifest']) && $size === 0) {
                    if ($record['manifest'] === '' || strlen($record['manifest']) > self::CHUNK_BYTES
                        || strlen($metadata) + strlen($record['manifest']) > self::MAX_MANIFEST_BYTES) {
                        $this->invalid('Das Verzeichnis der Sicherungsdaten ist zu groß oder beschädigt.');
                    }
                    $metadata .= $record['manifest'];

                    continue;
                }
                if ($metadata !== '') {
                    $this->invalid();
                }
                if ($restore !== null && $stream === null) {
                    $temporary = new TeachingBackupTemporaryFile;
                    $stream = fopen($temporary->path, 'w+b');
                    if ($stream === false) {
                        $this->invalid('Eine Unterrichtsdatei konnte nicht wiederhergestellt werden.');
                    }
                }
                if (($record['end_file'] ?? null) === true) {
                    $file = ['size_bytes' => $size, 'sha256' => hash_final($hash)];
                    if ($expectedFiles !== null && $file !== array_intersect_key($expectedFiles[count($files)] ?? [], $file)) {
                        $this->invalid();
                    }
                    $files[] = $file;
                    if ($restore !== null) {
                        rewind($stream);
                        $restore(count($files) - 1, $stream);
                        fclose($stream);
                        $stream = $temporary = null;
                    }
                    $hash = hash_init('sha256');
                    $size = 0;

                    continue;
                }
                $bytes = is_string($record['data'] ?? null) ? base64_decode($record['data'], true) : false;
                if ($bytes === false || $bytes === '' || strlen($bytes) > self::CHUNK_BYTES) {
                    $this->invalid();
                }
                $size += strlen($bytes);
                if ($expectedFiles !== null && $size > ($expectedFiles[count($files)]['size_bytes'] ?? -1)) {
                    $this->invalid();
                }
                hash_update($hash, $bytes);
                if ($stream !== null && fwrite($stream, $bytes) !== strlen($bytes)) {
                    $this->invalid('Eine Unterrichtsdatei konnte nicht wiederhergestellt werden.');
                }
            }
            $manifest = $this->encryption->decrypt($metadata, PersonalTeachingBackupEncryption::FILE, requireDedicatedKey: true);
        } catch (DecryptException|JsonException $exception) {
            $this->invalid();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            unset($temporary);
        }

        $payload = $manifest['payload'] ?? null;
        if (! $ownerVerified || ($manifest['format'] ?? null) !== self::FORMAT || ! is_array($payload) || ($payload['version'] ?? null) !== 2
            || ($payload['school_id'] ?? null) !== $schoolId || ($payload['user_id'] ?? null) !== $ownerId
            || ! is_array($payload['files'] ?? null) || count($payload['files']) !== count($files)) {
            $this->invalid();
        }
        foreach ($files as $index => $file) {
            $descriptor = $payload['files'][$index] ?? null;
            if (! is_array($descriptor) || $file !== array_intersect_key($descriptor, $file)) {
                $this->invalid();
            }
        }

        return $manifest;
    }

    private function read(string $path): Generator
    {
        foreach ($this->encryption->archiveKeyIds() as $keyId) {
            try {
                $keyPair = $this->encryption->archiveKeyPair((string) $keyId);
            } catch (PersonalTeachingBackupKeyUnavailable) {
                continue;
            }
            try {
                $records = $this->records->read($path, $keyPair);
                try {
                    $records->rewind();
                } catch (RuntimeException) {
                    continue;
                }
                try {
                    yield from $records;
                } catch (RuntimeException) {
                    $this->invalid();
                }

                return;
            } finally {
                sodium_memzero($keyPair);
            }
        }
        $this->invalid();
    }

    private function allocate(int $schoolId, int $ownerId): string
    {
        $relative = $this->relativePath($schoolId, $ownerId, (string) Str::uuid());
        if (! Storage::disk('local')->makeDirectory(dirname($relative))) {
            $this->invalid('Der private Sicherungsordner ist nicht verfügbar.');
        }
        $this->rollback->track('local', $relative);

        return $relative;
    }

    private function relativePath(int $schoolId, int $ownerId, string $id): string
    {
        return "teaching/personal_backup_archives/{$schoolId}/{$ownerId}/{$id}.schooltool";
    }

    private function withLocation(array $payload, string $relative, int $bytes, int $remaining): array
    {
        $this->backups->ensureSpace($bytes <= $remaining);
        unset($payload['archive']);
        $payload['archive'] = ['id' => pathinfo($relative, PATHINFO_FILENAME), 'size_bytes' => $bytes];

        return $payload;
    }

    private function size(string $path): int
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false) {
            $this->invalid('Das Sicherungsarchiv ist nicht verfügbar.');
        }

        return $size;
    }

    private function invalid(string $message = 'Das Sicherungsarchiv ist unvollständig, beschädigt oder gehört zu einer anderen Installation.'): never
    {
        throw ValidationException::withMessages(['backup' => $message]);
    }
}

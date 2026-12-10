<?php

namespace App\Services;

use App\Models\TeachingBackup;
use App\Models\TeachingBackupRestoreRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class TeachingBackupLegacyMigration
{
    public function __construct(
        private readonly TeachingBackupEnvelope $envelope,
        private readonly TeachingBackupService $backups,
    ) {}

    public function status(TeachingBackup $backup): string
    {
        return match (true) {
            isset($backup->summary['legacy_migration_source']) => 'original retained',
            $this->isProtected($backup) => 'recorded as protected',
            $this->isLegacySource($backup, $backup->path) => Storage::disk($backup->disk)->exists($backup->path)
                ? 'legacy candidate' : 'legacy file missing',
            default => 'requires review',
        };
    }

    public function migrate(TeachingBackup $backup): bool
    {
        if ($this->isProtected($backup)) {
            return false;
        }
        if (($backup->summary['container_format'] ?? null) === 'encrypted'
            || ! $this->isLegacySource($backup, $backup->path)) {
            throw new RuntimeException('Unexpected legacy backup storage reference.');
        }

        $this->envelope->assertCanSeal();
        $this->assertIdle($backup);
        $source = new TeachingBackupTemporaryFile;
        $digest = $this->captureSource($backup->disk, $backup->path, $source);
        if ($this->envelope->recognizes($source->path)) {
            throw new RuntimeException('An envelope is present without stored integrity metadata.');
        }
        $sealed = $this->envelope->seal($source->path, legacy: true);
        if (! hash_equals($digest, $sealed['integrity']['sha256'])) {
            throw new RuntimeException('The legacy backup changed while being sealed.');
        }

        $path = dirname($backup->path).'/'.Str::uuid().'.'.TeachingBackupEnvelope::EXTENSION;
        $summary = array_replace($backup->summary ?? [], [
            'container_format' => 'encrypted',
            'archive_integrity' => $sealed['integrity'],
            'legacy_migration_source' => $backup->path,
        ]);
        $replacement = clone $backup;
        $replacement->fill(['path' => $path, 'summary' => $summary]);
        $disk = Storage::disk($backup->disk);
        if ($disk->exists($path)) {
            throw new RuntimeException('The replacement path already exists.');
        }
        $input = fopen($sealed['file']->path, 'rb');
        if ($input === false) {
            throw new RuntimeException('The protected backup could not be opened.');
        }

        try {
            if (! $disk->writeStream($path, $input, ['visibility' => 'private'])) {
                throw new RuntimeException('The protected backup could not be stored.');
            }
            $this->backups->assertRestorable($replacement, verifyScope: true);
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        } finally {
            fclose($input);
        }

        try {
            DB::transaction(function () use ($backup, $path, $summary, $digest): void {
                $current = TeachingBackup::query()->lockForUpdate()->findOrFail($backup->id);
                $this->assertIdle($current);
                if ($current->getRawOriginal() !== $backup->getRawOriginal()
                    || ! hash_equals($digest, $this->captureSource($current->disk, $current->path))) {
                    throw new RuntimeException('The legacy backup changed before the replacement was committed.');
                }
                if (! $current->update(['path' => $path, 'summary' => $summary])) {
                    throw new RuntimeException('The protected backup reference could not be saved.');
                }
            });
        } catch (Throwable $exception) {
            // A failed commit may have reached the server. Keep the protected copy if its state is unknown.
            try {
                if (! TeachingBackup::query()->where('disk', $backup->disk)->where('path', $path)->exists()) {
                    $disk->delete($path);
                }
            } catch (Throwable) {
            }

            throw $exception;
        }

        return true;
    }

    public function removeOriginal(TeachingBackup $backup): bool
    {
        return DB::transaction(function () use ($backup): bool {
            $current = TeachingBackup::query()->lockForUpdate()->findOrFail($backup->id);
            $source = $current->summary['legacy_migration_source'] ?? null;
            if ($source === null) {
                return false;
            }
            $this->assertIdle($current);
            if (! is_string($source) || ! $this->isLegacySource($current, $source)
                || ! $this->isProtected($current) || $current->summary['archive_integrity']['origin'] !== 'legacy'
                || TeachingBackup::query()->where('disk', $current->disk)->where('path', $source)->exists()) {
                throw new RuntimeException('Unexpected retained source reference.');
            }

            $this->backups->assertRestorable($current, verifyScope: true);
            $disk = Storage::disk($current->disk);
            if ($disk->exists($source)) {
                if (! hash_equals($current->summary['archive_integrity']['sha256'], $this->captureSource($current->disk, $source))
                    || ! $disk->delete($source)) {
                    throw new RuntimeException('The retained source could not be verified and removed.');
                }
            }
            $summary = $current->summary;
            unset($summary['legacy_migration_source']);
            if (! $current->update(['summary' => $summary])) {
                throw new RuntimeException('Retained source bookkeeping could not be saved.');
            }

            return true;
        });
    }

    private function isProtected(TeachingBackup $backup): bool
    {
        $integrity = $backup->summary['archive_integrity'] ?? [];

        return ($backup->summary['container_format'] ?? null) === 'encrypted'
            && in_array($integrity['origin'] ?? null, ['schooltool', 'legacy'], true)
            && is_string($integrity['sha256'] ?? null)
            && preg_match('/\A[a-f0-9]{64}\z/', $integrity['sha256']) === 1
            && is_string($integrity['key_id'] ?? null)
            && is_string($integrity['signing_key_id'] ?? null);
    }

    private function isLegacySource(TeachingBackup $backup, string $path): bool
    {
        $directory = "teaching-backups/{$backup->school_id}/{$backup->schoolyear_id}/";

        return $backup->disk === 'local' && str_starts_with($path, $directory)
            && preg_match('/\A[a-z0-9][a-z0-9._ -]*\.(zip|json)\z/i', substr($path, strlen($directory))) === 1;
    }

    private function assertIdle(TeachingBackup $backup): void
    {
        if (TeachingBackupRestoreRun::query()->whereIn('status', TeachingBackupService::ACTIVE_RESTORE_STATUSES)
            ->where(fn ($query) => $query->where('teaching_backup_id', $backup->id)->orWhere('pre_restore_backup_id', $backup->id))
            ->exists()) {
            throw new RuntimeException('A restore is still using the backup.');
        }
    }

    private function captureSource(string $disk, string $path, ?TeachingBackupTemporaryFile $copy = null): string
    {
        $input = Storage::disk($disk)->readStream($path);
        if (! is_resource($input)) {
            throw new RuntimeException('The legacy backup could not be read.');
        }

        try {
            $output = $copy === null ? null : fopen($copy->path, 'wb');
            if ($output === false) {
                throw new RuntimeException('The legacy backup could not be staged.');
            }
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new RuntimeException('The legacy backup could not be read.');
                }
                $size += strlen($chunk);
                if ($size > TeachingBackupEnvelope::MAX_PLAINTEXT_BYTES
                    || ($output !== null && fwrite($output, $chunk) !== strlen($chunk))) {
                    throw new RuntimeException('The legacy backup exceeded the staging limit or could not be copied.');
                }
                hash_update($hash, $chunk);
            }

            return hash_final($hash);
        } finally {
            fclose($input);
            if (is_resource($output ?? null)) {
                fclose($output);
            }
        }
    }
}

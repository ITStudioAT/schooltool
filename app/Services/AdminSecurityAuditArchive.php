<?php

namespace App\Services;

use App\Models\AdminUserChangeAudit;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AdminSecurityAuditArchive
{
    private const MAX_ARCHIVE_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly AdminSecurityAuditArchiveEncryption $encryption) {}

    /** @return array{exported: int, pruned: int, available: bool} */
    public function maintain(): array
    {
        $result = ['exported' => 0, 'pruned' => 0, 'available' => false];
        if (! Schema::hasColumn('admin_user_change_audits', 'archived_at')) {
            return $result;
        }

        $databaseDays = (int) config('admin-security-audit.database_days');
        $archiveDays = (int) config('admin-security-audit.archive_days');
        $local = app()->environment(['local', 'testing']);
        $bucket = config('filesystems.disks.admin_security_audit_s3.bucket');
        if ($databaseDays < 1 || $archiveDays < $databaseDays || $archiveDays > 3650 || (! $local && blank($bucket))) {
            Log::channel('security')->warning('Administrative audit archive unavailable.');

            return $result;
        }

        try {
            $this->encryption->assertCanEncrypt();
        } catch (Throwable) {
            Log::channel('security')->warning('Administrative audit archive encryption is unavailable.');

            return $result;
        }

        $result['available'] = true;
        $verified = [];
        $records = AdminUserChangeAudit::query()->whereNull('archived_at')->orderBy('id')->limit(100)->get();
        foreach ($records as $record) {
            try {
                $original = $this->originalPayload($record);
                $fingerprint = hash('sha256', $this->encode($original));
                $name = "events/{$fingerprint}.enc";
                $payload = array_replace($original, [
                    'before' => $record->before, 'after' => $record->after, 'record_fingerprint' => $fingerprint,
                ]);
                $ciphertext = $this->encryption->encrypt($this->encode($payload));
                if ($local) {
                    $this->appendLocal($name, $ciphertext);
                } else {
                    $this->appendLockedObject($bucket, $name, $ciphertext, $archiveDays);
                }
                if ($this->recover($name) !== $payload) {
                    throw new RuntimeException('The archived audit record differs from the original.');
                }
                $verified[$name] = true;
                $result['exported'] += AdminUserChangeAudit::query()->whereKey($record->id)
                    ->whereNull('archived_at')->update(['archived_at' => now()]);
            } catch (Throwable) {
                // Preserve both pending and previously archived SQL evidence while the sink is unhealthy.
                Log::channel('security')->warning('Administrative audit archive delivery failed.');
                $result['available'] = false;

                return $result;
            }
        }

        $expired = AdminUserChangeAudit::query()
            ->whereNotNull('archived_at')->where('created_at', '<', now()->subDays($databaseDays))
            ->orderBy('id')->limit(100)->get();
        foreach ($expired as $record) {
            try {
                $name = 'events/'.hash('sha256', $this->encode($this->originalPayload($record))).'.enc';
                if (! isset($verified[$name])) {
                    $this->recover($name);
                }
                $result['pruned'] += (int) $record->delete();
            } catch (Throwable) {
                Log::channel('security')->warning('Administrative audit archive retention verification failed.');
                $result['available'] = false;

                return $result;
            }
        }

        if ($local) {
            $this->pruneLocalArchive($archiveDays);
        }

        return $result;
    }

    /**
     * Recover a single authenticated audit record. Never include the recovered snapshots in logs.
     *
     * @return array<string, mixed>
     */
    public function recover(string $name): array
    {
        if (! preg_match('/\Aevents\/([a-f0-9]{64})\.enc\z/', $name, $matches)) {
            throw new RuntimeException('Invalid audit archive object ID.');
        }

        $disk = app()->environment(['local', 'testing']) ? 'admin_security_audit' : 'admin_security_audit_s3';
        $stream = Storage::disk($disk)->readStream($name);
        if (! is_resource($stream)) {
            throw new RuntimeException('The audit archive object is unavailable.');
        }
        try {
            $ciphertext = stream_get_contents($stream, self::MAX_ARCHIVE_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($ciphertext === false || strlen($ciphertext) > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('The audit archive object could not be read within the permitted size.');
        }

        if ($this->encryption->recognizes($ciphertext)) {
            $payload = json_decode($this->encryption->decrypt($ciphertext), true, 512, JSON_THROW_ON_ERROR);
        } else {
            // Version zero used the application key for both the outer record and its snapshots.
            $original = Crypt::decryptString($ciphertext);
            $payload = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
            foreach (['before', 'after'] as $field) {
                if (isset($payload[$field])) {
                    $payload[$field] = json_decode(Crypt::decryptString($payload[$field]), true, 512, JSON_THROW_ON_ERROR);
                }
            }
            $payload['record_fingerprint'] = hash('sha256', $original);
        }

        $fingerprint = $payload['record_fingerprint'] ?? null;
        if (! is_string($fingerprint) || ! hash_equals($matches[1], $fingerprint)) {
            throw new RuntimeException('The audit archive object does not match its stored ID.');
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function originalPayload(AdminUserChangeAudit $record): array
    {
        return [
            'id' => $record->id, 'event' => $record->event, 'school_id' => $record->school_id,
            'actor_id' => $record->actor_id, 'target_id' => $record->target_id,
            'created_at' => $record->created_at->toISOString(),
            'before' => $record->getRawOriginal('before'), 'after' => $record->getRawOriginal('after'),
        ];
    }

    private function encode(#[\SensitiveParameter] array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }

    private function appendLocal(string $name, string $ciphertext): void
    {
        $path = Storage::disk('admin_security_audit')->path($name);
        File::ensureDirectoryExists(dirname($path), 0700, true);
        $temporary = tempnam(dirname($path), '.audit-');
        if ($temporary === false) {
            throw new RuntimeException('Could not stage an audit record.');
        }
        try {
            if (file_put_contents($temporary, $ciphertext, LOCK_EX) !== strlen($ciphertext)) {
                throw new RuntimeException('Could not write an audit record.');
            }
            if (! @link($temporary, $path) && (is_link($path) || ! is_file($path))) {
                throw new RuntimeException('Could not append an audit record.');
            }
        } finally {
            unlink($temporary);
        }
    }

    private function appendLockedObject(string $bucket, string $name, string $ciphertext, int $days): void
    {
        $client = Storage::disk('admin_security_audit_s3')->getClient();
        try {
            $client->putObject([
                'Bucket' => $bucket, 'Key' => $name, 'Body' => $ciphertext,
                'IfNoneMatch' => '*', 'ChecksumAlgorithm' => 'SHA256',
                'ObjectLockMode' => 'COMPLIANCE', 'ObjectLockRetainUntilDate' => now()->addDays($days)->toDateTimeImmutable(),
                'ContentType' => 'application/octet-stream',
            ]);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() !== 412) {
                throw $exception;
            }
            $retention = $client->getObjectRetention(['Bucket' => $bucket, 'Key' => $name])['Retention'];
            if (($retention['Mode'] ?? null) !== 'COMPLIANCE'
                || ! isset($retention['RetainUntilDate']) || now()->gte($retention['RetainUntilDate'])) {
                throw new RuntimeException('An existing audit object is not retention locked.');
            }
        }
    }

    private function pruneLocalArchive(int $days): void
    {
        $directory = Storage::disk('admin_security_audit')->path('events');
        if (! is_dir($directory)) {
            return;
        }
        $cutoff = now()->subDays($days)->timestamp;
        foreach (new \FilesystemIterator($directory) as $entry) {
            if (! $entry->isLink() && $entry->isFile() && $entry->getMTime() < $cutoff
                && preg_match('/\A[a-f0-9]{64}\.enc\z/', $entry->getFilename())) {
                unlink($entry->getPathname());
            }
        }
    }
}

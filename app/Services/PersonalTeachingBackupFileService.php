<?php

namespace App\Services;

use App\Exceptions\PersonalTeachingBackupKeyUnavailable;
use App\Models\PersonalTeachingBackup;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use SensitiveParameter;

class PersonalTeachingBackupFileService
{
    public function __construct(
        private readonly PersonalTeachingBackupEncryption $encryption,
        private readonly PersonalTeachingBackupStorage $backups,
    ) {}

    public function contents(PersonalTeachingBackup $backup): string
    {
        return $this->encryption->encrypt([
            'format' => 'personal-teaching-backup',
            'created_at' => $backup->created_at->toISOString(),
            'payload' => $backup->payload,
            'summary' => $backup->summary,
        ], PersonalTeachingBackupEncryption::FILE);
    }

    public function filename(PersonalTeachingBackup $backup): string
    {
        return "unterricht-sicherung-{$backup->id}.schooltool";
    }

    public function import(User $user, string $contents): PersonalTeachingBackup
    {
        return $this->backups->create($user, fn (User $owner): PersonalTeachingBackup => $this->prepareImport($owner, $contents));
    }

    public function verifyPortableFile(int $schoolId, int $userId, #[SensitiveParameter] string $contents): void
    {
        $envelope = $this->encryption->decrypt($contents, PersonalTeachingBackupEncryption::FILE, requireDedicatedKey: true);
        $this->validatePortableEnvelope($envelope, $schoolId, $userId);
    }

    public function rekeyLegacyPortableFile(
        int $schoolId,
        int $userId,
        #[SensitiveParameter] string $contents,
        #[SensitiveParameter] ?string $historicalKey = null,
    ): string {
        if (str_starts_with($contents, PersonalTeachingBackupEncryption::PREFIX)) {
            throw new RuntimeException('This file already uses the portable backup format.');
        }

        $decodedKey = null;
        try {
            if ($historicalKey === null) {
                $envelope = $this->encryption->decrypt($contents, PersonalTeachingBackupEncryption::FILE);
            } else {
                $decodedKey = str_starts_with($historicalKey, 'base64:') ? base64_decode(substr($historicalKey, 7), true) : $historicalKey;
                $cipher = config('app.cipher');
                if (! is_string($decodedKey) || ! Encrypter::supported($decodedKey, $cipher)) {
                    throw new DecryptException('Invalid historical application key.');
                }
                $envelope = json_decode((new Encrypter($decodedKey, $cipher))->decryptString($contents), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($envelope)) {
                    throw new DecryptException('Invalid legacy personal backup file.');
                }
            }

            $this->validatePortableEnvelope($envelope, $schoolId, $userId);
            $replacement = $this->encryption->encrypt($envelope, PersonalTeachingBackupEncryption::FILE, $decodedKey);
            if ($this->encryption->decrypt($replacement, PersonalTeachingBackupEncryption::FILE, requireDedicatedKey: true) !== $envelope) {
                throw new RuntimeException('Verification of the independently encrypted replacement failed.');
            }

            return $replacement;
        } finally {
            if (is_string($decodedKey)) {
                sodium_memzero($decodedKey);
            }
        }
    }

    private function prepareImport(User $user, string $contents): PersonalTeachingBackup
    {
        if (! str_starts_with($contents, PersonalTeachingBackupEncryption::PREFIX)) {
            throw ValidationException::withMessages(['backup' => 'Ältere Dateien müssen vor dem Import lokal mit einem separaten Backupschlüssel neu verschlüsselt werden.']);
        }
        try {
            $envelope = $this->encryption->decrypt($contents, PersonalTeachingBackupEncryption::FILE, requireDedicatedKey: true);
        } catch (DecryptException|JsonException|PersonalTeachingBackupKeyUnavailable) {
            throw ValidationException::withMessages(['backup' => 'Die Sicherungsdatei ist beschädigt oder stammt nicht von dieser Schooltool-Installation.']);
        }
        $createdAt = $this->validatePortableEnvelope($envelope, (int) $user->school_id, (int) $user->id);

        $backup = new PersonalTeachingBackup([
            'payload' => $envelope['payload'],
            'summary' => $envelope['summary'] ?? [],
            'mail_status' => 'imported',
            'mail_message' => 'Sicherungsdatei importiert.',
        ]);
        $backup->created_at = $createdAt->setTimezone(new DateTimeZone(config('app.timezone')));

        return $backup;
    }

    private function validatePortableEnvelope(#[SensitiveParameter] array $envelope, int $schoolId, int $userId): DateTimeImmutable
    {
        $payload = $envelope['payload'] ?? null;
        if (! is_array($payload) || ($envelope['format'] ?? null) !== 'personal-teaching-backup'
            || ! is_string($envelope['created_at'] ?? null) || ($payload['version'] ?? null) !== 1
            || ! is_array($payload['tables'] ?? null) || ! is_array($payload['settings'] ?? null) || ! is_array($payload['files'] ?? null)
            || ! is_array($envelope['summary'] ?? [])) {
            throw ValidationException::withMessages(['backup' => 'Das Format dieser Sicherungsdatei wird nicht unterstützt.']);
        }

        abort_unless(($payload['user_id'] ?? null) === $userId && ($payload['school_id'] ?? null) === $schoolId,
            403, 'Diese Sicherung gehört nicht zu Ihrem Benutzerkonto.');

        $timestamp = $envelope['created_at'];
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $timestamp) !== 1) {
            throw ValidationException::withMessages(['backup' => 'Der Zeitstempel der Sicherungsdatei ist ungültig.']);
        }
        $format = str_contains($timestamp, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
        $createdAt = DateTimeImmutable::createFromFormat($format, $timestamp);
        if ($createdAt === false || DateTimeImmutable::getLastErrors() !== false) {
            throw ValidationException::withMessages(['backup' => 'Der Zeitstempel der Sicherungsdatei ist ungültig.']);
        }

        return $createdAt;
    }
}

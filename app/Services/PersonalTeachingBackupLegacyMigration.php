<?php

namespace App\Services;

use App\Models\PersonalTeachingBackup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;

final class PersonalTeachingBackupLegacyMigration
{
    public function __construct(private readonly PersonalTeachingBackupEncryption $encryption) {}

    public function inspect(int $schoolId, int $backupId): string
    {
        $backup = $this->backup($schoolId, $backupId);
        $this->authenticatedPayload($backup);

        return $this->isDedicated($backup) ? 'protected' : 'legacy-readable';
    }

    public function verifyIndependentOfApplicationKey(int $schoolId, int $backupId): bool
    {
        $backup = $this->backup($schoolId, $backupId);
        if (! $this->isDedicated($backup)) {
            return false;
        }

        $this->authenticatedPayload($backup, requireDedicatedKey: true);

        return true;
    }

    public function migrate(int $schoolId, int $backupId): string
    {
        return DB::transaction(function () use ($schoolId, $backupId): string {
            $ownerId = PersonalTeachingBackup::query()->where('school_id', $schoolId)
                ->whereKey($backupId)->value('user_id');
            User::query()->lockForUpdate()->findOrFail($ownerId, ['id']);
            $backup = $this->backup($schoolId, $backupId, lock: true);
            if ((int) $backup->user_id !== (int) $ownerId) {
                throw new RuntimeException('The backup owner changed before the replacement was written.');
            }
            $payload = $this->authenticatedPayload($backup);
            if ($this->isDedicated($backup)) {
                return 'protected';
            }

            $ciphertext = $this->encryption->encrypt($payload, PersonalTeachingBackupEncryption::PAYLOAD);
            $updated = PersonalTeachingBackup::query()->where('school_id', $schoolId)->whereKey($backupId)
                ->toBase()->update(['payload' => $ciphertext]);
            $stored = $this->backup($schoolId, $backupId, lock: true);
            if ($updated !== 1 || ! hash_equals($ciphertext, (string) $stored->getRawOriginal('payload'))
                || $payload !== $this->authenticatedPayload($stored)) {
                throw new RuntimeException('The verified replacement could not be read from the database.');
            }

            return 'migrated';
        });
    }

    private function backup(int $schoolId, int $backupId, bool $lock = false): PersonalTeachingBackup
    {
        return PersonalTeachingBackup::query()->where('school_id', $schoolId)->useWritePdo()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->findOrFail($backupId, ['id', 'school_id', 'user_id', 'payload']);
    }

    private function isDedicated(PersonalTeachingBackup $backup): bool
    {
        return str_starts_with((string) $backup->getRawOriginal('payload'), PersonalTeachingBackupEncryption::PREFIX);
    }

    private function authenticatedPayload(#[SensitiveParameter] PersonalTeachingBackup $backup, bool $requireDedicatedKey = false): array
    {
        $payload = $this->encryption->decrypt($backup->getRawOriginal('payload'), PersonalTeachingBackupEncryption::PAYLOAD, $requireDedicatedKey);
        if (($payload['version'] ?? null) !== 1 || ($payload['school_id'] ?? null) !== (int) $backup->school_id
            || ($payload['user_id'] ?? null) !== (int) $backup->user_id || ! is_array($payload['tables'] ?? null)
            || ! is_array($payload['settings'] ?? null) || ! is_array($payload['files'] ?? null)) {
            throw new RuntimeException('The authenticated backup does not match the stored account and school.');
        }

        return $payload;
    }
}

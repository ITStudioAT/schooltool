<?php

namespace App\Services;

use App\Models\PersonalTeachingBackup;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

final class PersonalTeachingBackupStorage
{
    /** @param Closure(User): PersonalTeachingBackup $prepare */
    public function create(User $owner, Closure $prepare): PersonalTeachingBackup
    {
        return DB::transaction(function () use ($owner, $prepare): PersonalTeachingBackup {
            $owner = User::query()->where('school_id', $owner->school_id)->lockForUpdate()->findOrFail($owner->id);
            abort_if($owner->isExplicitlyInactive(), 403);
            $backups = PersonalTeachingBackup::query()->where('user_id', $owner->id)->useWritePdo()->toBase();
            $limits = $this->limits();
            $this->ensureSpace($backups->count() < $limits['count']);

            $length = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH(CAST(payload AS BLOB))' : 'OCTET_LENGTH(payload)';
            $remaining = $limits['bytes'] - (int) $backups->sum(DB::raw($length));
            $this->ensureSpace($remaining > 0);

            $backup = $prepare($owner);
            $this->ensureSpace(strlen($backup->getAttributes()['payload']) <= $remaining);
            $backup->forceFill(['user_id' => $owner->id, 'school_id' => $owner->school_id])->save();

            return $backup;
        });
    }

    /** @return array{count: int, bytes: int} */
    public function limits(): array
    {
        return [
            'count' => max(1, (int) config('personal_teaching_backups.max_count', 20)),
            'bytes' => max(1, (int) config('personal_teaching_backups.max_bytes', 256 * 1024 * 1024)),
        ];
    }

    private function ensureSpace(bool $available): void
    {
        abort_unless($available, 409, 'Das Speicherlimit für persönliche Sicherungen ist erreicht. Vorhandene Sicherungen bleiben verfügbar.');
    }
}

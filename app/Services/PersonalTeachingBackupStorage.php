<?php

namespace App\Services;

use App\Models\PersonalTeachingBackup;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PersonalTeachingBackupStorage
{
    public function __construct(private readonly TeachingFileRollback $rollback) {}

    /** @param Closure(User, int): PersonalTeachingBackup $prepare */
    public function create(User $owner, Closure $prepare): PersonalTeachingBackup
    {
        return $this->rollback->transaction(function () use ($owner, $prepare): PersonalTeachingBackup {
            $owner = User::query()->where('school_id', $owner->school_id)->lockForUpdate()->findOrFail($owner->id);
            abort_if($owner->isExplicitlyInactive(), 403);
            $backups = PersonalTeachingBackup::query()->where('user_id', $owner->id)->useWritePdo()->toBase();
            $limits = $this->limits();
            $this->ensureSpace($backups->count() < $limits['count']);

            $length = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH(CAST(payload AS BLOB))' : 'OCTET_LENGTH(payload)';
            $archiveBytes = $backups->pluck('summary')->sum(fn (string $summary): int => (int) (json_decode($summary, true, flags: JSON_THROW_ON_ERROR)['archive_bytes'] ?? 0));
            $remaining = $limits['bytes'] - (int) $backups->sum(DB::raw($length)) - $archiveBytes;
            $this->ensureSpace($remaining > 0);

            $backup = $prepare($owner, $remaining);
            $this->ensureSpace(strlen($backup->getAttributes()['payload']) + (int) ($backup->summary['archive_bytes'] ?? 0) <= $remaining);
            $backup->forceFill(['user_id' => $owner->id, 'school_id' => $owner->school_id])->save();

            return $backup;
        });
    }

    /** @return array{count: int, bytes: int} */
    public function limits(): array
    {
        return [
            'count' => max(1, (int) config('personal_teaching_backups.max_count', 20)),
            'bytes' => max(1, (int) config('personal_teaching_backups.max_bytes')),
        ];
    }

    public function ensureSpace(bool $available): void
    {
        if (! $available) {
            throw new ConflictHttpException('Das Speicherlimit für persönliche Sicherungen ist erreicht. Vorhandene Sicherungen bleiben verfügbar.');
        }
    }
}

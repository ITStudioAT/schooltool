<?php

namespace App\Jobs\Teaching;

use App\Models\TeachingBackup;
use App\Models\TeachingBackupRestoreRun;
use App\Models\User;
use App\Policies\TeachingBackupPolicy;
use App\Services\TeachingBackupService;
use App\Support\TeachingBackupRestoreSelection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class RestoreTeachingBackupJob implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT_SECONDS = 600;

    public int $tries = 2;

    public int $timeout = self::TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $restoreRunId,
        public int $schoolId,
        public int $schoolyearId,
    ) {
        $this->onQueue('maintenance');
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('teaching-backup-restore:'.$this->schoolId.':'.$this->schoolyearId))
                ->shared()
                ->releaseAfter(60)
                ->expireAfter(3600),
        ];
    }

    public function handle(TeachingBackupService $service): void
    {
        DB::transaction(function () use ($service): void {
            $this->handleLocked($service);
        });
    }

    private function handleLocked(TeachingBackupService $service): void
    {
        $run = $this->restoreRunForUpdate();

        if (! $run || ! in_array($run->status, ['pending', 'running'], true)) {
            return;
        }

        $run->update([
            'status' => 'running',
            'progress_current' => 1,
            'progress_total' => $run->type === TeachingBackupService::PORTAL_RECOVERY ? 1 : 3,
            'message' => 'Wiederherstellung wird geprüft.',
        ]);

        $backup = TeachingBackup::query()->lockForUpdate()->find($run->teaching_backup_id);
        $user = User::query()->lockForUpdate()->find($run->user_id);

        if (! $backup || ! $user) {
            $this->markFailed($run, 'Wiederherstellung fehlgeschlagen.', 'missing_restore_context');

            return;
        }

        $this->lockUserRoles($user);
        // A persistent worker can retain a previous job's cached role permissions.
        app(PermissionRegistrar::class)->clearPermissionsCollection();

        if ($user->isExplicitlyInactive() || ! app(TeachingBackupPolicy::class)->mayRestore($user)) {
            $this->markFailed($run, 'Keine Berechtigung für die Wiederherstellung.', 'forbidden');

            return;
        }

        if (! $this->restoreScopeMatches($run, $backup, $user)) {
            $this->markFailed($run, 'Keine Berechtigung für die Wiederherstellung.', 'restore_scope_mismatch');

            return;
        }

        try {
            $legacyArchiveDigest = $run->selection[TeachingBackupRestoreSelection::LEGACY_DIGEST] ?? null;
            if ($run->type === TeachingBackupService::PORTAL_RECOVERY) {
                $counts = $service->recoverMissingPortalSubmissions($backup, $user, $legacyArchiveDigest);
                $failed = $counts['failed'] > 0;
                $message = sprintf('%d OVH-Abgaben ergänzt, %d vorhanden, %d übersprungen.', $counts['recovered'], $counts['present'], $counts['skipped']);
                $run->update([
                    'status' => $failed ? 'failed' : 'completed',
                    'progress_current' => $failed ? 0 : 1,
                    'result' => ['portal_recovery' => $counts, 'failed' => $failed],
                    'finished_at' => now(),
                    'message' => $failed ? 'Wiederherstellung wegen eines Speicherfehlers angehalten. '.$message : $message,
                ]);

                return;
            }

            $legacyReference = $run->selection[TeachingBackupRestoreSelection::LEGACY_REFERENCE] ?? null;
            $service->assertAuthorizedRestoreSource($backup, $legacyArchiveDigest, $legacyReference);
            $preRestoreBackup = $service->createForRestoreRun($run, $user);
            $service->pruneBackupRetention((int) $run->school_id, (int) $run->schoolyear_id);
            $run->update([
                'pre_restore_backup_id' => $preRestoreBackup->id,
                'progress_current' => 2,
                'message' => 'Sicherheitskopie vor Wiederherstellung erstellt.',
            ]);

            $result = $service->restoreFull($backup, $user, $legacyArchiveDigest, $legacyReference);
        } catch (ValidationException $exception) {
            $this->markFailed($run, $exception->getMessage(), 'invalid_backup');

            return;
        } catch (JsonException) {
            $this->markFailed($run, 'Datensicherung kann nicht gelesen werden', 'invalid_backup');

            return;
        }

        $result['pre_restore_backup_id'] = $preRestoreBackup->id;

        $run->update([
            'status' => 'completed',
            'progress_current' => 3,
            'result' => $result,
            'finished_at' => now(),
            'message' => 'Wiederherstellung abgeschlossen.',
        ]);
    }

    private function restoreScopeMatches(TeachingBackupRestoreRun $run, TeachingBackup $backup, User $user): bool
    {
        return (int) $backup->school_id === (int) $run->school_id
            && (int) $backup->schoolyear_id === (int) $run->schoolyear_id
            && (int) $user->school_id === (int) $run->school_id
            && (int) $user->schoolyear_id === (int) $run->schoolyear_id;
    }

    private function lockUserRoles(User $user): void
    {
        DB::table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->getKey())
            ->lockForUpdate()
            ->get(['role_id']);

        $user->load('roles');
    }

    public function failed(?Throwable $exception): void
    {
        $run = $this->restoreRun();

        if (! $run || ! in_array($run->status, ['pending', 'running'], true)) {
            return;
        }

        $this->markFailed($run, 'Wiederherstellung fehlgeschlagen.', 'unexpected_error');
    }

    private function restoreRun(): ?TeachingBackupRestoreRun
    {
        return TeachingBackupRestoreRun::query()
            ->with(['backup', 'user'])
            ->where('id', $this->restoreRunId)
            ->where('school_id', $this->schoolId)
            ->where('schoolyear_id', $this->schoolyearId)
            ->first();
    }

    private function restoreRunForUpdate(): ?TeachingBackupRestoreRun
    {
        return TeachingBackupRestoreRun::query()
            ->where('id', $this->restoreRunId)
            ->where('school_id', $this->schoolId)
            ->where('schoolyear_id', $this->schoolyearId)
            ->lockForUpdate()
            ->first();
    }

    private function markFailed(TeachingBackupRestoreRun $run, string $message, string $reason): void
    {
        $run->update([
            'status' => 'failed',
            'finished_at' => now(),
            'result' => [
                'failed' => true,
                'reason' => $reason,
                'message' => $message,
            ],
            'message' => $message,
        ]);
    }
}

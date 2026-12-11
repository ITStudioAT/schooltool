<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Exceptions\TeachingBackupKeyUnavailable;
use App\Http\Controllers\Controller;
use App\Jobs\Teaching\RestoreTeachingBackupJob;
use App\Models\Schoolyear;
use App\Models\TeachingBackup;
use App\Models\TeachingBackupRestoreRun;
use App\Models\User;
use App\Policies\TeachingBackupPolicy;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeachingBackupEnvelope;
use App\Services\TeachingBackupService;
use App\Services\TeachingBackupTemporaryFile;
use App\Support\TeachingBackupRestoreSelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TeachingBackupController extends Controller
{
    private const KEY_UNAVAILABLE = 'Der Schlüssel für die Datensicherung ist auf diesem System nicht verfügbar.';

    public function index(TeachingBackupPolicy $policy): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $backups = TeachingBackup::query()
            ->with('schoolyear:id,name')
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $authUser->schoolyear_id)
            ->latest()
            ->get()
            ->map(fn (TeachingBackup $backup): array => $this->backupPayload($backup))
            ->all();

        return response()->json([
            'data' => $backups,
            'meta' => [
                'can_delete' => $policy->mayDelete($authUser),
                'can_restore' => $policy->mayRestore($authUser),
                'can_import_legacy' => $authUser->hasAnyRole(['admin', 'super_admin']),
            ],
        ]);
    }

    public function store(TeachingBackupService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        try {
            $backup = $service->createForUser($authUser);
        } catch (TeachingBackupKeyUnavailable) {
            abort(503, self::KEY_UNAVAILABLE);
        }
        $service->pruneBackupRetention((int) $authUser->school_id, (int) $authUser->schoolyear_id);

        return response()->json([
            'data' => $this->backupPayload($backup),
        ], 201);
    }

    public function restoreRuns(TeachingBackupService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $service->recoverStaleRestoreRuns((int) $authUser->school_id, (int) $authUser->schoolyear_id);

        $runs = TeachingBackupRestoreRun::query()
            ->with([
                'backup:id,filename,created_at',
                'preRestoreBackup:id,school_id,schoolyear_id,user_id,disk,path,filename,summary,created_at',
                'preRestoreBackup.schoolyear:id,name',
                'user:id,first_name,last_name,email',
            ])
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $authUser->schoolyear_id)
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (TeachingBackupRestoreRun $run): array => $this->restoreRunPayload($run))
            ->all();

        return response()->json([
            'data' => $runs,
            'meta' => [
                'queue_health' => $service->restoreQueueHealth((int) $authUser->school_id, (int) $authUser->schoolyear_id),
            ],
        ]);
    }

    public function import(Request $request, TeachingBackupService $service, TeachingBackupEnvelope $envelope, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'backup' => ['required', 'file', 'max:51200'],
        ]);

        $file = $validated['backup'];
        $sourcePath = $file->getRealPath();

        if (! is_string($sourcePath)) {
            abort(422, 'Datensicherung kann nicht gelesen werden');
        }

        if (! $envelope->recognizes($sourcePath)) {
            abort_unless($authUser->hasAnyRole(['admin', 'super_admin']) && $authUser->school_id && $authUser->schoolyear_id, 403);
            $digest = hash_file('sha256', $sourcePath);
            abort_if($digest === false, 422, 'Datensicherung kann nicht gelesen werden');
            $profileSecurity->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TEACHING_BACKUP_LEGACY_IMPORT,
                consume: true, context: ['archive_sha256' => $digest]);
        }

        try {
            $result = $service->importForUser($authUser, $sourcePath, $file->getClientOriginalName());
        } catch (TeachingBackupKeyUnavailable) {
            abort(503, self::KEY_UNAVAILABLE);
        } catch (JsonException) {
            abort(422, 'Datensicherung kann nicht gelesen werden');
        }

        $service->pruneBackupRetention((int) $authUser->school_id, (int) $authUser->schoolyear_id);

        return response()->json([
            'data' => $this->backupPayload($result['backup']),
            'meta' => [
                'imported' => $result['imported'],
                'duplicate' => $result['duplicate'],
                'message' => $result['duplicate']
                    ? 'Diese Backup-Datei ist bereits vorhanden. Der vorhandene Eintrag wurde verwendet.'
                    : 'Backup-Datei wurde importiert.',
            ],
        ], $result['imported'] ? 201 : 200);
    }

    public function download(Request $request, TeachingBackup $backup, ProfileSecurityConfirmation $profileSecurity, TeachingBackupEnvelope $envelope): StreamedResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::forUser($authUser)->authorize('download', $backup);
        $profileSecurity->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT, $backup->id, consume: true);

        try {
            $disk = Storage::disk($backup->disk);
            $exists = $disk->exists($backup->path);
        } catch (Throwable $exception) {
            report($exception);

            abort(404, 'Datensicherung nicht gefunden');
        }

        if (! $exists) {
            abort(404, 'Datensicherung nicht gefunden');
        }

        $filename = $this->downloadFilename($backup);
        $contentType = match ($backup->summary['container_format'] ?? null) {
            'encrypted' => 'application/octet-stream',
            'zip' => 'application/zip',
            default => 'application/json',
        };

        $size = $disk->size($backup->path);
        $stream = $disk->readStream($backup->path);

        if (! is_resource($stream)) {
            abort(404, 'Datensicherung nicht gefunden');
        }

        $snapshot = null;
        if ($contentType === 'application/octet-stream') {
            try {
                $snapshot = $this->copyAndVerifyForDownload($stream, $size, $backup, $envelope);
            } catch (TeachingBackupKeyUnavailable) {
                abort(503, self::KEY_UNAVAILABLE);
            } catch (JsonException) {
                abort(422, 'Die Integrität der Datensicherung konnte nicht bestätigt werden.');
            } finally {
                fclose($stream);
            }
            $stream = fopen($snapshot->path, 'rb');
            abort_unless(is_resource($stream), 503, 'Die Datensicherung konnte nicht geöffnet werden.');
        }

        return response()->streamDownload(static function () use ($stream, $snapshot): void {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 8192);

                    if ($chunk === false) {
                        throw new RuntimeException('Die Datensicherung konnte nicht vollständig gelesen werden.');
                    }

                    echo $chunk;
                }
            } finally {
                fclose($stream);
                unset($snapshot);
            }
        }, $filename, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => $contentType,
            'Content-Length' => $size,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param resource $input */
    private function copyAndVerifyForDownload($input, int $size, TeachingBackup $backup, TeachingBackupEnvelope $envelope): TeachingBackupTemporaryFile
    {
        if ($size > TeachingBackupEnvelope::MAX_ENVELOPE_BYTES) {
            throw new JsonException('Backup exceeds the verified container limit.');
        }
        $snapshot = new TeachingBackupTemporaryFile;
        $output = fopen($snapshot->path, 'wb');
        if ($output === false) {
            throw new JsonException('Backup snapshot is unavailable.');
        }
        try {
            $copied = stream_copy_to_stream($input, $output, $size + 1);
        } finally {
            fclose($output);
        }
        if ($copied !== $size) {
            throw new JsonException('Backup snapshot has a different size.');
        }
        $envelope->assertStoredIntegrity($snapshot->path, $backup->summary['archive_integrity'] ?? []);

        return $snapshot;
    }

    public function destroy(Request $request, TeachingBackup $backup, TeachingBackupService $service, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        Gate::authorize('delete', $backup);
        $profileSecurity->assertConfirmed($request, $request->user(), ProfileSecurityConfirmation::TEACHING_BACKUP_DELETE, (int) $backup->id, consume: true);

        try {
            $deleted = $service->deleteWhenIdle($backup);
        } catch (RuntimeException) {
            abort(503, 'Die Sicherungsdatei konnte nicht entfernt werden.');
        }
        abort_if(! $deleted && data_get($backup->fresh(), 'summary.legacy_migration_source') !== null, 409,
            'Die Datensicherung kann nach der geprüften Bereinigung der Altdatei entfernt werden.');
        abort_unless($deleted, 409, 'Die Datensicherung wird gerade für eine Wiederherstellung benötigt.');

        return response()->json([
            'data' => [
                'id' => (int) $backup->id,
                'deleted' => true,
            ],
        ]);
    }

    public function preview(TeachingBackup $backup, TeachingBackupService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if ($backup->school_id !== $authUser->school_id || $backup->schoolyear_id !== $authUser->schoolyear_id) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! Storage::disk($backup->disk)->exists($backup->path)) {
            abort(404, 'Datensicherung nicht gefunden');
        }

        try {
            $preview = $service->preview($backup);
        } catch (TeachingBackupKeyUnavailable) {
            abort(503, self::KEY_UNAVAILABLE);
        } catch (JsonException) {
            abort(422, 'Datensicherung kann nicht gelesen werden');
        }

        return response()->json([
            'data' => $preview,
        ]);
    }

    public function restore(Request $request, TeachingBackup $backup, TeachingBackupService $service, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        Gate::authorize('restore', $backup);
        $authUser = $request->user();
        $selection = TeachingBackupRestoreSelection::validated($request);
        $profileSecurity->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TEACHING_BACKUP_PARTIAL_RESTORE,
            (int) $backup->id, consume: true, context: $selection);

        if (! Storage::disk($backup->disk)->exists($backup->path)) {
            abort(404, 'Datensicherung nicht gefunden');
        }

        if ($this->hasActiveRestore($backup, $service)) {
            abort(409, 'Eine Wiederherstellung läuft bereits.');
        }

        try {
            $reference = $service->assertAuthorizedRestoreSource($backup,
                $selection[TeachingBackupRestoreSelection::LEGACY_DIGEST] ?? null,
                $selection[TeachingBackupRestoreSelection::LEGACY_REFERENCE] ?? null);
            app(TeachingBackupEnvelope::class)->assertCanSeal();
        } catch (TeachingBackupKeyUnavailable) {
            abort(503, self::KEY_UNAVAILABLE);
        } catch (JsonException) {
            abort(422, 'Datensicherung kann nicht gelesen werden');
        }

        $run = $this->startRestoreRun($backup, $authUser, 'partial', $selection, 'running', $this->restoreAuditMetadata($request, $backup, $authUser, 'partial', $selection, $reference));

        try {
            $preRestoreBackup = $service->createForUser($authUser, 'pre_restore');
            $service->pruneBackupRetention((int) $authUser->school_id, (int) $authUser->schoolyear_id);
            $run->update([
                'pre_restore_backup_id' => $preRestoreBackup->id,
                'progress_current' => 1,
                'progress_total' => 2,
                'message' => 'Sicherheitskopie vor Wiederherstellung erstellt.',
            ]);

            $result = $service->restoreSelection($backup, $authUser, $selection);
        } catch (ValidationException $exception) {
            $this->failRestoreRun($run, $exception->getMessage(), 'invalid_backup');

            throw $exception;
        } catch (JsonException) {
            $this->failRestoreRun($run, 'Datensicherung kann nicht gelesen werden', 'invalid_backup');

            abort(422, 'Datensicherung kann nicht gelesen werden');
        } catch (Throwable $exception) {
            $this->failRestoreRun($run, 'Wiederherstellung fehlgeschlagen.', 'unexpected_error');

            throw $exception;
        }

        $result['pre_restore_backup'] = $this->backupPayload($preRestoreBackup);
        $result['pre_restore_backup_id'] = $preRestoreBackup->id;
        $this->completeRestoreRun($run, $result);
        $result['restore_run'] = $this->restoreRunPayload($run->refresh());

        return response()->json([
            'data' => $result,
        ]);
    }

    public function restoreFull(Request $request, TeachingBackup $backup, TeachingBackupService $service, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        Gate::authorize('restore', $backup);
        $selection = TeachingBackupRestoreSelection::validatedLegacy($request);
        $profileSecurity->assertConfirmed($request, $request->user(), ProfileSecurityConfirmation::TEACHING_BACKUP_RESTORE,
            (int) $backup->id, consume: true, context: $selection ?: null);

        return $this->queueRestore($request, $backup, $service, 'full', $selection);
    }

    public function recoverPortalFiles(Request $request, TeachingBackup $backup, TeachingBackupService $service, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        Gate::authorize('restore', $backup);
        $request->validate(['confirm_missing_only' => ['accepted']]);
        $selection = TeachingBackupRestoreSelection::MISSING_PORTAL_FILES + TeachingBackupRestoreSelection::validatedLegacy($request, missingFilesOnly: true);
        $profileSecurity->assertConfirmed($request, $request->user(), ProfileSecurityConfirmation::TEACHING_BACKUP_PORTAL_RECOVERY,
            (int) $backup->id, consume: true, context: $selection);

        return $this->queueRestore($request, $backup, $service, TeachingBackupService::PORTAL_RECOVERY, $selection);
    }

    /** @param array<string, mixed> $selection */
    private function queueRestore(Request $request, TeachingBackup $backup, TeachingBackupService $service, string $type, array $selection = []): JsonResponse
    {
        $authUser = $request->user();

        if (! Storage::disk($backup->disk)->exists($backup->path)) {
            abort(404, 'Datensicherung nicht gefunden');
        }

        if ($this->hasActiveRestore($backup, $service)) {
            abort(409, 'Eine Wiederherstellung läuft bereits.');
        }

        try {
            $reference = $service->assertAuthorizedRestoreSource($backup,
                $selection[TeachingBackupRestoreSelection::LEGACY_DIGEST] ?? null,
                $selection[TeachingBackupRestoreSelection::LEGACY_REFERENCE] ?? null,
                missingFilesOnly: $type === TeachingBackupService::PORTAL_RECOVERY);
            if ($type !== TeachingBackupService::PORTAL_RECOVERY) {
                app(TeachingBackupEnvelope::class)->assertCanSeal();
            }
        } catch (TeachingBackupKeyUnavailable) {
            abort(503, self::KEY_UNAVAILABLE);
        } catch (JsonException) {
            abort(422, 'Datensicherung kann nicht gelesen werden');
        }

        $run = $this->startRestoreRun($backup, $authUser, $type, $selection, 'pending', $this->restoreAuditMetadata($request, $backup, $authUser, $type, $selection, $reference));
        $run->update([
            'message' => 'Wiederherstellung wurde in die Warteschlange gestellt.',
        ]);

        try {
            RestoreTeachingBackupJob::dispatch($run->id, $backup->school_id, $backup->schoolyear_id);
        } catch (Throwable $exception) {
            $this->failRestoreRun($run, 'Wiederherstellung fehlgeschlagen.', 'dispatch_failed');

            throw $exception;
        }

        return response()->json([
            'data' => [
                'queued' => true,
                'message' => $type === TeachingBackupService::PORTAL_RECOVERY
                    ? 'Wiederherstellung fehlender OVH-Abgaben wurde gestartet. Der Verlauf zeigt den Fortschritt.'
                    : 'Vollständige Wiederherstellung wurde gestartet. Der Verlauf zeigt den Fortschritt.',
                'restore_run' => $this->restoreRunPayload($run->refresh()),
            ],
        ], 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function backupPayload(TeachingBackup $backup): array
    {
        $backup->loadMissing('schoolyear:id,name');

        return [
            'id' => (int) $backup->id,
            'school_id' => (int) $backup->school_id,
            'schoolyear_id' => (int) $backup->schoolyear_id,
            'schoolyear_name' => $backup->schoolyear?->name,
            'user_id' => $backup->user_id !== null ? (int) $backup->user_id : null,
            'filename' => $backup->filename,
            'summary' => array_diff_key($backup->summary ?? [], ['legacy_migration_source' => true]),
            'download_url' => "/api/admin/teaching/backups/{$backup->id}/download",
            'created_at' => $backup->created_at?->toDateTimeString(),
        ];
    }

    private function downloadFilename(TeachingBackup $backup): string
    {
        $extension = match ($backup->summary['container_format'] ?? null) {
            'encrypted' => TeachingBackupEnvelope::EXTENSION,
            'zip' => 'zip',
            default => 'json',
        };
        $filename = basename(str_replace('\\', '/', $backup->filename));
        $filename = trim($filename) !== '' ? $filename : "teaching-backup-{$backup->id}.{$extension}";
        $filename = Str::ascii($filename);
        $filename = preg_replace('/[^\x20-\x7E]/', '', $filename) ?? '';
        $filename = preg_replace('/[\/\\\\]+/', '-', $filename) ?? '';
        $filename = trim($filename, " \t\n\r\0\x0B.");
        $filename = preg_replace('/\.(json|zip|schooltool-backup)\z/i', '', $filename) ?? $filename;

        if ($filename === '') {
            return "teaching-backup-{$backup->id}.{$extension}";
        }

        return "{$filename}.{$extension}";
    }

    /**
     * @param  array<string, mixed>  $selection
     */
    private function startRestoreRun(TeachingBackup $backup, User $authUser, string $type, array $selection, string $status = 'running', array $auditMetadata = []): TeachingBackupRestoreRun
    {
        return DB::transaction(function () use ($backup, $authUser, $type, $selection, $status, $auditMetadata): TeachingBackupRestoreRun {
            Schoolyear::query()->lockForUpdate()->findOrFail($backup->schoolyear_id);
            TeachingBackup::query()->lockForUpdate()->findOrFail($backup->id);
            abort_if(TeachingBackupRestoreRun::query()
                ->where('school_id', $backup->school_id)->where('schoolyear_id', $backup->schoolyear_id)
                ->whereIn('status', TeachingBackupService::ACTIVE_RESTORE_STATUSES)->exists(),
                409, 'Eine Wiederherstellung läuft bereits.');

            return TeachingBackupRestoreRun::query()->create([
                'teaching_backup_id' => $backup->id,
                'school_id' => $backup->school_id,
                'schoolyear_id' => $backup->schoolyear_id,
                'user_id' => $authUser->id,
                'type' => $type,
                'status' => $status,
                'progress_current' => 0,
                'progress_total' => $type === 'full' ? 3 : 1,
                'selection' => $selection,
                'audit_metadata' => $auditMetadata,
                'started_at' => now(),
                'message' => 'Wiederherstellung gestartet.',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function completeRestoreRun(TeachingBackupRestoreRun $run, array $result): void
    {
        $run->update([
            'status' => 'completed',
            'progress_current' => (int) max(1, $run->progress_total),
            'result' => $result,
            'finished_at' => now(),
            'message' => 'Wiederherstellung abgeschlossen.',
        ]);
    }

    private function failRestoreRun(TeachingBackupRestoreRun $run, string $message, string $reason): void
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

    private function hasActiveRestore(TeachingBackup $backup, TeachingBackupService $service): bool
    {
        $service->recoverStaleRestoreRuns((int) $backup->school_id, (int) $backup->schoolyear_id);

        return TeachingBackupRestoreRun::query()
            ->where('school_id', $backup->school_id)
            ->where('schoolyear_id', $backup->schoolyear_id)
            ->whereIn('status', TeachingBackupService::ACTIVE_RESTORE_STATUSES)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreRunPayload(TeachingBackupRestoreRun $run): array
    {
        return [
            'id' => (int) $run->id,
            'backup_id' => $run->teaching_backup_id !== null ? (int) $run->teaching_backup_id : null,
            'backup_filename' => $run->backup?->filename,
            'pre_restore_backup_id' => $run->pre_restore_backup_id !== null ? (int) $run->pre_restore_backup_id : null,
            'pre_restore_backup_filename' => $run->preRestoreBackup?->filename,
            'pre_restore_backup' => $run->preRestoreBackup ? $this->backupPayload($run->preRestoreBackup) : null,
            'type' => $run->type,
            'status' => $run->status,
            'progress_current' => (int) $run->progress_current,
            'progress_total' => (int) $run->progress_total,
            'selection' => $run->selection,
            'result' => $run->result,
            'audit_metadata' => $run->audit_metadata,
            'message' => $run->message,
            'user_name' => trim(sprintf('%s %s', $run->user?->first_name, $run->user?->last_name)) ?: $run->user?->email,
            'started_at' => $run->started_at?->toDateTimeString(),
            'finished_at' => $run->finished_at?->toDateTimeString(),
            'created_at' => $run->created_at?->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    private function restoreAuditMetadata(Request $request, TeachingBackup $backup, User $authUser, string $type, array $selection, ?array $legacyReference): array
    {
        return [
            'requested_at' => now()->toIso8601String(),
            'type' => $type,
            'actor' => [
                'user_id' => (int) $authUser->id,
                'email' => $authUser->email,
                'name' => trim(sprintf('%s %s', $authUser->first_name, $authUser->last_name)) ?: null,
            ],
            'scope' => [
                'school_id' => (int) $backup->school_id,
                'schoolyear_id' => (int) $backup->schoolyear_id,
            ],
            'backup' => [
                'id' => (int) $backup->id,
                'filename' => $backup->filename,
            ],
            'request' => [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ],
            'selection' => $selection,
            ...($legacyReference === null ? [] : ['legacy_provenance' => $legacyReference]),
        ];
    }
}

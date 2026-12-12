<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RestorePersonalTeachingBackupRequest;
use App\Models\PersonalTeachingBackup;
use App\Models\User;
use App\Services\PersonalTeachingBackupDeliveryService;
use App\Services\PersonalTeachingBackupFileService;
use App\Services\PersonalTeachingBackupRecoveryService;
use App\Services\PersonalTeachingBackupService;
use App\Services\PersonalTeachingBackupStorage;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PersonalTeachingBackupController extends Controller
{
    public function index(PersonalTeachingBackupStorage $storage): JsonResponse
    {
        $user = $this->authorizedUser();
        $backups = PersonalTeachingBackup::query()
            ->where('user_id', $user->id)
            ->where('school_id', $user->school_id)
            ->select(['id', 'created_at', 'summary', 'mail_status', 'mail_message', 'mailed_at', 'recovery_requested_at'])
            ->latest('id')
            ->get();

        return response()->json(['data' => $backups, 'limits' => $storage->limits()]);
    }

    public function store(PersonalTeachingBackupService $service): JsonResponse
    {
        $user = $this->authorizedUser();
        $backup = $service->create($user);

        return response()->json(['data' => $this->metadata($backup->refresh())], 201);
    }

    public function sendToMailbox(Request $request, PersonalTeachingBackup $backup, PersonalTeachingBackupDeliveryService $delivery, ProfileSecurityConfirmation $profileSecurity): JsonResponse
    {
        $user = $this->authorizeBackup($backup);
        $profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, (int) $backup->id,
            consume: true, context: ['delivery' => 'email']);
        $delivery->deliver($user, $backup);

        return response()->json(['data' => $this->metadata($backup->refresh())]);
    }

    public function import(Request $request, PersonalTeachingBackupFileService $files): JsonResponse
    {
        $user = $this->authorizedUser();
        $validated = $request->validate([
            'backup' => ['required', 'file', 'max:102400'],
        ]);
        $backup = $files->import($user, $validated['backup']->getContent());

        return response()->json(['data' => $this->metadata($backup)], 201);
    }

    public function download(Request $request, PersonalTeachingBackup $backup, PersonalTeachingBackupFileService $files, ProfileSecurityConfirmation $profileSecurity): StreamedResponse
    {
        $user = $this->authorizeBackup($backup);
        $profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, (int) $backup->id);
        $contents = $files->contents($backup);

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, $files->filename($backup), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function restoreReview(PersonalTeachingBackup $backup, PersonalTeachingBackupRecoveryService $recovery): JsonResponse
    {
        $this->authorizeBackup($backup);

        return response()->json(['data' => $recovery->restoreReview($backup)])->header('Cache-Control', 'private, no-store');
    }

    public function restore(RestorePersonalTeachingBackupRequest $request, PersonalTeachingBackup $backup, PersonalTeachingBackupService $service, ProfileSecurityConfirmation $profileSecurity, PersonalTeachingBackupRecoveryService $recovery): JsonResponse
    {
        $user = $this->authorizeBackup($backup);
        $context = $recovery->restoreContext($backup);
        $profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, (int) $backup->id,
            consume: true, context: $context);
        $service->restore($user, $backup, $context);

        return response()->json(['data' => ['restored' => true]]);
    }

    public function destroy(Request $request, int $backup, ProfileSecurityConfirmation $profileSecurity, UserService $accounts): Response
    {
        $user = $this->authorizedUser();
        DB::transaction(function () use ($request, $backup, $user, $profileSecurity, $accounts): void {
            $owner = User::query()->where('school_id', $user->school_id)->lockForUpdate()->findOrFail($user->id);
            abort_unless(! $owner->isExplicitlyInactive() && $owner->hasAnyRole(['admin', 'teaching_admin', 'teacher']), 403);
            $stored = PersonalTeachingBackup::query()->where('user_id', $owner->id)->where('school_id', $owner->school_id)
                ->lockForUpdate()->findOrFail($backup, ['id', 'school_id', 'user_id', 'created_at', 'recovery_requested_at']);
            abort_if($stored->recovery_requested_at !== null, 409, 'Für diese Sicherung läuft eine Wiederherstellungsanfrage.');
            $profileSecurity->assertConfirmed($request, $owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_DELETE,
                (int) $stored->id, consume: true);
            $accounts->recordSecurityEvent($owner, 'personal_backup_deleted', (int) $owner->id,
                ['backup_id' => (int) $stored->id, 'created_at' => $stored->created_at?->toISOString()],
                ['backup_id' => (int) $stored->id, 'deleted' => true], (int) $owner->school_id);
            $stored->delete();
        });

        return response()->noContent();
    }

    private function authorizedUser(): User
    {
        $user = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($user && $user->school_id, 403, 'Sie haben keine Berechtigung.');

        return $user;
    }

    private function authorizeBackup(PersonalTeachingBackup $backup): User
    {
        $user = $this->authorizedUser();
        abort_unless((int) $backup->user_id === (int) $user->id && (int) $backup->school_id === (int) $user->school_id, 404);

        return $user;
    }

    /** @return array<string, mixed> */
    private function metadata(PersonalTeachingBackup $backup): array
    {
        return $backup->only(['id', 'created_at', 'summary', 'mail_status', 'mail_message', 'mailed_at', 'recovery_requested_at']);
    }
}

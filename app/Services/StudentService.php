<?php

namespace App\Services;

use App\Http\Middleware\RestrictModuleSession;
use App\Models\Import116;
use App\Models\SchoolTool;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StudentService
{
    /** @return array{0: ?User, 1: ?Import116} */
    public function loginCandidate(string $email, int $schoolId, int $schoolyearId, bool $lock = false): array
    {
        $user = User::where('email', $email)
            ->where('school_id', $schoolId)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($user?->hasRole('student')) {
            $this->rejectBlockedAccount($user);

            return [$user, null];
        }

        $import = $this->importForLoginMailbox($email, $schoolId, $schoolyearId, $user, $lock);
        if (! $import) {
            return [null, null];
        }

        $user = $this->existingUserForImport116($import, $lock);
        if ($user && strcasecmp(trim((string) $user->email), trim($email)) !== 0) {
            return [null, null];
        }
        $this->rejectBlockedAccount($user);

        return [
            $user ?? (new User)->forceFill([
                'id' => -((int) $import->id),
                'school_id' => $schoolId,
                'email' => $email,
            ]),
            $import,
        ];
    }

    public function importForLoginMailbox(string $email, int $schoolId, int $schoolyearId, ?User $mailboxAccount, bool $lock = false): ?Import116
    {
        $imports = Import116::query()->where('school_id', $schoolId)->where('schoolyear_id', $schoolyearId);
        if ($mailboxAccount) {
            $linked = (clone $imports)->where(function ($query) use ($mailboxAccount): void {
                $query->where('user_id', $mailboxAccount->id);
                if ($mailboxAccount->import116_id) {
                    $query->orWhere('id', $mailboxAccount->import116_id);
                }
            })->when($lock, fn ($query) => $query->lockForUpdate())->first();
            if ($linked) {
                return $linked;
            }
        }

        return $imports->where('email', $email)->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    public function loginCodeContext(User $user, ?Import116 $import, int $schoolyearId, string $sessionId): string
    {
        return implode(':', [$sessionId, $schoolyearId, $import?->id ?? 0, $user->auth_session_version ?? '']);
    }

    /** @param Closure(User, ?Import116): bool $verify */
    public function verifyLogin(string $email, int $schoolId, int $schoolyearId, Closure $verify, bool $mailboxProof = false): ?User
    {
        return DB::transaction(function () use ($email, $schoolId, $schoolyearId, $verify, $mailboxProof): ?User {
            $activeSchoolyearId = SchoolTool::query()->where('school_id', $schoolId)->sharedLock()->value('active_schoolyear_id');
            abort_unless((int) $activeSchoolyearId === $schoolyearId, 403, 'Das Schuljahr ist für diese Schule nicht aktiv.');
            [$user, $import] = $this->loginCandidate($email, $schoolId, $schoolyearId, lock: true);
            abort_unless($user, 403, 'Die E-Mail-Adresse ist nicht für diese Schule registriert. Bitte wenden Sie sich an Ihren Lehrer oder Administrator.');

            if (! $verify($user, $import)) {
                return null;
            }

            RestrictModuleSession::assertLoginAllowed($user);

            $user = $import ? $this->createUserFromImport116($import, preserveExistingEmail: true) : $user;
            if ($mailboxProof) {
                $user->verifyCurrentMailbox($email);
            }

            return $user;
        }, attempts: 3);
    }

    private function rejectBlockedAccount(?User $user): void
    {
        abort_if($user?->isExplicitlyInactive() && ($user->auth_session_version !== null || $user->hasRole('student')),
            403, 'Die E-Mail-Adresse ist nicht für diese Schule registriert. Bitte wenden Sie sich an Ihren Lehrer oder Administrator.');
    }

    public function createUserFromImport116(Import116 $import116User, bool $preserveExistingProfile = false, bool $preserveExistingEmail = false): User
    {
        $importEmail = trim((string) ($import116User->email ?? ''));
        $resolvedEmail = $importEmail !== '' ? $importEmail : "import116.{$import116User->id}@schooltool.noemail";

        $user = $this->existingUserForImport116($import116User);
        abort_if($user?->isExplicitlyInactive() && $user->auth_session_version !== null, 403, 'Dieses Benutzerkonto ist gesperrt.');

        if ($user && $preserveExistingProfile) {
            $user->schoolyear_id = $import116User->schoolyear_id;
            $user->is_active = 1;
            $user->save();
            if (! $user->hasRole('student')) {
                $user->assignRole('student');
            }

            return $user;
        }

        if (! $user) {
            $user = new User;
        }

        if ($preserveExistingEmail && $user->exists) {
            $resolvedEmail = $user->email;
        } elseif ($importEmail !== '' && $this->canUseEmailForUser($user, $importEmail)) {
            $resolvedEmail = $importEmail;
        } elseif (trim((string) $user->email) !== '') {
            $resolvedEmail = trim((string) $user->email);
        }

        $user->school_id = (int) $import116User->school_id;
        $user->schoolyear_id = $import116User->schoolyear_id ? (int) $import116User->schoolyear_id : null;
        $user->email = $resolvedEmail;
        $user->last_name = $import116User->last_name;
        $user->first_name = $import116User->first_name;
        $user->phone = $import116User->phone_1 ?? $import116User->phone_2;
        $user->is_active = 1;
        $user->sex = $import116User->sex;
        $user->import116_id = (int) $import116User->id;
        if ($user->exists && $user->isDirty('email')) {
            app(UserService::class)->revokeAfterEmailChange($user);
        } else {
            $user->save();
        }

        if ((int) ($import116User->user_id ?? 0) !== (int) $user->id) {
            $import116User->user_id = (int) $user->id;
            $import116User->save();
        }

        if (! $user->hasRole('student')) {
            $user->assignRole('student');
        }

        return $user;
    }

    public function isTokenValid($user, $token)
    {
        if (! $user->token_2fa || ! $user->token_2fa_expires_at) {
            return false;
        }

        if ($user->token_2fa !== $token) {
            return false;
        }

        if ($user->token_2fa_expires_at->isPast()) {
            return false;
        }

        return true;
    }

    public function isPasswordValid(User $user, string $password): bool
    {
        return $user->exists && filled($user->getAuthPassword()) && Hash::check($password, $user->getAuthPassword());
    }

    public function performLogin($user): void
    {
        // Synchronize user data from Import116 before login
        $this->syncUserDataFromImport116($user);

        // Synchronize schoolyear_id with active schoolyear from SchoolTool
        $schoolTool = SchoolTool::where('school_id', $user->school_id)->first();
        if ($schoolTool && $schoolTool->active_schoolyear_id && $user->schoolyear_id !== $schoolTool->active_schoolyear_id) {
            $user->schoolyear_id = $schoolTool->active_schoolyear_id;
        }

        $user->login_at = now();
        $user->login_ip = request()->ip();
        $user->save();

        RestrictModuleSession::login($user, RestrictModuleSession::TEACHING);
    }

    /**
     * Synchronize user data from Import116 to User
     * Updates user information if corresponding Import116 record exists
     */
    public function syncUserDataFromImport116(User $user): User
    {
        // Find Import116 record by email, school_id and schoolyear_id
        $import116Query = Import116::where('email', $user->email)
            ->where('school_id', $user->school_id);

        if ($user->schoolyear_id) {
            $import116Query->where('schoolyear_id', $user->schoolyear_id);
        }

        $import116 = $import116Query->first();

        // If no Import116 record found, return user unchanged
        if (! $import116) {
            return $user;
        }

        // Track if any changes were made
        $hasChanges = false;

        // Synchronize basic fields
        if ($import116->first_name && $user->first_name !== $import116->first_name) {
            $user->first_name = $import116->first_name;
            $hasChanges = true;
        }

        if ($import116->last_name && $user->last_name !== $import116->last_name) {
            $user->last_name = $import116->last_name;
            $hasChanges = true;
        }

        // Synchronize phone (prefer phone_1, fallback to phone_2)
        $import116Phone = $import116->phone_1 ?? $import116->phone_2;
        if ($import116Phone && $user->phone !== $import116Phone) {
            $user->phone = $import116Phone;
            $hasChanges = true;
        }

        // Synchronize sex
        if ($import116->sex && $user->sex !== $import116->sex) {
            $user->sex = $import116->sex;
            $hasChanges = true;
        }

        // Synchronize class
        if ($import116->class && $user->schoolclass !== $import116->class) {
            $user->schoolclass = $import116->class;
            $hasChanges = true;
        }

        // Synchronize schoolyear_id
        if ($import116->schoolyear_id && $user->schoolyear_id !== $import116->schoolyear_id) {
            $user->schoolyear_id = $import116->schoolyear_id;
            $hasChanges = true;
        }

        // Update import116_id if not set
        if ($user->import116_id !== $import116->id) {
            $user->import116_id = $import116->id;
            $hasChanges = true;
        }

        // Save only if changes were made
        if ($hasChanges) {
            $user->save();
        }

        return $user;
    }

    public function existingUserForImport116(Import116 $import116User, bool $lock = false): ?User
    {
        $schoolId = (int) $import116User->school_id;
        $importId = (int) $import116User->id;

        if ((int) ($import116User->user_id ?? 0) > 0) {
            $directUser = User::where('id', (int) $import116User->user_id)
                ->where('school_id', $schoolId)
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->first();
            if ($directUser) {
                return $directUser;
            }
        }

        $linkedUser = User::where('school_id', $schoolId)
            ->where('import116_id', $importId)
            ->orderByDesc('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
        if ($linkedUser) {
            return $linkedUser;
        }

        $importEmail = trim((string) ($import116User->email ?? ''));
        if ($importEmail !== '') {
            return User::where('school_id', $schoolId)
                ->where('email', $importEmail)
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->first();
        }

        return null;
    }

    private function canUseEmailForUser(User $user, string $targetEmail): bool
    {
        $targetEmail = trim($targetEmail);
        if ($targetEmail === '') {
            return false;
        }

        $conflictExists = User::where('school_id', (int) $user->school_id)
            ->where('email', $targetEmail)
            ->where('id', '!=', (int) $user->id)
            ->exists();

        return ! $conflictExists;
    }
}

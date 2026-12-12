<?php

namespace App\Services;

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SpecialistAdminSetup
{
    public function __construct(
        private readonly AdminEmailCodes $codes,
        private readonly AdminService $admin,
        private readonly ResetUserPassword $reset,
    ) {}

    public function eligible(User $user): bool
    {
        return $user->is_active && $user->confirmed_at !== null && $user->getAuthPassword() === null
            && ! $user->hasEnabledTwoFactorAuthentication()
            && ! $user->hasAnyRole(['admin', 'super_admin'])
            && $user->hasAnyRole(['teacher', ...User::SPECIALIST_ADMIN_ROLES])
            && $this->mailbox($user) !== null;
    }

    public function issue(User $actor, User $target, int $schoolId): string
    {
        return DB::transaction(function () use ($actor, $target, $schoolId): string {
            $user = User::whereKey($target->id)->where('school_id', $schoolId)->lockForUpdate()->firstOrFail();
            abort_unless($this->eligible($user), 409, 'Für dieses Konto ist keine Ersteinrichtung möglich.');
            $token = Str::random(48);
            abort_unless(Cache::store('database')->put($this->cacheKey($user), [
                'digest' => $this->digest($user, $token),
                'issuer_id' => $actor->id,
                'issuer_credentials' => app(ImpersonationSession::class)->credentialFingerprint($actor),
            ], now()->addMinutes(30)), 503);
            Log::info('Specialist admin setup invitation issued.', ['actor_id' => $actor->id, 'user_id' => $user->id, 'school_id' => $schoolId]);

            return $token;
        });
    }

    public function start(int $userId, string $token, string $sessionId): void
    {
        DB::transaction(function () use ($userId, $token, $sessionId): void {
            $user = $this->lockedCandidate($userId, $token);
            $this->admin->sendEmailCode(
                $user, AdminEmailCodePurpose::SpecialistAdminSetup, $this->mailbox($user),
                'Ersteinrichtung Ihres Schooltool-Kontos', $this->context($token, $sessionId),
            );
        });
    }

    public function finish(int $userId, string $token, string $sessionId, string $code, string $password): User
    {
        return DB::transaction(function () use ($userId, $token, $sessionId, $code, $password): User {
            $user = $this->lockedCandidate($userId, $token);
            abort_unless($this->codes->verify(
                $user, AdminEmailCodePurpose::SpecialistAdminSetup, $this->mailbox($user), $code, $this->context($token, $sessionId),
            ), 422, 'Der Einrichtungscode ist falsch oder abgelaufen.');

            $this->reset->reset($user, ['password' => $password, 'password_confirmation' => $password]);
            if ($user->is_2fa) {
                $user->forceFill(['email_2fa_verified_at' => now()])->save();
            } else {
                $user->verifyCurrentMailbox($user->email);
            }
            Cache::store('database')->forget($this->cacheKey($user));

            return $user;
        });
    }

    private function lockedCandidate(int $userId, string $token): User
    {
        $user = User::whereKey($userId)->lockForUpdate()->first();
        $grant = $user ? Cache::store('database')->get($this->cacheKey($user)) : null;
        abort_unless($user && is_array($grant) && $this->eligible($user)
            && hash_equals($grant['digest'], $this->digest($user, $token)), 422, 'Die Einladung ist ungültig oder abgelaufen.');
        $issuer = User::query()->lockForUpdate()->find($grant['issuer_id']);
        abort_unless($issuer && ! $issuer->isExplicitlyInactive()
            && Gate::forUser($issuer)->allows('updateManagedAccount', [$user, (int) $user->school_id])
            && hash_equals($grant['issuer_credentials'], app(ImpersonationSession::class)->credentialFingerprint($issuer)),
            422, 'Die Einladung ist ungültig oder abgelaufen.');

        return $user;
    }

    private function mailbox(User $user): ?string
    {
        if ($user->hasRole('teacher')) {
            return PrivilegedAuthenticatorEnrollment::verifiedMailbox($user);
        }

        if ($user->is_2fa) {
            return filled($user->email_2fa) && strcasecmp($user->email, $user->email_2fa) !== 0 ? $user->email_2fa : null;
        }

        return filled($user->email) ? $user->email : null;
    }

    private function cacheKey(User $user): string
    {
        return 'specialist-admin-setup:'.$user->id;
    }

    private function digest(User $user, string $token): string
    {
        return hash_hmac('sha256', json_encode([
            $user->id, $user->school_id, $user->email, $this->mailbox($user), (bool) $user->is_2fa,
            $user->auth_session_version, $user->roles->pluck('name')->sort()->values(), $token,
        ], JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    private function context(string $token, string $sessionId): string
    {
        return $sessionId.':'.hash('sha256', $token);
    }
}

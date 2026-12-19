<?php

namespace App\Services;

use App\Http\Middleware\RestrictStudentsTimetablesImpersonation;
use App\Models\SharedAuthenticator;
use App\Models\User;
use App\Support\LocalDevelopmentRequest;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Lab404\Impersonate\Events\LeaveImpersonation;
use Lab404\Impersonate\Events\TakeImpersonation;

class ImpersonationSession
{
    public const STATE = 'impersonation.authorization';

    public const RETURN_URL = 'impersonation.return_url';

    private const MFA = 'impersonation.verified_mfa';

    private const ADMIN_PASSWORD = 'auth.admin_password_session';

    private const MFA_MINUTES = 10;

    private const SESSION_MINUTES = 15;

    public function returnUrl(Session $session): string
    {
        return (string) $session->get(
            RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
            $this->adminReturnUrl($session->get(self::RETURN_URL)),
        );
    }

    public function adminReturnUrl(?string $returnUrl): string
    {
        $returnUrl = (string) $returnUrl;
        if ($returnUrl === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $returnUrl) === 1) {
            return '/admin';
        }

        $parts = parse_url($returnUrl);
        if (! is_array($parts) || isset($parts['scheme']) || isset($parts['host'])
            || preg_match('/\A\/admin(?:\/[a-zA-Z0-9_-]+)*\/?\z/', $parts['path'] ?? '') !== 1) {
            return '/admin';
        }

        return $returnUrl;
    }

    public function authorizedActor(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->confirmed_at && $user->canImpersonate();
    }

    public function rememberMfa(Session $session, User $actor): void
    {
        if ($actor->needsAuthenticatorSession() && $actor->hasEnabledTwoFactorAuthentication()) {
            $proof = $session->get(self::MFA);
            $now = now()->timestamp;
            $session->put(self::MFA, [
                'actor_id' => $actor->id,
                'credentials' => $this->credentialFingerprint($actor),
                'verified_at' => $now,
                'authenticated_at' => $this->matchesMfa($proof, $actor) ? ($proof['authenticated_at'] ?? $now) : $now,
                'last_activity_at' => $now,
                'local_persistent' => LocalDevelopmentRequest::allowsPersistentSession(request()),
            ]);
        }
    }

    public function authorizePrivilegedSession(Session $session, User $user): bool
    {
        $now = now()->timestamp;
        $impersonation = $session->get(self::STATE, []);
        $proofKey = self::MFA;
        if (($impersonation['target_id'] ?? null) === $user->id && ($impersonation['expires_at'] ?? 0) > $now) {
            $actor = User::find($impersonation['actor_id'] ?? null);
            if (! $this->authorizedActor($actor) || ! $actor->matchesAuthSession($session, 'web')) {
                return false;
            }
            $user = $actor;
            $proofKey = self::STATE.'.actor_mfa';
            if ($this->matchesAdminPassword($impersonation['actor_password'] ?? null, $actor)) {
                return $this->refreshBrowserProof($session, self::STATE.'.actor_password', $impersonation['actor_password'], false);
            }
        }

        $proof = $session->get($proofKey);
        if (! $this->matchesMfa($proof, $user)) {
            return false;
        }

        return $this->refreshBrowserProof($session, $proofKey, $proof, $proofKey === self::MFA);
    }

    public function rememberAdminPasswordSession(Session $session, User $user, bool $passwordVerified = true): void
    {
        $now = now()->timestamp;
        $session->put(self::ADMIN_PASSWORD, [
            'actor_id' => $user->id,
            'credentials' => $this->adminPasswordFingerprint($user),
            'password_verified' => $passwordVerified,
            'authenticated_at' => $now,
            'last_activity_at' => $now,
            'local_persistent' => LocalDevelopmentRequest::allowsPersistentSession(request()),
        ]);
    }

    public function authorizeAdminPasswordSession(Session $session, User $user): bool
    {
        $proof = $session->get(self::ADMIN_PASSWORD);

        return ! $session->has(self::STATE) && $this->matchesAdminPassword($proof, $user)
            && $this->refreshBrowserProof($session, self::ADMIN_PASSWORD, $proof, allowLocalPersistence: true);
    }

    public function adminPasswordProof(Session $session, User $user): ?array
    {
        $proof = $session->get(self::ADMIN_PASSWORD);

        return $this->matchesAdminPassword($proof, $user) ? $proof : null;
    }

    public function matchesAdminPassword(mixed $proof, User $user): bool
    {
        return is_array($proof) && ($proof['actor_id'] ?? null) === $user->id
            && $user->allowsAdminPasswordSession() && is_string($proof['credentials'] ?? null)
            && hash_equals($this->adminPasswordFingerprint($user), $proof['credentials']);
    }

    public function hasRecentAdminPassword(Session $session, User $actor): bool
    {
        $proof = $this->adminPasswordProof($session, $actor);

        return $proof !== null && ($proof['password_verified'] ?? false) && ($proof['authenticated_at'] ?? 0) > now()->subMinutes(self::MFA_MINUTES)->timestamp;
    }

    public function restoreAdminPassword(Session $session, User $user, array $proof): void
    {
        abort_unless($this->matchesAdminPassword($proof, $user), 403);
        $session->put(self::ADMIN_PASSWORD, $proof);
    }

    private function adminPasswordFingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $user->getAuthPassword(), $user->auth_session_version, $user->school_id, $user->email,
            (bool) $user->is_2fa, $user->email_2fa,
            $user->getRoleNames()->sort()->values()->all(),
            ...($user->login_second_factor_enabled ? ['login_second_factor_enabled'] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function refreshBrowserProof(Session $session, string $proofKey, array $proof, bool $allowLocalPersistence): bool
    {
        $now = now()->timestamp;
        $localPersistent = $allowLocalPersistence && LocalDevelopmentRequest::allowsPersistentSession(request());
        $expired = ($proof['authenticated_at'] ?? 0) <= $now - 12 * 60 * 60
            || ($proof['last_activity_at'] ?? 0) <= $now - 30 * 60;
        if ($expired && (! $localPersistent || ($proof['local_persistent'] ?? false) !== true)) {
            return false;
        }

        if ($localPersistent) {
            // A still-valid session can opt in on its first qualifying local request.
            $session->put($proofKey.'.local_persistent', true);
        }
        $session->put($proofKey.'.last_activity_at', $now);

        return true;
    }

    public function hasSessionMfa(Session $session, User $actor): bool
    {
        $proof = $session->get(self::MFA);
        if ($this->matchesMfa($proof, $actor)) {
            return true;
        }

        // Older logins stored the verification time as the end of the ten-minute window.
        // They still need a fresh code, and the password must match the authenticated session.
        $expiresAt = $proof['expires_at'] ?? null;
        $passwordHash = $session->get('password_hash_web');

        return is_array($proof) && ! array_key_exists('credentials', $proof)
            && ($proof['actor_id'] ?? null) === $actor->id && $actor->hasEnabledTwoFactorAuthentication()
            && is_int($expiresAt) && $expiresAt <= now()->addMinutes(self::MFA_MINUTES)->timestamp
            && $actor->shared_authenticator_id === null
            && $actor->two_factor_confirmed_at !== null
            && $actor->two_factor_confirmed_at->timestamp <= $expiresAt - self::MFA_MINUTES * 60
            && is_string($passwordHash) && hash_equals(Auth::guard('web')->hashPasswordForCookie($actor->getAuthPassword()), $passwordHash);
    }

    public function hasRecentMfa(Session $session, User $actor): bool
    {
        return $this->validHopperMfa($actor, $session->get(self::MFA));
    }

    public function rebindMfaAfterEmailChange(Session $session, User $previous, User $user): void
    {
        $proof = $session->get(self::MFA);
        if ($previous->is($user) && $this->matchesMfa($proof, $previous)) {
            $session->put(self::MFA.'.credentials', $this->credentialFingerprint($user));
        }
    }

    public function hopperMfaProof(Session $session, User $actor): ?array
    {
        $proof = $session->get(self::MFA);

        return $this->validHopperMfa($actor, $proof) ? $proof : null;
    }

    public function restoreHopperMfa(Session $session, User $actor, ?array $proof, int $maximumAge = self::MFA_MINUTES * 60): void
    {
        abort_unless($this->validHopperMfa($actor, $proof, $maximumAge), 403, 'Die Authenticator-Bestätigung ist abgelaufen.');
        $session->put(self::MFA, $proof);
    }

    public function validHopperMfa(User $actor, mixed $proof, int $maximumAge = self::MFA_MINUTES * 60): bool
    {
        $now = now()->timestamp;

        return $this->matchesMfa($proof, $actor)
            && is_int($proof['verified_at'] ?? null)
            && $proof['verified_at'] <= $now
            && $proof['verified_at'] > $now - $maximumAge;
    }

    private function matchesMfa(mixed $proof, User $actor): bool
    {
        if (! is_array($proof) || ($proof['actor_id'] ?? null) !== $actor->id || ! $actor->hasEnabledTwoFactorAuthentication()) {
            return false;
        }

        return is_string($proof['credentials'] ?? null)
            && ($actor->shared_authenticator_id === null || $actor->authenticator()->belongsToInstallation())
            && hash_equals($this->credentialFingerprint($actor), $proof['credentials']);
    }

    public function credentialFingerprint(User $actor): string
    {
        $factor = $actor->authenticator();

        return hash('sha256', json_encode([
            $actor->getAuthPassword(), $actor->auth_session_version,
            $factor->two_factor_secret, $factor->two_factor_confirmed_at,
            ...($actor->login_second_factor_enabled ? ['login_second_factor_enabled'] : []),
            ...($actor->shared_authenticator_id === null ? [] : [$actor->shared_authenticator_id, SharedAuthenticator::installation()]),
        ], JSON_THROW_ON_ERROR));
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [$this, 'clearPreviousMfa']);
        $events->listen(TakeImpersonation::class, [$this, 'started']);
        $events->listen(LeaveImpersonation::class, [$this, 'ended']);
    }

    public function clearPreviousMfa(Login $event): void
    {
        if ($event->guard === 'web' && request()->hasSession()) {
            request()->session()->forget([self::MFA, self::STATE.'.actor_mfa', self::ADMIN_PASSWORD]);
        }
    }

    public function started(TakeImpersonation $event): void
    {
        $actorProof = session()->pull(self::MFA);
        $passwordProof = session()->pull(self::ADMIN_PASSWORD);
        foreach ([$event->impersonator, $event->impersonated] as $user) {
            if ($user instanceof User) {
                session()->put($user->authSessionKey('web'), $user->auth_session_version);
            }
        }
        $this->syncPasswordHash($event->impersonated->getAuthPassword());
        $state = [
            'actor_id' => (int) $event->impersonator->getAuthIdentifier(),
            'target_id' => (int) $event->impersonated->getAuthIdentifier(),
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->timestamp,
        ];
        if ($event->impersonator instanceof User && $this->matchesMfa($actorProof, $event->impersonator)) {
            $state['actor_mfa'] = $actorProof;
        } elseif ($event->impersonator instanceof User && $this->matchesAdminPassword($passwordProof, $event->impersonator)) {
            $state['actor_password'] = $passwordProof;
        }
        session()->put(self::STATE, $state);
        $this->audit('impersonation_started', $state['actor_id'], $state['target_id']);
    }

    public function ended(LeaveImpersonation $event): void
    {
        $state = session()->pull(self::STATE, []);
        session()->forget(self::MFA);
        if ($event->impersonated instanceof User) {
            session()->forget($event->impersonated->authSessionKey('web'));
        }
        if ($event->impersonator instanceof User && $this->matchesMfa($state['actor_mfa'] ?? null, $event->impersonator)) {
            session()->put(self::MFA, $state['actor_mfa']);
        } elseif ($event->impersonator instanceof User && $this->matchesAdminPassword($state['actor_password'] ?? null, $event->impersonator)) {
            session()->put(self::ADMIN_PASSWORD, $state['actor_password']);
        }
        $this->syncPasswordHash($event->impersonator->getAuthPassword());
        $this->audit(
            'impersonation_ended',
            (int) $event->impersonator->getAuthIdentifier(),
            $event->impersonated === null ? null : (int) $event->impersonated->getAuthIdentifier(),
        );
    }

    public function audit(string $event, ?int $actorId, ?int $targetId): void
    {
        Log::channel('security')->notice('Security event', [
            'security_event' => $event,
            'actor_id' => $actorId,
            'target_id' => $targetId,
        ]);
    }

    private function syncPasswordHash(?string $passwordHash): void
    {
        session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($passwordHash));
    }
}

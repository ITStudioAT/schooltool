<?php

namespace App\Services;

use App\Models\User;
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

    private const MFA = 'impersonation.verified_mfa';

    private const LEGACY_MFA_MINUTES = 10;

    private const SESSION_MINUTES = 15;

    public function authorizedActor(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->confirmed_at && $user->canImpersonate();
    }

    public function rememberMfa(Session $session, User $actor): void
    {
        if ($this->authorizedActor($actor) && $actor->hasEnabledTwoFactorAuthentication()) {
            $session->put(self::MFA, [
                'actor_id' => $actor->id,
                'credentials' => $this->credentialFingerprint($actor),
            ]);
        }
    }

    public function hasSessionMfa(Session $session, User $actor): bool
    {
        return $this->matchesMfa($session->get(self::MFA), $actor);
    }

    private function matchesMfa(mixed $proof, User $actor): bool
    {
        if (! is_array($proof) || ($proof['actor_id'] ?? null) !== $actor->id || ! $actor->hasEnabledTwoFactorAuthentication()) {
            return false;
        }

        if (is_string($proof['credentials'] ?? null)) {
            return hash_equals($this->credentialFingerprint($actor), $proof['credentials']);
        }

        // Existing sessions contain the time of verification plus the old ten-minute window.
        return is_int($proof['expires_at'] ?? null) && $actor->two_factor_confirmed_at !== null
            && $actor->two_factor_confirmed_at->timestamp <= $proof['expires_at'] - (self::LEGACY_MFA_MINUTES * 60);
    }

    private function credentialFingerprint(User $actor): string
    {
        return hash('sha256', $actor->getAuthPassword()."\n".$actor->two_factor_secret);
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
            request()->session()->forget([self::MFA, self::STATE.'.actor_mfa']);
        }
    }

    public function started(TakeImpersonation $event): void
    {
        $actorProof = session()->pull(self::MFA);
        $this->syncPasswordHash($event->impersonated->getAuthPassword());
        $state = [
            'actor_id' => (int) $event->impersonator->getAuthIdentifier(),
            'target_id' => (int) $event->impersonated->getAuthIdentifier(),
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->timestamp,
        ];
        if ($event->impersonator instanceof User && $this->matchesMfa($actorProof, $event->impersonator)) {
            $state['actor_mfa'] = [
                'actor_id' => $event->impersonator->id,
                'credentials' => $this->credentialFingerprint($event->impersonator),
            ];
        }
        session()->put(self::STATE, $state);
        $this->audit('impersonation_started', $state['actor_id'], $state['target_id']);
    }

    public function ended(LeaveImpersonation $event): void
    {
        $state = session()->pull(self::STATE, []);
        session()->forget(self::MFA);
        if ($event->impersonator instanceof User && $this->matchesMfa($state['actor_mfa'] ?? null, $event->impersonator)) {
            $this->rememberMfa(request()->session(), $event->impersonator);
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
        Log::notice('Security event', [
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

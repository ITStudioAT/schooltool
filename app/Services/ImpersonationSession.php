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

    private const MFA_MINUTES = 10;

    private const SESSION_MINUTES = 15;

    public function authorizedActor(?User $user): bool
    {
        return $user !== null && $user->is_active && $user->confirmed_at && $user->canImpersonate();
    }

    public function rememberMfa(Session $session, User $actor): void
    {
        if ($this->authorizedActor($actor)) {
            $session->put(self::MFA, [
                'actor_id' => $actor->id,
                'expires_at' => now()->addMinutes(self::MFA_MINUTES)->timestamp,
            ]);
        }
    }

    public function hasRecentMfa(Session $session, User $actor): bool
    {
        $proof = $session->get(self::MFA, []);

        return $actor->hasEnabledTwoFactorAuthentication()
            && ($proof['actor_id'] ?? null) === $actor->id
            && ($proof['expires_at'] ?? 0) > now()->timestamp;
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
            request()->session()->forget(self::MFA);
        }
    }

    public function started(TakeImpersonation $event): void
    {
        session()->forget(self::MFA);
        $this->syncPasswordHash($event->impersonated->getAuthPassword());
        $state = [
            'actor_id' => (int) $event->impersonator->getAuthIdentifier(),
            'target_id' => (int) $event->impersonated->getAuthIdentifier(),
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->timestamp,
        ];
        session()->put(self::STATE, $state);
        $this->audit('impersonation_started', $state['actor_id'], $state['target_id']);
    }

    public function ended(LeaveImpersonation $event): void
    {
        session()->forget([self::STATE, self::MFA]);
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

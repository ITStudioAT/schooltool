<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ImpersonationSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpFoundation\Response;

class EnforceImpersonationSession
{
    public function __construct(
        private readonly ImpersonationSession $security,
        private readonly ImpersonateManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $this->manager->isImpersonating()) {
            return $next($request);
        }

        $session = $request->session();
        $state = $session->get(ImpersonationSession::STATE, []);
        $actorId = (int) $this->manager->getImpersonatorId();
        $guard = Auth::guard('web');
        $targetId = $guard->id();
        $matches = ($state['actor_id'] ?? null) === $actorId
            && $targetId !== null && ($state['target_id'] ?? null) === (int) $targetId;
        $actor = $matches ? User::query()->find($actorId) : null;
        $canReturn = $this->security->authorizedActor($actor) && $actor->matchesAuthSession($session, 'web');

        $proofValid = isset($state['actor_password'])
            ? $actor && $this->security->matchesAdminPassword($state['actor_password'], $actor)
            : $actor?->hasEnabledTwoFactorAuthentication();
        if ($canReturn && $proofValid && ($state['expires_at'] ?? 0) > now()->timestamp) {
            return $next($request);
        }

        $this->security->audit($canReturn && $proofValid ? 'impersonation_expired' : 'impersonation_revoked', $actorId, $targetId === null ? null : (int) $targetId);
        $returnUrl = $this->security->returnUrl($session);
        $returned = $canReturn && $this->manager->leave();
        if ($returned) {
            $session->forget([
                ImpersonationSession::RETURN_URL,
                RestrictStudentsTimetablesImpersonation::SESSION_KEY,
                RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
                'auth.password_confirmed_at',
                'login.id',
                'login.remember',
                'login.two_factor_started_at',
                'login.context',
            ]);
            $session->regenerate();
        } else {
            $guard->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();
        }

        $redirect = $returned ? $returnUrl : '/admin/login';

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Die Benutzer-Übernahme ist beendet.',
                'redirect' => $redirect,
            ], $returned ? 409 : 401)->header('X-Schooltool-Impersonation-Ended', '1');
        }

        return redirect($redirect);
    }
}

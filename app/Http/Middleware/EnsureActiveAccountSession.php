<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\HopperAuthentication;
use App\Services\ImpersonationSession;
use App\Support\SessionLogin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccountSession
{
    public function __construct(private readonly ImpersonationSession $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $guards = $request->is('api/homepage/register/*') ? ['web', 'register'] : ['web'];

        foreach ($guards as $name) {
            $guard = Auth::guard($name);
            $user = $guard->user();
            if (! $user instanceof User) {
                continue;
            }

            $authenticatedWithSession = $session->has($guard->getName());
            $reauthenticate = $name === 'web' && $authenticatedWithSession && $user->needsAuthenticatorSession()
                && ($guard->viaRemember() || (! $this->security->authorizePrivilegedSession($session, $user)
                    && ! $this->security->authorizeAdminPasswordSession($session, $user)));
            $hopperSessionValid = $name !== 'web' || ! $authenticatedWithSession
                || app(HopperAuthentication::class)->validActiveLink($session, $user);
            if (! $user->isExplicitlyInactive() && ! $reauthenticate && $hopperSessionValid
                && (! $authenticatedWithSession || $user->matchesAuthSession($session, $name))) {
                continue;
            }

            $guard->logoutCurrentDevice();
            $session->forget($user->authSessionKey($name));
            if ($name === 'web') {
                $session->invalidate();
                $session->regenerateToken();
            } else {
                $session->regenerate(true);
            }

            if ($request->is('api/*') || ($request->expectsJson() && $request->header('X-Inertia') !== 'true')) {
                return response()->json(['message' => 'Bitte melden Sie sich erneut an.'], 401)
                    ->header(SessionLogin::REQUIRED_HEADER, '1');
            }

            return SessionLogin::redirect($request);
        }

        return $next($request);
    }
}

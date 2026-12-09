<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ImpersonationSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpFoundation\Response;

class RequireImpersonationMfa
{
    public function __construct(
        private readonly ImpersonationSession $security,
        private readonly ImpersonateManager $manager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $actor = $guard->user();
        abort_unless($actor instanceof User && $this->security->authorizedActor($actor)
            && $request->user()?->getAuthIdentifier() === $actor->getAuthIdentifier(), 403, 'Sie haben keine Berechtigung.');
        abort_if($this->manager->isImpersonating(), 409, 'Es läuft bereits eine Benutzer-Übernahme.');
        abort_unless($actor->hasEnabledTwoFactorAuthentication(), 428,
            'Richten Sie zuerst unter Profil → 2-Faktor-Auth eine Authenticator-App ein. Melden Sie sich danach mit dem Code aus dieser App an.');
        abort_unless($request->hasSession() && ! $guard->viaRemember()
            && $this->security->hasSessionMfa($request->session(), $actor), 428,
            'Bitte melden Sie sich für die Benutzer-Übernahme erneut mit Ihrer Zwei-Faktor-App an.');

        return $next($request);
    }
}

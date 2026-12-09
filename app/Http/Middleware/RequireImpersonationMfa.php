<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ImpersonationSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class RequireImpersonationMfa
{
    public function __construct(
        private readonly ImpersonationSession $security,
        private readonly ImpersonateManager $manager,
        private readonly TwoFactorAuthenticationProvider $provider,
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
        abort_unless($request->hasSession(), 403, 'Sitzung nicht verfügbar.');

        $input = $request->isJson() ? $request->json() : $request->request;
        $confirmation = $input->all();
        $input->remove('password');
        $input->remove('code');

        if ($guard->viaRemember() || ! $this->security->hasRecentMfa($request->session(), $actor)) {
            $requiresPassword = $guard->viaRemember() || ! $this->security->hasSessionMfa($request->session(), $actor);
            if (! array_key_exists('code', $confirmation) || ($requiresPassword && ! array_key_exists('password', $confirmation))) {
                return response()->json([
                    'code' => 'impersonation_mfa_required',
                    'requires_password' => $requiresPassword,
                    'message' => 'Bestätige die Benutzer-Übernahme mit dem Code aus deiner Authenticator-App.',
                ], 428)->header('Cache-Control', 'no-store');
            }

            $this->verifyConfirmation($actor, $confirmation, $requiresPassword);
            $request->session()->migrate(true);
            $this->security->rememberMfa($request->session(), $actor);
        }

        return $next($request);
    }

    private function verifyConfirmation(User $actor, #[\SensitiveParameter] array $confirmation, bool $requiresPassword): void
    {
        $rules = ['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']];
        if ($requiresPassword) {
            $rules['password'] = ['required', 'string', 'max:255'];
        }

        $credentials = Validator::make($confirmation, $rules)->validate();
        $valid = RateLimiter::attempt("impersonation-mfa:{$actor->id}", 5, fn (): bool => (
            ! $requiresPassword || Hash::check($credentials['password'], $actor->getAuthPassword())
        ) && $this->provider->verify(Fortify::currentEncrypter()->decrypt($actor->two_factor_secret), $credentials['code']), 60);

        if (! $valid) {
            throw ValidationException::withMessages([
                'code' => ($requiresPassword ? 'Kennwort oder Authenticator-Code ungültig.' : 'Authenticator-Code ungültig.')
                    .' Bei mehreren Fehlversuchen warte eine Minute.',
            ]);
        }
    }
}

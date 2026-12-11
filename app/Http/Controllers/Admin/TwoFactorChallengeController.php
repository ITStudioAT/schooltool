<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TwoFactorChallengeRequest;
use App\Models\User;
use App\Services\AdminPasskeys;
use App\Services\AdminService;
use App\Services\ImpersonationSession;
use App\Services\UserAuthenticator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

class TwoFactorChallengeController extends Controller
{
    private const CHALLENGE_TTL_MINUTES = 10;

    public function __invoke(
        TwoFactorChallengeRequest $request,
        UserAuthenticator $authenticator,
        AdminService $adminService,
        AdminPasskeys $passkeys,
    ): JsonResponse {
        abort_if(Auth::guard('web')->check(), 409, 'Sie sind bereits angemeldet.');

        $user = $this->challengedUser($request);
        $validated = $request->validated();
        $recoveryCode = $validated['recovery_code'] ?? null;

        if ($recoveryCode !== null) {
            $verifiedUser = $authenticator->consumeRecoveryCode($user, $recoveryCode);
            if ($verifiedUser === null) {
                event(new TwoFactorAuthenticationFailed($user));
                $this->invalidFactor('recovery_code');
            }
            $user = $verifiedUser;
        } elseif ($passkeys->required($user)) {
            abort_unless(isset($validated['passkey']), 428, 'Bestätigen Sie Ihre Anmeldung mit einem Passkey oder Wiederherstellungscode.');
            $passkeys->verify($request, $user, 'login', $validated['passkey']);
        } elseif (! isset($validated['code']) || ! $authenticator->verify($user, $validated['code'])) {
            event(new TwoFactorAuthenticationFailed($user));
            $this->invalidFactor('code');
        }

        event(new ValidTwoFactorAuthenticationCodeProvided($user));

        $remember = (bool) $request->session()->get('login.remember', false);
        $redirectUrl = $this->safeIntendedUrl($request->session()->pull('url.intended'));
        $request->session()->forget([
            'login.id',
            'login.remember',
            'login.two_factor_started_at',
            'login.two_factor_credentials',
            'login.context',
        ]);

        $adminService->completeLogin($user, $remember, authenticatorVerified: true);

        return response()->json([
            'step' => 'LOGIN_SUCCESS',
            'auth' => true,
            'redirect_url' => $redirectUrl,
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }

    public function passkeyOptions(Request $request, AdminPasskeys $passkeys): JsonResponse
    {
        abort_if(Auth::guard('web')->check(), 409);
        $user = $this->challengedUser($request);
        abort_unless($passkeys->required($user), 403);

        return response()->json(['options' => $passkeys->options($request, $user, 'login')])->header('Cache-Control', 'private, no-store');
    }

    private function challengedUser(Request $request): User
    {
        $startedAt = (int) $request->session()->get('login.two_factor_started_at', 0);
        $expired = $startedAt === 0 || $startedAt < now()->subMinutes(self::CHALLENGE_TTL_MINUTES)->timestamp;

        if ($expired) {
            $this->clearChallenge($request);
            abort(401, 'Die Zwei-Faktor-Anmeldung ist abgelaufen. Bitte melden Sie sich erneut an.');
        }

        $user = User::query()->find($request->session()->get('login.id'));
        $valid = $user instanceof User
            && $user->is_active
            && $user->confirmed_at
            && $user->hasAdminShellAccess()
            && $user->hasEnabledTwoFactorAuthentication()
            && hash_equals(
                app(ImpersonationSession::class)->credentialFingerprint($user),
                (string) $request->session()->get('login.two_factor_credentials', ''),
            );

        if (! $valid) {
            $this->clearChallenge($request);
            abort(401, 'Die Zwei-Faktor-Anmeldung konnte nicht fortgesetzt werden.');
        }

        return $user;
    }

    private function invalidFactor(string $field): never
    {
        throw ValidationException::withMessages([
            $field => ['Der eingegebene Sicherheitscode ist ungültig.'],
        ]);
    }

    private function clearChallenge(Request $request): void
    {
        $request->session()->forget([
            'login.id',
            'login.remember',
            'login.two_factor_started_at',
            'login.two_factor_credentials',
            'login.context',
        ]);
    }

    private function safeIntendedUrl(mixed $intended): string
    {
        if (! is_string($intended) || $intended === '') {
            return '/admin';
        }

        $parts = parse_url($intended);

        if ($parts === false || isset($parts['host']) && $parts['host'] !== request()->getHost()) {
            return '/admin';
        }

        $path = $parts['path'] ?? '';

        if (! str_starts_with($path, '/admin') || str_starts_with($path, '//')) {
            return '/admin';
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}

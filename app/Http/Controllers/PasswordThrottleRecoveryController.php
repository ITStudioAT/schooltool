<?php

namespace App\Http\Controllers;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use App\Services\ImpersonationSession;
use App\Services\ManagedPasswordThrottleRecovery;
use App\Services\PrivilegedAuthenticatorEnrollment;
use App\Services\UserAuthenticator;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class PasswordThrottleRecoveryController extends Controller
{
    private const PROOF = 'login.password_throttle_proof';

    public function show(AdminService $admin): Response
    {
        return $this->form($admin, 'request');
    }

    public function send(Request $request, AdminService $admin): Response
    {
        $input = $this->credentials($request);
        if (in_array($request->input('method'), ['authenticator', 'support'], true)) {
            return $this->form($admin, $request->input('method'), $input);
        }

        app(Timebox::class)->call(function () use ($admin, $input, $request): void {
            $user = $this->candidate($input);
            $mailbox = $user ? PrivilegedAuthenticatorEnrollment::verifiedMailbox($user) : null;
            if ($user && $mailbox) {
                try {
                    $admin->sendEmailCode($user, AdminEmailCodePurpose::PasswordThrottleRecovery, $mailbox,
                        'Code zur Freigabe der Kennwortanmeldung', $request->session()->getId(), portalMail: true);
                } catch (HttpExceptionInterface $exception) {
                    if ($exception->getStatusCode() !== 429) {
                        report($exception);
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }, 400_000);

        return $this->form($admin, 'verify', $input);
    }

    public function verify(Request $request, AdminEmailCodes $codes, AdminService $admin): Response
    {
        $input = $this->credentials($request);
        if ($request->input('method') === 'support') {
            $token = $request->validate(['token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{32}\z/']])['token'];
            $candidate = $this->candidate($input);
            $user = $candidate ? app(ManagedPasswordThrottleRecovery::class)->redeem($candidate, $token) : null;

            return $user ? $this->grant($request, $admin, $user)
                : $this->form($admin, 'support', $input, 'Der Freigabecode ist ungültig oder abgelaufen.');
        }

        $code = $request->validate(['code' => ['required', 'digits:6']])['code'];
        $user = $this->candidate($input);
        $mailbox = $user ? PrivilegedAuthenticatorEnrollment::verifiedMailbox($user) : null;
        if (! $user || ! $mailbox || ! $codes->verify($user, AdminEmailCodePurpose::PasswordThrottleRecovery, $mailbox, (string) $code, $request->session()->getId())) {
            return $this->form($admin, 'verify', $input, 'Der Bestätigungscode ist falsch oder abgelaufen.');
        }

        return $this->grant($request, $admin, $user);
    }

    public function verifyAuthenticator(Request $request, UserAuthenticator $authenticator, AdminService $admin): Response
    {
        $input = $this->credentials($request);
        $proof = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'authenticator_code' => ['required', 'digits:6'],
        ]);
        $verified = app(Timebox::class)->call(function () use ($authenticator, $input, $proof): ?User {
            $user = $this->candidate($input);
            if (! $user || ! $user->hasEnabledTwoFactorAuthentication() || ! $user->getAuthPassword()
                || ! Hash::check($proof['password'], $user->getAuthPassword())) {
                return null;
            }

            $cache = Cache::store('database');
            $key = 'password-throttle-authenticator:'.$user->id;
            $factor = $cache->lock($key.':lock', 10)->get(function () use ($authenticator, $cache, $key, $proof, $user): ?User {
                $limits = new RateLimiter($cache);
                if ($limits->tooManyAttempts($key, 5)) {
                    return null;
                }
                $limits->hit($key, 300);

                try {
                    if ($authenticator->verify($user, (string) $proof['authenticator_code'])) {
                        $limits->clear($key);

                        return $user;
                    }
                } catch (HttpExceptionInterface $exception) {
                    if (! in_array($exception->getStatusCode(), [423, 429], true)) {
                        throw $exception;
                    }
                }

                return null;
            });

            return $factor instanceof User ? $factor : null;
        }, 600_000);

        return $verified ? $this->grant($request, $admin, $verified)
            : $this->form($admin, 'authenticator', $input, 'Kennwort oder Authenticator-Code ist ungültig. Bei mehreren Fehlversuchen warten Sie bitte einige Minuten.');
    }

    private function grant(Request $request, AdminService $admin, User $user): Response
    {
        $request->session()->regenerate(true);
        $request->session()->put(self::PROOF, [
            'user_id' => $user->id,
            'credentials' => app(ImpersonationSession::class)->credentialFingerprint($user),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return $this->form($admin, 'verified');
    }

    public static function hasProof(Request $request, User $user): bool
    {
        $proof = $request->hasSession() ? $request->session()->get(self::PROOF, []) : [];

        return ($proof['user_id'] ?? null) === $user->id && ($proof['expires_at'] ?? 0) > now()->timestamp
            && hash_equals($proof['credentials'] ?? '', app(ImpersonationSession::class)->credentialFingerprint($user));
    }

    private function candidate(array $input): ?User
    {
        $user = User::query()->where('school_id', $input['school_id'])->where('email', $input['email'])->first();

        return $user && ! $user->isExplicitlyInactive() ? $user : null;
    }

    private function credentials(Request $request): array
    {
        return $request->validate(['school_id' => ['required', 'integer', 'min:1'], 'email' => ['required', 'email', 'max:255']]);
    }

    private function form(AdminService $admin, string $step, array $input = [], ?string $error = null): Response
    {
        return response()->view('homepage.password-throttle-recovery', [
            'step' => $step, 'input' => $input, 'error' => $error, 'schools' => $step === 'request' ? $admin->loginSchools() : [],
        ], $error ? 422 : 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}

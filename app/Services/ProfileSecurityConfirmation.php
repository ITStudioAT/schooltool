<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class ProfileSecurityConfirmation
{
    public const EMAIL = 'email';

    public const PASSWORD = 'password';

    public const SEPA_EXPORT = 'sepa-export';

    public const TEACHING_BACKUP_EXPORT = 'teaching-backup-export';

    public const SPECIALIST_ADMIN_INVITATION = 'specialist-admin-invitation';

    public const TWO_FACTOR = 'two-factor';

    private const PROOF = 'auth.profile_confirmation';

    private const CHALLENGE = 'auth.profile_confirmation_challenge';

    public function __construct(
        private readonly AdminEmailCodes $codes,
        private readonly AdminService $admin,
        private readonly TwoFactorAuthenticationProvider $provider,
        private readonly ImpersonateManager $impersonation,
    ) {}

    /** @return array{confirmed: bool, factor?: string} */
    public function confirm(Request $request, User $user): array
    {
        $this->ensureBrowserIdentity($request, $user);
        $user = $user->fresh() ?? abort(403);
        $this->ensureBrowserIdentity($request, $user);
        $data = $request->validate([
            'purpose' => ['required', 'in:'.implode(',', [
                self::EMAIL, self::PASSWORD, self::SEPA_EXPORT, self::TEACHING_BACKUP_EXPORT, self::SPECIALIST_ADMIN_INVITATION, self::TWO_FACTOR,
            ])],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);
        if (! $user->getAuthPassword() || ! Hash::check($data['password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => 'Das eingegebene Kennwort ist nicht korrekt.']);
        }

        $purpose = $data['purpose'];
        $code = $data['code'] ?? null;
        $session = $request->session();
        $factor = $this->factor($user);
        abort_if((in_array($purpose, [self::SEPA_EXPORT, self::TEACHING_BACKUP_EXPORT, self::SPECIALIST_ADMIN_INVITATION], true)
            || ($purpose === self::PASSWORD && $user->requiresAuthenticator()))
            && $factor !== 'authenticator', 428, 'Richten Sie zuerst Ihre Authenticator-App ein.');
        if ($factor === 'authenticator') {
            if ($code === null) {
                return ['confirmed' => false, 'factor' => $factor];
            }
            if (! $this->provider->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code)) {
                $this->invalidCode();
            }
        } elseif ($factor === 'email') {
            $challengeKey = self::CHALLENGE.'.'.$purpose;
            $context = $session->get($challengeKey);
            if ($code === null) {
                $context = Str::random(40);
                $this->admin->sendEmailCode(
                    $user, AdminEmailCodePurpose::ProfileSecurityConfirmation, $user->email_2fa, 'Sicherheitsänderung bestätigen', $context,
                );
                $session->put($challengeKey, $context);

                return ['confirmed' => false, 'factor' => $factor];
            }
            if (! is_string($context) || ! $this->codes->verify(
                $user, AdminEmailCodePurpose::ProfileSecurityConfirmation, $user->email_2fa, $code, $context,
            )) {
                $this->invalidCode();
            }
            $session->forget($challengeKey);
        }

        $session->regenerate(true);
        $session->passwordConfirmed();
        $session->put(self::PROOF.'.'.$purpose, [
            'identity' => $this->fingerprint($user),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return ['confirmed' => true];
    }

    public function assertConfirmed(Request $request, User $user, string $purpose): void
    {
        $this->ensureBrowserIdentity($request, $user);
        $proof = $request->session()->get(self::PROOF.'.'.$purpose);
        abort_unless(is_array($proof) && ($proof['expires_at'] ?? 0) > now()->timestamp
            && hash_equals($this->fingerprint($user), $proof['identity'] ?? ''), 428,
            'Bestätigen Sie zuerst Ihr aktuelles Kennwort und, falls eingerichtet, Ihren zweiten Faktor.');
    }

    public function requireExistingFactorConfirmation(Request $request, User $user): void
    {
        if ($this->factor($user) !== null) {
            $this->assertConfirmed($request, $user, self::TWO_FACTOR);
        }
    }

    public static function clear(Session $session): void
    {
        $session->forget([self::PROOF, self::CHALLENGE]);
    }

    public function ensureBrowserIdentity(Request $request, User $user): void
    {
        abort_unless($request->hasSession() && ! $this->impersonation->isImpersonating()
            && Auth::guard('web')->id() === $user->getAuthIdentifier() && ! $user->isExplicitlyInactive(),
            403, 'Diese Änderung ist nur im eigenen angemeldeten Browser möglich.');
    }

    private function factor(User $user): ?string
    {
        if ($user->hasEnabledTwoFactorAuthentication()) {
            return 'authenticator';
        }
        if ($user->is_2fa) {
            abort_unless(filled($user->email_2fa) && strcasecmp($user->email, $user->email_2fa) !== 0, 423,
                'Für dieses Konto ist keine gültige zweite E-Mail-Adresse hinterlegt.');

            return 'email';
        }

        return null;
    }

    private function fingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $user->id, $user->school_id, $user->email, $user->getAuthPassword(),
            (bool) $user->is_2fa, $user->email_2fa, $user->auth_session_version,
            $user->hasEnabledTwoFactorAuthentication() ? $user->two_factor_secret : null,
        ], JSON_THROW_ON_ERROR));
    }

    private function invalidCode(): never
    {
        throw ValidationException::withMessages(['code' => 'Der Code ist falsch oder abgelaufen.']);
    }
}

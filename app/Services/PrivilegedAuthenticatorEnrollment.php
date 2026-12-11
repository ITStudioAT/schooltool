<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

class PrivilegedAuthenticatorEnrollment
{
    private const SESSION_KEY = 'login.authenticator_enrollment';

    public function __construct(
        private readonly AdminEmailCodes $codes,
        private readonly TwoFactorAuthenticationProvider $provider,
    ) {}

    public function verifiedAddress(User $user): string
    {
        return self::verifiedMailbox($user)
            ?? abort(423, 'Für die Einrichtung ist eine bestätigte E-Mail-Adresse erforderlich. Wenden Sie sich an die zuständige Administration.');
    }

    public static function verifiedMailbox(User $user): ?string
    {
        $address = $user->is_2fa
            ? ($user->email_2fa_verified_at ? $user->email_2fa : null)
            : ($user->email_verified_at ? $user->email : null);

        return filled($address) ? $address : null;
    }

    public function begin(User $user, string $code, AdminEmailCodePurpose $purpose = AdminEmailCodePurpose::AuthenticatorEnrollment): array
    {
        abort_if(Auth::guard('web')->check() || $user->hasEnabledTwoFactorAuthentication(), 409);

        abort_unless($this->codes->verify(
            $user, $purpose, $this->verifiedAddress($user), $code, session()->getId(),
        ), 422, 'Der E-Mail-Code ist falsch oder abgelaufen.');

        $secretLength = (int) config('fortify-options.two-factor-authentication.secret-length', 16);
        $secret = $this->provider->generateSecretKey($secretLength);
        $encryptedSecret = Fortify::currentEncrypter()->encrypt($secret);
        $user->two_factor_secret = $encryptedSecret;
        session()->regenerate(true);
        session()->forget(['login.id', 'login.remember', 'login.two_factor_started_at', 'login.context']);
        session()->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'credentials' => $this->fingerprint($user),
            'secret' => $encryptedSecret,
            'purpose' => $purpose->value,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return [
            'step' => 'LOGIN_ENROLL_AUTHENTICATOR',
            'qr_code_svg' => $user->twoFactorQrCodeSvg(),
            'manual_key' => $secret,
        ];
    }

    public function confirm(string $code, AdminEmailCodePurpose $purpose = AdminEmailCodePurpose::AuthenticatorEnrollment): User
    {
        abort_if(Auth::guard('web')->check(), 409);
        $pending = session()->get(self::SESSION_KEY, []);
        abort_unless(($pending['expires_at'] ?? 0) > now()->timestamp
            && ($pending['purpose'] ?? AdminEmailCodePurpose::AuthenticatorEnrollment->value) === $purpose->value, 401,
            'Die Einrichtung ist abgelaufen. Melden Sie sich erneut an.');

        $user = DB::transaction(function () use ($pending, $code): User {
            $user = User::query()->lockForUpdate()->find($pending['user_id']);
            abort_unless($user && $user->requiresAuthenticator() && $user->is_active && $user->confirmed_at
                && ! $user->hasEnabledTwoFactorAuthentication()
                && hash_equals($pending['credentials'], $this->fingerprint($user)), 401,
                'Die Einrichtung ist abgelaufen. Melden Sie sich erneut an.');

            if (! $this->provider->verify(Fortify::currentEncrypter()->decrypt($pending['secret']), $code)) {
                throw ValidationException::withMessages(['code' => 'Der Authenticator-Code ist ungültig.']);
            }

            $user->forceFill([
                'two_factor_secret' => $pending['secret'],
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
                    json_encode(Collection::times(8, fn (): string => RecoveryCode::generate())->all(), JSON_THROW_ON_ERROR),
                ),
            ])->save();

            return $user;
        });

        session()->forget(self::SESSION_KEY);
        TwoFactorAuthenticationConfirmed::dispatch($user);

        return $user;
    }

    private function fingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $user->id, $user->school_id, $user->email, $user->email_verified_at,
            $user->email_2fa, $user->email_2fa_verified_at, (bool) $user->is_2fa,
            $user->getAuthPassword(), $user->auth_session_version,
        ], JSON_THROW_ON_ERROR));
    }
}

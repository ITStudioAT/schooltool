<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

class AdminPasskeys
{
    private const PREFIX = 'auth.admin_passkey.';

    public function eligible(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin']) && $user->hasEnabledTwoFactorAuthentication();
    }

    public function required(User $user): bool
    {
        return $this->eligible($user) && $user->hasPasskeysEnabled();
    }

    public function options(Request $request, User $user, string $flow): array
    {
        $options = $flow === 'register'
            ? app(GenerateRegistrationOptions::class)($user)
            : app(GenerateVerificationOptions::class)($user);
        $request->session()->put(self::PREFIX.$flow, [
            'identity' => app(ImpersonationSession::class)->credentialFingerprint($user),
            'expires_at' => now()->addMinutes(2)->timestamp,
            'options' => WebAuthn::toJson($options),
        ]);

        return WebAuthn::toBrowserArray($options);
    }

    public function register(Request $request, User $user, string $name, string $credential): void
    {
        $challenge = $this->consume($request, $user, 'register');
        try {
            app(StorePasskey::class)($user, $name, WebAuthn::fromJson($credential, PublicKeyCredential::class),
                WebAuthn::fromJson($challenge, PublicKeyCredentialCreationOptions::class));
        } catch (Throwable) {
            $this->invalid();
        }
    }

    public function verify(Request $request, User $user, string $flow, string $credential): void
    {
        $challenge = $this->consume($request, $user, $flow);
        try {
            app(VerifyPasskey::class)(WebAuthn::fromJson($credential, PublicKeyCredential::class),
                WebAuthn::fromJson($challenge, PublicKeyCredentialRequestOptions::class), $user);
        } catch (Throwable) {
            $this->invalid();
        }
    }

    private function consume(Request $request, User $user, string $flow): string
    {
        $challenge = $request->session()->pull(self::PREFIX.$flow);
        if (! is_array($challenge) || $challenge['expires_at'] <= now()->timestamp
            || ! hash_equals($challenge['identity'], app(ImpersonationSession::class)->credentialFingerprint($user))
            || ! Cache::store('database')->add('admin-passkey-used:'.hash('sha256', $challenge['options']), true, 120)) {
            $this->invalid();
        }

        return $challenge['options'];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['passkey' => 'Der Passkey konnte nicht bestätigt werden. Bitte starten Sie die Bestätigung erneut.']);
    }
}

<?php

namespace App\Services;

use App\Models\SharedAuthenticator;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

class UserAuthenticator
{
    public function __construct(private readonly TwoFactorAuthenticationProvider $provider) {}

    public function verify(User $user, #[\SensitiveParameter] string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $current = $this->currentAccount($user);
            if ($current === null) {
                return false;
            }

            $factor = $current->authenticator();
            $limiter = $factor instanceof SharedAuthenticator ? $this->limitSharedAttempts($factor) : null;
            if (! $this->verifySecret($factor->two_factor_secret, $code)) {
                return false;
            }

            $prefix = $factor instanceof SharedAuthenticator ? 'shared-authenticator-code:' : 'authenticator-code:';
            $replayKey = $prefix.hash_hmac('sha256', $code, $factor->two_factor_secret);
            $window = (int) config('fortify-options.two-factor-authentication.window', 1);
            if (! Cache::store('database')->add($replayKey, true, max(2, 2 * $window + 2) * 30)) {
                return false;
            }

            if ($limiter !== null) {
                $limiter->clear($this->limiterKey($factor));
            }

            return true;
        });
    }

    public function consumeRecoveryCode(User $user, #[\SensitiveParameter] string $code): ?User
    {
        return DB::transaction(function () use ($user, $code): ?User {
            $current = $this->currentAccount($user);
            if ($current === null) {
                return null;
            }

            $factor = $current;
            if ($current->shared_authenticator_id !== null) {
                $factor = $current->authenticator();
                $this->limitSharedAttempts($factor);
            }

            $codes = $current->recoveryCodes();
            $matchingIndex = collect($codes)->search(fn (mixed $stored): bool => is_string($stored) && hash_equals($stored, $code));
            if ($matchingIndex === false) {
                return null;
            }

            $codes[$matchingIndex] = RecoveryCode::generate();
            $factor->forceFill(['two_factor_recovery_codes' => self::encryptCodes($codes)])->save();
            if ($factor instanceof SharedAuthenticator) {
                (new RateLimiter(Cache::store('database')))->clear($this->limiterKey($factor));
            }
            RecoveryCodeReplaced::dispatch($current, $code);

            return $current;
        });
    }

    public function lockShared(User $user): SharedAuthenticator
    {
        $factor = $user->sharedAuthenticator()->lockForUpdate()->firstOrFail();
        abort_unless($factor->belongsToInstallation(), 423, 'Dieser Authenticator gehört zu einer anderen Schooltool-Installation.');

        return $factor;
    }

    public function newSecret(): string
    {
        return $this->provider->generateSecretKey((int) config('fortify-options.two-factor-authentication.secret-length', 16));
    }

    public function verifySecret(#[\SensitiveParameter] string $encryptedSecret, #[\SensitiveParameter] string $code): bool
    {
        return $this->provider->verify(Fortify::currentEncrypter()->decrypt($encryptedSecret), $code);
    }

    public static function newRecoveryCodes(): string
    {
        return self::encryptCodes(Collection::times(8, fn (): string => RecoveryCode::generate())->all());
    }

    public function setAccountFactor(User $user, ?SharedAuthenticator $factor, #[\SensitiveParameter] array $standalone): void
    {
        $user->forceFill($standalone + [
            'shared_authenticator_id' => $factor?->getKey(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'auth_session_version' => (string) Str::uuid(),
            'remember_token' => null,
        ])->save();
        $user->unsetRelation('sharedAuthenticator');
        $user->tokens()->delete();
    }

    private static function encryptCodes(#[\SensitiveParameter] array $codes): string
    {
        return Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR));
    }

    private function currentAccount(User $user): ?User
    {
        $current = User::query()->lockForUpdate()->find($user->getKey());
        if ($current?->shared_authenticator_id !== null) {
            $current->setRelation('sharedAuthenticator', $this->lockShared($current));
        }
        $fingerprint = app(ImpersonationSession::class);
        if (! $current || $current->isExplicitlyInactive() || ! $current->hasEnabledTwoFactorAuthentication()
            || ! hash_equals($fingerprint->credentialFingerprint($user), $fingerprint->credentialFingerprint($current))) {
            return null;
        }

        return $current;
    }

    private function limitSharedAttempts(SharedAuthenticator $factor): RateLimiter
    {
        $limiter = new RateLimiter(Cache::store('database'));
        $key = $this->limiterKey($factor);
        abort_if($limiter->tooManyAttempts($key, 5), 429, 'Zu viele Versuche für den gemeinsamen Authenticator.');
        $limiter->hit($key, 60);

        return $limiter;
    }

    private function limiterKey(SharedAuthenticator $factor): string
    {
        return 'shared-authenticator-attempts:'.$factor->getKey();
    }
}

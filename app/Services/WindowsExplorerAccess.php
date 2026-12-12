<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WindowsExplorerAccess
{
    private const TokenMinutes = 10;

    public function start(string $deviceHash, string $deviceKey, ?string $deviceName): array
    {
        abort_unless($this->publicKey($deviceKey) !== null, 422, 'Ungültiger Geräteschlüssel.');
        $this->connections()->where('expires_at', '<=', now())->limit(100)->delete();

        $id = Str::uuid()->toString();
        $code = strtoupper(bin2hex(random_bytes(6)));
        $this->connections()->insert([
            'id' => $id,
            'approval_code' => $code,
            'device_hash' => $deviceHash,
            'device_key' => $deviceKey,
            'device_name' => $deviceName,
            'expires_at' => now()->addMinutes(10),
        ]);

        return ['id' => $id, 'code' => $code];
    }

    public function approve(User $user, string $root, string $code): bool
    {
        return $this->active()
            ->where('approval_code', strtoupper($code))
            ->whereNull('user_id')
            ->whereNotNull('device_key')
            ->update([
                'user_id' => $user->getKey(), 'root_hash' => $this->rootHash($root),
                'credential_hash' => $this->credentialHash($user),
            ]) === 1;
    }

    public function claim(string $id, string $deviceSecret): ?array
    {
        return DB::transaction(function () use ($id, $deviceSecret): ?array {
            $grant = $this->unexpired()->where('id', $id)->whereNotNull('device_hash')->whereNotNull('device_key')->lockForUpdate()->first();
            abort_unless($grant && hash_equals($grant->device_hash, hash('sha256', $deviceSecret)), 401);
            $this->requireNotRevoked($grant->revoked_at);
            if ($grant->user_id === null) {
                return null;
            }
            $user = User::find($grant->user_id);
            abort_unless($user && $this->isEligible($user) && $this->matchesCredentials($grant->credential_hash, $user), 403);

            $token = bin2hex(random_bytes(32));
            $this->connections()->where('id', $id)->update([
                'access_hash' => hash('sha256', $token),
                'access_expires_at' => now()->addMinutes(self::TokenMinutes),
                'approval_code' => null,
                'device_hash' => null,
                'expires_at' => now()->addDays(7),
            ]);

            return [
                'token' => $token,
                'device_id' => $id,
                'expires_in' => self::TokenMinutes * 60,
            ];
        });
    }

    public function challenge(string $id): string
    {
        // Requesting a challenge neither changes an active device nor reveals whether the ID exists.
        return Crypt::encryptString(json_encode([$id, Str::random(48), now()->addMinutes(2)->timestamp], JSON_THROW_ON_ERROR));
    }

    /** @return array{token: string, expires_in: int} */
    public function renew(string $id, string $challenge, string $signature): array
    {
        try {
            $proof = json_decode(Crypt::decryptString($challenge), true);
        } catch (DecryptException) {
            abort(401);
        }
        abort_unless(is_array($proof) && ($proof[0] ?? null) === $id && is_string($proof[1] ?? null)
            && is_int($proof[2] ?? null) && $proof[2] > now()->timestamp, 401);

        return DB::transaction(function () use ($id, $challenge, $signature, $proof): array {
            $grant = $this->unexpired()->where('id', $id)->whereNotNull('access_hash')
                ->whereNotNull('device_key')->lockForUpdate()->first();
            abort_unless($grant, 401);
            $key = $this->publicKey($grant->device_key);
            $bytes = base64_decode($signature, true);
            abort_unless($key !== null && is_string($bytes) && strlen($bytes) === 256
                && openssl_verify('schooltool-explorer-refresh-v1:'.$id.':'.$challenge, $bytes, $key, OPENSSL_ALGO_SHA256) === 1, 401);
            $this->requireNotRevoked($grant->revoked_at);
            $user = User::find($grant->user_id);
            abort_unless($user && $this->isEligible($user), 403);
            abort_unless($this->matchesCredentials($grant->credential_hash, $user), 401, 'Windows-Zugriff widerrufen.',
                ['X-Schooltool-Access' => 'revoked']);
            $now = now();
            $expiresIn = min(self::TokenMinutes * 60, Carbon::parse($grant->expires_at)->timestamp - $now->timestamp);
            abort_unless($expiresIn > 0 && $proof[2] > $now->timestamp
                && Cache::store('database')->add('windows-explorer:proof:'.$proof[1], true, now()->setTimestamp($proof[2])), 401);

            $token = bin2hex(random_bytes(32));
            $this->connections()->where('id', $id)->update([
                'previous_access_hash' => $grant->access_hash,
                'previous_access_expires_at' => $grant->access_expires_at,
                'access_hash' => hash('sha256', $token),
                'access_expires_at' => $now->addSeconds($expiresIn),
            ]);

            return ['token' => $token, 'expires_in' => $expiresIn];
        });
    }

    private function publicKey(string $key): ?\OpenSSLAsymmetricKey
    {
        $modulus = base64_decode($key, true);
        if (! is_string($modulus) || strlen($modulus) !== 256 || ord($modulus[0]) < 128 || (ord($modulus[255]) & 1) !== 1) {
            return null;
        }

        // PKCS#1 DER encoding for an unsigned 2048-bit RSA modulus and the
        // Windows CNG public exponent 65537.
        $der = "\x30\x82\x01\x0a\x02\x82\x01\x01\x00".$modulus."\x02\x03\x01\x00\x01";
        $pem = "-----BEGIN RSA PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END RSA PUBLIC KEY-----\n";

        return openssl_pkey_get_public($pem) ?: null;
    }

    /** @return array{User, string} */
    public function owner(Request $request): array
    {
        $grant = $this->signedGrant($request);
        $this->requireNotRevoked($grant->revoked_at);
        $user = User::find($grant->user_id);
        abort_unless($user && $this->isEligible($user), 403);
        abort_unless($this->matchesCredentials($grant->credential_hash, $user), 401, 'Windows-Zugriff widerrufen.',
            ['X-Schooltool-Access' => 'revoked']);

        return [$user, $grant->root_hash];
    }

    public function revoke(User $user): void
    {
        $this->active()->where('user_id', $user->getKey())->update(['revoked_at' => now()]);
    }

    public function revokeDevice(Request $request): void
    {
        $grant = $this->signedGrant($request);
        $this->active()->where('id', $grant->id)->update(['revoked_at' => now()]);
    }

    private function signedGrant(Request $request): object
    {
        $token = $request->bearerToken();
        $grant = $this->tokenGrants($token)->first();
        abort_unless($grant, 401);

        $timestamp = (string) $request->header('X-Schooltool-Device-Time');
        $nonce = (string) $request->header('X-Schooltool-Device-Nonce');
        $signature = (string) $request->header('X-Schooltool-Device-Signature');
        abort_unless(preg_match('/\A[0-9]{10}\z/', $timestamp) && abs(now()->timestamp - (int) $timestamp) <= 45
            && preg_match('/\A[a-f0-9]{32}\z/', $nonce) && strlen($signature) === 344, 401);
        $bytes = base64_decode($signature, true);
        $key = $this->publicKey($grant->device_key);
        $message = implode("\n", ['schooltool-explorer-request-v1', $request->method(), $request->route()->getName(),
            hash('sha256', $token), hash('sha256', $request->getContent()), $timestamp, $nonce]);
        abort_unless($key && is_string($bytes) && strlen($bytes) === 256
            && openssl_verify($message, $bytes, $key, OPENSSL_ALGO_SHA256) === 1, 401);

        $cache = Cache::store('database');
        $replayKey = 'windows-explorer-request-proofs:'.$grant->id;
        try {
            $accepted = $cache->lock($replayKey.':lock', 5)->block(1, function () use ($cache, $replayKey, $nonce, $timestamp): bool {
                $now = now()->timestamp;
                $proofs = array_filter($cache->get($replayKey, []), static fn (int $until): bool => $until >= $now);
                if (isset($proofs[$nonce]) || (int) $timestamp + 45 < $now || count($proofs) >= 1000) {
                    return false;
                }
                $proofs[$nonce] = (int) $timestamp + 45;

                return $cache->put($replayKey, $proofs, 91);
            });
        } catch (LockTimeoutException) {
            abort(429, 'Bitte versuchen Sie es erneut.', ['Retry-After' => '1']);
        }
        abort_unless($accepted, 401);

        return $grant;
    }

    public function revokeOwnedDevice(User $user, string $id): void
    {
        abort_unless($this->active()->where('user_id', $user->getKey())->where('id', $id)->update(['revoked_at' => now()]) === 1, 404);
    }

    public function devices(User $user): array
    {
        return $this->active()->where('user_id', $user->getKey())->whereNotNull('access_hash')
            ->whereNotNull('device_key')->whereNotNull('access_expires_at')
            ->orderByDesc('expires_at')->get(['id', 'device_name', 'expires_at'])->all();
    }

    private function tokenGrants(?string $token): Builder
    {
        $hash = $this->accessHash($token);

        return $this->unexpired()->whereNotNull('device_key')->whereNotNull('access_expires_at')->where(fn (Builder $query) => $query
            ->where(fn (Builder $current) => $current->where('access_hash', $hash)->where('access_expires_at', '>', now()))
            ->orWhere(fn (Builder $previous) => $previous->where('previous_access_hash', $hash)->where('previous_access_expires_at', '>', now())));
    }

    private function accessHash(?string $token): string
    {
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 401);

        return hash('sha256', $token);
    }

    public function state(User $user): string
    {
        $grants = $this->unexpired()->where('user_id', $user->getKey());
        $state = $grants
            ->selectRaw(
                'CASE WHEN revoked_at IS NOT NULL OR credential_hash IS NULL OR credential_hash <> ? THEN 3 WHEN access_hash IS NULL THEN 2 ELSE 1 END AS access_state',
                [$this->credentialHash($user)],
            )
            ->orderBy('access_state')
            ->value('access_state');

        return match ((int) $state) {
            1 => 'active',
            2 => 'pending',
            3 => 'revoked',
            default => 'none',
        };
    }

    private function requireNotRevoked(?string $revokedAt): void
    {
        abort_if($revokedAt !== null, 401, 'Windows-Zugriff widerrufen.', ['X-Schooltool-Access' => 'revoked']);
    }

    public function isEligible(User $user): bool
    {
        return $user->is_active && filled($user->confirmed_at) && $user->hasRole('super_admin')
            && $user->hasEnabledTwoFactorAuthentication()
            && ($user->shared_authenticator_id === null || $user->authenticator()->belongsToInstallation());
    }

    private function matchesCredentials(?string $hash, User $user): bool
    {
        return $hash !== null && hash_equals($hash, $this->credentialHash($user));
    }

    private function credentialHash(User $user): string
    {
        $factor = $user->authenticator();

        return hash_hmac('sha256', json_encode([
            $user->id, $user->school_id, $user->getAuthPassword(), $user->auth_session_version,
            $user->email_2fa, $factor->two_factor_secret, $factor->two_factor_confirmed_at, $factor->two_factor_recovery_codes,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function rootHash(string $root): string
    {
        return hash('sha256', $root);
    }

    private function active(): Builder
    {
        return $this->unexpired()->whereNull('revoked_at');
    }

    private function unexpired(): Builder
    {
        return $this->connections()->where('expires_at', '>', now());
    }

    private function connections(): Builder
    {
        return DB::table('windows_explorer_access');
    }
}

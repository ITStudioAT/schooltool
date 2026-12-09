<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WindowsExplorerAccess
{
    public function start(string $deviceHash): array
    {
        $this->connections()->where('expires_at', '<=', now())->limit(100)->delete();

        $id = Str::uuid()->toString();
        $code = strtoupper(bin2hex(random_bytes(6)));
        $this->connections()->insert([
            'id' => $id,
            'approval_code' => $code,
            'device_hash' => $deviceHash,
            'expires_at' => now()->addMinutes(10),
        ]);

        return ['id' => $id, 'code' => $code];
    }

    public function approve(User $user, string $root, string $code): bool
    {
        return $this->active()
            ->where('approval_code', strtoupper($code))
            ->whereNull('user_id')
            ->update([
                'user_id' => $user->getKey(), 'root_hash' => $this->rootHash($root),
                'credential_hash' => $this->credentialHash($user),
            ]) === 1;
    }

    public function claim(string $id, string $deviceSecret): ?string
    {
        return DB::transaction(function () use ($id, $deviceSecret): ?string {
            $grant = $this->unexpired()->where('id', $id)->whereNotNull('device_hash')->lockForUpdate()->first();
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
                'approval_code' => null,
                'device_hash' => null,
                'expires_at' => now()->addDays(7),
            ]);

            return $token;
        });
    }

    /** @return array{User, string} */
    public function owner(?string $token): array
    {
        $grant = $this->unexpired()->where('access_hash', $this->accessHash($token))->first();
        abort_unless($grant, 401);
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

    public function revokeDevice(?string $token): void
    {
        $grants = $this->unexpired()->where('access_hash', $this->accessHash($token));
        if ((clone $grants)->whereNull('revoked_at')->update(['revoked_at' => now()]) === 0) {
            abort_unless($grants->exists(), 401);
        }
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
            && $user->hasEnabledTwoFactorAuthentication();
    }

    private function matchesCredentials(?string $hash, User $user): bool
    {
        return $hash !== null && hash_equals($hash, $this->credentialHash($user));
    }

    private function credentialHash(User $user): string
    {
        return hash_hmac('sha256', json_encode([
            $user->id, $user->school_id, $user->getAuthPassword(), $user->auth_session_version,
            $user->email_2fa, $user->two_factor_secret, $user->two_factor_confirmed_at, $user->two_factor_recovery_codes,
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

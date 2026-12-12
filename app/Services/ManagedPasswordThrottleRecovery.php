<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ManagedPasswordThrottleRecovery
{
    private const LIFETIME_MINUTES = 10;

    public function __construct(
        private readonly ProfileSecurityConfirmation $profileSecurity,
        private readonly ImpersonationSession $security,
        private readonly UserService $accounts,
    ) {}

    public function eligible(User $actor, User $target): bool
    {
        return $actor->isNot($target) && ! $target->isExplicitlyInactive()
            && filled($target->getAuthPassword())
            && Gate::forUser($actor)->allows('updateManagedAccount', [$target, (int) $target->school_id]);
    }

    /** @return array{school_id: int, state: string} */
    public function confirmationContext(User $actor, User $target): array
    {
        abort_unless($this->eligible($actor, $target), 403);

        return ['school_id' => (int) $target->school_id, 'state' => $this->security->credentialFingerprint($target)];
    }

    public function issue(Request $request, User $actor, string $account, int $schoolId): string
    {
        return DB::transaction(function () use ($request, $actor, $account, $schoolId): string {
            $target = User::query()->where('school_id', $schoolId)->lockForUpdate()->findOrFail($account);
            $actor = $actor->fresh() ?? abort(403);
            $context = $this->confirmationContext($actor, $target);
            $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::MANAGED_PASSWORD_THROTTLE_RECOVERY,
                targetId: $target->id, consume: true, context: $context);

            $token = Str::random(32);
            $expiry = now()->addMinutes(self::LIFETIME_MINUTES);
            $cache = Cache::store('database');
            $key = $this->key($target);
            abort_unless($cache->add($key.':issued', true, now()->addMinute()), 429);
            abort_unless($cache->put($key, [
                'digest' => hash('sha256', $token),
                'target_state' => $context['state'],
                'actor_id' => $actor->id,
                'actor_state' => $this->security->credentialFingerprint($actor),
                'expires_at' => $expiry->timestamp,
            ], $expiry), 503);

            $this->accounts->recordSecurityEvent($actor, 'password_throttle_recovery_issued', $target->id, [], [], $schoolId);

            return $token;
        });
    }

    public function redeem(User $target, #[\SensitiveParameter] string $token): ?User
    {
        return DB::transaction(function () use ($target, $token): ?User {
            $target = User::query()->lockForUpdate()->find($target->id);
            if (! $target || $target->isExplicitlyInactive()) {
                return null;
            }

            $cache = Cache::store('database');
            $key = $this->key($target);
            $grant = $cache->get($key);
            if (! is_array($grant) || $grant['expires_at'] <= now()->timestamp
                || ! hash_equals($grant['digest'], hash('sha256', $token))
                || ! hash_equals($grant['target_state'], $this->security->credentialFingerprint($target))) {
                return null;
            }

            $actor = User::query()->find($grant['actor_id']);
            if (! $actor || $actor->isExplicitlyInactive() || ! $this->eligible($actor, $target)
                || ! hash_equals($grant['actor_state'], $this->security->credentialFingerprint($actor))) {
                return null;
            }

            abort_unless($cache->forget($key), 409);
            $this->accounts->recordSecurityEvent($actor, 'password_throttle_recovery_redeemed', $target->id, [], [], (int) $target->school_id);

            return $target;
        });
    }

    private function key(User $target): string
    {
        return 'managed-password-throttle-recovery:'.$target->id;
    }
}

<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UserHopperService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadHopperAccounts(User $user): array
    {
        return $this->verifiedLinkedAccounts($user)
            ->map(fn (User $account) => $this->hopperAccountPayload($account))
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, User>
     */
    public function switchableAccountUsers(User $user, ?Request $browser = null): Collection
    {
        return $this->verifiedLinkedAccounts($user)
            ->filter(fn (User $target): bool => ! $this->requiresTwoFactor($target)
                || ($browser !== null && app(HopperAuthentication::class)->hasFreshAccountProofs($browser, $user, $target)))
            ->values();
    }

    /** @return Collection<int, User> */
    public function verifiedLinkedAccounts(User $user): Collection
    {
        $user = $user->fresh();

        return $user === null ? collect() : $this->verifiedLinkedAccountsFromCurrentState($user);
    }

    /** @return Collection<int, User> */
    public function linkedAccountsWithSameVerifiedEmail(User $user): Collection
    {
        $user = $user->fresh();
        if ($user === null || ! $user->email_verified_at) {
            return collect();
        }

        $email = trim((string) $user->email);
        if ($email === '') {
            return collect();
        }

        return $this->verifiedLinkedAccountsFromCurrentState($user)
            ->filter(fn (User $account): bool => $account->email_verified_at
                && strcasecmp($email, trim((string) $account->email)) === 0)
            ->values();
    }

    /** @return Collection<int, User> */
    private function verifiedLinkedAccountsFromCurrentState(User $user): Collection
    {
        if (! $this->isActiveHopperTarget($user)) {
            return collect();
        }

        $authentication = app(HopperAuthentication::class);

        return $this->availableHopperTargets($this->normalizeHopperAccountIds($user->hopper_account_ids))
            ->filter(fn (User $account): bool => $authentication->verifiedLink($user, $account))
            ->values();
    }

    /**
     * @param  list<int>  $accountIds
     * @return Collection<int, User>
     */
    private function availableHopperTargets(array $accountIds): Collection
    {
        if ($accountIds === []) {
            return collect();
        }

        return User::query()
            ->with(['roles', 'selectedSchool'])
            ->whereIn('id', $accountIds)
            ->get()
            ->filter(fn (User $target): bool => $this->canUseAsHopperTarget($target));
    }

    public function storeHopperAccount(User $user, User $targetUser): void
    {
        if ($user->id === $targetUser->id) {
            abort(422, 'Das aktuelle Konto kann nicht als Hopper-Konto gespeichert werden.');
        }

        if (! $this->canUseAsHopperTarget($targetUser)) {
            abort(422, 'Dieses Konto kann nicht für den Schnellwechsel verwendet werden.');
        }

        DB::transaction(function () use ($user, $targetUser) {
            $freshUser = $user->fresh(['roles']);
            $freshTargetUser = $targetUser->fresh(['roles']);

            if (! $freshUser || ! $freshTargetUser) {
                abort(404, 'Das ausgewählte Konto wurde nicht gefunden.');
            }

            $userAccountIds = $this->normalizeHopperAccountIds($freshUser->hopper_account_ids);
            if (! in_array($freshTargetUser->id, $userAccountIds, true)) {
                $userAccountIds[] = $freshTargetUser->id;
            }

            $targetAccountIds = $this->normalizeHopperAccountIds($freshTargetUser->hopper_account_ids);
            if (! in_array($freshUser->id, $targetAccountIds, true)) {
                $targetAccountIds[] = $freshUser->id;
            }

            $freshUser->forceFill([
                'hopper_account_ids' => array_values($userAccountIds),
            ])->save();

            $freshTargetUser->forceFill([
                'hopper_account_ids' => array_values($targetAccountIds),
            ])->save();
        });

    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function removeHopperAccount(User $user, int $targetUserId): array
    {
        DB::transaction(function () use ($user, $targetUserId) {
            $accounts = User::query()->whereIn('id', [$user->id, $targetUserId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $freshUser = $accounts->get($user->id);
            if (! $freshUser) {
                abort(404, 'Das aktuelle Konto wurde nicht gefunden.');
            }

            $userAccountIds = collect($this->normalizeHopperAccountIds($freshUser->hopper_account_ids))
                ->reject(fn (int $accountId) => $accountId === $targetUserId)
                ->values()
                ->all();

            $freshUser->forceFill([
                'hopper_account_ids' => $userAccountIds,
            ])->save();

            $targetUser = $accounts->get($targetUserId);
            if (! $targetUser) {
                return;
            }

            $targetAccountIds = collect($this->normalizeHopperAccountIds($targetUser->hopper_account_ids))
                ->reject(fn (int $accountId) => $accountId === $freshUser->id)
                ->values()
                ->all();

            $targetUser->forceFill([
                'hopper_account_ids' => $targetAccountIds,
            ])->save();
            app(HopperAuthentication::class)->revokeVerifiedLink($freshUser->id, $targetUser->id);
        });

        $refreshedUser = $user->fresh();

        return $this->loadHopperAccounts($refreshedUser instanceof User ? $refreshedUser : $user);
    }

    public function linkedHopperTarget(User $user, int $targetUserId): User
    {
        $accountIds = $this->normalizeHopperAccountIds($user->hopper_account_ids);
        if (! in_array($targetUserId, $accountIds, true)) {
            abort(403, 'Wechsel zu diesem Hopper-Konto ist nicht erlaubt.');
        }

        $targetUser = User::query()
            ->with(['roles', 'selectedSchool'])
            ->find($targetUserId);

        abort_unless($targetUser && app(HopperAuthentication::class)->verifiedLink($user, $targetUser), 403,
            'Bestätigen Sie dieses Konto erneut über „Konto hinzufügen“.');

        return $targetUser;
    }

    public function canUseAsHopperTarget(User $user): bool
    {
        return $user->hasAdminShellAccess();
    }

    private function isActiveHopperTarget(User $target): bool
    {
        return (bool) $target->is_active && filled($target->confirmed_at);
    }

    private function requiresTwoFactor(User $target): bool
    {
        return $target->requiresAuthenticator() || $target->hasEnabledTwoFactorAuthentication() || (bool) $target->is_2fa;
    }

    /**
     * @return array<string, mixed>
     */
    private function hopperAccountPayload(User $user): array
    {
        $school = $user->selectedSchool;
        $schoolLabel = trim((string) ($school?->long_name ?: $school?->short_name));

        return [
            'id' => (int) $user->id,
            'school_id' => (int) $user->school_id,
            'school_label' => $schoolLabel !== '' ? $schoolLabel : ('Schule #'.(int) $user->school_id),
            'email' => (string) $user->email,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'full_name' => $user->full_name,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function normalizeHopperAccountIds(mixed $value): array
    {
        return collect(is_array($value) ? $value : [])
            ->map(fn ($accountId) => is_numeric($accountId) ? (int) $accountId : 0)
            ->filter(fn (int $accountId) => $accountId > 0)
            ->unique()
            ->values()
            ->all();
    }
}

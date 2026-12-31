<?php

namespace App\Services\MaterialsV2;

use App\Models\MaterialV2Item;
use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\AdminNavigationService;
use App\Services\LicenceService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\UserHopperService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class MaterialV2ReadScope
{
    /** @param Collection<int, User> $accounts */
    private function __construct(private Collection $accounts) {}

    public static function forAccount(User $user): self
    {
        return new self(collect([$user]));
    }

    public static function includingHopperAccounts(User $user): self
    {
        $apiRoles = app(AccessScopeService::class)->roleNamesForScope('materials_access');
        $linkedAccountRoles = AdminNavigationService::MATERIALS_LINKED_ACCOUNT_ROLES;
        $apiOnlyRoles = array_diff($apiRoles, $linkedAccountRoles);
        $visibility = app(SchoolToolModuleStatusService::class);
        $licences = app(LicenceService::class);
        $linkedAccounts = app(UserHopperService::class)->switchableAccountUsers($user)
            ->filter(fn (User $target): bool => $target->selectedSchool !== null
                && $target->hasAnyRole($linkedAccountRoles)
                && $visibility->adminVisibleForModule('materials', $target->selectedSchool, $target)
                && $licences->toolAccessStatusForUser($target, $target->selectedSchool, 'Materialientool', $apiRoles) === 'active'
                && (! $target->hasAnyRole($apiOnlyRoles)
                    || $licences->toolAccessStatusForUser($target, $target->selectedSchool, 'Materialientool', $linkedAccountRoles) === 'active'));

        return new self($linkedAccounts->prepend($user)->unique('id'));
    }

    public function constrain(Builder|QueryBuilder $query): void
    {
        $query->where(function (Builder|QueryBuilder $owners): void {
            foreach ($this->accounts as $account) {
                $owners->orWhere(fn (Builder|QueryBuilder $owner) => $owner->where([
                    'school_id' => $account->school_id,
                    'user_id' => $account->id,
                ]));
            }
        });
    }

    public function forSchool(?int $schoolId): self
    {
        if ($schoolId === null) {
            return $this;
        }

        $accounts = $this->accounts->filter(fn (User $account): bool => (int) $account->school_id === $schoolId);
        if ($accounts->isEmpty()) {
            throw ValidationException::withMessages([
                'source_school_id' => 'Für diese Quellschule sind keine Materialien zugänglich.',
            ]);
        }

        return new self($accounts);
    }

    public function allows(MaterialV2Item $item): bool
    {
        return $this->accounts->contains(fn (User $account): bool => (int) $item->user_id === (int) $account->id
            && (int) $item->school_id === (int) $account->school_id);
    }

    public function includesLinkedAccounts(): bool
    {
        return $this->accounts->count() > 1;
    }

    /** @return list<array{id:int,name:string}> */
    public function schools(): array
    {
        return $this->accounts->pluck('selectedSchool')
            ->filter()
            ->unique('id')
            ->map(fn ($school): array => [
                'id' => (int) $school->id,
                'name' => $school->long_name ?: ($school->short_name ?: "Schule #{$school->id}"),
            ])
            ->values()
            ->all();
    }
}

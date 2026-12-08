<?php

namespace App\Services\MaterialsV2;

use App\Models\MaterialV2Item;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Scout\Engines\CollectionEngine;
use Laravel\Scout\Engines\DatabaseEngine;

class MaterialV2ScoutSearchService
{
    /** @param list<string> $systemCategories */
    public function search(
        User $user,
        string $search,
        int $page,
        int $perPage,
        string $category = '',
        int $clusterId = 0,
        string $reminderFrom = '',
        string $reminderTo = '',
        string $reminderOrder = '',
        ?MaterialV2ReadScope $readScope = null,
        string $systemCategory = '',
        string $customCategory = '',
        bool $orderByTitle = false,
        array $systemCategories = [],
    ): LengthAwarePaginator {
        $scope = $readScope ?? MaterialV2ReadScope::forAccount($user);
        $normalizedSearch = Str::squish($search);
        $normalizedCategory = Str::squish($category);
        $categories = app(MaterialV2CategoryService::class);
        $reminders = ($systemCategories ?: [$systemCategory ?: $categories->systemCategoryFromName($normalizedCategory)])
            === [MaterialV2CategoryService::REMINDER_CATEGORY];
        $orderByTitle = $orderByTitle && ! $reminders;
        $filter = function (Builder $query) use (
            $scope, $categories, $normalizedCategory, $systemCategory, $customCategory, $clusterId, $reminderFrom, $reminderTo, $systemCategories,
        ): void {
            $scope->constrain($query);
            $categories->filterItems($query, $normalizedCategory, $systemCategory, $customCategory, $systemCategories);
            $this->applyFilters($query, $clusterId, $reminderFrom, $reminderTo);
        };

        if ($normalizedSearch === '') {
            $query = MaterialV2Item::query();
            $filter($query);

            return $this->browse(
                query: $query,
                page: $page,
                perPage: $perPage,
                reminders: $reminders,
                reminderOrder: $reminderOrder,
                orderByTitle: $orderByTitle,
            );
        }

        $engine = (new MaterialV2Item)->searchableUsing();
        // External indexes can calculate pagination totals before the SQL owner filter runs.
        if (! $engine instanceof DatabaseEngine && ! $engine instanceof CollectionEngine) {
            return app(MaterialV2SearchService::class)->search(
                user: $user,
                search: $search,
                page: $page,
                perPage: $perPage,
                category: $category,
                clusterId: $clusterId,
                reminderFrom: $reminderFrom,
                reminderTo: $reminderTo,
                reminderOrder: $reminderOrder,
                readScope: $scope,
                systemCategory: $systemCategory,
                customCategory: $customCategory,
                orderByTitle: $orderByTitle,
                systemCategories: $systemCategories,
            );
        }

        $searchQuery = MaterialV2Item::search($normalizedSearch, $engine instanceof CollectionEngine ? $filter : null)
            ->query($filter);

        if ($orderByTitle) {
            $searchQuery->orderBy('title')->orderByDesc('id');
        }

        return $searchQuery->paginate($perPage, 'page', $page);
    }

    private function browse(
        Builder $query,
        int $page,
        int $perPage,
        bool $reminders,
        string $reminderOrder,
        bool $orderByTitle,
    ): LengthAwarePaginator {
        if ($reminders && in_array($reminderOrder, ['asc', 'desc'], true)) {
            return $query
                ->orderBy('reminder_date', $reminderOrder)
                ->orderBy('reminder_time', $reminderOrder)
                ->latest('id')
                ->paginate($perPage, page: $page);
        }

        if ($reminders) {
            return $query
                ->orderByRaw('CASE WHEN reminder_date >= ? THEN 0 ELSE 1 END', [now()->toDateString()])
                ->orderByRaw(
                    'CASE WHEN reminder_date >= ? THEN reminder_date END ASC',
                    [now()->toDateString()],
                )
                ->orderByRaw(
                    'CASE WHEN reminder_date < ? THEN reminder_date END DESC',
                    [now()->toDateString()],
                )
                ->orderBy('reminder_time')
                ->latest('id')
                ->paginate($perPage, page: $page);
        }

        return $query
            ->when($orderByTitle, fn (Builder $query) => $query->orderBy('title')->orderByDesc('id'), fn (Builder $query) => $query->latest())
            ->paginate($perPage, page: $page);
    }

    private function applyFilters(
        Builder $query,
        int $clusterId,
        string $reminderFrom,
        string $reminderTo,
    ): void {
        $query
            ->with(['attachments', 'automaticTagSuggestions', 'cluster'])
            ->when(
                $clusterId > 0,
                fn (Builder $query): Builder => $query->where('material_v2_cluster_id', $clusterId),
            )
            ->when(
                $reminderFrom !== '',
                fn (Builder $query): Builder => $query->whereDate('reminder_date', '>=', $reminderFrom),
            )
            ->when(
                $reminderTo !== '',
                fn (Builder $query): Builder => $query->whereDate('reminder_date', '<=', $reminderTo),
            );
    }
}

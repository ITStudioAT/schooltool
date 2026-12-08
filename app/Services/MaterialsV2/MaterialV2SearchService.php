<?php

namespace App\Services\MaterialsV2;

use App\Models\MaterialV2Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class MaterialV2SearchService
{
    public function __construct(private MaterialV2CategoryService $categories) {}

    private const MAX_FUZZY_CANDIDATES = 500;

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
        $query = MaterialV2Item::query()->with(['attachments', 'automaticTagSuggestions', 'cluster']);
        ($readScope ?? MaterialV2ReadScope::forAccount($user))->constrain($query);

        $normalizedCategory = Str::squish($category);
        $this->categories->filterItems($query, $normalizedCategory, $systemCategory, $customCategory, $systemCategories);
        $reminderCategory = ($systemCategories ?: [$systemCategory ?: $this->categories->systemCategoryFromName($normalizedCategory)])
            === [MaterialV2CategoryService::REMINDER_CATEGORY];
        $orderByTitle = $orderByTitle && ! $reminderCategory;

        if ($clusterId > 0) {
            $query->where('material_v2_cluster_id', $clusterId);
        }

        if ($reminderFrom !== '') {
            $query->whereDate('reminder_date', '>=', $reminderFrom);
        }

        if ($reminderTo !== '') {
            $query->whereDate('reminder_date', '<=', $reminderTo);
        }

        $normalizedSearch = $this->normalize($search);
        if ($normalizedSearch === '') {
            if (
                $reminderCategory
                && in_array($reminderOrder, ['asc', 'desc'], true)
            ) {
                return $query
                    ->orderBy('reminder_date', $reminderOrder)
                    ->orderBy('reminder_time', $reminderOrder)
                    ->latest('id')
                    ->paginate($perPage, page: $page);
            }

            if ($reminderCategory) {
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

        $queryTokens = collect(preg_split('/\s+/u', $normalizedSearch) ?: [])
            ->filter(fn (string $token): bool => Str::length($token) >= 2)
            ->unique()
            ->take(8)
            ->values();

        $candidates = $orderByTitle
            ? $query->orderBy('title')->orderByDesc('id')->lazy()
            : $query->latest()->limit(self::MAX_FUZZY_CANDIDATES)->get();

        $matchedItems = $candidates
            ->map(function (MaterialV2Item $item) use ($normalizedSearch, $queryTokens): MaterialV2Item {
                [$score, $matchedTerms] = $this->score($item, $normalizedSearch, $queryTokens);
                $item->setAttribute('search_score', round($score, 2));
                $item->setAttribute('matched_terms', $matchedTerms);

                return $item;
            })
            ->filter(fn (MaterialV2Item $item): bool => (float) $item->getAttribute('search_score') > 0);

        if ($orderByTitle) {
            $pageItems = [];
            $total = 0;
            $offset = ($page - 1) * $perPage;

            foreach ($matchedItems as $item) {
                if ($total >= $offset && count($pageItems) < $perPage) {
                    $pageItems[] = $item;
                }

                $total++;
            }
        } else {
            $rankedItems = $matchedItems->sort(function (MaterialV2Item $left, MaterialV2Item $right): int {
                $scoreComparison = (float) $right->getAttribute('search_score') <=> (float) $left->getAttribute('search_score');

                return $scoreComparison !== 0 ? $scoreComparison : $right->id <=> $left->id;
            })->values();

            $pageItems = $rankedItems->forPage($page, $perPage)->values();
            $total = $rankedItems->count();
        }

        return new LengthAwarePaginator(
            items: $pageItems,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => request()->url(),
                'query' => request()->query(),
            ],
        );
    }

    /**
     * @param  Collection<int, string>  $queryTokens
     * @return array{0: float, 1: array<int, string>}
     */
    private function score(MaterialV2Item $item, string $normalizedSearch, Collection $queryTokens): array
    {
        $title = $this->normalize($item->title);
        $category = $this->normalize($this->categories->systemCategory($item).' '.$this->categories->customCategory($item));
        $description = $this->normalize((string) $item->description);
        $linkUrl = $this->normalize((string) $item->link_url);
        $keywords = $this->normalize(collect([
            ...($item->user_keywords ?? []),
            ...$item->automaticTagSuggestions->pluck('tag_name')->all(),
        ])->implode(' '));
        $document = $this->normalize((string) $item->search_text);
        $searchWords = collect(preg_split('/\s+/u', "{$title} {$category} {$description} {$linkUrl} {$keywords} {$document}") ?: [])
            ->filter()
            ->unique()
            ->take(5000)
            ->values();

        $score = 0.0;
        $matchedTerms = [];

        if (Str::contains($title, $normalizedSearch)) {
            $score += 45;
        } elseif (Str::contains($document, $normalizedSearch)) {
            $score += 16;
        }

        foreach ($queryTokens as $queryToken) {
            $tokenScore = max(
                $this->fieldScore($title, $queryToken, 24),
                $this->fieldScore($category, $queryToken, 22),
                $this->fieldScore($keywords, $queryToken, 20),
                $this->fieldScore($linkUrl, $queryToken, 16),
                $this->fieldScore($description, $queryToken, 14),
                $this->fieldScore($document, $queryToken, 9),
                $this->fuzzyWordScore($searchWords, $queryToken),
            );

            if ($tokenScore > 0) {
                $score += $tokenScore;
                $matchedTerms[] = $queryToken;
            }
        }

        if ($queryTokens->isNotEmpty() && count($matchedTerms) === $queryTokens->count()) {
            $score += 24;
        }

        return [$score, array_values(array_unique($matchedTerms))];
    }

    private function fieldScore(string $field, string $queryToken, float $weight): float
    {
        if ($field === '') {
            return 0;
        }

        $words = preg_split('/\s+/u', $field) ?: [];
        if (in_array($queryToken, $words, true)) {
            return $weight;
        }

        if (Str::contains($field, $queryToken)) {
            return $weight * 0.72;
        }

        return 0;
    }

    /**
     * @param  Collection<int, string>  $searchWords
     */
    private function fuzzyWordScore(Collection $searchWords, string $queryToken): float
    {
        if (Str::length($queryToken) < 4) {
            return 0;
        }

        foreach ($searchWords as $word) {
            if (abs(Str::length($word) - Str::length($queryToken)) > 2) {
                continue;
            }

            $distance = levenshtein($queryToken, $word);
            $allowedDistance = Str::length($queryToken) >= 7 ? 2 : 1;

            if ($distance <= $allowedDistance) {
                return $distance === 1 ? 8 : 5;
            }
        }

        return 0;
    }

    private function normalize(string $value): string
    {
        return Str::of($value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^\p{L}\p{N}]+/u', ' ')
            ->squish()
            ->toString();
    }
}

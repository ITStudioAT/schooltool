<?php

namespace App\Services\MaterialsV2;

use App\Models\MaterialV2Category;
use App\Models\MaterialV2Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MaterialV2CategoryService
{
    public const REMINDER_CATEGORY = 'Termine';

    public const SCREENSHOT_CATEGORY = 'Screenshots';

    public const LINK_CATEGORY = 'Links';

    public const VIDEO_CATEGORY = 'Videos';

    public const FILE_CATEGORY = 'Dateien';

    public const NOTE_CATEGORY = 'Notizen';

    public const DEFAULT_CATEGORIES = [
        self::REMINDER_CATEGORY,
        self::SCREENSHOT_CATEGORY,
        self::LINK_CATEGORY,
        self::VIDEO_CATEGORY,
        self::FILE_CATEGORY,
        self::NOTE_CATEGORY,
    ];

    /**
     * @param  array<string,mixed>  $input
     * @return array{system_category:mixed,custom_category:mixed}
     */
    public function classificationInput(array $input, ?MaterialV2Item $item = null): array
    {
        if (! array_key_exists('system_category', $input) && ! array_key_exists('custom_category', $input)
            && array_key_exists('category', $input)) {
            $legacyCategory = is_string($input['category']) ? $input['category'] : null;
            $systemCategory = $this->legacySystemCategory($legacyCategory);
            if ($systemCategory !== null) {
                $input['system_category'] = $systemCategory;
            } else {
                $input['system_category'] = null;
                $input['custom_category'] = $legacyCategory;
            }
        }

        return array_intersect_key($input, array_flip(['system_category', 'custom_category'])) + [
            'system_category' => $item ? $this->systemCategory($item) : null,
            'custom_category' => $item ? $this->customCategory($item) : null,
        ];
    }

    public function systemCategory(MaterialV2Item $item): ?string
    {
        // Only a SQL NULL represents a legacy row. An empty string records an explicit unassigned choice.
        if ($item->system_category !== null) {
            return $item->system_category ?: null;
        }

        return $this->legacySystemCategory($item->category) ?? match (true) {
            $item->reminder_date !== null && $item->link_url === null && $item->duration_seconds === null => self::REMINDER_CATEGORY,
            $item->duration_seconds > 0 && $item->reminder_date === null => self::VIDEO_CATEGORY,
            default => null,
        };
    }

    public function customCategory(MaterialV2Item $item): ?string
    {
        return $this->legacySystemCategory($item->category) === null ? $item->category : null;
    }

    private function legacySystemCategory(?string $name): ?string
    {
        $category = $this->systemCategoryFromName($name);

        return $category === self::VIDEO_CATEGORY ? null : $category;
    }

    public function systemCategoryFromName(?string $name): ?string
    {
        $normalized = Str::lower(trim((string) $name));

        foreach (self::DEFAULT_CATEGORIES as $category) {
            if ($normalized === Str::lower($category)) {
                return $category;
            }
        }

        return null;
    }

    /** @param list<string> $systemCategories */
    public function filterItems(
        Builder $query,
        string $legacyCategory,
        string $systemCategory,
        string $customCategory,
        array $systemCategories = [],
    ): void {
        $legacySystemCategory = $this->legacySystemCategory($legacyCategory);
        $systemCategory = $systemCategory ?: ($legacySystemCategory ?? '');
        $customCategory = $customCategory ?: ($legacySystemCategory === null ? $legacyCategory : '');

        if ($systemCategories !== []) {
            $query->whereIn(DB::raw($this->systemCategoryExpression()), $systemCategories);
        } elseif ($systemCategory !== '') {
            $query->whereRaw($this->systemCategoryExpression().' = ?', [$systemCategory]);
        }

        if ($customCategory !== '') {
            $query->where('category', $customCategory)
                ->whereNotIn(DB::raw('LOWER(TRIM(category))'), array_map(Str::lower(...), $this->legacySystemCategories()));
        }
    }

    private function systemCategoryExpression(): string
    {
        $legacyCases = collect($this->legacySystemCategories())
            ->map(fn (string $name): string => "WHEN LOWER(TRIM(category)) = '".Str::lower($name)."' THEN '{$name}'")
            ->implode(' ');

        return "NULLIF(COALESCE(system_category, CASE {$legacyCases}
            WHEN reminder_date IS NOT NULL AND link_url IS NULL AND duration_seconds IS NULL THEN 'Termine'
            WHEN duration_seconds > 0 AND reminder_date IS NULL THEN 'Videos' ELSE NULL END), '')";
    }

    /** @return list<string> */
    private function legacySystemCategories(): array
    {
        return array_values(array_diff(self::DEFAULT_CATEGORIES, [self::VIDEO_CATEGORY]));
    }

    /**
     * @return array<int, string>
     */
    private function customCategories(User $user, ?MaterialV2ReadScope $readScope = null): array
    {
        $scope = $readScope ?? MaterialV2ReadScope::forAccount($user);
        $items = MaterialV2Item::query();
        $saved = MaterialV2Category::query();
        $scope->constrain($items);
        $scope->constrain($saved);
        $itemCategories = $items
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->limit(500)
            ->pluck('category');

        $savedCategories = $saved
            ->orderBy('name')
            ->limit(500)
            ->pluck('name');

        return $itemCategories
            ->concat($savedCategories)
            ->map(fn (string $category): string => Str::squish($category))
            ->filter(fn (string $name): bool => $name !== '' && $this->legacySystemCategory($name) === null)
            ->unique(fn (string $category): string => $this->normalize($category))
            ->sort(strnatcasecmp(...))
            ->take(500)
            ->values()
            ->all();
    }

    /**
     * @return array{system:list<array{name:string,items_count:int}>,custom:list<array{name:string,items_count:int}>}
     */
    public function categoryDetails(User $user, ?MaterialV2ReadScope $readScope = null): array
    {
        $scope = $readScope ?? MaterialV2ReadScope::forAccount($user);
        $items = MaterialV2Item::query()->whereNull('appointment_completed_at');
        $scope->constrain($items);
        $systemCategory = $this->systemCategoryExpression();
        $itemCounts = $items
            ->selectRaw("category, {$systemCategory} AS assigned_category, COUNT(*) as items_count")
            ->groupBy('category', 'assigned_category')
            ->get()
            ->reduce(function (array $counts, MaterialV2Item $item): array {
                $categories = ['system' => $item->getAttribute('assigned_category'), 'custom' => $this->customCategory($item)];
                foreach (array_filter($categories) as $type => $category) {
                    $key = $this->normalize($category);
                    $counts[$type][$key] = ($counts[$type][$key] ?? 0) + (int) $item->getAttribute('items_count');
                }

                return $counts;
            }, []);

        $details = fn (array $categories, string $type): array => array_map(
            fn (string $category): array => [
                'name' => $category,
                'items_count' => $itemCounts[$type][$this->normalize($category)] ?? 0,
            ],
            $categories,
        );

        return [
            'system' => $details(self::DEFAULT_CATEGORIES, 'system'),
            'custom' => $details($this->customCategories($user, $scope), 'custom'),
        ];
    }

    public function existingCategory(User $user, string $name, ?string $except = null): ?string
    {
        $normalizedName = $this->normalize(Str::squish($name));
        $normalizedException = $except === null
            ? null
            : $this->normalize(Str::squish($except));

        $defaultCategory = collect($this->legacySystemCategories())->first(
            fn (string $category): bool => $normalizedName === $this->normalize($category),
        );

        if (is_string($defaultCategory) && $normalizedName !== $normalizedException) {
            return $defaultCategory;
        }

        $itemCategory = MaterialV2Item::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->first(function (string $category) use ($normalizedName, $normalizedException): bool {
                $normalizedCategory = $this->normalize($category);

                return $normalizedCategory === $normalizedName
                    && $normalizedCategory !== $normalizedException;
            });

        if (is_string($itemCategory)) {
            return Str::squish($itemCategory);
        }

        return MaterialV2Category::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->where('normalized_name', $normalizedName)
            ->when(
                $normalizedException !== null,
                fn ($query) => $query->where('normalized_name', '!=', $normalizedException),
            )
            ->value('name');
    }

    public function create(User $user, string $name): MaterialV2Category
    {
        $categoryName = Str::squish($name);

        return MaterialV2Category::query()->firstOrCreate(
            [
                'school_id' => $user->school_id,
                'user_id' => $user->id,
                'normalized_name' => $this->normalize($categoryName),
            ],
            ['name' => $categoryName],
        );
    }

    public function rename(User $user, string $originalName, string $name): MaterialV2Category
    {
        abort_if(
            $this->legacySystemCategory($originalName) !== null,
            409,
            'Standardkategorien können nicht umbenannt werden.',
        );

        $normalizedOriginalName = $this->normalize(Str::squish($originalName));
        $categoryName = Str::squish($name);
        $normalizedCategoryName = $this->normalize($categoryName);
        $matchingItemCategoryNames = MaterialV2Item::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->filter(fn (string $category): bool => $this->normalize($category) === $normalizedOriginalName)
            ->values()
            ->all();

        return DB::transaction(function () use (
            $user,
            $matchingItemCategoryNames,
            $normalizedOriginalName,
            $categoryName,
            $normalizedCategoryName,
        ): MaterialV2Category {
            if ($matchingItemCategoryNames !== []) {
                MaterialV2Item::query()
                    ->whereBelongsTo($user)
                    ->where('school_id', $user->school_id)
                    ->whereIn('category', $matchingItemCategoryNames)
                    ->update(['category' => $categoryName]);
            }

            $category = MaterialV2Category::query()->firstOrNew([
                'school_id' => $user->school_id,
                'user_id' => $user->id,
                'normalized_name' => $normalizedOriginalName,
            ]);
            $category->fill([
                'name' => $categoryName,
                'normalized_name' => $normalizedCategoryName,
            ]);
            $category->save();

            return $category;
        });
    }

    public function delete(User $user, string $name): void
    {
        abort_if(
            $this->legacySystemCategory($name) !== null,
            409,
            'Standardkategorien können nicht gelöscht werden.',
        );

        $normalizedName = $this->normalize(Str::squish($name));
        $category = MaterialV2Category::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->where('normalized_name', $normalizedName)
            ->first();

        abort_if($category === null, 404, 'Die Kategorie wurde nicht gefunden.');

        $isUsed = MaterialV2Item::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->contains(fn (string $itemCategory): bool => $this->normalize($itemCategory) === $normalizedName);

        abort_if($isUsed, 409, 'Diese Kategorie enthält noch Items.');

        $category->delete();
    }

    /**
     * @return array{category:?string,suggestion:?string}
     */
    public function resolve(User $user, ?string $category, bool $forceNewCategory = false): array
    {
        $enteredCategory = Str::squish((string) $category);
        if ($enteredCategory === '') {
            return ['category' => null, 'suggestion' => null];
        }

        $normalizedCategory = $this->normalize($enteredCategory);
        if ($this->legacySystemCategory($enteredCategory) !== null) {
            throw ValidationException::withMessages(['custom_category' => 'Bitte wähle dafür die Zuordnung.']);
        }

        $categories = $this->customCategories($user);
        $exactCategory = collect($categories)->first(
            fn (string $existingCategory): bool => $this->normalize($existingCategory) === $normalizedCategory,
        );

        if (is_string($exactCategory)) {
            return ['category' => $exactCategory, 'suggestion' => null];
        }

        if ($forceNewCategory) {
            return ['category' => $enteredCategory, 'suggestion' => null];
        }

        return [
            'category' => $enteredCategory,
            'suggestion' => $this->closestCategory($categories, $normalizedCategory),
        ];
    }

    public function isReminderCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::REMINDER_CATEGORY);
    }

    public function isScreenshotCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::SCREENSHOT_CATEGORY);
    }

    public function isLinkCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::LINK_CATEGORY);
    }

    public function isVideoCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::VIDEO_CATEGORY);
    }

    public function usesLinkUrl(?string $category): bool
    {
        return $this->isLinkCategory($category) || $this->isVideoCategory($category);
    }

    public function isFileCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::FILE_CATEGORY);
    }

    public function isNoteCategory(?string $category): bool
    {
        return $this->normalize(Str::squish((string) $category))
            === $this->normalize(self::NOTE_CATEGORY);
    }

    public function isClusterableCategory(?string $category): bool
    {
        return $this->isReminderCategory($category)
            || $this->isScreenshotCategory($category)
            || $this->usesLinkUrl($category)
            || $this->isFileCategory($category)
            || $this->isNoteCategory($category);
    }

    /**
     * @param  array<int, string>  $categories
     */
    private function closestCategory(array $categories, string $normalizedCategory): ?string
    {
        if (Str::length($normalizedCategory) < 3) {
            return null;
        }

        $closestCategory = null;
        $closestDistance = PHP_INT_MAX;

        foreach ($categories as $category) {
            $normalizedExistingCategory = $this->normalize($category);
            $longestLength = max(
                Str::length($normalizedCategory),
                Str::length($normalizedExistingCategory),
            );
            $allowedDistance = match (true) {
                $longestLength <= 4 => 1,
                $longestLength <= 10 => 2,
                default => 3,
            };

            if (abs(Str::length($normalizedCategory) - Str::length($normalizedExistingCategory)) > $allowedDistance) {
                continue;
            }

            $distance = levenshtein($normalizedCategory, $normalizedExistingCategory);
            $similarity = 1 - ($distance / max($longestLength, 1));

            if ($distance > $allowedDistance || $similarity < 0.7 || $distance >= $closestDistance) {
                continue;
            }

            $closestCategory = $category;
            $closestDistance = $distance;
        }

        return $closestCategory;
    }

    private function normalize(string $category): string
    {
        return Str::of($category)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^\p{L}\p{N}]+/u', ' ')
            ->squish()
            ->toString();
    }
}

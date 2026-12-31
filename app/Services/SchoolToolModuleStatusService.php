<?php

namespace App\Services;

use App\Models\Licence;
use App\Models\LicenceModule;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;

class SchoolToolModuleStatusService
{
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const TEST_MODUS = 'test_modus';

    public const COMMING_SOON = 'comming_soon';

    private const MODULE_LABELS = [
        'register' => 'Anmeldetool',
        'teaching' => 'Unterricht',
        'materials' => 'Materialien',
        'restaurant' => 'Restaurant',
        'aba' => 'ABA',
        'students_timetables' => 'SEPP',
    ];

    private const VERSION_FOUR_FEATURES = [
        'elections' => ['label' => 'Klassensprecherwahl', 'default' => true],
        'matura' => ['label' => 'Matura (00-Manager)', 'default' => true],
        'homepage' => ['label' => 'Homepage – neues Design', 'default' => true],
        'tutoring_dashboard' => ['label' => 'Nachhilfe-Tool', 'default' => false],
        'admin_design' => ['label' => 'Adminbereich – Kachelnavigation', 'default' => false],
        'sepp' => ['label' => 'SEPP – Kachel im V4-Dashboard', 'default' => true],
    ];

    /**
     * @var array<string, bool>
     */
    private const MODULE_DEFAULT_VISIBILITY = [
        'register' => true,
        'teaching' => false,
        'materials' => false,
        'restaurant' => false,
        'aba' => true,
        'students_timetables' => false,
    ];

    /**
     * @var array<string, string>
     */
    private const MODULE_FALLBACK_META = [
        'register' => 'Lizenz aus Tabelle',
        'teaching' => 'Lizenz aus Tabelle',
        'materials' => 'Lizenz aus Tabelle',
        'restaurant' => 'Lizenz aus Tabelle',
        'aba' => 'Lizenz aus Tabelle',
        'students_timetables' => 'Lizenz aus Tabelle',
    ];

    /**
     * @var array<string, bool|string>|null
     */
    private ?array $defaultAttributesCache = null;

    private ?SchoolTool $globalSchoolToolCache = null;

    /** @return array{elections: bool, matura: bool, homepage: bool, tutoring_dashboard: bool, admin_design: bool, sepp: bool} */
    public function versionFourFeatures(): array
    {
        $stored = $this->globalSchoolTool()?->version_four_features ?? [];
        $features = [];

        foreach (self::VERSION_FOUR_FEATURES as $key => $feature) {
            $features[$key] = (bool) ($stored[$key] ?? $feature['default']);
        }

        return $features;
    }

    /** @return array<string, string> */
    public static function featureLabels(): array
    {
        return self::MODULE_LABELS + array_map(fn (array $feature): string => $feature['label'], self::VERSION_FOUR_FEATURES);
    }

    public function versionFourFeatureEnabled(string $feature, ?User $user, ?School $school = null): bool
    {
        return $this->rolloutDecision($feature, $user, $school) ?? ($this->versionFourFeatures()[$feature] ?? false);
    }

    public function rolloutDecision(string $feature, ?User $user, ?School $school = null, ?string $audience = null): ?bool
    {
        return app(FeatureRolloutService::class)->allows($feature, $user, $this->globalSchoolTool(), $school?->id, $audience);
    }

    public function hasAdminRollout(string $feature): bool
    {
        return app(FeatureRolloutService::class)->hasAudienceOverride($feature, $this->globalSchoolTool(), 'admin');
    }

    public function isPilotRollout(string $feature): bool
    {
        return app(FeatureRolloutService::class)->isPilot($feature, $this->globalSchoolTool());
    }

    public function versionFourVisible(): bool
    {
        return (bool) $this->globalSchoolTool()?->version_four_visible;
    }

    public function canManageModuleVisibility(?User $user): bool
    {
        return $user?->is_active && $user->hasRole('super_admin');
    }

    public function canAccessVersionFour(?User $user): bool
    {
        return $this->canAccessVersionFourFeature($user, 'elections')
            || $this->canAccessVersionFourFeature($user, 'matura');
    }

    public function canAccessTutoringDashboard(?User $user): bool
    {
        $roles = app(AccessScopeService::class)->roleNamesForScope('tutoring_dashboard_access');

        return $user?->is_active && $user->hasAnyRole($roles)
            && ($this->rolloutDecision('tutoring_dashboard', $user, audience: 'admin') ?? $this->versionFourFeatures()['tutoring_dashboard'])
            && app(LicenceService::class)->isLicenceValid($user->selectedSchool, LicenceModule::PEER_TUTORING);
    }

    public function canAccessVersionFourFeature(?User $user, string $feature): bool
    {
        $decision = $this->rolloutDecision($feature, $user);
        if ($decision !== null) {
            return $decision;
        }

        $features = $this->versionFourFeatures();
        if (! array_key_exists($feature, $features)) {
            return false;
        }

        if ($this->canManageModuleVisibility($user)) {
            return $features[$feature];
        }

        return in_array($feature, ['elections', 'matura'], true) && $this->versionFourVisible();
    }

    public static function moduleEnabledByDefault(string $moduleKey): bool
    {
        return self::MODULE_DEFAULT_VISIBILITY[$moduleKey] ?? false;
    }

    /**
     * @return array<string, bool>
     */
    public function defaultAttributes(): array
    {
        if ($this->defaultAttributesCache !== null) {
            return $this->defaultAttributesCache;
        }

        $defaults = [];

        foreach (array_keys(self::MODULE_LABELS) as $moduleKey) {
            $isActive = self::moduleEnabledByDefault($moduleKey);

            $defaults[$this->adminVisibleField($moduleKey)] = $isActive;
            $defaults[$this->userVisibleField($moduleKey)] = $isActive;
            $defaults[$this->userTestModeField($moduleKey)] = false;
            $defaults[$this->userComingSoonField($moduleKey)] = false;
        }

        $globalTool = $this->globalSchoolTool();
        if (! $globalTool) {
            return $this->defaultAttributesCache = $this->appendLegacyStatusFields($defaults);
        }

        return $this->defaultAttributesCache = $this->appendLegacyStatusFields(array_merge($defaults, $this->normalizeAttributesFromRecord($globalTool)));
    }

    /**
     * @return array<int, string>
     */
    public function moduleVisibilityFields(): array
    {
        $fields = [];

        foreach (array_keys(self::MODULE_LABELS) as $moduleKey) {
            $fields[] = $this->adminVisibleField($moduleKey);
            $fields[] = $this->userVisibleField($moduleKey);
            $fields[] = $this->userTestModeField($moduleKey);
            $fields[] = $this->userComingSoonField($moduleKey);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function existingSchoolToolAttributes(array $attributes): array
    {
        $fillableAttributes = (new SchoolTool)->getFillable();

        return collect($attributes)
            ->filter(fn (mixed $value, string $key): bool => in_array($key, $fillableAttributes, true))
            ->all();
    }

    /**
     * @return array<int, array{
     *     key:string,
     *     label:string,
     *     meta:string,
     *     licence_id:int,
     *     licence_name:string,
     *     hasUserView:bool,
     *     adminVisibleField:string,
     *     userVisibleField:string,
     *     userTestModeField:string,
     *     userComingSoonField:string
     * }>
     */
    public function configurableModuleRows(): array
    {
        return app(LicenceService::class)->licencesByModule()
            ->sortBy(fn (Licence $licence): string => (string) ($licence->long_name ?? $licence->name))
            ->map(fn (Licence $licence, string $toolKey): ?array => $this->mapLicenceToModuleRow($licence, $toolKey))
            ->filter()
            ->values()
            ->all();
    }

    public function adminVisibleForModule(string $moduleKey, ?School $school = null, ?User $user = null): bool
    {
        $attributes = $this->moduleAttributes($moduleKey, $school);

        return (bool) $attributes[$this->adminVisibleField($moduleKey)]
            && $this->rolloutDecision($moduleKey, $user, $school, 'admin') !== false;
    }

    /** @return array{admin: bool, public: ?bool}|null Null indicates a feature without module visibility settings. */
    public function moduleBaseAccess(string $feature): ?array
    {
        if (! isset(self::MODULE_LABELS[$feature])) {
            return null;
        }

        $attributes = $this->moduleAttributes($feature);

        return [
            'admin' => $attributes[$this->adminVisibleField($feature)],
            'public' => $this->hasUserView($feature) ? $this->allowsUserAccess($this->statusFromAttributes($feature, $attributes)) : null,
        ];
    }

    public function userVisibleForModule(string $moduleKey, ?School $school = null, ?User $user = null, bool $pilotLogin = false): bool
    {
        $attributes = $this->moduleAttributes($moduleKey, $school);

        return (bool) $attributes[$this->userVisibleField($moduleKey)]
            && ($this->rolloutDecision($moduleKey, $user, $school, 'public') !== false || ($pilotLogin && $this->isPilotRollout($moduleKey)));
    }

    public function userStatusForModule(string $moduleKey, ?School $school = null, ?User $user = null, bool $pilotLogin = false): string
    {
        if ($this->rolloutDecision($moduleKey, $user, $school, 'public') === false
            && ! ($pilotLogin && $this->isPilotRollout($moduleKey))) {
            return self::INACTIVE;
        }

        return $this->statusFromAttributes($moduleKey, $this->moduleAttributes($moduleKey, $school));
    }

    public function statusForModule(string $moduleKey, ?School $school = null): string
    {
        return $this->userStatusForModule($moduleKey, $school);
    }

    public function statusForSchool(string $moduleKey, ?School $school = null): string
    {
        return $this->userStatusForModule($moduleKey, $school);
    }

    public function allowsUserAccess(string $status): bool
    {
        return in_array($status, [self::ACTIVE, self::TEST_MODUS], true);
    }

    public function allowsAccess(string $status): bool
    {
        return $this->allowsUserAccess($status);
    }

    public function isUserVisible(string $status): bool
    {
        return $status !== self::INACTIVE;
    }

    public function isVisible(string $status): bool
    {
        return $this->isUserVisible($status);
    }

    public function moduleKeyForTool(string $toolKey): ?string
    {
        return match ($toolKey) {
            'Anmeldetool' => 'register',
            'Lehrertool' => 'teaching',
            'Materialientool' => 'materials',
            'Restaurant' => 'restaurant',
            'ABA' => 'aba',
            'StudentsTimetables' => 'students_timetables',
            default => null,
        };
    }

    /**
     * @return array{
     *     key:string,
     *     label:string,
     *     meta:string,
     *     licence_id:int,
     *     licence_name:string,
     *     hasUserView:bool,
     *     adminVisibleField:string,
     *     userVisibleField:string,
     *     userTestModeField:string,
     *     userComingSoonField:string
     * }|null
     */
    private function mapLicenceToModuleRow(Licence $licence, string $toolKey): ?array
    {
        $moduleKey = $this->moduleKeyForTool($toolKey);
        if ($moduleKey === null) {
            return null;
        }

        $adminVisibleField = $this->adminVisibleField($moduleKey);
        $userVisibleField = $this->userVisibleField($moduleKey);
        $userTestModeField = $this->userTestModeField($moduleKey);
        $userComingSoonField = $this->userComingSoonField($moduleKey);

        $label = trim((string) ($licence->long_name ?: $licence->name));
        $licenceName = trim((string) ($licence->name ?? ''));
        $meta = $licenceName !== '' && $licenceName !== $label
            ? $licenceName
            : (self::MODULE_FALLBACK_META[$moduleKey] ?? 'Lizenz aus Tabelle');

        return [
            'key' => $moduleKey,
            'label' => $label,
            'meta' => $meta,
            'licence_id' => (int) $licence->id,
            'licence_name' => $licenceName,
            'hasUserView' => $this->hasUserView($moduleKey),
            'adminVisibleField' => $adminVisibleField,
            'userVisibleField' => $userVisibleField,
            'userTestModeField' => $userTestModeField,
            'userComingSoonField' => $userComingSoonField,
        ];
    }

    private function hasUserView(string $moduleKey): bool
    {
        return ! in_array($moduleKey, ['aba', 'materials'], true);
    }

    /**
     * @return array<string, bool>
     */
    private function moduleAttributes(string $moduleKey, ?School $school = null): array
    {
        if (! isset(self::MODULE_LABELS[$moduleKey])) {
            throw new \InvalidArgumentException(sprintf('Unknown module key [%s].', $moduleKey));
        }

        $attributes = $this->defaultAttributes();

        return [
            $this->adminVisibleField($moduleKey) => (bool) $attributes[$this->adminVisibleField($moduleKey)],
            $this->userVisibleField($moduleKey) => (bool) $attributes[$this->userVisibleField($moduleKey)],
            $this->userTestModeField($moduleKey) => (bool) $attributes[$this->userTestModeField($moduleKey)],
            $this->userComingSoonField($moduleKey) => (bool) $attributes[$this->userComingSoonField($moduleKey)],
        ];
    }

    private function adminVisibleField(string $moduleKey): string
    {
        return sprintf('%s_visible_admin', $moduleKey);
    }

    private function userVisibleField(string $moduleKey): string
    {
        return sprintf('%s_visible_user', $moduleKey);
    }

    private function userTestModeField(string $moduleKey): string
    {
        return sprintf('%s_user_test_mode', $moduleKey);
    }

    private function userComingSoonField(string $moduleKey): string
    {
        return sprintf('%s_user_comming_soon', $moduleKey);
    }

    public function globalSchoolTool(): ?SchoolTool
    {
        if ($this->globalSchoolToolCache !== null) {
            return $this->globalSchoolToolCache;
        }

        return $this->globalSchoolToolCache = SchoolTool::query()->orderBy('id')->first();
    }

    /**
     * @return array<string, bool>
     */
    private function normalizeAttributesFromRecord(SchoolTool $schoolTool): array
    {
        $attributes = [];
        $recordAttributes = $schoolTool->getAttributes();

        foreach (array_keys(self::MODULE_LABELS) as $moduleKey) {
            $legacyStatusField = sprintf('%s_status', $moduleKey);
            $adminVisibleField = $this->adminVisibleField($moduleKey);
            $userVisibleField = $this->userVisibleField($moduleKey);
            $userTestModeField = $this->userTestModeField($moduleKey);
            $userComingSoonField = $this->userComingSoonField($moduleKey);

            if (
                array_key_exists($adminVisibleField, $recordAttributes)
                && array_key_exists($userVisibleField, $recordAttributes)
                && array_key_exists($userTestModeField, $recordAttributes)
                && array_key_exists($userComingSoonField, $recordAttributes)
            ) {
                $attributes[$adminVisibleField] = (bool) $schoolTool->{$adminVisibleField};
                $attributes[$userVisibleField] = (bool) $schoolTool->{$userVisibleField};
                $attributes[$userTestModeField] = (bool) $schoolTool->{$userTestModeField};
                $attributes[$userComingSoonField] = (bool) $schoolTool->{$userComingSoonField};

                continue;
            }

            $legacyStatus = array_key_exists($legacyStatusField, $recordAttributes)
                ? (string) ($schoolTool->{$legacyStatusField} ?? self::INACTIVE)
                : self::INACTIVE;

            $attributes = array_merge($attributes, $this->legacyStatusAttributes($moduleKey, $legacyStatus));
        }

        return $attributes;
    }

    /**
     * @return array<string, bool>
     */
    private function legacyStatusAttributes(string $moduleKey, string $legacyStatus): array
    {
        return match ($legacyStatus) {
            self::ACTIVE => [
                $this->adminVisibleField($moduleKey) => true,
                $this->userVisibleField($moduleKey) => true,
                $this->userTestModeField($moduleKey) => false,
                $this->userComingSoonField($moduleKey) => false,
            ],
            self::TEST_MODUS => [
                $this->adminVisibleField($moduleKey) => true,
                $this->userVisibleField($moduleKey) => false,
                $this->userTestModeField($moduleKey) => true,
                $this->userComingSoonField($moduleKey) => false,
            ],
            self::COMMING_SOON => [
                $this->adminVisibleField($moduleKey) => true,
                $this->userVisibleField($moduleKey) => false,
                $this->userTestModeField($moduleKey) => false,
                $this->userComingSoonField($moduleKey) => true,
            ],
            default => [
                $this->adminVisibleField($moduleKey) => false,
                $this->userVisibleField($moduleKey) => false,
                $this->userTestModeField($moduleKey) => false,
                $this->userComingSoonField($moduleKey) => false,
            ],
        };
    }

    /**
     * @param  array<string, bool>  $attributes
     * @return array<string, bool|string>
     */
    private function appendLegacyStatusFields(array $attributes): array
    {
        foreach (array_keys(self::MODULE_LABELS) as $moduleKey) {
            $attributes[sprintf('%s_status', $moduleKey)] = $this->statusFromAttributes($moduleKey, $attributes);
        }

        return $attributes;
    }

    /**
     * @param  array<string, bool|string>  $attributes
     */
    private function statusFromAttributes(string $moduleKey, array $attributes): string
    {
        if ((bool) ($attributes[$this->userVisibleField($moduleKey)] ?? false)) {
            return self::ACTIVE;
        }

        if ((bool) ($attributes[$this->userTestModeField($moduleKey)] ?? false)) {
            return self::TEST_MODUS;
        }

        if ((bool) ($attributes[$this->userComingSoonField($moduleKey)] ?? false)) {
            return self::COMMING_SOON;
        }

        return self::INACTIVE;
    }
}

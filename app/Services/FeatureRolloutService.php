<?php

namespace App\Services;

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type RolloutState array{mode: string, revision: int, accounts: array<int, int>, role_names: ?list<string>}
 * @phpstan-type PilotAccount array{id: int, label: string, school_id: int, school_label: string}
 * @phpstan-type AudienceDescription array{key: string, label: string, mode: string, effective_mode: string, status_note: ?string, revision: int, pilots: list<PilotAccount>, role_names: ?list<string>}
 * @phpstan-type FeatureDescription array{key: string, label: string, scope: string, mode: string, effective_mode: string, status_note: ?string, revision: int, pilots: list<PilotAccount>, audiences: list<AudienceDescription>, role_options: list<array{name: string, label: string}>}
 */
class FeatureRolloutService
{
    public const MODES = ['off', 'super_admin', 'pilot', 'all'];

    public const AUDIENCES = ['admin', 'public'];

    private const PUBLIC_ACCESS = ['register', 'teaching', 'restaurant', 'students_timetables', 'tutoring_dashboard'];

    private const ADMIN_ROLE_SCOPES = [
        'register' => ['scope:tool_web_access', 'scope:staff_admin_access', 'scope:super_admin_access'],
        'teaching' => ['scope:teaching_access', 'scope:teaching_administration_access', 'scope:tool_web_access'],
        'materials' => ['scope:materials_access', 'scope:super_admin_access'],
        'restaurant' => ['scope:restaurant_access', 'scope:super_admin_access'],
        'aba' => ['scope:aba_module_access'],
        'students_timetables' => ['scope:students_timetables_access'],
        'sepp' => ['scope:students_timetables_access'],
        'tutoring_dashboard' => ['scope:tutoring_dashboard_access'],
    ];

    private const ROLE_LABELS = [
        'super_admin' => 'Super-Admin',
        'admin' => 'Admin',
        'register_admin' => 'Anmeldetool-Admin',
        'teaching_admin' => 'Unterrichts-Admin',
        'teacher' => 'Lehrkraft',
        'materials_admin' => 'Materialien-Admin',
        'materials_moderator' => 'Materialien-Moderator',
        'lunch_admin' => 'Restaurant-Admin',
        'aba_teacher' => 'ABA-Lehrkraft',
        'studentstimetables_admin' => 'SEPP-Admin',
        'studentstimetables_moderator' => 'SEPP-Moderator',
        'tutoring_admin' => 'Nachhilfe-Admin',
    ];

    public function canManage(?User $user): bool
    {
        return $user?->is_active && $user->hasRole('super_admin');
    }

    /**
     * Null leaves an existing feature on its legacy release rule until explicitly configured.
     * Feature-specific permissions and licence checks remain the caller's responsibility.
     */
    public function allows(string $feature, ?User $user, ?SchoolTool $configuration, ?int $schoolId = null, ?string $audience = null): ?bool
    {
        if (! isset(SchoolToolModuleStatusService::featureLabels()[$feature])) {
            return false;
        }

        $audience ??= $this->scope($feature) === 'admin' ? 'admin' : 'public';
        $scoped = $this->hasAudienceOverride($feature, $configuration, $audience);
        $state = $this->state($feature, $configuration, $audience);
        $adminOnly = $this->scope($feature) === 'admin' || ($scoped && $audience === 'admin');
        if ($feature === 'elections' && (! $user?->is_active || ! $user->hasAdminShellAccess())) {
            return false;
        }

        if ($state['mode'] === 'legacy') {
            return null;
        }

        if ($adminOnly && (! $user?->is_active || ! $user->selectedSchool || ! $user->hasAdminShellAccess())) {
            return false;
        }

        if ($scoped && $audience === 'admin' && in_array($state['mode'], ['all', 'pilot'], true)) {
            $allowedRoles = array_values(array_intersect($state['role_names'] ?? [], $this->adminRoles($feature)));
            if ($allowedRoles === [] || ! $user?->hasAnyRole($allowedRoles)) {
                return false;
            }
        }

        return match ($state['mode']) {
            'all' => true,
            'super_admin' => $this->canManage($user),
            'pilot' => $user?->is_active && $user->selectedSchool
                && ($schoolId === null || (int) $user->school_id === $schoolId)
                && ($state['accounts'][(int) $user->id] ?? null) === (int) $user->school_id,
            default => false,
        };
    }

    public function isPilot(string $feature, ?SchoolTool $configuration, ?string $audience = null): bool
    {
        $audience ??= $this->scope($feature) === 'admin' ? 'admin' : 'public';

        return $this->state($feature, $configuration, $audience)['mode'] === 'pilot';
    }

    public function hasAudienceOverride(string $feature, ?SchoolTool $configuration, string $audience): bool
    {
        return isset($configuration?->version_four_features['rollouts'][$feature]['audiences'][$audience]);
    }

    /**
     * @return list<FeatureDescription>
     */
    public function listing(?User $viewer = null): array
    {
        $modules = app(SchoolToolModuleStatusService::class);
        $configuration = $modules->globalSchoolTool();

        return array_map(fn (string $feature): array => $this->describe($feature, $configuration, $modules, $viewer), array_keys(SchoolToolModuleStatusService::featureLabels()));
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public function schools(): array
    {
        return School::query()->orderBy('long_name')->get(['id', 'long_name', 'short_name'])
            ->map(fn (School $school): array => ['id' => (int) $school->id, 'label' => $this->schoolLabel($school)])
            ->all();
    }

    /**
     * @return list<array{id: int, label: string, school_id: int, school_label: string}>
     */
    public function searchPilotUsers(int $schoolId, string $search, string $feature, ?string $audience = null): array
    {
        abort_unless(isset(SchoolToolModuleStatusService::featureLabels()[$feature]), 404);
        abort_if($audience !== null && ! in_array($audience, $this->audiences($feature), true), 404);

        $terms = preg_split('/\s+/', trim(str_replace(['%', '_', '\\'], ' ', $search)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if (mb_strlen(implode('', $terms)) < 2) {
            return [];
        }

        $query = $this->eligibleUsers($feature, $audience)->where('school_id', $schoolId);
        foreach (array_slice($terms, 0, 5) as $term) {
            $query->where(fn (Builder $names): Builder => $names
                ->whereLike('first_name', "%{$term}%")
                ->orWhereLike('last_name', "%{$term}%")
                ->orWhereLike('short', "%{$term}%"));
        }

        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(20)->get()
            ->map(fn (User $user): array => $this->describeAccount($user))
            ->all();
    }

    /**
     * @param  list<int>  $pilotUserIds
     * @param  ?list<string>  $roleNames
     * @return FeatureDescription
     */
    public function update(string $feature, string $mode, int $revision, array $pilotUserIds, ?string $audience = null, ?array $roleNames = null, ?User $viewer = null): array
    {
        abort_unless(isset(SchoolToolModuleStatusService::featureLabels()[$feature]), 404);
        abort_if($audience !== null && ! in_array($audience, $this->audiences($feature), true), 404);

        if ($audience === 'admin' && in_array($mode, ['all', 'pilot'], true)) {
            if ($roleNames === null || $roleNames === [] || array_diff($roleNames, $this->adminRoles($feature)) !== []) {
                throw ValidationException::withMessages(['role_names' => 'Wähle mindestens eine zulässige Rolle für die Verwaltung.']);
            }
        } elseif ($roleNames !== null) {
            throw ValidationException::withMessages(['role_names' => 'Eine Rollenauswahl ist nur bei einer Verwaltungsfreigabe für Berechtigte oder Pilotkonten möglich.']);
        }

        return DB::transaction(function () use ($feature, $mode, $revision, $pilotUserIds, $audience, $roleNames, $viewer): array {
            $configuration = SchoolTool::query()->oldest('id')->lockForUpdate()->first();
            abort_unless($configuration, 409, 'Die globale Schooltool-Konfiguration ist noch nicht eingerichtet.');

            $features = $configuration->version_four_features ?? [];
            abort_if($audience === null && ! empty($features['rollouts'][$feature]['audiences']), 409, 'Die Freigabe wird getrennt nach Bereich verwaltet. Bitte neu laden.');

            $state = $this->state($feature, $configuration, $audience);
            abort_unless($state['revision'] === $revision, 409, 'Die Freigabe wurde inzwischen geändert. Bitte neu laden.');

            $accounts = [];
            if ($mode === 'pilot') {
                $accounts = $this->eligibleUsers($feature, $audience, $roleNames)->whereKey($pilotUserIds)->pluck('school_id', 'id')
                    ->map(fn (mixed $schoolId): int => (int) $schoolId)->all();

                if ($accounts === [] || count($accounts) !== count($pilotUserIds)) {
                    throw ValidationException::withMessages([
                        'pilot_user_ids' => 'Mindestens ein ausgewähltes Konto ist nicht oder nicht mehr für den Pilotbetrieb berechtigt.',
                    ]);
                }
            }

            $newState = ['mode' => $mode, 'revision' => $revision + 1, 'accounts' => $accounts];
            if ($audience === null) {
                $features['rollouts'][$feature] = $newState;
            } else {
                $features['rollouts'][$feature]['audiences'][$audience] = $newState + ['role_names' => $roleNames];
            }
            $configuration->update(['version_four_features' => $features]);

            return $this->describe($feature, $configuration, app(SchoolToolModuleStatusService::class), $viewer);
        });
    }

    /** @return RolloutState */
    private function state(string $feature, ?SchoolTool $configuration, ?string $audience = null): array
    {
        $rollout = $configuration?->version_four_features['rollouts'][$feature] ?? [];
        if (! is_array($rollout)) {
            return ['mode' => 'off', 'revision' => 0, 'accounts' => [], 'role_names' => null];
        }

        $scoped = $audience !== null ? ($rollout['audiences'][$audience] ?? null) : null;
        $stored = $scoped ?? $rollout;
        if ($scoped === null && array_diff_key($rollout, ['audiences' => true]) === []) {
            return ['mode' => 'legacy', 'revision' => 0, 'accounts' => [], 'role_names' => null];
        }

        $mode = $stored['mode'] ?? null;

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
            'revision' => (int) ($stored['revision'] ?? 0),
            'accounts' => is_array($stored['accounts'] ?? null) ? $stored['accounts'] : [],
            'role_names' => $audience === 'admin' && is_array($scoped['role_names'] ?? null) ? $scoped['role_names'] : null,
        ];
    }

    /** @return FeatureDescription */
    private function describe(string $feature, ?SchoolTool $configuration, SchoolToolModuleStatusService $modules, ?User $viewer): array
    {
        $state = $this->state($feature, $configuration);

        return [
            'key' => $feature,
            'label' => SchoolToolModuleStatusService::featureLabels()[$feature],
            'scope' => $this->scope($feature),
            'mode' => $state['mode'],
            ...$this->effectiveStatus($feature, $state['mode'], $modules),
            'revision' => $state['revision'],
            'pilots' => $this->describePilots($feature, $state),
            'audiences' => array_map(fn (string $audience): array => $this->describeAudience($feature, $audience, $configuration, $modules, $viewer), $this->audiences($feature)),
            'role_options' => array_map(fn (string $name): array => ['name' => $name, 'label' => self::ROLE_LABELS[$name] ?? $name], $this->adminRoles($feature)),
        ];
    }

    /** @return AudienceDescription */
    private function describeAudience(string $feature, string $audience, ?SchoolTool $configuration, SchoolToolModuleStatusService $modules, ?User $viewer): array
    {
        $state = $this->state($feature, $configuration, $audience);
        $hasOverride = $this->hasAudienceOverride($feature, $configuration, $audience);
        $status = $this->effectiveStatus($feature, $state['mode'], $modules, $audience);
        if ($viewer && $feature === 'register' && $audience === 'admin' && $status['effective_mode'] !== 'off') {
            $status['status_note'] = $this->allows($feature, $viewer, $configuration, $viewer->school_id, 'admin') === false
                ? 'Dein Konto fällt nicht unter diese Verwaltungsfreigabe.'
                : app(AdminNavigationService::class)->registerMenuBlocker($viewer);
        }

        return [
            'key' => $audience,
            'label' => match (true) {
                $audience === 'admin' => 'Verwaltung',
                $feature === 'homepage' => 'Öffentliche Startseite',
                default => 'Schüler & öffentliche Zugänge',
            },
            'mode' => $state['mode'],
            ...$status,
            'revision' => $state['revision'],
            'role_names' => $state['role_names'],
            'pilots' => $this->describePilots($feature, $state, $hasOverride ? $audience : null),
        ];
    }

    /**
     * @param  RolloutState  $state
     * @return list<PilotAccount>
     */
    private function describePilots(string $feature, array $state, ?string $audience = null): array
    {
        $accounts = $state['accounts'];

        return $accounts === [] ? [] : $this->eligibleUsers($feature, $audience, $state['role_names'])
            ->whereKey(array_keys($accounts))->orderBy('last_name')->get()
            ->filter(fn (User $user): bool => $accounts[(int) $user->id] === (int) $user->school_id)
            ->map(fn (User $user): array => $this->describeAccount($user))
            ->values()
            ->all();
    }

    /**
     * @return array{effective_mode: string, status_note: ?string}
     */
    private function effectiveStatus(string $feature, string $mode, SchoolToolModuleStatusService $modules, ?string $audience = null): array
    {
        $note = null;
        if ($mode === 'off') {
            return ['effective_mode' => $mode, 'status_note' => $note];
        }

        $base = $modules->moduleBaseAccess($feature);
        if ($base !== null) {
            $enabledMode = $mode === 'legacy' ? 'all' : $mode;
            if ($audience !== null) {
                $enabled = $base[$audience];

                return [
                    'effective_mode' => $enabled ? $enabledMode : 'off',
                    'status_note' => ! $enabled && $mode !== 'legacy' ? 'Dieser Bereich ist in den Moduleinstellungen ausgeschaltet.' : null,
                ];
            }

            $effectiveMode = $base['admin'] || $base['public'] ? $enabledMode : 'off';
            if ($base['public'] !== null && $base['admin'] !== $base['public']) {
                $enabledLabel = match ($enabledMode) {
                    'pilot' => 'Pilot',
                    'super_admin' => 'Nur für Super-Admins',
                    default => 'Für alle Berechtigten',
                };
                $adminLabel = $base['admin'] ? $enabledLabel : 'Aus';
                $publicLabel = $base['public'] ? $enabledLabel : 'Aus';
                $note = "Adminbereich: {$adminLabel}. Schüler und Öffentlichkeit: {$publicLabel}.";
            } elseif ($effectiveMode === 'off' && $mode !== 'legacy') {
                $note = 'Die Sichtbarkeit des Moduls ist in den Einstellungen ausgeschaltet.';
            }

            return ['effective_mode' => $effectiveMode, 'status_note' => $note];
        }

        if ($mode !== 'legacy') {
            return ['effective_mode' => $mode, 'status_note' => $note];
        }

        $enabled = $modules->versionFourFeatures()[$feature];
        if (in_array($feature, ['elections', 'matura'], true)) {
            $forOtherAccounts = $modules->versionFourVisible();
            if ($enabled && ! $forOtherAccounts) {
                return ['effective_mode' => 'super_admin', 'status_note' => null];
            }
            if (! $enabled && $forOtherAccounts) {
                $note = 'Für Berechtigte außerhalb der Super-Admin-Rolle.';
            }
            $enabled = $enabled || $forOtherAccounts;
        }

        return ['effective_mode' => $enabled ? 'all' : 'off', 'status_note' => $note];
    }

    /**
     * @param  ?list<string>  $roleNames
     * @return Builder<User>
     */
    private function eligibleUsers(string $feature, ?string $audience = null, ?array $roleNames = null): Builder
    {
        $query = User::query()->where('is_active', true)
            ->whereHas('selectedSchool')
            ->with('selectedSchool:id,long_name,short_name');

        if ($audience === 'admin') {
            return $query->whereHas('roles', fn (Builder $rolesQuery): Builder => $rolesQuery->whereIn('name', $roleNames ?? $this->adminRoles($feature)));
        }

        if ($audience === 'public' || $this->scope($feature) !== 'admin') {
            return $query;
        }

        $roles = app(AccessScopeService::class)->roleNamesForScope('admin_shell_access');

        return $query->whereHas('roles', fn (Builder $rolesQuery): Builder => $rolesQuery
            ->where(fn (Builder $eligible): Builder => $eligible->whereIn('name', $roles)->orWhere('is_admin', true)));
    }

    /** @return list<string> */
    private function audiences(string $feature): array
    {
        return match ($this->scope($feature)) {
            'public_design' => ['public'],
            'public_access' => self::AUDIENCES,
            default => ['admin'],
        };
    }

    /** @return list<string> */
    private function adminRoles(string $feature): array
    {
        if (! in_array('admin', $this->audiences($feature), true)) {
            return [];
        }

        return app(AccessScopeService::class)->resolveRoleNames(self::ADMIN_ROLE_SCOPES[$feature] ?? ['scope:admin_shell_access']);
    }

    private function scope(string $feature): string
    {
        if ($feature === 'homepage') {
            return 'public_design';
        }

        return in_array($feature, self::PUBLIC_ACCESS, true) ? 'public_access' : 'admin';
    }

    /** @return array{id: int, label: string, school_id: int, school_label: string} */
    private function describeAccount(User $user): array
    {
        $name = trim("{$user->first_name} {$user->last_name}");
        $short = trim((string) $user->short);

        return [
            'id' => (int) $user->id,
            'label' => $name === '' ? ($short ?: "Konto #{$user->id}") : ($short === '' ? $name : "{$name} ({$short})"),
            'school_id' => (int) $user->school_id,
            'school_label' => $this->schoolLabel($user->selectedSchool),
        ];
    }

    private function schoolLabel(?School $school): string
    {
        return $school?->long_name ?: ($school?->short_name ?: 'Schule');
    }
}

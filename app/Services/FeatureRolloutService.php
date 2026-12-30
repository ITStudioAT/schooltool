<?php

namespace App\Services;

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeatureRolloutService
{
    public const MODES = ['off', 'pilot', 'all'];

    private const DEFINITIONS = [
        'elections' => ['label' => 'Klassensprecherwahl', 'initial_mode' => 'legacy'],
    ];

    public function canManage(?User $user): bool
    {
        return $user?->is_active && $user->hasRole('super_admin');
    }

    /**
     * Null leaves an existing feature on its legacy release rule until explicitly configured.
     * Feature-specific permissions and licence checks remain the caller's responsibility.
     */
    public function allows(string $feature, ?User $user, ?SchoolTool $configuration): ?bool
    {
        if (! isset(self::DEFINITIONS[$feature]) || ! $user?->is_active || ! $user->hasAdminShellAccess()) {
            return false;
        }

        $state = $this->state($feature, $configuration);
        if ($state['mode'] !== 'legacy' && ! $user->selectedSchool) {
            return false;
        }

        return match ($state['mode']) {
            'legacy' => null,
            'all' => true,
            'pilot' => ($state['accounts'][(int) $user->id] ?? null) === (int) $user->school_id,
            default => false,
        };
    }

    /**
     * @return list<array{key: string, label: string, mode: string, revision: int, pilots: list<array{id: int, label: string, school_id: int, school_label: string}>}>
     */
    public function listing(): array
    {
        $configuration = SchoolTool::query()->oldest('id')->first();

        return array_map(fn (string $feature): array => $this->describe($feature, $configuration), array_keys(self::DEFINITIONS));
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
    public function searchPilotUsers(int $schoolId, string $search): array
    {
        $terms = preg_split('/\s+/', trim(str_replace(['%', '_', '\\'], ' ', $search)), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if (mb_strlen(implode('', $terms)) < 2) {
            return [];
        }

        $query = $this->eligibleUsers()->where('school_id', $schoolId);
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
     * @return array{key: string, label: string, mode: string, revision: int, pilots: list<array{id: int, label: string, school_id: int, school_label: string}>}
     */
    public function update(string $feature, string $mode, int $revision, array $pilotUserIds): array
    {
        abort_unless(isset(self::DEFINITIONS[$feature]), 404);

        return DB::transaction(function () use ($feature, $mode, $revision, $pilotUserIds): array {
            $configuration = SchoolTool::query()->oldest('id')->lockForUpdate()->first();
            abort_unless($configuration, 409, 'Die globale Schooltool-Konfiguration ist noch nicht eingerichtet.');

            $state = $this->state($feature, $configuration);
            abort_unless($state['revision'] === $revision, 409, 'Die Freigabe wurde inzwischen geändert. Bitte neu laden.');

            $accounts = [];
            if ($mode === 'pilot') {
                $accounts = $this->eligibleUsers()->whereKey($pilotUserIds)->pluck('school_id', 'id')
                    ->map(fn (mixed $schoolId): int => (int) $schoolId)->all();

                if ($accounts === [] || count($accounts) !== count($pilotUserIds)) {
                    throw ValidationException::withMessages([
                        'pilot_user_ids' => 'Mindestens ein ausgewähltes Konto ist nicht oder nicht mehr für den Pilotbetrieb berechtigt.',
                    ]);
                }
            }

            $features = $configuration->version_four_features ?? [];
            $features['rollouts'][$feature] = ['mode' => $mode, 'revision' => $revision + 1, 'accounts' => $accounts];
            $configuration->update(['version_four_features' => $features]);

            return $this->describe($feature, $configuration);
        });
    }

    /** @return array{mode: string, revision: int, accounts: array<int, int>} */
    private function state(string $feature, ?SchoolTool $configuration): array
    {
        $stored = $configuration?->version_four_features['rollouts'][$feature] ?? null;
        if ($stored === null) {
            return ['mode' => self::DEFINITIONS[$feature]['initial_mode'] ?? 'off', 'revision' => 0, 'accounts' => []];
        }

        $mode = $stored['mode'] ?? null;

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
            'revision' => (int) ($stored['revision'] ?? 0),
            'accounts' => is_array($stored['accounts'] ?? null) ? $stored['accounts'] : [],
        ];
    }

    /** @return array{key: string, label: string, mode: string, revision: int, pilots: list<array{id: int, label: string, school_id: int, school_label: string}>} */
    private function describe(string $feature, ?SchoolTool $configuration): array
    {
        $state = $this->state($feature, $configuration);
        $accounts = $state['accounts'];
        $pilots = $accounts === [] ? [] : $this->eligibleUsers()->whereKey(array_keys($accounts))->orderBy('last_name')->get()
            ->filter(fn (User $user): bool => $accounts[(int) $user->id] === (int) $user->school_id)
            ->map(fn (User $user): array => $this->describeAccount($user))
            ->values()
            ->all();

        return [
            'key' => $feature,
            'label' => self::DEFINITIONS[$feature]['label'],
            'mode' => $state['mode'],
            'revision' => $state['revision'],
            'pilots' => $pilots,
        ];
    }

    /** @return Builder<User> */
    private function eligibleUsers(): Builder
    {
        $roles = app(AccessScopeService::class)->roleNamesForScope('admin_shell_access');

        return User::query()->where('is_active', true)
            ->whereHas('selectedSchool')
            ->whereHas('roles', fn (Builder $rolesQuery): Builder => $rolesQuery
                ->where(fn (Builder $eligible): Builder => $eligible->whereIn('name', $roles)->orWhere('is_admin', true)))
            ->with('selectedSchool:id,long_name,short_name');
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

<?php

namespace App\Services;

use App\Models\Licence;
use App\Models\LicenceModule;
use App\Models\LicenceUserPlan;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolUserLicence;
use App\Models\User;
use App\Models\UserLicence;
use App\Models\UserLicenceGrant;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LicenceService
{
    public function findToolLicence(?string $moduleKey): ?Licence
    {
        if (! in_array($moduleKey, LicenceModule::KEYS, true)) {
            return null;
        }

        return $this->licencesByModule([$moduleKey])->get($moduleKey);
    }

    /**
     * @param  list<string>  $moduleKeys
     * @return Collection<string, Licence>
     */
    public function licencesByModule(array $moduleKeys = LicenceModule::KEYS): Collection
    {
        return LicenceModule::query()
            ->whereKey(array_values(array_intersect($moduleKeys, LicenceModule::KEYS)))
            ->with('licence')
            ->get()
            ->mapWithKeys(fn (LicenceModule $binding): array => [
                $binding->module_key => $binding->licence->setRelation('moduleBinding', $binding),
            ]);
    }

    private ?bool $directLicenceTablesAvailable = null;

    public function selectableSchoolLicences($school)
    {
        return SchoolLicence::where('school_id', $school->id)->get();
    }

    public function isLicenceValid(?School $school, ?string $moduleKey): bool
    {
        return $this->licenceStatus($school, $moduleKey) === 'active';
    }

    public function licenceStatus(?School $school, ?string $moduleKey): string
    {
        return $school ? $this->schoolStatusForLicence($school, $this->findToolLicence($moduleKey)) : 'missing';
    }

    public function schoolStatusForLicence(?School $school, ?Licence $licence): string
    {
        if (! $school || ! $licence) {
            return 'missing';
        }

        if ($licence->configuredLicenceType() === Licence::TYPE_USER) {
            return 'missing';
        }

        if ($licence->configuredLicenceType() === Licence::TYPE_SCHOOL) {
            return $this->structuredSchoolAccessStatus($school, $licence);
        }

        if ($this->usesStructuredLicenceModel($licence)) {
            return $this->structuredSchoolAccessStatus($school, $licence);
        }

        $schoolLicence = SchoolLicence::where('school_id', $school->id)
            ->where('licence_id', $licence->id)
            ->first();

        if (! $schoolLicence) {
            return 'missing';
        }

        return $this->schoolLicenceStatus($schoolLicence, $licence);
    }

    public function toolAccessStatusForUser(?User $user, ?School $school, string $app, array $candidateRoleNames = []): string
    {
        if (! $school) {
            return 'missing';
        }

        $licence = $this->findToolLicence($app);
        if (! $licence) {
            return 'missing';
        }

        if ($licence->configuredLicenceType() === Licence::TYPE_SCHOOL) {
            return $this->structuredSchoolAccessStatus($school, $licence);
        }

        $grant = $this->userLicenceGrants($user, $school, [$licence->id])->get($licence->id);
        $directStatus = $grant && $user
            ? $this->userLicenceGrantStatus($grant, $this->roleNamesForUser($user), $candidateRoleNames)
            : 'missing';
        if ($directStatus === 'active' || $licence->configuredLicenceType() === Licence::TYPE_USER) {
            return $directStatus;
        }

        if ($this->usesStructuredLicenceModel($licence)) {
            $status = $this->structuredToolAccessStatusForUser($user, $school, $licence, $candidateRoleNames);

            return $status === 'missing' ? $directStatus : $status;
        }

        $schoolLicence = SchoolLicence::where('school_id', $school->id)
            ->where('licence_id', $licence->id)
            ->first();

        $schoolStatus = $this->schoolLicenceStatus($schoolLicence, $licence);
        if ($schoolStatus !== 'active') {
            return $schoolStatus === 'missing' ? $directStatus : $schoolStatus;
        }

        if (! $user || ! $schoolLicence) {
            return 'active';
        }

        $status = $this->userLicenceStatusForTool($user, $schoolLicence, $licence, $candidateRoleNames);

        return $status === 'missing' ? $directStatus : $status;
    }

    /**
     * Resolve several tool licence statuses using shared queries for the current request.
     *
     * @param  array<string, array<int, string>>  $appsWithCandidateRoles
     * @return array<string, string>
     */
    public function toolAccessStatusesForUser(?User $user, ?School $school, array $appsWithCandidateRoles): array
    {
        $statuses = collect($appsWithCandidateRoles)
            ->mapWithKeys(fn ($_roles, string $app): array => [$app => 'missing'])
            ->all();

        if (! $school || empty($appsWithCandidateRoles)) {
            return $statuses;
        }

        $licences = $this->licencesByModule(array_keys($appsWithCandidateRoles));

        if ($licences->isEmpty()) {
            return $statuses;
        }

        $schoolLicences = SchoolLicence::query()
            ->where('school_id', $school->id)
            ->whereIn('licence_id', $licences->pluck('id'))
            ->get()
            ->keyBy('licence_id');

        $userRoleNames = $user ? $this->roleNamesForUser($user) : [];
        $directGrants = $this->userLicenceGrants($user, $school, $licences->pluck('id')->all());
        $expiredDirectGrants = [];
        $structuredAssignmentTypesByLicenceId = [];

        foreach ($appsWithCandidateRoles as $app => $candidateRoleNames) {
            /** @var Licence|null $licence */
            $licence = $licences->get($app);
            if (! $licence || ! $user || $licence->configuredLicenceType() !== null || ! $this->usesStructuredLicenceModel($licence)) {
                continue;
            }

            $assignmentTypes = $this->structuredRelevantAssignmentTypesFromRoleNames($userRoleNames, $licence, $candidateRoleNames);
            if (! empty($assignmentTypes)) {
                $structuredAssignmentTypesByLicenceId[$licence->id] = $assignmentTypes;
            }
        }

        $structuredAssignments = collect();
        if ($user && ! empty($structuredAssignmentTypesByLicenceId)) {
            $structuredAssignments = SchoolUserLicence::query()
                ->where('school_id', $school->id)
                ->where('user_id', $user->id)
                ->whereIn('licence_id', array_keys($structuredAssignmentTypesByLicenceId))
                ->whereIn('assignment_type', collect($structuredAssignmentTypesByLicenceId)->flatten()->unique()->values()->all())
                ->orderBy('valid_until')
                ->get()
                ->groupBy('licence_id')
                ->map(fn (Collection $assignments): Collection => $assignments->groupBy('assignment_type'));
        }

        foreach ($appsWithCandidateRoles as $app => $candidateRoleNames) {
            /** @var Licence|null $licence */
            $licence = $licences->get($app);
            if (! $licence) {
                continue;
            }

            /** @var SchoolLicence|null $schoolLicence */
            $schoolLicence = $schoolLicences->get($licence->id);
            if ($licence->configuredLicenceType() === Licence::TYPE_SCHOOL) {
                $statuses[$app] = $this->structuredSchoolAccessStatusFromAssignment($schoolLicence, $licence);

                continue;
            }

            if ($grant = $directGrants->get($licence->id)) {
                $directStatus = $this->userLicenceGrantStatus($grant, $userRoleNames, $candidateRoleNames);
                if ($directStatus === 'active') {
                    $statuses[$app] = 'active';

                    continue;
                }
                if ($directStatus === 'expired') {
                    $expiredDirectGrants[] = $app;
                }
            }

            if ($licence->configuredLicenceType() === Licence::TYPE_USER) {
                continue;
            }

            if ($this->usesStructuredLicenceModel($licence)) {
                $statuses[$app] = $this->structuredToolAccessStatusForUserFromLoaded(
                    $user,
                    $schoolLicence,
                    $licence,
                    $candidateRoleNames,
                    $userRoleNames,
                    $structuredAssignments->get($licence->id, collect())
                );

                continue;
            }

            $schoolStatus = $this->schoolLicenceStatus($schoolLicence, $licence);
            if ($schoolStatus !== 'active') {
                $statuses[$app] = $schoolStatus;

                continue;
            }

            if (! $user || ! $schoolLicence) {
                $statuses[$app] = 'active';

                continue;
            }

            $statuses[$app] = $this->userLicenceStatusForToolFromRoleNames($user, $schoolLicence, $licence, $candidateRoleNames, $userRoleNames);
        }

        foreach ($expiredDirectGrants as $app) {
            if ($statuses[$app] === 'missing') {
                $statuses[$app] = 'expired';
            }
        }

        return $statuses;
    }

    private function userLicenceGrants(?User $user, School $school, array $licenceIds): Collection
    {
        if (! $user || $user->isExplicitlyInactive() || (int) $user->school_id !== (int) $school->id || $school->trashed()
            || ! $this->directLicenceTablesAvailable()) {
            return collect();
        }

        return UserLicenceGrant::query()
            ->where('user_id', $user->id)
            ->where('school_id', $school->id)
            ->when($licenceIds !== [], fn ($query) => $query->whereHas('userLicence', fn ($models) => $models->whereIn('licence_id', $licenceIds)))
            ->with('userLicence')
            ->get()
            ->keyBy(fn (UserLicenceGrant $grant): int => (int) $grant->userLicence->licence_id);
    }

    public function directLicenceTablesAvailable(): bool
    {
        return $this->directLicenceTablesAvailable ??= Schema::hasTable('user_licence_grants');
    }

    private function userLicenceGrantStatus(UserLicenceGrant $grant, array $userRoleNames, array $candidateRoleNames): string
    {
        $appRoles = $candidateRoleNames === [] ? $userRoleNames : array_intersect($userRoleNames, $candidateRoleNames);
        if (array_intersect($appRoles, $grant->userLicence->role_names) === []) {
            return 'missing';
        }

        return $this->datedAccessStatus($grant->valid_until, $grant->valid_from);
    }

    /**
     * @return list<array{id: int, name: string, valid_from: string, valid_until: string}>
     */
    public function personalLicenceOverview(?User $user, School $school): array
    {
        $roles = $user ? $this->roleNamesForUser($user) : [];

        return $this->userLicenceGrants($user, $school, [])
            ->filter(fn (UserLicenceGrant $grant): bool => array_intersect($roles, $grant->userLicence->role_names) !== [])
            ->sortBy(fn (UserLicenceGrant $grant): string => $grant->userLicence->name)
            ->map(fn (UserLicenceGrant $grant): array => [
                'id' => $grant->id,
                'name' => $grant->userLicence->name,
                'valid_from' => $grant->valid_from,
                'valid_until' => $grant->valid_until,
            ])
            ->values()
            ->all();
    }

    public function schoolLicenceStatus(?SchoolLicence $schoolLicence, ?Licence $licence = null): string
    {
        if (! $schoolLicence) {
            return 'missing';
        }

        $licenceModel = $this->effectiveSchoolLicenceModel($schoolLicence, $licence);
        $schoolLicenceRequired = $this->toBool($licenceModel['school_licence_required'] ?? true, true);
        if (! $schoolLicenceRequired) {
            return 'active';
        }

        if ($schoolLicence->valid_until === null) {
            return 'active';
        }

        try {
            $validUntil = Carbon::parse($schoolLicence->valid_until)->toDateString();
        } catch (\Throwable $e) {
            // Fail closed on malformed dates for security-sensitive checks.
            return 'expired';
        }

        return $validUntil >= Carbon::today()->toDateString() ? 'active' : 'expired';
    }

    public function selectableSchoolLicenceOverview(string $app): array
    {
        $licence = $this->findToolLicence($app);
        $schools = School::selectables()->get();

        if (! $licence) {
            return [
                'licence' => null,
                'schools' => $schools,
                'active_schools' => collect(),
                'status_by_school_id' => collect(),
                'overall_status' => 'missing',
            ];
        }

        $schoolIds = $schools->pluck('id');

        $schoolLicences = $schoolIds->isEmpty()
            ? collect()
            : SchoolLicence::query()
                ->where('licence_id', $licence->id)
                ->whereIn('school_id', $schoolIds)
                ->get()
                ->keyBy('school_id');

        $statusBySchoolId = $schools->mapWithKeys(function (School $school) use ($schoolLicences, $licence) {
            if ($this->usesStructuredLicenceModel($licence)) {
                return [$school->id => $this->structuredSchoolAccessStatus($school, $licence)];
            }

            /** @var SchoolLicence|null $schoolLicence */
            $schoolLicence = $schoolLicences->get($school->id);

            return [$school->id => $this->schoolLicenceStatus($schoolLicence, $licence)];
        });

        $activeSchools = $schools
            ->filter(fn (School $school) => $statusBySchoolId->get($school->id) === 'active')
            ->values();

        $hasAnySchoolWithLicence = $statusBySchoolId
            ->contains(fn (string $status) => $status !== 'missing');

        $overallStatus = 'missing';
        if ($activeSchools->isNotEmpty()) {
            $overallStatus = 'active';
        } elseif ($hasAnySchoolWithLicence) {
            $overallStatus = 'expired';
        }

        return [
            'licence' => $licence,
            'schools' => $schools,
            'active_schools' => $activeSchools,
            'status_by_school_id' => $statusBySchoolId,
            'overall_status' => $overallStatus,
        ];
    }

    public function selectableSchoolsForTool(string $app): array
    {
        $overview = $this->selectableSchoolLicenceOverview($app);
        $licence = $overview['licence'];

        $schools = collect();
        if ($licence && $overview['active_schools']->isNotEmpty()) {
            $activeSchoolIds = $overview['active_schools']->pluck('id');

            $schools = School::selectables()
                ->whereIn('id', $activeSchoolIds)
                ->with(['licences' => function ($query) use ($licence) {
                    $query->where('licences.id', $licence->id);
                }])
                ->get();
        }

        return [
            'licence' => $licence,
            'schools' => $schools,
            'status' => $overview['overall_status'],
        ];
    }

    public function selectableActiveLicencesForSchool(School $school): Collection
    {
        $schoolLicences = SchoolLicence::query()
            ->where('school_id', $school->id)
            ->with('licence')
            ->get()
            ->keyBy('licence_id');

        return Licence::query()
            ->where('is_selectable', true)
            ->with('moduleBinding')
            ->get()
            ->filter(function (Licence $licence) use ($school, $schoolLicences) {
                if ($licence->configuredLicenceType() === Licence::TYPE_USER) {
                    return false;
                }

                if ($licence->configuredLicenceType() === Licence::TYPE_SCHOOL) {
                    return $this->structuredSchoolAccessStatusFromAssignment($schoolLicences->get($licence->id), $licence) === 'active';
                }

                if ($this->usesStructuredLicenceModel($licence)) {
                    return $this->structuredSchoolAccessStatus($school, $licence) === 'active';
                }

                /** @var SchoolLicence|null $schoolLicence */
                $schoolLicence = $schoolLicences->get($licence->id);

                return $schoolLicence !== null
                    && $this->schoolLicenceStatus($schoolLicence, $licence) === 'active';
            })
            ->map(function (Licence $licence) use ($schoolLicences) {
                /** @var SchoolLicence|null $schoolLicence */
                $schoolLicence = $schoolLicences->get($licence->id);
                if ($schoolLicence) {
                    $licence->setRelation('pivot', $schoolLicence);
                }

                return $licence;
            })
            ->sortBy('long_name')
            ->values();
    }

    public function isAssignableSchoolLicence(Licence $licence): bool
    {
        return $licence->configuredLicenceType() !== Licence::TYPE_USER
            && $licence->school_licence_enabled
            && $this->normalizeLicenceModel($licence->licence_model)['school_licence_required'];
    }

    public function schoolAddLicence($school, $data, bool $newSchoolLicenceOnly = false): SchoolLicence
    {
        return DB::transaction(function () use ($school, $data, $newSchoolLicenceOnly): SchoolLicence {
            $licence = Licence::query()->lockForUpdate()->findOrFail((int) $data['licence_id']);
            abort_if($licence->configuredLicenceType() === Licence::TYPE_USER, 409, 'Eine User-Lizenz kann nicht an eine Schule vergeben werden.');
            abort_if($newSchoolLicenceOnly && ! $this->isAssignableSchoolLicence($licence), 409, 'Diese Lizenz ist nicht mehr als Schullizenz verfügbar.');

            if (isset($data['school_licence_id'])) {
                $schoolLicence = $licence->schoolAssignments()
                    ->where('school_id', $school['id'])
                    ->lockForUpdate()
                    ->find($data['school_licence_id']);

                abort_if($newSchoolLicenceOnly || ! $schoolLicence, 409, 'Diese Lizenzzuweisung ist nicht mehr verfügbar. Lade die Übersicht neu.');

                $schoolLicence->valid_until = $data['valid_until'] ?? null;
                $schoolLicence->save();

                return $schoolLicence;
            }

            $templateModel = $this->normalizeLicenceModel($licence->licence_model);
            $schoolLicence = $licence->schoolAssignments()->where('school_id', $school['id'])->first();

            if ($schoolLicence) {
                abort_if($newSchoolLicenceOnly, 409, 'Diese Lizenz ist der Schule bereits zugewiesen.');
                $schoolLicence->valid_until = $data['valid_until'];
                if ($schoolLicence->licence_model === null) {
                    $schoolLicence->licence_model = $templateModel;
                }
                $schoolLicence->save();

                return $schoolLicence;
            }

            return SchoolLicence::create([
                'school_id' => $school['id'],
                'licence_id' => $licence->id,
                'valid_until' => $data['valid_until'] ?? null,
                'licence_model' => $templateModel,
            ]);
        });
    }

    public function setLicenceType(Licence $licence, string $type): void
    {
        $directLicencesAvailable = $this->directLicenceTablesAvailable();
        abort_if($type === Licence::TYPE_USER && ! $directLicencesAvailable, 503, 'Die User-Lizenzvergabe ist noch nicht eingerichtet.');

        if ($licence->exists) {
            abort_if(
                $licence->schoolAssignments()->exists()
                || $licence->schoolUserLicences()->exists()
                || ($directLicencesAvailable && $licence->directUserGrants()->exists()),
                409,
                'Der Lizenztyp kann nach einer Vergabe nicht mehr geändert werden.',
            );
        }

        $licence->licence_model = [...($licence->licence_model ?? []), 'licence_type' => $type];
        $licence->save();

        if ($type === Licence::TYPE_USER) {
            $licence->directUserLicences()->firstOrCreate([], [
                'name' => Str::limit($licence->name, 120, ''),
                'role_names' => [],
            ]);
        }
    }

    public function deleteLicences($ids)
    {

        // Wenn die Schule eine Lizenz zugeordnet hat, kann nicht gelöscht werden
        if (SchoolLicence::whereIn('licence_id', $ids)->exists()) {
            abort(409, 'Mindestens eine Lizenz ist noch einer Schule zugeordnet und kann nicht gelöscht werden.');
        }

        abort_if($this->directLicenceTablesAvailable() && UserLicence::query()->whereIn('licence_id', $ids)->exists(),
            409, 'Mindestens ein Modul wird von einem Userlizenzmodell verwendet.');

        abort_if(LicenceModule::query()->whereIn('licence_id', $ids)->exists(),
            409, 'Mindestens eine Lizenz ist einem Modul zugeordnet.');

        Licence::whereIn('id', $ids)->delete();
    }

    public function checkLicence(School $school, ?Licence $licence): array
    {
        if (! $licence) {
            return ['status' => 'error', 'msg' => 'Die Lizenz konnte nicht gefunden werden.'];
        }

        $school_licence = SchoolLicence::where('school_id', $school->id)->where('licence_id', $licence->id)->first();
        if (! $school_licence) {
            return ['status' => 'error', 'msg' => 'Die Schule hat für die App keine Lizenz.'];
        }

        if ($this->schoolStatusForLicence($school, $licence) !== 'active') {
            return ['status' => 'error', 'msg' => 'Die Lizenz für die App ist abgelaufen.'];
        }

        return ['status' => 'ok'];
    }

    public function saveLicenceModel(Licence $licence, array $licenceModel): Licence
    {
        if ($this->isStructuredLicenceConfiguration($licenceModel)) {
            $normalizedStructuredConfiguration = $this->normalizeStructuredLicenceConfiguration($licenceModel);

            $licence->licence_schema_version = 2;
            $licence->school_licence_enabled = $normalizedStructuredConfiguration['school_licence_enabled'];
            $licence->school_price_per_year = $normalizedStructuredConfiguration['school_price_per_year'];
            $licence->school_included_storage_gb = $normalizedStructuredConfiguration['school_included_storage_gb'];
            $licence->school_extra_storage_step_gb = $normalizedStructuredConfiguration['school_extra_storage_step_gb'];
            $licence->school_extra_storage_step_price = $normalizedStructuredConfiguration['school_extra_storage_step_price'];
            $licence->admin_licence_enabled = $normalizedStructuredConfiguration['admin_licence_enabled'];
            $licence->admin_price_per_year = $normalizedStructuredConfiguration['admin_price_per_year'];
            $licence->admin_role_names = $normalizedStructuredConfiguration['admin_role_names'];
            $licence->admin_included_storage_gb = $normalizedStructuredConfiguration['admin_included_storage_gb'];
            $licence->admin_extra_storage_step_gb = $normalizedStructuredConfiguration['admin_extra_storage_step_gb'];
            $licence->admin_extra_storage_step_price = $normalizedStructuredConfiguration['admin_extra_storage_step_price'];
            $licence->user_licence_enabled = $normalizedStructuredConfiguration['user_licence_enabled'];
            $licence->user_price_per_year = $normalizedStructuredConfiguration['user_price_per_year'];
            $licence->user_role_names = $normalizedStructuredConfiguration['user_role_names'];
            $licence->user_included_storage_gb = $normalizedStructuredConfiguration['user_included_storage_gb'];
            $licence->user_extra_storage_step_gb = $normalizedStructuredConfiguration['user_extra_storage_step_gb'];
            $licence->user_extra_storage_step_price = $normalizedStructuredConfiguration['user_extra_storage_step_price'];
            $licence->save();
            $licence->refresh();

            return $licence;
        }

        $normalizedModel = $this->normalizeLicenceModel($licenceModel);
        if ($licence->configuredLicenceType() !== null) {
            $normalizedModel['licence_type'] = $licence->configuredLicenceType();
        }
        $syncedPlansByRole = $this->syncLicenceUserPlans($licence, $normalizedModel['user_licence_plans_by_role'] ?? []);
        $normalizedModel['user_licence_plans_by_role'] = $syncedPlansByRole;
        $licence->licence_model = $normalizedModel;
        $licence->save();
        $licence->refresh();

        return $licence;
    }

    public function editableLicenceConfiguration(Licence $licence): array
    {
        if ($this->usesStructuredLicenceModel($licence) || $this->licenceHasStructuredConfiguration($licence)) {
            return $this->normalizeStructuredLicenceConfiguration([
                'school_licence_enabled' => $licence->school_licence_enabled,
                'school_price_per_year' => $licence->school_price_per_year,
                'school_included_storage_gb' => $licence->school_included_storage_gb,
                'school_extra_storage_step_gb' => $licence->school_extra_storage_step_gb,
                'school_extra_storage_step_price' => $licence->school_extra_storage_step_price,
                'admin_licence_enabled' => $licence->admin_licence_enabled,
                'admin_price_per_year' => $licence->admin_price_per_year,
                'admin_role_names' => $licence->admin_role_names,
                'admin_included_storage_gb' => $licence->admin_included_storage_gb,
                'admin_extra_storage_step_gb' => $licence->admin_extra_storage_step_gb,
                'admin_extra_storage_step_price' => $licence->admin_extra_storage_step_price,
                'user_licence_enabled' => $licence->user_licence_enabled,
                'user_price_per_year' => $licence->user_price_per_year,
                'user_role_names' => $licence->user_role_names,
                'user_included_storage_gb' => $licence->user_included_storage_gb,
                'user_extra_storage_step_gb' => $licence->user_extra_storage_step_gb,
                'user_extra_storage_step_price' => $licence->user_extra_storage_step_price,
            ]);
        }

        $legacyLicenceModel = $this->normalizeLicenceModel($licence->licence_model);
        $requiredLegacyRoles = collect($legacyLicenceModel['user_licence_required_by_role'] ?? [])
            ->filter(fn ($isRequired) => (bool) $isRequired)
            ->keys()
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->values()
            ->all();

        $adminRoleNames = collect($requiredLegacyRoles)
            ->filter(fn (string $roleName) => $this->looksLikeAdminRoleName($roleName))
            ->values()
            ->all();

        $userRoleNames = collect($requiredLegacyRoles)
            ->filter(fn (string $roleName) => ! $this->looksLikeAdminRoleName($roleName))
            ->values()
            ->all();

        return $this->normalizeStructuredLicenceConfiguration([
            'school_licence_enabled' => $this->toBool($legacyLicenceModel['school_licence_required'] ?? true, true),
            'school_price_per_year' => $licence->price_per_year,
            'school_included_storage_gb' => null,
            'school_extra_storage_step_gb' => null,
            'school_extra_storage_step_price' => null,
            'admin_licence_enabled' => count($adminRoleNames) > 0,
            'admin_price_per_year' => null,
            'admin_role_names' => $adminRoleNames,
            'admin_included_storage_gb' => null,
            'admin_extra_storage_step_gb' => null,
            'admin_extra_storage_step_price' => null,
            'user_licence_enabled' => count($userRoleNames) > 0,
            'user_price_per_year' => null,
            'user_role_names' => $userRoleNames,
            'user_included_storage_gb' => null,
            'user_extra_storage_step_gb' => null,
            'user_extra_storage_step_price' => null,
        ]);
    }

    public function normalizeStructuredLicenceConfiguration(mixed $licenceConfiguration): array
    {
        if (is_string($licenceConfiguration)) {
            $decoded = json_decode($licenceConfiguration, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $licenceConfiguration = $decoded;
            }
        }

        $licenceConfiguration = is_array($licenceConfiguration) ? $licenceConfiguration : [];

        return [
            'school_licence_enabled' => $this->toBool($licenceConfiguration['school_licence_enabled'] ?? true, true),
            'school_price_per_year' => $this->normalizePriceString($licenceConfiguration['school_price_per_year'] ?? null),
            'school_included_storage_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['school_included_storage_gb'] ?? null),
            'school_extra_storage_step_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['school_extra_storage_step_gb'] ?? null),
            'school_extra_storage_step_price' => $this->normalizePriceString($licenceConfiguration['school_extra_storage_step_price'] ?? null),
            'admin_licence_enabled' => $this->toBool($licenceConfiguration['admin_licence_enabled'] ?? false, false),
            'admin_price_per_year' => $this->normalizePriceString($licenceConfiguration['admin_price_per_year'] ?? null),
            'admin_role_names' => $this->normalizeRoleNames($licenceConfiguration['admin_role_names'] ?? []),
            'admin_included_storage_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['admin_included_storage_gb'] ?? null),
            'admin_extra_storage_step_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['admin_extra_storage_step_gb'] ?? null),
            'admin_extra_storage_step_price' => $this->normalizePriceString($licenceConfiguration['admin_extra_storage_step_price'] ?? null),
            'user_licence_enabled' => $this->toBool($licenceConfiguration['user_licence_enabled'] ?? false, false),
            'user_price_per_year' => $this->normalizePriceString($licenceConfiguration['user_price_per_year'] ?? null),
            'user_role_names' => $this->normalizeRoleNames($licenceConfiguration['user_role_names'] ?? []),
            'user_included_storage_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['user_included_storage_gb'] ?? null),
            'user_extra_storage_step_gb' => $this->normalizePositiveIntegerString($licenceConfiguration['user_extra_storage_step_gb'] ?? null),
            'user_extra_storage_step_price' => $this->normalizePriceString($licenceConfiguration['user_extra_storage_step_price'] ?? null),
        ];
    }

    public function normalizeLicenceModel($licenceModel): array
    {
        $default = $this->defaultLicenceModel();

        $licenceModel = $this->parseLicenceModelInput($licenceModel);

        if (! is_array($licenceModel)) {
            return $default;
        }

        $schoolLicenceRequired = $this->toBool($licenceModel['school_licence_required'] ?? $default['school_licence_required'], true);

        $affectedRolesRaw = $licenceModel['affected_roles'] ?? [];
        $affectedRoles = [];
        if (is_array($affectedRolesRaw)) {
            foreach ($affectedRolesRaw as $role) {
                if (! is_string($role)) {
                    continue;
                }
                $role = trim($role);
                if ($role === '' || in_array($role, $affectedRoles, true)) {
                    continue;
                }
                $affectedRoles[] = $role;
            }
        }

        $roleRequirementsRaw = $licenceModel['user_licence_required_by_role'] ?? [];
        $roleRequirementsRaw = is_array($roleRequirementsRaw) ? $roleRequirementsRaw : [];
        $roleRequirements = [];

        foreach ($affectedRoles as $roleName) {
            $roleRequirements[$roleName] = $this->toBool($roleRequirementsRaw[$roleName] ?? false, false);
        }

        $rolePlansRaw = $licenceModel['user_licence_plans_by_role'] ?? [];
        $rolePlansRaw = is_array($rolePlansRaw) ? $rolePlansRaw : [];
        $rolePlans = [];

        foreach ($affectedRoles as $roleName) {
            $rawPlans = $rolePlansRaw[$roleName] ?? [];
            $rawPlans = is_array($rawPlans) ? $rawPlans : [];

            $plans = [];
            foreach ($rawPlans as $plan) {
                if (! is_array($plan)) {
                    continue;
                }

                $planId = null;
                if (array_key_exists('id', $plan) && is_numeric($plan['id'])) {
                    $planId = (int) $plan['id'];
                }

                $text = trim((string) ($plan['text'] ?? ''));
                $pricePerYear = trim((string) ($plan['price_per_year'] ?? ''));

                // Leere UI-Zeilen nicht persistieren.
                if ($text === '' && $pricePerYear === '') {
                    continue;
                }

                if ($text === '') {
                    continue;
                }

                $normalizedPlan = [
                    'text' => mb_substr($text, 0, 255),
                    'price_per_year' => mb_substr($pricePerYear, 0, 255),
                ];
                if ($planId) {
                    $normalizedPlan['id'] = $planId;
                }

                $plans[] = $normalizedPlan;
            }

            $rolePlans[$roleName] = $plans;

            if (($roleRequirements[$roleName] ?? false) === true && count($rolePlans[$roleName]) === 0) {
                $rolePlans[$roleName][] = $this->defaultUserLicencePlan();
            }
        }

        return [
            'school_licence_required' => $schoolLicenceRequired,
            'affected_roles' => $affectedRoles,
            'user_licence_required_by_role' => $roleRequirements,
            'user_licence_plans_by_role' => $rolePlans,
        ];
    }

    public function mergeLicenceModels(mixed $schoolLicenceModelRaw, mixed $baseLicenceModelRaw): array
    {
        $schoolSourceModel = $this->parseLicenceModelInput($schoolLicenceModelRaw);
        $baseSourceModel = $this->parseLicenceModelInput($baseLicenceModelRaw);

        $schoolModel = $this->normalizeLicenceModel($schoolSourceModel);
        $baseModel = $this->normalizeLicenceModel($baseSourceModel);

        $affectedRoles = collect(array_merge(
            is_array($schoolModel['affected_roles'] ?? null) ? $schoolModel['affected_roles'] : [],
            is_array($baseModel['affected_roles'] ?? null) ? $baseModel['affected_roles'] : []
        ))
            ->map(fn ($role) => is_string($role) ? trim($role) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $schoolRequiredByRoleSource = is_array($schoolSourceModel['user_licence_required_by_role'] ?? null)
            ? $schoolSourceModel['user_licence_required_by_role']
            : [];
        $baseRequiredByRole = is_array($baseModel['user_licence_required_by_role'] ?? null)
            ? $baseModel['user_licence_required_by_role']
            : [];

        $schoolPlansByRole = is_array($schoolModel['user_licence_plans_by_role'] ?? null)
            ? $schoolModel['user_licence_plans_by_role']
            : [];
        $basePlansByRole = is_array($baseModel['user_licence_plans_by_role'] ?? null)
            ? $baseModel['user_licence_plans_by_role']
            : [];

        $requiredByRole = [];
        $plansByRole = [];

        foreach ($affectedRoles as $roleName) {
            $requiredByRole[$roleName] = array_key_exists($roleName, $schoolRequiredByRoleSource)
                ? $this->toBool($schoolRequiredByRoleSource[$roleName], false)
                : (bool) ($baseRequiredByRole[$roleName] ?? false);

            $schoolRolePlans = (array_key_exists($roleName, $schoolPlansByRole) && is_array($schoolPlansByRole[$roleName]))
                ? $schoolPlansByRole[$roleName]
                : [];
            $baseRolePlans = (array_key_exists($roleName, $basePlansByRole) && is_array($basePlansByRole[$roleName]))
                ? $basePlansByRole[$roleName]
                : [];

            $mergedPlans = [];
            $seenPlanKeys = [];
            foreach (array_merge($schoolRolePlans, $baseRolePlans) as $plan) {
                if (! is_array($plan)) {
                    continue;
                }

                $planId = (isset($plan['id']) && is_numeric($plan['id'])) ? (int) $plan['id'] : null;
                $planText = isset($plan['text']) ? trim((string) $plan['text']) : '';
                $planPrice = isset($plan['price_per_year']) ? trim((string) $plan['price_per_year']) : '';
                $planKey = $planId !== null && $planId > 0
                    ? "id:{$planId}"
                    : 'txt:'.$planText.'|price:'.$planPrice;

                if (isset($seenPlanKeys[$planKey])) {
                    continue;
                }

                $seenPlanKeys[$planKey] = true;
                $mergedPlans[] = $plan;
            }

            $plansByRole[$roleName] = $mergedPlans;
        }

        $schoolLicenceRequired = $schoolSourceModel !== null && array_key_exists('school_licence_required', $schoolSourceModel)
            ? $this->toBool($schoolSourceModel['school_licence_required'], true)
            : $this->toBool($baseModel['school_licence_required'] ?? true, true);

        return [
            'school_licence_required' => $schoolLicenceRequired,
            'affected_roles' => $affectedRoles,
            'user_licence_required_by_role' => $requiredByRole,
            'user_licence_plans_by_role' => $plansByRole,
        ];
    }

    private function defaultLicenceModel(): array
    {
        return [
            'school_licence_required' => true,
            'affected_roles' => [],
            'user_licence_required_by_role' => [],
            'user_licence_plans_by_role' => [],
        ];
    }

    private function defaultUserLicencePlan(): array
    {
        return [
            'text' => 'Standard',
            'price_per_year' => '0',
        ];
    }

    private function effectiveSchoolLicenceModel(SchoolLicence $schoolLicence, ?Licence $licence = null): array
    {
        if ($this->parseLicenceModelInput($schoolLicence->licence_model) !== null) {
            return $this->normalizeLicenceModel($schoolLicence->licence_model);
        }

        if ($licence && $this->parseLicenceModelInput($licence->licence_model) !== null) {
            return $this->normalizeLicenceModel($licence->licence_model);
        }

        return $this->defaultLicenceModel();
    }

    private function mergedSchoolLicenceModel(SchoolLicence $schoolLicence, ?Licence $licence = null): array
    {
        return $this->mergeLicenceModels($schoolLicence->licence_model, $licence?->licence_model);
    }

    private function userLicenceStatusForTool(User $user, SchoolLicence $schoolLicence, ?Licence $licence = null, array $candidateRoleNames = []): string
    {
        return $this->userLicenceStatusForToolFromRoleNames($user, $schoolLicence, $licence, $candidateRoleNames, $this->roleNamesForUser($user));
    }

    private function userLicenceStatusForToolFromRoleNames(User $user, SchoolLicence $schoolLicence, ?Licence $licence, array $candidateRoleNames, array $userRoleNames): string
    {
        $licenceModel = $this->mergedSchoolLicenceModel($schoolLicence, $licence);

        $requiredRoleNames = collect($licenceModel['user_licence_required_by_role'] ?? [])
            ->filter(fn ($isRequired) => (bool) $isRequired)
            ->keys()
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($requiredRoleNames)) {
            return 'active';
        }

        $candidateRoleNames = collect($candidateRoleNames)
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (! empty($candidateRoleNames)) {
            $userRoleNames = array_values(array_intersect($userRoleNames, $candidateRoleNames));
        }

        $relevantRequiredRoles = array_values(array_intersect($userRoleNames, $requiredRoleNames));
        if (empty($relevantRequiredRoles)) {
            // None of the user's relevant roles require a per-user licence assignment.
            return 'active';
        }

        $assignments = app(SchoolUserLicenceAssignmentService::class)
            ->assignmentsForSchoolLicence($schoolLicence, $requiredRoleNames, [$user->id]);
        $userAssignments = isset($assignments[(string) $user->id]) && is_array($assignments[(string) $user->id])
            ? $assignments[(string) $user->id]
            : [];

        $hasExpiredAssignment = false;

        foreach ($relevantRequiredRoles as $roleName) {
            if (! array_key_exists($roleName, $userAssignments)) {
                continue;
            }

            $entry = $this->normalizeUserLicenceAssignmentEntry($userAssignments[$roleName] ?? null);

            if ($this->isDateActive($entry['valid_until'])) {
                return 'active';
            }

            $hasExpiredAssignment = true;
        }

        return $hasExpiredAssignment ? 'expired' : 'missing';
    }

    private function structuredToolAccessStatusForUserFromLoaded(
        ?User $user,
        ?SchoolLicence $schoolLicence,
        Licence $licence,
        array $candidateRoleNames,
        array $userRoleNames,
        Collection $assignmentsByType
    ): string {
        $schoolStatus = $this->structuredSchoolAccessStatusFromAssignment($schoolLicence, $licence);
        if ($this->structuredSchoolLicenceEnabled($licence) && $schoolStatus !== 'active') {
            return $schoolStatus;
        }

        if (! $user) {
            return 'active';
        }

        $relevantAssignmentTypes = $this->structuredRelevantAssignmentTypesFromRoleNames($userRoleNames, $licence, $candidateRoleNames);
        if (empty($relevantAssignmentTypes)) {
            return 'active';
        }

        $hasExpiredAssignment = false;

        foreach ($relevantAssignmentTypes as $assignmentType) {
            $status = $this->structuredUserAssignmentCollectionStatus($assignmentsByType->get($assignmentType, collect()));

            if ($status === 'active') {
                return 'active';
            }

            if ($status === 'expired') {
                $hasExpiredAssignment = true;
            }
        }

        if ($schoolLicence) {
            $legacyStatus = $this->structuredLegacyAssignmentStatusForUserFromRoleNames($user, $schoolLicence, $licence, $candidateRoleNames, $userRoleNames);
            if ($legacyStatus !== 'missing') {
                return $legacyStatus;
            }
        }

        return $hasExpiredAssignment ? 'expired' : 'missing';
    }

    private function structuredToolAccessStatusForUser(?User $user, School $school, Licence $licence, array $candidateRoleNames = []): string
    {
        $schoolLicence = SchoolLicence::query()
            ->where('school_id', $school->id)
            ->where('licence_id', $licence->id)
            ->first();
        $schoolStatus = $this->structuredSchoolAccessStatusFromAssignment($schoolLicence, $licence);
        if ($this->structuredSchoolLicenceEnabled($licence) && $schoolStatus !== 'active') {
            return $schoolStatus;
        }

        if (! $user) {
            return 'active';
        }

        $relevantAssignmentTypes = $this->structuredRelevantAssignmentTypes($user, $licence, $candidateRoleNames);
        if (empty($relevantAssignmentTypes)) {
            return 'active';
        }

        $assignmentsByType = SchoolUserLicence::query()
            ->where('school_id', $school->id)
            ->where('licence_id', $licence->id)
            ->where('user_id', $user->id)
            ->whereIn('assignment_type', $relevantAssignmentTypes)
            ->orderBy('valid_until')
            ->get()
            ->groupBy('assignment_type');

        $hasExpiredAssignment = false;

        foreach ($relevantAssignmentTypes as $assignmentType) {
            $status = $this->structuredUserAssignmentCollectionStatus($assignmentsByType->get($assignmentType, collect()));

            if ($status === 'active') {
                return 'active';
            }

            if ($status === 'expired') {
                $hasExpiredAssignment = true;
            }
        }

        if ($schoolLicence) {
            $legacyStatus = $this->structuredLegacyAssignmentStatusForUser($user, $schoolLicence, $licence, $candidateRoleNames);
            if ($legacyStatus !== 'missing') {
                return $legacyStatus;
            }
        }

        return $hasExpiredAssignment ? 'expired' : 'missing';
    }

    private function structuredSchoolAccessStatus(School $school, Licence $licence): string
    {
        $schoolLicence = SchoolLicence::query()
            ->where('school_id', $school->id)
            ->where('licence_id', $licence->id)
            ->first();

        return $this->structuredSchoolAccessStatusFromAssignment($schoolLicence, $licence);
    }

    private function structuredSchoolAccessStatusFromAssignment(?SchoolLicence $schoolLicence, Licence $licence): string
    {
        if ($licence->configuredLicenceType() !== Licence::TYPE_SCHOOL && ! $this->structuredSchoolLicenceEnabled($licence)) {
            return 'active';
        }

        if (! $schoolLicence) {
            return 'missing';
        }

        return $this->datedAccessStatus($schoolLicence->valid_until);
    }

    private function structuredRelevantAssignmentTypes(User $user, Licence $licence, array $candidateRoleNames = []): array
    {
        return $this->structuredRelevantAssignmentTypesFromRoleNames($this->roleNamesForUser($user), $licence, $candidateRoleNames);
    }

    private function structuredRelevantAssignmentTypesFromRoleNames(array $userRoleNames, Licence $licence, array $candidateRoleNames = []): array
    {
        $candidateRoleNames = collect($candidateRoleNames)
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (! empty($candidateRoleNames)) {
            $userRoleNames = array_values(array_intersect($userRoleNames, $candidateRoleNames));
        }

        $assignmentTypes = [];

        if ($this->toBool($licence->admin_licence_enabled ?? false, false)) {
            $adminRoleNames = $this->normalizeRoleNames($licence->admin_role_names ?? []);
            if ($this->configuredRolesMatchUserRoles($userRoleNames, $adminRoleNames)) {
                $assignmentTypes[] = 'admin';
            }
        }

        if ($this->toBool($licence->user_licence_enabled ?? false, false)) {
            $userRoleNamesForLicence = $this->normalizeRoleNames($licence->user_role_names ?? []);
            if ($this->configuredRolesMatchUserRoles($userRoleNames, $userRoleNamesForLicence)) {
                $assignmentTypes[] = 'user';
            }
        }

        return array_values(array_unique($assignmentTypes));
    }

    private function structuredLegacyAssignmentStatusForUser(User $user, SchoolLicence $schoolLicence, Licence $licence, array $candidateRoleNames = []): string
    {
        return $this->structuredLegacyAssignmentStatusForUserFromRoleNames($user, $schoolLicence, $licence, $candidateRoleNames, $this->roleNamesForUser($user));
    }

    private function structuredLegacyAssignmentStatusForUserFromRoleNames(User $user, SchoolLicence $schoolLicence, Licence $licence, array $candidateRoleNames, array $userRoleNames): string
    {
        $relevantRoleNamesByType = $this->structuredRelevantRoleNamesByTypeFromRoleNames($userRoleNames, $licence, $candidateRoleNames);
        if (empty($relevantRoleNamesByType)) {
            return 'active';
        }

        $assignments = app(SchoolUserLicenceAssignmentService::class)
            ->assignmentsForSchoolLicence($schoolLicence, collect($relevantRoleNamesByType)->flatten()->values()->all(), [$user->id]);
        $userAssignments = isset($assignments[(string) $user->id]) && is_array($assignments[(string) $user->id])
            ? $assignments[(string) $user->id]
            : [];

        $hasExpiredAssignment = false;

        foreach ($relevantRoleNamesByType as $roleNames) {
            foreach ($roleNames as $roleName) {
                if (! array_key_exists($roleName, $userAssignments)) {
                    continue;
                }

                $entry = $this->normalizeUserLicenceAssignmentEntry($userAssignments[$roleName] ?? null);

                if ($this->isDateActive($entry['valid_until'])) {
                    return 'active';
                }

                $hasExpiredAssignment = true;
            }
        }

        return $hasExpiredAssignment ? 'expired' : 'missing';
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function structuredRelevantRoleNamesByType(User $user, Licence $licence, array $candidateRoleNames = []): array
    {
        return $this->structuredRelevantRoleNamesByTypeFromRoleNames($this->roleNamesForUser($user), $licence, $candidateRoleNames);
    }

    private function structuredRelevantRoleNamesByTypeFromRoleNames(array $userRoleNames, Licence $licence, array $candidateRoleNames = []): array
    {
        $candidateRoleNames = collect($candidateRoleNames)
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (! empty($candidateRoleNames)) {
            $userRoleNames = array_values(array_intersect($userRoleNames, $candidateRoleNames));
        }

        $relevantRoleNamesByType = [];

        if ($this->toBool($licence->admin_licence_enabled ?? false, false)) {
            $matchingAdminRoleNames = $this->matchingConfiguredRoleNames($userRoleNames, $this->normalizeRoleNames($licence->admin_role_names ?? []));
            if (! empty($matchingAdminRoleNames)) {
                $relevantRoleNamesByType['admin'] = $matchingAdminRoleNames;
            }
        }

        if ($this->toBool($licence->user_licence_enabled ?? false, false)) {
            $matchingUserRoleNames = $this->matchingConfiguredRoleNames($userRoleNames, $this->normalizeRoleNames($licence->user_role_names ?? []));
            if (! empty($matchingUserRoleNames)) {
                $relevantRoleNamesByType['user'] = $matchingUserRoleNames;
            }
        }

        return $relevantRoleNamesByType;
    }

    /**
     * @return array<int, string>
     */
    private function roleNamesForUser(User $user): array
    {
        $roles = $user->relationLoaded('roles')
            ? $user->roles
            : $user->roles()->get(['name']);

        return $roles
            ->pluck('name')
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function structuredUserAssignmentCollectionStatus(Collection $assignments): string
    {
        if ($assignments->isEmpty()) {
            return 'missing';
        }

        $hasExpiredAssignment = false;

        foreach ($assignments as $assignment) {
            if (! $assignment instanceof SchoolUserLicence) {
                continue;
            }

            $status = $this->datedAccessStatus(
                $assignment->valid_until?->format('Y-m-d') ?? null,
                $assignment->valid_from?->format('Y-m-d') ?? null
            );

            if ($status === 'active') {
                return 'active';
            }

            if ($status === 'expired') {
                $hasExpiredAssignment = true;
            }
        }

        return $hasExpiredAssignment ? 'expired' : 'missing';
    }

    private function structuredSchoolLicenceEnabled(Licence $licence): bool
    {
        return $this->toBool($licence->school_licence_enabled ?? true, true);
    }

    private function usesStructuredLicenceModel(?Licence $licence): bool
    {
        return $licence !== null
            && isset($licence->licence_schema_version)
            && (int) $licence->licence_schema_version >= 2;
    }

    private function licenceHasStructuredConfiguration(Licence $licence): bool
    {
        return $licence->school_price_per_year !== null
            || $licence->school_included_storage_gb !== null
            || $licence->school_extra_storage_step_gb !== null
            || $licence->school_extra_storage_step_price !== null
            || $licence->admin_price_per_year !== null
            || $licence->admin_included_storage_gb !== null
            || $licence->admin_extra_storage_step_gb !== null
            || $licence->admin_extra_storage_step_price !== null
            || $licence->user_price_per_year !== null
            || $licence->user_included_storage_gb !== null
            || $licence->user_extra_storage_step_gb !== null
            || $licence->user_extra_storage_step_price !== null
            || ! empty($this->normalizeRoleNames($licence->admin_role_names ?? []))
            || ! empty($this->normalizeRoleNames($licence->user_role_names ?? []))
            || $this->toBool($licence->admin_licence_enabled ?? false, false)
            || $this->toBool($licence->user_licence_enabled ?? false, false);
    }

    private function normalizeUserLicenceAssignmentEntry($entry): array
    {
        if (is_string($entry)) {
            $validUntil = trim($entry);

            return [
                'valid_until' => $validUntil !== '' ? $validUntil : null,
                'is_activated' => false,
                'plan_id' => null,
            ];
        }

        if (! is_array($entry)) {
            return [
                'valid_until' => null,
                'is_activated' => false,
                'plan_id' => null,
            ];
        }

        $rawValidUntil = $entry['valid_until'] ?? null;
        $validUntil = is_string($rawValidUntil) && trim($rawValidUntil) !== '' ? trim($rawValidUntil) : null;
        $planId = isset($entry['plan_id']) && is_numeric($entry['plan_id']) && (int) $entry['plan_id'] > 0
            ? (int) $entry['plan_id']
            : null;

        return [
            'valid_until' => $validUntil,
            'is_activated' => (bool) ($entry['is_activated'] ?? false),
            'plan_id' => $planId,
        ];
    }

    private function isDateActive(?string $validUntil): bool
    {
        if (! is_string($validUntil) || trim($validUntil) === '') {
            return true;
        }

        try {
            return Carbon::parse(trim($validUntil))->toDateString() >= Carbon::today()->toDateString();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function datedAccessStatus(?string $validUntil, ?string $validFrom = null): string
    {
        if ($validFrom !== null && trim($validFrom) !== '') {
            try {
                if (Carbon::parse(trim($validFrom))->toDateString() > Carbon::today()->toDateString()) {
                    return 'missing';
                }
            } catch (\Throwable $e) {
                return 'expired';
            }
        }

        if ($validUntil === null || trim($validUntil) === '') {
            return 'active';
        }

        try {
            $normalizedValidUntil = Carbon::parse(trim($validUntil))->toDateString();
        } catch (\Throwable $e) {
            return 'expired';
        }

        return $normalizedValidUntil >= Carbon::today()->toDateString() ? 'active' : 'expired';
    }

    private function toBool($value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (bool) ((int) $value);
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'ja'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'nein'], true)) {
                return false;
            }
        }

        return $default;
    }

    private function parseLicenceModelInput(mixed $licenceModel): ?array
    {
        if (is_string($licenceModel)) {
            $decoded = json_decode($licenceModel, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return null;
            }

            $licenceModel = $decoded;
        }

        return is_array($licenceModel) ? $licenceModel : null;
    }

    private function normalizeRoleNames(mixed $roleNames): array
    {
        if (is_string($roleNames)) {
            $decoded = json_decode($roleNames, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $roleNames = $decoded;
            }
        }

        if (! is_array($roleNames)) {
            return [];
        }

        return collect($roleNames)
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->pipe(function (Collection $roleNames) {
                if ($roleNames->contains('*')) {
                    return collect(['*']);
                }

                return $roleNames;
            })
            ->unique()
            ->values()
            ->all();
    }

    private function configuredRolesMatchUserRoles(array $userRoleNames, array $configuredRoleNames): bool
    {
        if (empty($userRoleNames) || empty($configuredRoleNames)) {
            return false;
        }

        if (in_array('*', $configuredRoleNames, true)) {
            return true;
        }

        return ! empty(array_intersect($userRoleNames, $configuredRoleNames));
    }

    private function matchingConfiguredRoleNames(array $userRoleNames, array $configuredRoleNames): array
    {
        if (empty($userRoleNames) || empty($configuredRoleNames)) {
            return [];
        }

        if (in_array('*', $configuredRoleNames, true)) {
            return $userRoleNames;
        }

        return array_values(array_intersect($userRoleNames, $configuredRoleNames));
    }

    private function normalizePriceString(mixed $price): ?string
    {
        if ($price === null) {
            return null;
        }

        $normalized = trim((string) $price);
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^[1-9][0-9]*$/', $normalized) === 1) {
            return $normalized;
        }

        if (preg_match('/^[1-9][0-9]*[.,]0+$/', $normalized) === 1) {
            return strtok(str_replace(',', '.', $normalized), '.');
        }

        return $normalized;
    }

    private function normalizePositiveIntegerString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        return preg_match('/^[1-9][0-9]*$/', $normalized) === 1 ? $normalized : $normalized;
    }

    private function isStructuredLicenceConfiguration(array $licenceModel): bool
    {
        return array_key_exists('school_licence_enabled', $licenceModel)
            || array_key_exists('school_price_per_year', $licenceModel)
            || array_key_exists('school_included_storage_gb', $licenceModel)
            || array_key_exists('school_extra_storage_step_gb', $licenceModel)
            || array_key_exists('school_extra_storage_step_price', $licenceModel)
            || array_key_exists('admin_licence_enabled', $licenceModel)
            || array_key_exists('admin_price_per_year', $licenceModel)
            || array_key_exists('admin_role_names', $licenceModel)
            || array_key_exists('admin_included_storage_gb', $licenceModel)
            || array_key_exists('admin_extra_storage_step_gb', $licenceModel)
            || array_key_exists('admin_extra_storage_step_price', $licenceModel)
            || array_key_exists('user_licence_enabled', $licenceModel)
            || array_key_exists('user_price_per_year', $licenceModel)
            || array_key_exists('user_role_names', $licenceModel)
            || array_key_exists('user_included_storage_gb', $licenceModel)
            || array_key_exists('user_extra_storage_step_gb', $licenceModel)
            || array_key_exists('user_extra_storage_step_price', $licenceModel);
    }

    private function looksLikeAdminRoleName(string $roleName): bool
    {
        $normalizedRoleName = strtolower(trim($roleName));

        return str_contains($normalizedRoleName, 'admin')
            || in_array($normalizedRoleName, ['super_admin'], true);
    }

    private function syncLicenceUserPlans(Licence $licence, array $plansByRole): array
    {
        $existingPlans = $licence->userPlans()->get()->keyBy('id');
        $keptPlanIds = [];
        $syncedPlansByRole = [];

        foreach ($plansByRole as $roleName => $plans) {
            if (! is_string($roleName) || ! is_array($plans)) {
                continue;
            }

            $roleName = trim($roleName);
            if ($roleName === '') {
                continue;
            }

            $syncedPlansByRole[$roleName] = [];
            $sortOrder = 0;

            foreach ($plans as $plan) {
                if (! is_array($plan)) {
                    continue;
                }

                $text = trim((string) ($plan['text'] ?? ''));
                $pricePerYear = trim((string) ($plan['price_per_year'] ?? ''));
                if ($text === '' || $pricePerYear === '') {
                    continue;
                }

                $planId = (isset($plan['id']) && is_numeric($plan['id'])) ? (int) $plan['id'] : null;
                /** @var LicenceUserPlan $planModel */
                $planModel = ($planId && $existingPlans->has($planId))
                    ? $existingPlans->get($planId)
                    : new LicenceUserPlan(['licence_id' => $licence->id]);

                $planModel->licence_id = $licence->id;
                $planModel->role_name = $roleName;
                $planModel->text = mb_substr($text, 0, 255);
                $planModel->price_per_year = mb_substr($pricePerYear, 0, 255);
                $planModel->sort_order = $sortOrder++;
                $planModel->save();

                $keptPlanIds[] = (int) $planModel->id;

                $syncedPlansByRole[$roleName][] = [
                    'id' => (int) $planModel->id,
                    'text' => $planModel->text,
                    'price_per_year' => $planModel->price_per_year,
                ];
            }
        }

        if (! empty($keptPlanIds)) {
            $licence->userPlans()->whereNotIn('id', $keptPlanIds)->delete();
        } else {
            $licence->userPlans()->delete();
        }

        return $syncedPlansByRole;
    }
}

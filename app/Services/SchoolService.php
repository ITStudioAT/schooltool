<?php

namespace App\Services;

use App\Http\Resources\Admin\LicenceResource;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\SchoolUserLicence;
use App\Models\Schoolyear;
use App\Models\Teacher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class SchoolService
{
    public function create($data)
    {
        return DB::transaction(function () use ($data) {
            // Merken falls upload_file gesetzt ist
            $path = $data['upload_file'] ?? null;
            unset($data['upload_file']);

            // Schule anlegen
            $school = School::create($data);

            // Schuljahre aus Config anlegen (ab aktuellem Schuljahr)
            $schoolyear = $this->createSchoolyearsFromConfig($school);

            // Super-Admin anlegen
            $user = User::create([
                'school_id' => $school->id,
                'schoolyear_id' => $schoolyear->id,
                'last_name' => config('schooltool.sa_last_name') ?: 'Kron',
                'first_name' => config('schooltool.sa_first_name') ?: 'Günther',
                'email' => config('schooltool.sa_email') ?: 'kron@naturwelt.at',
                'password' => $this->superAdminPassword(),
            ]);

            $user->email_verified_at = now();
            $user->confirmed_at = now();
            $user->is_active = 1;
            $user->save();

            $user->assignRole('super_admin');

            // SchoolTool - Record erzeugen
            $schoolTool = SchoolTool::create([
                'school_id' => $school->id,
            ]);

            // Folder für Logo etc anlegen (immer lokal, da Teaching-Uploads direkt auf lokales Dateisystem schreiben)
            $hlp_path = $school->id.'/temp';
            if (! Storage::disk('local')->directoryExists($hlp_path)) {
                Storage::disk('local')->makeDirectory($hlp_path);
            }
            $hlp_path = $school->id.'/excel';
            if (! Storage::disk('local')->directoryExists($hlp_path)) {
                Storage::disk('local')->makeDirectory($hlp_path);
            }
            $hlp_path = $school->id.'/pdf';
            if (! Storage::disk('local')->directoryExists($hlp_path)) {
                Storage::disk('local')->makeDirectory($hlp_path);
            }

            // Logo verschieben
            if ($path) {
                $school = $this->moveLogo($school, $path);
            }

            return $school;
        });
    }

    private function superAdminPassword(): string
    {
        $configuredPassword = config('schooltool.sa_pw');

        return is_string($configuredPassword) && $configuredPassword !== ''
            ? $configuredPassword
            : Hash::make(Str::random(64));
    }

    private function createSchoolyearsFromConfig(School $school): Schoolyear
    {
        $schoolyears = collect(config('schooltool.schoolyears', []))
            ->filter(fn ($entry) => ! empty($entry['name']) && ! empty($entry['from']) && ! empty($entry['to']))
            ->values();

        if ($schoolyears->isEmpty()) {
            return Schoolyear::create([
                'school_id' => $school->id,
                'name' => 'Schuljahr',
                'is_active' => true,
            ]);
        }

        $today = Carbon::today();

        $startIndex = $schoolyears->search(function ($entry) use ($today) {
            $from = Carbon::parse($entry['from'])->startOfDay();
            $to = Carbon::parse($entry['to'])->endOfDay();

            return $today->betweenIncluded($from, $to);
        });

        if ($startIndex === false) {
            $startIndex = $schoolyears->search(function ($entry) use ($today) {
                $from = Carbon::parse($entry['from'])->startOfDay();

                return $from->greaterThanOrEqualTo($today);
            });
        }

        if ($startIndex === false) {
            $startIndex = $schoolyears->count() - 1;
        }

        $activeSchoolyear = null;
        foreach ($schoolyears->slice($startIndex)->values() as $index => $entry) {
            $created = Schoolyear::create([
                'school_id' => $school->id,
                'name' => $entry['name'],
                'concerns' => $entry['concerns'] ?? null,
                'from' => $entry['from'],
                'until' => $entry['to'],
                'sem_2_start' => $entry['sem_2_start'] ?? null,
                'is_active' => $index === 0,
            ]);

            if ($index === 0) {
                $activeSchoolyear = $created;
            }
        }

        return $activeSchoolyear;
    }

    public function update($school, $data)
    {

        // Merken falls upload_file gesetzt ist
        $path = $data['upload_file'] ?? null;
        unset($data['upload_file']);

        // Schule updaten
        $school->update($data);

        // Logo verschieben
        if ($path) {
            $school = $this->moveLogo($school, $path);
        }

        return $school;
    }

    public function deleteSchools($ids)
    {
        foreach ($ids as $id) {
            $this->guardSchoolDeletionAllowed((int) $id);
        }

        foreach ($ids as $id) {
            $this->deleteSchool($id);
        }
    }

    private function guardSchoolDeletionAllowed(int $id): void
    {
        $school = School::find($id);
        if (! $school) {
            return;
        }

        if (SchoolLicence::query()->where('school_id', $id)->exists()) {
            abort(409, "Schule '{$school->long_name}' kann nicht gelöscht werden, weil ihr Lizenzen zugeordnet sind.");
        }
    }

    private function deleteSchool($id): bool
    {

        // Schule 1 kann nicht gelöscht werden (Big Boss Schule)
        if ($id == 1) {
            return false;
        }

        // Schule mit Registers kann nicht gelöscht werden
        if (School::where('id', $id)->has('registers')->exists()) {
            return false;
        }

        // Die Schule hat mehr User als nur den Super-Admin und kann daher nicht gelöscht werden
        if (School::where('id', $id)->has('users', '>', 1)->exists()) {
            return false;
        }

        // Eine Schule darf nicht gelöscht werden, wenn eines ihrer Schuljahre noch Abhängigkeiten hat
        $hasSchoolyearDependencies = Schoolyear::where('school_id', $id)
            ->get()
            ->contains(fn (Schoolyear $schoolyear) => $schoolyear->hasDependencies());
        if ($hasSchoolyearDependencies) {
            return false;
        }

        $school = School::findOrFail($id);

        SchoolUserLicence::query()->where('school_id', $id)->delete();
        SchoolLicence::query()->where('school_id', $id)->delete();

        // Super-Admin löschen
        User::where('school_id', $id)->each(function ($user) {
            $user->syncRoles([]);   // removes all role assignments
            $user->delete();
        });

        // Schuljahr der Schule löschen
        Schoolyear::where('school_id', $id)->delete();

        // SchoolTool der Schule löschen
        SchoolTool::where('school_id', $id)->delete();

        // Schulen löschen
        $school = School::find($id);

        if ($school) {
            // Logo löschen, falls vorhanden
            if ($school->logo) {
                Storage::disk('public')->delete("images/{$school->logo}");
            }

            // Schule löschen
            $this->deleteSchoolPrivateStorageArtifacts((int) $school->id);
            $school->delete();
        }

        return true;
    }

    private function deleteSchoolPrivateStorageArtifacts(int $schoolId): void
    {
        // Keep storage cleanup idempotent and defensive to avoid deletion aborts on partial filesystem errors.
        $paths = [
            (string) $schoolId,
            "materials/schools/{$schoolId}",
            "materials/temp/{$schoolId}",
        ];

        foreach ($paths as $relativePath) {
            try {
                Storage::disk('local')->deleteDirectory($relativePath);
            } catch (\Throwable $e) {
                // Ignore disk-level cleanup errors and continue with direct filesystem fallback below.
            }
        }

        File::deleteDirectory(storage_path("app/private/{$schoolId}"));
        File::deleteDirectory(storage_path("app/private/materials/schools/{$schoolId}"));
        File::deleteDirectory(storage_path("app/private/materials/temp/{$schoolId}"));
    }

    public function schoolInfos(int|School $school): array
    {
        if (is_int($school)) {
            $school = School::query()->findOrFail($school);
        }

        $school->loadMissing('licences');

        $schoolId = (int) $school->id;
        $licences = $school->licences->sortBy('name')->values();
        $authUser = Auth::user();
        if ($authUser) {
            $authUser->loadMissing('roles');
        }
        $authUserRoleNames = $authUser
            ? $authUser->roles
                ->pluck('name')
                ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
                ->filter()
                ->values()
                ->all()
            : [];

        $licenceService = app(LicenceService::class);
        $licenceIds = $licences->pluck('id')->all();
        $schoolLicencesById = $licenceIds === []
            ? collect()
            : SchoolLicence::query()
                ->where('school_id', $schoolId)
                ->select([
                    'id',
                    'school_id',
                    'licence_id',
                    'valid_until',
                    'licence_model',
                    'user_licence_assignments',
                ])
                ->get()
                ->keyBy(fn (SchoolLicence $schoolLicence) => (string) $schoolLicence->id);

        $userLicenceAssignments = $licenceIds === []
            ? collect()
            : SchoolUserLicence::query()
                ->where('school_id', $schoolId)
                ->whereIn('licence_id', $licenceIds)
                ->select([
                    'id',
                    'school_id',
                    'licence_id',
                    'assignment_type',
                    'user_id',
                    'role_name',
                    'valid_until',
                    'charged_price',
                    'is_active',
                    'plan_id',
                    'extra_storage_units',
                    'extra_storage_unit_price',
                ])
                ->get()
                ->groupBy('licence_id');

        $licenceRows = $licences
            ->map(function ($licence) use ($authUser, $authUserRoleNames, $licenceService, $schoolLicencesById, $userLicenceAssignments) {
                $row = (new LicenceResource($licence))->resolve();
                $schoolLicenceId = (string) ($row['school_licence_id'] ?? '');
                $schoolLicence = $schoolLicencesById->get($schoolLicenceId);
                $row['licence_model'] = $this->mergeDashboardLicenceModel(
                    $schoolLicence->licence_model ?? ($row['licence_model'] ?? null),
                    $licence->licence_model ?? null,
                    $licenceService
                );

                $mergedModel = $row['licence_model'];
                $schoolLicenceRequired = (bool) ($mergedModel['school_licence_required'] ?? true);

                $row['school_licence_enabled'] = (bool) $licence->school_licence_enabled;
                $row['school_licence_required'] = $schoolLicenceRequired;
                $row['admin_licence_enabled'] = (bool) $licence->admin_licence_enabled;
                $row['user_licence_enabled'] = (bool) $licence->user_licence_enabled;

                $stored = $userLicenceAssignments->get($licence->id, collect());

                $row = array_merge($row, $this->dashboardUserSummary($stored, $schoolLicence, $schoolLicenceRequired, 'admin'));
                $row = array_merge($row, $this->dashboardUserSummary($stored, $schoolLicence, $schoolLicenceRequired, 'user'));

                $structuredLicenceConfiguration = $this->dashboardStructuredLicenceConfiguration($schoolLicence, $licence, $licenceService);

                $row = $this->attachCurrentUserLicenceSummary(
                    $row,
                    $authUser,
                    $authUserRoleNames,
                    $schoolLicence,
                    $structuredLicenceConfiguration,
                    $stored,
                );

                $row = $this->classifyMyLicences($row, $structuredLicenceConfiguration);

                return $row;
            })
            ->values()
            ->all();

        $data = [
            'licences' => $licenceRows,
        ];

        $data['admins'] = [];
        if ($authUser?->hasAnyRole(['admin', 'super_admin'])) {
            $roles = ['admin', 'register_admin', 'super_admin', 'teaching_admin', 'materials_admin'];
            $data['admins'] = User::where('school_id', $schoolId)
                ->whereHas('roles', fn ($query) => $query
                    ->whereIn('name', $roles)
                    ->where('guard_name', 'web'))
                ->with('roles:id,name')
                ->orderBy('last_name')
                ->get(['id', 'short', 'first_name', 'last_name', 'email'])
                ->map(fn (User $admin): array => [
                    'id' => $admin->id,
                    'short' => $admin->short,
                    'first_name' => $admin->first_name,
                    'last_name' => $admin->last_name,
                    'email' => $admin->email,
                    'roles' => $admin->roles->sortBy('name')->pluck('name')->values(),
                ]);
        }

        $data['teachers']['count_active'] = User::where('school_id', $schoolId)
            ->whereHas('roles', fn ($query) => $query
                ->where('name', 'teacher')
                ->where('guard_name', 'web'))
            ->count();
        $data['teachers']['count'] = Teacher::where('school_id', $schoolId)->count();

        return $data;
    }

    /**
     * @return array{admin_licence_count: int, admin_licence_active_count: int, admin_licence_expired_count: int}|array{user_licence_count: int, user_licence_active_count: int, user_licence_expired_count: int}
     */
    private function dashboardUserSummary(
        Collection $storedAssignments,
        ?SchoolLicence $schoolLicence,
        bool $schoolLicenceRequired,
        string $type
    ): array {
        $today = now()->toDateString();

        $statusesByUser = $storedAssignments
            ->filter(fn (SchoolUserLicence $a) => $a->assignment_type === $type)
            ->filter(fn (SchoolUserLicence $a) => (int) $a->user_id > 0)
            ->groupBy(fn (SchoolUserLicence $a) => (int) $a->user_id)
            ->map(function (Collection $assignments) use ($schoolLicence, $schoolLicenceRequired, $today): string {
                foreach ($assignments as $assignment) {
                    $userValid = $assignment->valid_until?->format('Y-m-d') ?? null;
                    if ($this->isDashboardAssignmentActive($schoolLicenceRequired, $schoolLicence?->valid_until, $userValid, $today)) {
                        return 'active';
                    }
                }

                return 'expired';
            });

        $total = $statusesByUser->count();
        $active = $statusesByUser->filter(fn (string $s) => $s === 'active')->count();

        return [
            "{$type}_licence_count" => $total,
            "{$type}_licence_active_count" => $active,
            "{$type}_licence_expired_count" => $total - $active,
        ];
    }

    private function isDashboardAssignmentActive(bool $schoolLicenceRequired, mixed $schoolValidUntil, ?string $userValidUntil, string $today): bool
    {
        if ($schoolLicenceRequired && ! $this->isDashboardDateActive($schoolValidUntil, $today)) {
            return false;
        }

        return $this->isDashboardDateActive($userValidUntil, $today);
    }

    private function isDashboardDateActive(mixed $value, string $today): bool
    {
        if ($value === null) {
            return true;
        }
        $date = is_string($value) ? trim($value) : (string) $value;

        return $date === '' || $date >= $today;
    }

    private function classifyMyLicences(array $row, array $structuredLicenceConfiguration): array
    {
        $roles = $row['current_user_licence']['roles'] ?? [];
        if (! is_array($roles) || $roles === []) {
            $row['my_admin_licence'] = null;
            $row['my_user_licence'] = null;

            return $row;
        }

        $adminRoleNames = $this->resolveRoleNamesForType($structuredLicenceConfiguration, 'admin');
        $userRoleNames = $this->resolveRoleNamesForType($structuredLicenceConfiguration, 'user');

        $row['my_admin_licence'] = $this->bestRoleSummary($roles, $adminRoleNames);
        $row['my_user_licence'] = $this->bestRoleSummary($roles, $userRoleNames);

        return $row;
    }

    /**
     * @return array<int, string>
     */
    private function resolveRoleNamesForType(array $structuredLicenceConfiguration, string $type): array
    {
        $enabledKey = $type === 'admin' ? 'admin_licence_enabled' : 'user_licence_enabled';
        $roleKey = $type === 'admin' ? 'admin_role_names' : 'user_role_names';

        if (! (bool) ($structuredLicenceConfiguration[$enabledKey] ?? false)) {
            return [];
        }

        return $this->normalizeRoleNames($structuredLicenceConfiguration[$roleKey] ?? []);
    }

    private function parseLicenceModelArray(mixed $licenceModel): array
    {
        if (is_string($licenceModel)) {
            $decoded = json_decode($licenceModel, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $licenceModel = $decoded;
            }
        }

        return is_array($licenceModel) ? $licenceModel : [];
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

    /**
     * @return array<int, string>
     */
    private function normalizeRoleNames(mixed $roleNames): array
    {
        return collect(is_array($roleNames) ? $roleNames : [])
            ->map(fn ($roleName) => is_string($roleName) ? trim($roleName) : '')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function bestRoleSummary(array $roles, array $roleNames): ?array
    {
        if ($roleNames === []) {
            return null;
        }

        $matched = collect($roles)
            ->filter(fn (array $entry) => in_array($entry['role_name'] ?? '', $roleNames, true));

        if ($matched->isEmpty()) {
            return null;
        }

        $active = $matched->first(fn (array $entry) => ! empty($entry['is_active']));

        if ($active) {
            return [
                'is_active' => true,
                'valid_until' => $active['valid_until'] ?? null,
            ];
        }

        $first = $matched->first();

        return [
            'is_active' => false,
            'valid_until' => $first['valid_until'] ?? null,
        ];
    }

    private function mergeDashboardLicenceModel(mixed $schoolLicenceModelRaw, mixed $baseLicenceModelRaw, LicenceService $licenceService): array
    {
        return $licenceService->mergeLicenceModels($schoolLicenceModelRaw, $baseLicenceModelRaw);
    }

    private function dashboardStructuredLicenceConfiguration(
        ?SchoolLicence $schoolLicence,
        $licence,
        LicenceService $licenceService
    ): array {
        $baseConfiguration = $licenceService->editableLicenceConfiguration($licence);
        $schoolSourceModel = $this->parseLicenceModelArray($schoolLicence->licence_model ?? null);

        if (! $this->isStructuredLicenceConfiguration($schoolSourceModel)) {
            return $baseConfiguration;
        }

        return $licenceService->normalizeStructuredLicenceConfiguration(array_merge($baseConfiguration, $schoolSourceModel));
    }

    private function attachCurrentUserLicenceSummary(
        array $licence,
        ?User $authUser,
        array $authUserRoleNames,
        ?SchoolLicence $schoolLicence,
        array $structuredLicenceConfiguration,
        Collection $preloadedAssignments,
    ): array {
        $schoolLicenceRequired = (bool) ($licence['school_licence_required'] ?? true);
        $schoolLicenceValidUntil = isset($licence['valid_until']) ? (string) $licence['valid_until'] : null;
        $isSchoolLicenceActive = ! $schoolLicenceRequired || $this->isDateActiveForSchoolInfo($schoolLicenceValidUntil);

        $requiredRoles = collect(array_merge(
            $this->resolveRoleNamesForType($structuredLicenceConfiguration, 'admin'),
            $this->resolveRoleNamesForType($structuredLicenceConfiguration, 'user')
        ))
            ->unique()
            ->values()
            ->all();

        $matchedRoles = collect($authUserRoleNames)
            ->filter(fn (string $roleName) => in_array($roleName, $requiredRoles, true))
            ->values()
            ->all();

        $assignments = $schoolLicence
            ? app(SchoolUserLicenceAssignmentService::class)->assignmentsForSchoolLicence(
                $schoolLicence,
                $requiredRoles,
                $authUser ? [(int) $authUser->id] : [],
                $preloadedAssignments,
            )
            : [];
        $userAssignments = [];
        if ($authUser && isset($assignments[(string) $authUser->id]) && is_array($assignments[(string) $authUser->id])) {
            $userAssignments = $assignments[(string) $authUser->id];
        }

        $plansByRole = is_array($licence['licence_model']['user_licence_plans_by_role'] ?? null)
            ? $licence['licence_model']['user_licence_plans_by_role']
            : [];

        $roleSummaries = collect($matchedRoles)
            ->map(function (string $roleName) use ($plansByRole, $userAssignments, $schoolLicenceRequired, $schoolLicenceValidUntil) {
                $assigned = array_key_exists($roleName, $userAssignments);
                $assignmentEntry = $assigned
                    ? $this->normalizeUserLicenceAssignmentEntryForSchoolInfo($userAssignments[$roleName])
                    : ['valid_until' => null, 'is_activated' => false, 'plan_id' => null];
                $validUntil = $assignmentEntry['valid_until'];
                $isActivated = $assignmentEntry['is_activated'];
                $planId = $assignmentEntry['plan_id'];

                $plans = isset($plansByRole[$roleName]) && is_array($plansByRole[$roleName])
                    ? $plansByRole[$roleName]
                    : [];
                $selectedPlan = collect($plans)
                    ->first(function ($plan) use ($planId) {
                        return is_array($plan)
                            && $planId !== null
                            && isset($plan['id'])
                            && (int) $plan['id'] === (int) $planId;
                    });
                $firstPlan = collect($plans)->first(fn ($plan) => is_array($plan));
                $plan = is_array($selectedPlan) ? $selectedPlan : $firstPlan;

                $isActive = $assigned && (
                    (! $schoolLicenceRequired || $this->isDateActiveForSchoolInfo($schoolLicenceValidUntil))
                    && $this->isDateActiveForSchoolInfo($validUntil)
                );

                return [
                    'role_name' => $roleName,
                    'assigned' => $assigned,
                    'is_activated' => $isActivated,
                    'is_active' => $isActive,
                    'valid_until' => $validUntil,
                    'plan_id' => $planId,
                    'plan' => is_array($plan)
                        ? [
                            'id' => isset($plan['id']) ? (int) $plan['id'] : null,
                            'text' => isset($plan['text']) ? (string) $plan['text'] : null,
                            'price_per_year' => isset($plan['price_per_year']) ? (string) $plan['price_per_year'] : null,
                        ]
                        : null,
                ];
            })
            ->values()
            ->all();

        $hasUserLicence = collect($roleSummaries)->contains(fn (array $entry) => $entry['is_active']);
        $selectedRoleSummary = collect($roleSummaries)->first(fn (array $entry) => $entry['is_active'])
            ?? collect($roleSummaries)->first(fn (array $entry) => $entry['assigned'])
            ?? collect($roleSummaries)->first();

        $toolHasUserLicence = count($requiredRoles) > 0;
        $requiresUserLicenceForCurrentUser = $isSchoolLicenceActive && count($matchedRoles) > 0;

        $licence['current_user_licence'] = [
            'enabled' => $toolHasUserLicence,
            'required' => $requiresUserLicenceForCurrentUser,
            'is_relevant_for_user' => count($matchedRoles) > 0,
            'has_licence' => $hasUserLicence,
            'is_activated' => is_array($selectedRoleSummary) ? (bool) ($selectedRoleSummary['is_activated'] ?? false) : false,
            'role_name' => is_array($selectedRoleSummary) ? $selectedRoleSummary['role_name'] : null,
            'plan_id' => is_array($selectedRoleSummary) ? ($selectedRoleSummary['plan_id'] ?? null) : null,
            'valid_until' => is_array($selectedRoleSummary) ? ($selectedRoleSummary['valid_until'] ?? null) : null,
            'plan' => is_array($selectedRoleSummary) ? ($selectedRoleSummary['plan'] ?? null) : null,
            'roles' => $roleSummaries,
        ];

        return $licence;
    }

    private function normalizeUserLicenceAssignmentEntryForSchoolInfo(mixed $entry): array
    {
        // Legacy shape: role => "YYYY-MM-DD" (or null)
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

    private function isDateActiveForSchoolInfo(?string $validUntil): bool
    {
        if (! is_string($validUntil) || trim($validUntil) === '') {
            return true;
        }

        try {
            return Carbon::parse($validUntil)->startOfDay()->greaterThanOrEqualTo(now()->startOfDay());
        } catch (\Throwable $exception) {
            return false;
        }
    }

    public function loadSwitchableSchools($user, ?string $email = null)
    {
        $email = is_string($email) && trim($email) !== '' ? trim($email) : $user->email;
        $users = User::where('email', $email)->get();
        $ids = $users->pluck('id');

        $schools = User::whereIn('id', $ids)
            ->with('selectedSchool')
            ->get()
            ->pluck('selectedSchool')
            ->filter()
            ->unique('id')
            ->sortBy('long_name')
            ->values();

        return $schools;
    }

    public function switchSchool($user, $school_id, ?string $email = null)
    {
        if ($email !== null && trim($email) !== '' && strcasecmp((string) $user->email, trim($email)) !== 0) {
            abort(403, 'Andere Konten können Sie über „Account öffnen“ aufrufen.');
        }

        // Prüfen, ob es den User mit der Schule gibt
        $targetUser = User::where('email', $user->email)
            ->where('school_id', $school_id)
            ->first();

        if (! $targetUser) {
            abort(403, 'Wechsel zu der Schule nicht möglich.');
        }

        if ($targetUser->is_2fa || $targetUser->hasEnabledTwoFactorAuthentication()) {
            abort(423, 'Dieses Konto ist mit Zwei-Faktor-Authentifizierung geschützt. Bitte melden Sie sich direkt bei der Zielschule an.');
        }

        if ($user->hasRole('super_admin') && ! $targetUser->hasRole('super_admin')) {
            $targetUser->assignRole('super_admin');
        }

        if (Auth::check()) {
            Auth::guard('web')->logout();
        }

        session()->forget([
            'auth.password_confirmed_at',
            'login.id',
            'login.remember',
            'login.two_factor_started_at',
            'login.context',
            'two_factor_empty_at',
            'two_factor_confirming_at',
        ]);

        Auth::guard('web')->login($targetUser, true);
        session()->regenerate();

        return $targetUser;
    }

    private function moveLogo(School $school, string $path): School
    {
        $source = $this->resolveTemporaryLogoPath($path);
        $destDir = Storage::disk('public')->path('images/logos');

        $extension = Str::lower(pathinfo($source, PATHINFO_EXTENSION));
        $newFilename = "logo_{$school->id}.{$extension}";
        $destPath = $destDir.DIRECTORY_SEPARATOR.$newFilename;

        File::ensureDirectoryExists($destDir);
        File::copy($source, $destPath);

        $school->logo = $newFilename;
        $school->save();

        return $school;
    }

    private function resolveTemporaryLogoPath(string $path): string
    {
        $pathWithoutQuery = Str::before($path, '?');
        $relativePath = Str::after($pathWithoutQuery, '/storage/');

        if ($relativePath === $pathWithoutQuery || ! Str::startsWith($relativePath, 'temp/')) {
            abort(422, 'Der Logo-Pfad ist ungültig.');
        }

        $source = realpath(Storage::disk('public')->path($relativePath));
        $temporaryRoot = realpath(Storage::disk('public')->path('temp'));

        if ($source === false || $temporaryRoot === false) {
            abort(422, 'Die Logo-Datei wurde nicht gefunden.');
        }

        $normalizedSource = Str::lower(str_replace('\\', '/', $source));
        $normalizedRoot = Str::lower(rtrim(str_replace('\\', '/', $temporaryRoot), '/').'/');
        $allowedExtensions = config('schooltool.chunk_uploads.profiles.school-logo.allowed_extensions', []);
        $extension = Str::lower(pathinfo($source, PATHINFO_EXTENSION));

        if (
            ! Str::startsWith($normalizedSource, $normalizedRoot)
            || ! is_array($allowedExtensions)
            || ! in_array($extension, $allowedExtensions, true)
        ) {
            abort(422, 'Die Logo-Datei ist ungültig.');
        }

        return $source;
    }

    public function addAdmin($school_id, $schoolyear_id, $data, $roles): User
    {

        if ($user = User::where('school_id', $school_id)->where('email', $data['email'])->first()) {
            abort(409, 'Dieser Admin existiert bereits und kann daher nicht angelegt werden.');
        }

        // Check if the user shoul get an super_admin role, but there exists an super_admin user ==> not allowed
        $role = 'super_admin';
        if (in_array($role, $roles)) {
            if ($users = User::where('school_id', $school_id)
                ->role($role) // provided by Spatie\Permission\Traits\HasRoles
                ->count() > 0
            ) {
                abort(409, 'Für diese Schule existiert bereits ein Super-Admin.');
            }
        }

        $data['school_id'] = $school_id;
        $data['schoolyear_id'] = $schoolyear_id;
        $data['password'] = null;

        $user = User::create($data);

        $user->email_verified_at = now();
        $user->confirmed_at = now();
        $user->is_active = 1;
        $user->save();

        $user->assignRole($roles);

        return $user;
    }

    public function deleteAdmin($user_id, $is_delete_complete)
    {

        if ($user_id == 1) {
            abort(409, 'Der Big-Boss-User kann nicht gelöscht werden.');
        }
        $user = User::findOrFail($user_id);

        $roles = ['admin', 'register_admin'];
        foreach ($roles as $role) {
            $user->removeRole($role);
        }

        if ($is_delete_complete) {
            if (count($user->registerDateBookings) > 0) {
                abort(409, 'Der Benutzer hat noch gebuchte Anmeldungen und kann nicht gelöscht werden. Seine Rollen wurden gelöscht.');
            }

            $user->delete();
        }
    }
}

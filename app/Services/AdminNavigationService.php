<?php

namespace App\Services;

use App\Models\LicenceModule;
use App\Models\User;
use App\Services\MaterialsV2\MaterialV2CloudCopy;
use App\Traits\HasRoleTrait;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class AdminNavigationService
{
    use HasRoleTrait;

    private const REGISTER_DASHBOARD_ROLES = ['register_admin', 'admin', 'super_admin'];

    private const TEACHING_DASHBOARD_ROLES = ['admin', 'teaching_admin', 'teacher', 'super_admin'];

    public const MATERIALS_LINKED_ACCOUNT_ROLES = ['materials_admin', 'materials_moderator'];

    private const MATERIALS_DASHBOARD_ROLES = [...self::MATERIALS_LINKED_ACCOUNT_ROLES, 'admin', 'super_admin'];

    private const RESTAURANT_DASHBOARD_ROLES = ['lunch_admin', 'admin', 'super_admin'];

    private const STUDENTS_TIMETABLES_DASHBOARD_ROLES = ['super_admin', 'admin', 'studentstimetables_admin', 'studentstimetables_moderator'];

    private const ABA_DASHBOARD_ROLES = AccessScopeService::ABA_MODULE_ROLES;

    private const LICENCE_DASHBOARD_ROLES = [
        'Anmeldetool' => self::REGISTER_DASHBOARD_ROLES,
        'Lehrertool' => self::TEACHING_DASHBOARD_ROLES,
        'Materialientool' => self::MATERIALS_DASHBOARD_ROLES,
        'Restaurant' => self::RESTAURANT_DASHBOARD_ROLES,
        'StudentsTimetables' => self::STUDENTS_TIMETABLES_DASHBOARD_ROLES,
        'ABA' => self::ABA_DASHBOARD_ROLES,
    ];

    private const SETTINGS_ROLES = [
        'super_admin',
        'admin',
        'register_admin',
        'teaching_admin',
        'materials_admin',
        'materials_moderator',
        'lunch_admin',
    ];

    /** @return list<string> */
    public function dashboardRolesForLicenceModule(string $moduleKey): array
    {
        if ($moduleKey === LicenceModule::PEER_TUTORING) {
            return app(AccessScopeService::class)->roleNamesForScope('tutoring_dashboard_access');
        }

        return self::LICENCE_DASHBOARD_ROLES[$moduleKey] ?? [];
    }

    public function registerMenuBlocker(User $user): ?string
    {
        if (! $user->hasAnyRole(self::REGISTER_DASHBOARD_ROLES)) {
            return 'Für den Menüeintrag Anmeldetool braucht dein Konto die Rolle Anmeldetool-Admin, Admin oder Super-Admin.';
        }

        if (! $user->selectedSchool) {
            return 'Wähle eine Schule, um das Anmeldetool im Menü zu sehen.';
        }

        $status = app(LicenceService::class)->toolAccessStatusForUser($user, $user->selectedSchool, 'Anmeldetool', self::REGISTER_DASHBOARD_ROLES);

        return match ($status) {
            'active' => null,
            'expired' => 'Die Anmeldetool-Lizenz für deine ausgewählte Schule ist abgelaufen.',
            default => 'Für dein Konto an der ausgewählten Schule fehlt eine passende Anmeldetool-Lizenz.',
        };
    }

    /* MENÜ AUF DER LINKEN SEITE */
    public function dashboardMenu(): array
    {
        $menu = [];
        if (! Auth::check()) {
            return [];
        }

        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing(['roles', 'selectedSchool.schoolTool']);
        $user_name = substr($user->last_name.' '.$user->first_name, 0, 17);
        $isSuperAdmin = $this->userHasRole(['super_admin']);
        $moduleStatusService = app(SchoolToolModuleStatusService::class);
        $licenceStatuses = app(LicenceService::class)->toolAccessStatusesForUser($user, $user->selectedSchool, self::LICENCE_DASHBOARD_ROLES);

        $menu[] = ['title' => 'Home', 'icon' => 'mdi-home', 'to' => '/admin', 'active_paths' => ['/admin'], 'active_exact' => true, 'is_active' => true];

        $registerLicenceStatus = $licenceStatuses['Anmeldetool'] ?? 'missing';
        $teachingLicenceStatus = $licenceStatuses['Lehrertool'] ?? 'missing';
        $materialsLicenceStatus = $licenceStatuses['Materialientool'] ?? 'missing';
        $restaurantLicenceStatus = $licenceStatuses['Restaurant'] ?? 'missing';
        $studentsTimetablesLicenceStatus = $licenceStatuses['StudentsTimetables'] ?? 'missing';
        $abaLicenceStatus = $licenceStatuses['ABA'] ?? 'missing';
        $registerModuleStatus = $moduleStatusService->userStatusForModule('register', $user->selectedSchool, $user);
        $teachingModuleStatus = $moduleStatusService->userStatusForModule('teaching', $user->selectedSchool, $user);
        $materialsModuleStatus = $moduleStatusService->userStatusForModule('materials', $user->selectedSchool, $user);
        $restaurantModuleStatus = $moduleStatusService->userStatusForModule('restaurant', $user->selectedSchool, $user);
        $studentsTimetablesModuleStatus = $moduleStatusService->userStatusForModule('students_timetables', $user->selectedSchool, $user);
        $abaModuleStatus = $moduleStatusService->userStatusForModule('aba', $user->selectedSchool, $user);
        // ANMELDESYSTEM
        if ($user->hasAnyRole(self::REGISTER_DASHBOARD_ROLES)) {
            if ($registerLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('register', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'Anmeldetool',
                    'icon' => 'mdi-calendar-cursor',
                    'to' => '/admin/register_system',
                    'active_paths' => ['/admin/register_system'],
                    'is_active' => ($registerLicenceStatus === 'active'),
                ] + $this->dashboardStatusMeta($registerLicenceStatus, $registerModuleStatus, 'Anmeldetool');
            }
        }

        // TEACHER

        if ($user->hasAnyRole(self::TEACHING_DASHBOARD_ROLES)) {
            if ($teachingLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('teaching', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'Unterricht',
                    'icon' => 'mdi-school',
                    'to' => '/admin/teaching?panel=table',
                    'active_paths' => ['/admin/teaching'],
                    'is_active' => ($teachingLicenceStatus === 'active'),
                ] + $this->dashboardStatusMeta($teachingLicenceStatus, $teachingModuleStatus, 'Unterricht');
                $menu[] = [
                    'title' => 'Unterricht Tools',
                    'icon' => 'mdi-tools',
                    'to' => '/admin/teaching-tools',
                    'active_paths' => ['/admin/teaching-tools'],
                    'is_active' => ($teachingLicenceStatus === 'active'),
                ] + $this->dashboardStatusMeta($teachingLicenceStatus, $teachingModuleStatus, 'Unterricht Tools');
            }
        }

        // ABA
        if ($user->hasAnyRole(self::ABA_DASHBOARD_ROLES)) {
            if ($abaLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('aba', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'ABA',
                    'icon' => 'mdi-certificate-outline',
                    'to' => '/admin/aba',
                    'active_paths' => ['/admin/aba'],
                    'is_active' => ($abaLicenceStatus === 'active'),
                ] + $this->dashboardStatusMeta($abaLicenceStatus, $abaModuleStatus, 'ABA');
            }
        }

        // MATERIALS
        if ($user->hasAnyRole(self::MATERIALS_DASHBOARD_ROLES)) {
            if ($materialsLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('materials', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'Materialien',
                    'icon' => 'mdi-text-box-search-outline',
                    'to' => '/admin/materials-v2',
                    'active_paths' => ['/admin/materials-v2'],
                    'is_active' => ($materialsLicenceStatus === 'active'),
                ] + $this->dashboardStatusMeta($materialsLicenceStatus, $materialsModuleStatus, 'Materialien');
            }
        }

        if ($user->hasAdminShellAccess() && $moduleStatusService->canAccessVersionFour($user)) {
            $menu[] = ['title' => 'Helpers', 'icon' => 'mdi-tools', 'to' => '/admin/helpers', 'active_paths' => ['/admin/helpers'], 'is_active' => true];
        }

        // RESTAURANT
        if ($user->hasAnyRole(self::RESTAURANT_DASHBOARD_ROLES)) {
            if ($restaurantLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('restaurant', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'Restaurant',
                    'icon' => 'mdi-silverware-fork-knife',
                    'to' => '/admin/restaurant',
                    'is_active' => ($restaurantLicenceStatus === 'active'),
                    'active_paths' => ['/admin/restaurant'],
                ] + $this->dashboardStatusMeta($restaurantLicenceStatus, $restaurantModuleStatus, 'Restaurant');
            }
        }

        // STUDENTS TIMETABLES
        if ($user->hasAnyRole(self::STUDENTS_TIMETABLES_DASHBOARD_ROLES)) {
            if ($studentsTimetablesLicenceStatus !== 'missing' && $moduleStatusService->adminVisibleForModule('students_timetables', $user->selectedSchool, $user)) {
                $menu[] = [
                    'title' => 'SEPP',
                    'icon' => 'mdi-calendar-clock',
                    'to' => '/admin/students-timetables',
                    'active_paths' => ['/admin/students-timetables'],
                    'is_active' => ($studentsTimetablesLicenceStatus === 'active'),
                    'visible_in_v4' => $moduleStatusService->versionFourFeatureEnabled('sepp', $user),
                ] + $this->dashboardStatusMeta($studentsTimetablesLicenceStatus, $studentsTimetablesModuleStatus, 'SEPP');
            }
        }

        if ($moduleStatusService->canAccessTutoringDashboard($user)) {
            $menu[] = ['title' => 'Nachhilfe-Tool', 'icon' => 'mdi-book-open-page-variant-outline', 'to' => '/admin/nachhilfe', 'active_paths' => ['/admin/nachhilfe'], 'is_active' => true];
        }

        if ($user->hasRole('super_admin')) {
            $menu[] = ['title' => 'Spiele', 'icon' => 'mdi-gamepad-variant-outline', 'to' => '/admin/spiele', 'active_paths' => ['/admin/spiele'], 'is_active' => true];
            $menu[] = ['title' => 'Speicher', 'icon' => 'mdi-database-outline', 'to' => '/admin/speicher', 'active_paths' => ['/admin/speicher'], 'is_active' => true];
        }

        // DOKUMENTATION
        $menu[] = ['title' => 'Dokumentation', 'icon' => 'mdi-book-open-variant', 'href' => '/documentation/index.html', 'is_active' => true];

        if ($user->hasAdminShellAccess()) {
            $menu[] = ['title' => 'Profil', 'icon' => 'mdi-account-circle', 'to' => '/admin/profile', 'active_paths' => ['/admin/profile'], 'is_active' => true];
        }

        if ($user->hasAnyRole(self::SETTINGS_ROLES)) {
            $menu[] = ['title' => 'Einstellungen', 'icon' => 'mdi-cog', 'to' => '/admin/settings', 'active_paths' => ['/admin/settings'], 'is_active' => true];
        }

        $administrationTools = $user->hasAnyRole(app(AccessScopeService::class)->roleNamesForScope('admin_or_super_admin_access'));
        $isClassHead = app(WebUntisClassAdministration::class)->isClassHead($user);
        if ($administrationTools || $isClassHead) {
            $menu[] = [
                'title' => 'Verwaltung',
                'icon' => 'mdi-clipboard-text-outline',
                'to' => '/admin/verwaltung',
                'active_paths' => ['/admin/verwaltung'],
                'is_active' => true,
                'webuntis_class_head' => $isClassHead,
                'administration_tools' => $administrationTools,
            ];
        }

        if ($isSuperAdmin) {
            $menu[] = [
                'title' => 'Lizenzen',
                'icon' => 'mdi-card-account-details-outline',
                'to' => '/admin/lizenzverwaltung',
                'active_paths' => ['/admin/lizenzverwaltung', '/admin/userlizenzen'],
                'is_active' => true,
            ];
        }

        if (app(FeatureRolloutService::class)->canManage($user)) {
            $menu[] = ['title' => 'Funktionsfreigaben', 'icon' => 'mdi-toggle-switch-outline', 'to' => '/admin/funktionsfreigaben', 'active_paths' => ['/admin/funktionsfreigaben'], 'is_active' => true];
        }

        // ABMELDEN
        $menu[] = ['title' => 'Abmelden', 'icon' => 'mdi-power-cycle', 'click' => 'logout', 'is_active' => true];
        $hopperDashboardMenu = $this->hopperDashboardMenu($user);
        if ($hopperDashboardMenu !== null) {
            $menu[] = $hopperDashboardMenu;
        }

        if ($isSuperAdmin) {
            $menu[] = [
                'title' => 'Gruppen',
                'subtitle' => 'nur Super-Admins',
                'icon' => 'mdi-account-multiple-outline',
                'to' => '/admin/groups',
                'active_paths' => ['/admin/groups'],
                'is_active' => true,
                'divider_before' => true,
            ];
        }

        return $menu;
    }

    public function routeCapabilities(?User $user, array $menu): array
    {
        $capabilities = [
            'home' => false,
            'helpers' => false,
            'settings' => false,
            'administration' => false,
            'administration_tools' => false,
            'webuntis_class_head' => false,
            'licence_management' => false,
            'feature_rollouts' => false,
            'profile' => false,
            'users' => false,
            'user_roles' => false,
            'super_admin' => false,
            'register_system' => false,
            'teaching' => false,
            'materials_v2' => false,
            'materials_v2_cloud_copy' => false,
            'groups' => false,
            'restaurant' => false,
            'students_timetables' => false,
            'aba' => false,
            'tutoring_dashboard' => false,
            'games' => false,
            'storage' => false,
        ];

        if (! $user) {
            return $capabilities;
        }

        $menuByPath = $this->dashboardMenuByPath($menu);
        $isSuperAdmin = $user->hasRole('super_admin');

        $capabilities['home'] = $user->hasAdminShellAccess();
        $capabilities['helpers'] = $capabilities['home'] && isset($menuByPath['/admin/helpers']);
        $capabilities['settings'] = $user->hasAnyRole(self::SETTINGS_ROLES);
        $capabilities['administration'] = isset($menuByPath['/admin/verwaltung']);
        $capabilities['administration_tools'] = $menuByPath['/admin/verwaltung']['administration_tools'] ?? false;
        $capabilities['webuntis_class_head'] = $menuByPath['/admin/verwaltung']['webuntis_class_head'] ?? false;
        $capabilities['licence_management'] = $isSuperAdmin;
        $capabilities['feature_rollouts'] = app(FeatureRolloutService::class)->canManage($user);
        $capabilities['profile'] = $capabilities['home'];
        $capabilities['users'] = $user->hasAnyRole(['admin', 'super_admin']);
        $capabilities['user_roles'] = $user->hasRole('super_admin');
        $capabilities['super_admin'] = $user->hasAnyRole(['admin', 'super_admin']);
        $capabilities['register_system'] = $this->menuRouteCapability($user, $menuByPath, '/admin/register_system', self::REGISTER_DASHBOARD_ROLES);
        $capabilities['teaching'] = $this->menuRouteCapability($user, $menuByPath, '/admin/teaching', self::TEACHING_DASHBOARD_ROLES);
        $capabilities['materials_v2'] = $this->menuRouteCapability($user, $menuByPath, '/admin/materials-v2', self::MATERIALS_DASHBOARD_ROLES);
        $capabilities['materials_v2_cloud_copy'] = $capabilities['materials_v2'] && app(MaterialV2CloudCopy::class)->availableFor($user);
        $capabilities['groups'] = $user->hasRole('super_admin');
        $capabilities['restaurant'] = $this->menuRouteCapability($user, $menuByPath, '/admin/restaurant', self::RESTAURANT_DASHBOARD_ROLES);
        $capabilities['students_timetables'] = $this->menuRouteCapability($user, $menuByPath, '/admin/students-timetables', self::STUDENTS_TIMETABLES_DASHBOARD_ROLES);
        $capabilities['aba'] = $this->menuRouteCapability($user, $menuByPath, '/admin/aba', self::ABA_DASHBOARD_ROLES);
        $capabilities['tutoring_dashboard'] = $capabilities['home'] && isset($menuByPath['/admin/nachhilfe']);
        $capabilities['games'] = $isSuperAdmin;
        $capabilities['storage'] = $isSuperAdmin;

        return $capabilities;
    }

    /* MENÜ PROFILE */
    public function profileMenu(): array
    {
        $menu = [];
        if (auth()->user()?->hasAdminShellAccess()) {
            $menu[] = ['title' => '', 'subtitle' => 'Home', 'icon' => 'mdi-home', 'color' => 'secondary',  'to' => '/admin'];
            $menu[] = ['title' => '', 'subtitle' => 'Kennwort ändern', 'icon' => 'mdi-form-textbox-password', 'color' => 'secondary',  'action' => 'wantToChangePassword'];
            $menu[] = ['title' => '', 'subtitle' => '2-FA-Authentifizierung', 'icon' => 'mdi-two-factor-authentication', 'color' => 'secondary',  'action' => 'wantToChange2Fa'];
        }

        return $menu;
    }

    public function userMenu(): array
    /* BENUTZER/ROLLEN: Menü ganz oben */
    {
        $menu = [];
        $menu[] = ['title' => '', 'subtitle' => 'Home', 'icon' => 'mdi-home', 'color' => 'secondary',  'to' => '/admin'];
        if ($this->userHasRole(['super_admin'])) {
            $menu[] = ['title' => '', 'subtitle' => 'Rollen', 'icon' => 'mdi-badge-account-horizontal-outline', 'color' => 'secondary',  'to' => '/admin/users/roles'];
        }

        return $menu;
    }

    /* BENUTZER/ROLLEN: Informationsblöcke */
    public function userSelection(): array
    {
        $userService = new UserService;
        $selection = [];
        $all_users = ['title' => 'Alle Benutzer', 'icon' => 'mdi-account-group', 'url' => '/admin/users/all_users', 'infos' => $userService->allUsersInfos()];

        if ($this->userHasRole(['admin'])) {
            $selection[] = $all_users;
        }

        return $selection;
    }

    private function dashboardStatusMeta(string $licenceStatus, string $moduleStatus, string $moduleLabel): array
    {
        if ($licenceStatus === 'expired') {
            return [
                'status_icon' => 'mdi-clock-alert-outline',
                'status_color' => 'warning',
                'status_title' => $moduleLabel.': Lizenz abgelaufen',
            ];
        }

        if ($licenceStatus === 'missing') {
            return [
                'status_icon' => 'mdi-alert-circle-outline',
                'status_color' => 'error',
                'status_title' => $moduleLabel.': Lizenz nicht vorhanden',
            ];
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function hopperDashboardMenu(User $user): ?array
    {
        $hopperAccounts = app(UserHopperService::class)->loadHopperAccounts($user);

        if ($hopperAccounts === []) {
            return null;
        }

        return [
            'title' => 'Hopp',
            'icon' => 'mdi-swap-horizontal',
            'is_active' => true,
            'children' => collect($hopperAccounts)
                ->map(function (array $account): array {
                    $name = trim((string) ($account['full_name'] ?? ''));
                    $email = trim((string) ($account['email'] ?? ''));
                    $detail = collect([$name, $email])
                        ->filter(fn (string $value) => $value !== '')
                        ->implode(' • ');

                    return [
                        'title' => (string) ($account['school_label'] ?? 'Schule'),
                        'subtitle' => $detail,
                        'icon' => 'mdi-school-outline',
                        'click' => 'switchHopperAccount',
                        'target_user_id' => (int) ($account['id'] ?? 0),
                        'is_active' => true,
                    ];
                })
                ->filter(fn (array $account) => $account['target_user_id'] > 0)
                ->values()
                ->all(),
        ];
    }

    /**
     * Apply the dashboard visibility rules to module routes:
     * - hidden item => route disabled
     * - shown but disabled item => route disabled
     * - shown and enabled item => route allowed
     * Additionally require the correct role for the module.
     */
    private function menuRouteCapability(User $user, Collection $menuByPath, string $path, array $allowedRoles): bool
    {
        $dashboardShow = $menuByPath->has($path);
        $dashboardDisabled = ! (bool) data_get($menuByPath->get($path), 'is_active', false);
        $disableAllWebRoutes = ! $dashboardShow || $dashboardDisabled;

        if ($disableAllWebRoutes) {
            return false;
        }

        return $user->hasAnyRole($allowedRoles);
    }

    private function dashboardMenuByPath(array $menu): Collection
    {
        return collect($menu)
            ->filter(fn (array $item) => isset($item['to']) && is_string($item['to']))
            ->flatMap(function (array $item): array {
                $activePaths = data_get($item, 'active_paths', []);
                if (! is_array($activePaths)) {
                    $activePaths = [];
                }

                return collect(array_merge([$item['to']], $activePaths))
                    ->filter(fn (mixed $path) => is_string($path) && $path !== '')
                    ->mapWithKeys(fn (string $path): array => [$path => $item])
                    ->all();
            });
    }
}

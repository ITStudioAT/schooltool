import { createRouter, createWebHistory } from 'vue-router'
import { consumeHopperTeachingCourse } from '@/helpers/hopperLogin'
import { useAdminStore } from '@/stores/admin/AdminStore'
import {
    networkAdditionalQuestionsPath, networkBuildPath, networkDeviceQuestionsPath, networkQuestionsPath,
    networkRoomPlanNumbers, networkRoomPlanPath,
    networkTasksPath, networkTestsPath,
} from '@/pages/admin/teachingTools/networkRoomPlans'

const Index = () => import('@/pages/admin/index/Index.vue')
const Auth_Login = () => import('@/pages/admin/auth/Login.vue')
const Auth_UnknownPassword = () => import('@/pages/admin/auth/UnknownPassword.vue')
const Auth_Register = () => import('@/pages/admin/auth/Register.vue')
const Auth_EmailVerification = () => import('@/pages/admin/auth/EmailVerification.vue')
const Users = () => import('@/pages/admin/users/Users.vue')
const Users_AllUsers = () => import('@/pages/admin/users/AllUsers/Items.vue')
const Users_Roles = () => import('@/pages/admin/users/Roles/Items.vue')
const Users_UsersWithRoles = () => import('@/pages/admin/users/UsersWithRoles/Items.vue')

const RegisterSystem = () => import('@/pages/admin/registerSystem/RegisterSystem.vue')
const RegisterSystem_Details = () => import('@/pages/admin/registerSystem/RegisterDetails.vue')
const Helpers = () => import('@/pages/admin/helpers/Helpers.vue')
const TutoringDashboard = () => import('@/pages/admin/tutoring/TutoringDashboard.vue')
const Games = () => import('@/pages/admin/games/Games.vue')
const Storage = () => import('@/pages/admin/storage/Storage.vue')


const Teaching = () => import('@/pages/admin/teaching/Teaching.vue')
const TeachingTools = () => import('@/pages/admin/teachingTools/TeachingTools.vue')
const NumberSystemLocalProbe = () => import('@/pages/admin/teachingTools/NumberSystemLocalProbe.vue')
const MaterialsV2 = () => import('@/pages/admin/materialsV2/MaterialsV2.vue')
const Restaurant = () => import('@/pages/admin/restaurant/Restaurant.vue')
const MenuPlansEntry = () => import('@/pages/admin/restaurant/components/MenuPlansEntry.vue')
const StudentsTimetables = () => import('@/pages/admin/studentsTimetables/StudentsTimetables.vue')
const Settings = () => import('@/pages/admin/settings/Settings.vue')
const Administration = () => import('@/pages/admin/settings/Administration.vue')
const LicenceManagement = () => import('@/pages/admin/settings/LicenceManagement.vue')
const FeatureRollouts = () => import('@/pages/admin/settings/FeatureRollouts.vue')
const GroupAdministration = () => import('@/pages/admin/groups/GroupAdministration.vue')
const Profile = () => import('@/pages/admin/profile/Profile.vue')
const Aba = () => import('@/pages/admin/aba/Aba.vue')
const AbaDetails = () => import('@/pages/admin/aba/AbaDetails.vue')

const networkBuildHistoryPath = `${networkTasksPath}/build-network`

export const routes = [
    { path: '/admin', component: Index, meta: { capability: 'home' } },
    { path: '/admin/settings', component: Settings, meta: { capability: 'settings' } },
    {
        path: '/admin/verwaltung',
        name: 'admin.administration',
        component: Administration,
        meta: { capability: 'administration', recentTitle: 'Verwaltung' },
    },
    {
        path: '/admin/lizenzverwaltung',
        component: LicenceManagement,
        meta: {
            capability: 'licence_management',
            recentTitle: 'Lizenzverwaltung',
            recentPanels: { 'school-licences': 'Schullizenzen', roles: 'Rollen', billing: 'Abrechnung' },
        },
    },
    {
        path: '/admin/userlizenzen',
        component: LicenceManagement,
        props: { userLicencesPage: true },
        meta: { capability: 'licence_management', recentTitle: 'Benutzerlizenzen' },
    },
    { path: '/admin/userlizenzen/altbestand', component: LicenceManagement, props: { legacyOnly: true }, meta: { capability: 'licence_management', recentTitle: 'Lizenzen · Altbestand' } },
    { path: '/admin/funktionsfreigaben', component: FeatureRollouts, meta: { capability: 'feature_rollouts' } },
    { path: '/admin/groups', component: GroupAdministration, meta: { capability: 'groups' } },
    { path: '/admin/login', component: Auth_Login, meta: { public: true } },
    { path: '/admin/unknown_password', component: Auth_UnknownPassword, meta: { public: true } },
    { path: '/admin/register', component: Auth_Register, meta: { public: true } },
    { path: '/admin/email_verification', component: Auth_EmailVerification, meta: { public: true } },
    { path: '/admin/profile', component: Profile, meta: { capability: 'profile' } },
    { path: '/admin/users', component: Users, meta: { capability: 'users', recentTitle: 'Benutzerverwaltung' } },
    { path: '/admin/users/all_users', component: Users_AllUsers, meta: { capability: 'users', recentTitle: 'Alle Benutzer' } },
    { path: '/admin/users/roles', component: Users_Roles, meta: { capability: 'user_roles', recentTitle: 'Rollen' } },
    { path: '/admin/users/users_with_roles', component: Users_UsersWithRoles, meta: { capability: 'users', recentTitle: 'Benutzer mit Rollen' } },
    { path: '/admin/register_system', component: RegisterSystem, meta: { capability: 'register_system' } },
    { path: '/admin/register_system/details', component: RegisterSystem_Details, meta: { capability: 'register_system', recentTitle: 'Anmeldetool · Details' } },
    { path: '/admin/helpers', component: Helpers, meta: { capability: 'helpers' } },
    { path: '/admin/nachhilfe', component: TutoringDashboard, meta: { capability: 'tutoring_dashboard' } },
    { path: '/admin/spiele', redirect: { name: 'admin-gezeitenlabor' }, meta: { capability: 'games' } },
    {
        path: '/admin/spiele/gezeitenlabor',
        name: 'admin-gezeitenlabor',
        component: Games,
        meta: { capability: 'games', recentTitle: 'Gezeitenlabor' },
    },
    {
        path: '/admin/spiele/orbitwache',
        name: 'admin-orbitwache',
        component: Games,
        props: { game: 'orbitwache' },
        meta: { capability: 'games', recentTitle: 'Orbitwache' },
    },
    {
        path: '/admin/spiele/signalpfade',
        name: 'admin-signalpfade',
        component: Games,
        props: { game: 'signalpfade' },
        meta: { capability: 'games', recentTitle: 'Signalpfade' },
    },
    { path: '/admin/speicher', redirect: { name: 'admin-my-storage' }, meta: { capability: 'storage' } },
    {
        path: '/admin/speicher/meine-daten',
        name: 'admin-my-storage',
        component: Storage,
        props: { section: 'my-data' },
        meta: { capability: 'storage', recentTitle: 'Speicher · Meine Daten' },
    },
    {
        path: '/admin/speicher/ovh-explorer',
        name: 'admin-ovh-explorer',
        component: Storage,
        props: { section: 'ovh-explorer' },
        meta: { capability: 'storage', recentTitle: 'OVH Explorer' },
    },
    {
        path: '/admin/speicher/ovh-cloud',
        name: 'admin-ovh-cloud',
        component: Storage,
        props: { section: 'ovh-cloud' },
        meta: { capability: 'storage', recentTitle: 'OVH Cloud' },
    },
    { path: '/admin/super_admin/:section?', redirect: '/admin' },
    {
        path: '/admin/teaching/datensicherung',
        redirect: to => ({ path: '/admin/teaching/settings', query: { ...to.query, panel: 'backup', scope: 'school' } }),
    },
    { path: '/admin/teaching/:section?', component: Teaching, meta: { capability: 'teaching', teachingWorkspace: true } },
    { path: '/admin/teaching-tools', component: TeachingTools, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/multiple-choice', component: TeachingTools, props: { section: 'multiple-choice' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/tests', component: TeachingTools, props: { section: 'tests' }, meta: { capability: 'teaching' } },
    {
        path: networkTestsPath,
        component: TeachingTools,
        props: { section: 'tests', testPage: 'networks' },
        meta: { capability: 'teaching', recentTitle: 'Netzwerke · Testübersicht', recentHistoryPath: `${networkTestsPath}/overview` },
    },
    {
        path: networkTasksPath,
        component: TeachingTools,
        props: { section: 'tests', testPage: 'network-tasks' },
        meta: { capability: 'teaching', recentTitle: 'Netzwerke · Aufgabenbereiche' },
    },
    {
        path: networkBuildPath,
        component: TeachingTools,
        props: { section: 'tests', testPage: 'build-network' },
        meta: { capability: 'teaching', recentTitle: 'Netzwerk bauen', recentHistoryPath: networkBuildHistoryPath },
    },
    {
        path: networkQuestionsPath,
        component: TeachingTools,
        props: { section: 'tests', testPage: 'questions' },
        meta: { capability: 'teaching', recentTitle: 'Netzwerkfragen', recentHistoryPath: `${networkTasksPath}/questions` },
    },
    { path: networkDeviceQuestionsPath, redirect: networkQuestionsPath, meta: { capability: 'teaching' } },
    { path: networkAdditionalQuestionsPath, redirect: networkQuestionsPath, meta: { capability: 'teaching' } },
    ...networkRoomPlanNumbers.map(roomPlanNumber => ({
        path: networkRoomPlanPath(roomPlanNumber),
        component: TeachingTools,
        props: { section: 'tests', testPage: 'room-plan', roomPlanNumber },
        meta: {
            capability: 'teaching',
            recentTitle: `Netzwerk · Raumplan ${roomPlanNumber}`,
            recentHistoryPath: `${networkBuildHistoryPath}/room-plan/${roomPlanNumber}`,
        },
    })),
    { path: '/admin/teaching-tools/simulator', redirect: '/admin/teaching-tools/multiple-choice', meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/games', component: TeachingTools, props: { section: 'games' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations', component: TeachingTools, props: { section: 'explanations' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/number-systems', component: TeachingTools, props: { section: 'explanations', category: 'number-systems' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/networks', component: TeachingTools, props: { section: 'explanations', category: 'networks' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/artificial-intelligence', component: TeachingTools, props: { section: 'explanations', category: 'artificial-intelligence' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/databases', component: TeachingTools, props: { section: 'explanations', category: 'databases' }, meta: { capability: 'teaching' } },
    {
        path: '/admin/teaching-tools/explanations/databases/overview',
        name: 'teaching-explanations-databases-overview',
        component: TeachingTools,
        props: { section: 'explanations', category: 'databases' },
        meta: { capability: 'teaching', explanationOverview: true },
    },
    { path: '/admin/teaching-tools/explanations/raspberry-pi', component: TeachingTools, props: { section: 'explanations', category: 'raspberry-pi' }, meta: { capability: 'teaching' } },
    {
        path: '/admin/teaching-tools/explanations/raspberry-pi/overview',
        name: 'teaching-explanations-raspberry-pi-overview',
        component: TeachingTools,
        props: { section: 'explanations', category: 'raspberry-pi' },
        meta: { capability: 'teaching', explanationOverview: true },
    },
    { path: '/admin/teaching-tools/explanations/projekt-blink', component: TeachingTools, props: { section: 'explanations', explanation: 'projekt-blink' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/button-led', component: TeachingTools, props: { section: 'explanations', explanation: 'button-led' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/button-led-2', component: TeachingTools, props: { section: 'explanations', explanation: 'button-led-2' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/databases/skill-check', component: TeachingTools, props: { section: 'explanations', category: 'database-skill-check' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/databases/workshop', component: TeachingTools, props: { section: 'explanations', category: 'database-workshop' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/database-workshop', redirect: '/admin/teaching-tools/explanations/databases/workshop' },
    { path: '/admin/teaching-tools/explanations/table-design', component: TeachingTools, props: { section: 'explanations', explanation: 'table-design' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/book-queries', component: TeachingTools, props: { section: 'explanations', explanation: 'book-queries' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/neural-network-learning', component: TeachingTools, props: { section: 'explanations', explanation: 'neural-network-learning' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-fundamentals', component: TeachingTools, props: { section: 'explanations', explanation: 'network-fundamentals' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-media', component: TeachingTools, props: { section: 'explanations', explanation: 'network-media' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-communication', component: TeachingTools, props: { section: 'explanations', explanation: 'network-communication' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-addressing', component: TeachingTools, props: { section: 'explanations', explanation: 'network-addressing' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-protocols', component: TeachingTools, props: { section: 'explanations', explanation: 'network-protocols' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-security', component: TeachingTools, props: { section: 'explanations', explanation: 'network-security' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/network-operations', component: TeachingTools, props: { section: 'explanations', explanation: 'network-operations' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/decimal-to-hexadecimal', component: TeachingTools, props: { section: 'explanations', explanation: 'decimal-to-hexadecimal' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/binary-to-hexadecimal', component: TeachingTools, props: { section: 'explanations', explanation: 'binary-to-hexadecimal' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/hexadecimal-to-binary', component: TeachingTools, props: { section: 'explanations', explanation: 'hexadecimal-to-binary' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/decimal-to-binary', component: TeachingTools, props: { section: 'explanations', explanation: 'decimal-to-binary' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/binary-to-decimal', component: TeachingTools, props: { section: 'explanations', explanation: 'binary-to-decimal' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/explanations/hexadecimal-to-decimal', component: TeachingTools, props: { section: 'explanations', explanation: 'hexadecimal-to-decimal' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/games/number-systems', component: TeachingTools, props: { section: 'games', game: 'number-systems' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/games/networks', component: TeachingTools, props: { section: 'games', game: 'networks' }, meta: { capability: 'teaching' } },
    { path: '/admin/teaching-tools/games/number-systems/local/:probe', component: NumberSystemLocalProbe, meta: { capability: 'teaching' } },
    { path: '/admin/materials-v2', component: MaterialsV2, meta: { capability: 'materials_v2' } },
    {
        path: '/admin/restaurant/:section?',
        component: Restaurant,
        meta: {
            capability: 'restaurant',
            recentTitle: 'Restaurant',
            recentSections: {
                foods: 'Speisen',
                menus: 'Menüs',
                'menu-plans': 'Menüpläne',
                bookings: 'Buchungen',
                reports: 'Auswertungen',
                users: 'Benutzer',
                sepa: 'SEPA-Verwaltung',
                settings: 'Einstellungen',
                synchronisation: 'Synchronisation',
            },
        },
    },
    { path: '/admin/menu-plans', component: MenuPlansEntry, meta: { capability: 'restaurant' } },
    {
        path: '/admin/students-timetables/:section?/:subsection?/:detail?/:action?',
        component: StudentsTimetables,
        meta: {
            capability: 'students_timetables',
            recentTitle: 'SEPP',
            recentSections: {
                '': 'Stundenplan',
                timetable: 'Stundenplan',
                'timetable-v3': 'Stundenplan',
                'tests-v3': 'Tests',
                'tt-entries': 'TT-Einträge',
                imports: 'Importe',
                'subjects-overview': 'Fächer',
                teachers: 'Lehrer:innen',
                weeks: 'Wochen',
                usage: 'Nutzungsstatistik',
            },
        },
    },
    { path: '/admin/aba', component: Aba, meta: { capability: 'aba' } },
    { path: '/admin/aba/details/:abaId', component: AbaDetails, meta: { capability: 'aba', recentTitle: 'ABA · Details' } },
]

export function resolveAdminRouteAccess(path) {
    const normalizedPath = normalizeAdminPath(path)
    if (normalizedPath === '') {
        return null
    }

    const exactRoute = routes.find((route) => !route.path.includes('/:') && route.path === normalizedPath)
    if (exactRoute) {
        return {
            public: exactRoute.meta?.public === true,
            capability: typeof exactRoute.meta?.capability === 'string' ? exactRoute.meta.capability : null,
        }
    }

    const dynamicRoute = routes.find((route) => {
        if (!route.path.includes('/:')) {
            return false
        }

        const staticPrefix = route.path.replace(/\/:.*/g, '')
        return normalizedPath === staticPrefix || normalizedPath.startsWith(`${staticPrefix}/`)
    })

    if (!dynamicRoute) {
        return null
    }

    return {
        public: dynamicRoute.meta?.public === true,
        capability: typeof dynamicRoute.meta?.capability === 'string' ? dynamicRoute.meta.capability : null,
    }
}

function normalizeAdminPath(path) {
    if (typeof path !== 'string') {
        return ''
    }

    const trimmedPath = path.trim()
    if (trimmedPath.length > 1 && trimmedPath.endsWith('/')) {
        return trimmedPath.replace(/\/+$/, '')
    }

    return trimmedPath
}

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, savedPosition) {
        if (['/admin/lizenzverwaltung', '/admin/userlizenzen', '/admin/userlizenzen/altbestand', '/admin/funktionsfreigaben'].includes(to.path)) {
            return savedPosition ?? (to.path === from.path ? false : { top: 0, left: 0 })
        }

        return false
    },
})

router.beforeEach(async (to, from, next) => {
    const routeAccess = resolveAdminRouteAccess(to.path)
    if (!routeAccess) {
        redirectToApplicationError(404, 'Die Seite konnte nicht gefunden werden')
        next(false)
        return
    }

    if (routeAccess.public || !routeAccess.capability) {
        next()
        return
    }

    const config = await loadAdminConfigForRouteGuard(to)
    if (!config) {
        next(false)
        return
    }

    if (config.is_auth !== true) {
        next('/admin/login')
        return
    }

    if (isAdminHomeRoute(to)) {
        const destination = consumeHopperTeachingCourse(config)
        if (destination && config.capabilities?.teaching === true) {
            next(destination)
            return
        }
    }

    if (
        normalizeAdminPath(to.path) === '/admin/register_system'
        && config.register_synchronisation_available === true
        && Array.isArray(config.roles)
        && config.roles.includes('super_admin')
    ) {
        next()
        return
    }

    if (config.capabilities?.[routeAccess.capability] === true) {
        next()
        return
    }

    redirectToApplicationError(403, 'Sie können auf diese Seite nicht zugreifen')
    next(false)
})

async function loadAdminConfigForRouteGuard(to) {
    try {
        const adminStore = useAdminStore()
        if (adminStore.config) {
            return adminStore.config
        }

        return await adminStore.loadConfig({ includeSchoolInfos: isAdminHomeRoute(to) })
    } catch (error) {
        redirectToApplicationError(error.response?.status || 500, error.response?.data?.message || 'Fehler passiert.')
        return null
    }
}

function isAdminHomeRoute(to) {
    return (to.path || '').replace(/\/+$/, '') === '/admin'
}

function redirectToApplicationError(status, message) {
    const redirectUrl = `/application/error?status=${status}&message=${encodeURIComponent(message)}&type=error`
    window.location.href = redirectUrl
}

export default router

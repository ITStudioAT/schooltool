import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import router, { resolveAdminRouteAccess } from '../../../../resources/routes/admin.js'
import { useAdminStore } from '@/stores/admin/AdminStore'

describe('admin route access metadata', () => {
    it('marks public auth routes as public', () => {
        expect(resolveAdminRouteAccess('/admin/login')).toEqual({
            public: true,
            capability: null,
        })
    })

    it('maps teaching subroutes to the teaching capability', () => {
        expect(resolveAdminRouteAccess('/admin/teaching/settings')).toEqual({
            public: false,
            capability: 'teaching',
        })
    })

    it('maps students timetable v2 routes to the students timetables capability', () => {
        expect(resolveAdminRouteAccess('/admin/students-timetables/timetable-v2/overview')).toEqual({
            public: false,
            capability: 'students_timetables',
        })
    })

    it('maps the independent materials v2 route to its own capability', () => {
        expect(resolveAdminRouteAccess('/admin/materials-v2')).toEqual({
            public: false,
            capability: 'materials_v2',
        })
    })

    it('treats removed aba legacy routes as unknown', () => {
        expect(resolveAdminRouteAccess('/admin/aba/results/1')).toBeNull()
        expect(resolveAdminRouteAccess('/admin/aba/ai-settings/seed-report/review')).toBeNull()
    })

    it('maps aba detail routes to the aba capability', () => {
        expect(resolveAdminRouteAccess('/admin/aba/details/42')).toEqual({
            public: false,
            capability: 'aba',
        })
    })

    it('normalizes trailing slashes for known admin routes', () => {
        expect(resolveAdminRouteAccess('/admin/')).toEqual({
            public: false,
            capability: 'home',
        })
    })

    it('returns null for unknown admin routes', () => {
        expect(resolveAdminRouteAccess('/admin/unknown')).toBeNull()
    })

    it('protects the standalone groups page with its dedicated capability', () => {
        expect(resolveAdminRouteAccess('/admin/groups')).toEqual({
            public: false,
            capability: 'groups',
        })
    })

    it.each([
        ['/admin/verwaltung', 'administration'],
        ['/admin/lizenzverwaltung', 'licence_management'],
        ['/admin/userlizenzen', 'licence_management'],
        ['/admin/userlizenzen/altbestand', 'licence_management'],
        ['/admin/funktionsfreigaben', 'feature_rollouts'],
        ['/admin/spiele', 'games'],
        ['/admin/spiele/gezeitenlabor', 'games'],
        ['/admin/spiele/orbitwache', 'games'],
        ['/admin/spiele/signalpfade', 'games'],
        ['/admin/speicher', 'storage'],
        ['/admin/speicher/meine-daten', 'storage'],
        ['/admin/speicher/ovh-cloud', 'storage'],
    ])('protects %s with the %s capability', (path, capability) => {
        expect(resolveAdminRouteAccess(path)).toEqual({ public: false, capability })
    })

    it('treats the legacy super admin route as a redirect without capability guard', () => {
        expect(resolveAdminRouteAccess('/admin/super_admin/teachers')).toEqual({
            public: false,
            capability: null,
        })
    })
})

describe('register synchronisation route guard exception', () => {
    const originalLocation = window.location
    let assignedHref = ''

    beforeEach(() => {
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: new Proxy(originalLocation, {
                get(target, prop) {
                    const value = Reflect.get(target, prop, target)
                    return typeof value === 'function' ? value.bind(target) : value
                },
                set(target, prop, value) {
                    if (prop === 'href') {
                        assignedHref = String(value)
                        return true
                    }
                    return Reflect.set(target, prop, value, target)
                },
            }),
        })
        assignedHref = ''
    })

    afterEach(() => {
        Object.defineProperty(window, 'location', { configurable: true, value: originalLocation })
    })

    async function navigateAs(config: Record<string, unknown>, path: string) {
        setActivePinia(createPinia())
        const store = useAdminStore()
        store.config = { is_auth: true, ...config } as any
        const beforeFullPath = router.currentRoute.value.fullPath
        await router.push(path)
        return {
            assignedHref,
            currentPath: router.currentRoute.value.path,
            currentFullPath: router.currentRoute.value.fullPath,
            beforeFullPath,
        }
    }

    it('allows exact normalized /admin/register_system for super_admin with sync flag despite register_system false', async () => {
        const result = await navigateAs({
            roles: ['super_admin'],
            register_synchronisation_available: true,
            capabilities: { register_system: false },
        }, '/admin/register_system/?panel=users')

        expect(result.assignedHref).toBe('')
        expect(result.currentPath.replace(/\/+$/, '')).toBe('/admin/register_system')
        expect(router.currentRoute.value.query.panel).toBe('users')
    })

    it.each([
        [{ roles: ['super_admin'], register_synchronisation_available: false, capabilities: { register_system: false } }, '/admin/register_system'],
        [{ roles: ['register_admin'], register_synchronisation_available: true, capabilities: { register_system: false } }, '/admin/register_system'],
        [{ roles: ['super_admin'], register_synchronisation_available: true, capabilities: { register_system: false } }, '/admin/register_system/details'],
    ])('still blocks unauthorized config %o or details path %s', async (config, path) => {
        const result = await navigateAs(config, path)

        expect(result.assignedHref).toContain('/application/error?status=403')
        expect(result.currentFullPath).toBe(result.beforeFullPath)
    })
})

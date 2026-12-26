import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { rememberHopperTeachingCourse } from '@/helpers/hopperLogin'
import { useAdminStore } from '@/stores/admin/AdminStore'
import router, { resolveAdminRouteAccess, routes } from '../../../../resources/routes/admin.js'

describe('admin routes', () => {
    it('opens the pending Hopp course on the initial navigation after login', async () => {
        setActivePinia(createPinia())
        const store = useAdminStore()
        const config = {
            is_auth: true,
            user: { id: 37 },
            selected_school: { id: 17 },
            capabilities: { home: true, teaching: true },
        }
        let finishConfigRequest!: () => void
        const loadConfig = vi.spyOn(store, 'loadConfig').mockImplementation(() => new Promise(resolve => {
            finishConfigRequest = () => {
                store.config = config as any
                resolve(config)
            }
        }))
        rememberHopperTeachingCourse(37, { schoolId: 17, courseId: 18 })

        try {
            const navigation = router.push('/admin')
            await vi.waitFor(() => expect(loadConfig).toHaveBeenCalledOnce())
            expect(router.currentRoute.value.path).toBe('/')
            finishConfigRequest()
            await navigation
            expect(router.currentRoute.value.path).toBe('/admin/teaching')
            expect(router.currentRoute.value.query).toEqual({ panel: 'table', course: '18' })

            await router.push('/admin')
            expect(router.currentRoute.value.path).toBe('/admin')
        } finally {
            loadConfig.mockRestore()
            window.sessionStorage.clear()
        }
    })

    it.each([
        ['/admin/teaching-tools/tests', { section: 'tests' }],
        ['/admin/teaching-tools/tests/networks', { section: 'tests', testPage: 'networks' }],
        ['/admin/teaching-tools/tests/networks/build-network', { section: 'tests', testPage: 'build-network' }],
        ['/admin/teaching-tools/tests/networks/build-network/room-plan/1', { section: 'tests', testPage: 'room-plan', roomPlanNumber: 1 }],
        ['/admin/teaching-tools/tests/networks/questions', { section: 'tests', testPage: 'questions' }],
        ['/admin/teaching-tools/games', { section: 'games' }],
        ['/admin/teaching-tools/explanations', { section: 'explanations' }],
        ['/admin/teaching-tools/explanations/number-systems', { section: 'explanations', category: 'number-systems' }],
        ['/admin/teaching-tools/explanations/databases', { section: 'explanations', category: 'databases' }],
        ['/admin/teaching-tools/explanations/projekt-blink', { section: 'explanations', explanation: 'projekt-blink' }],
        ['/admin/teaching-tools/explanations/button-led', { section: 'explanations', explanation: 'button-led' }],
        ['/admin/teaching-tools/explanations/table-design', { section: 'explanations', explanation: 'table-design' }],
        ['/admin/teaching-tools/explanations/book-queries', { section: 'explanations', explanation: 'book-queries' }],
        ['/admin/teaching-tools/explanations/decimal-to-binary', { section: 'explanations', explanation: 'decimal-to-binary' }],
        ['/admin/teaching-tools/explanations/network-protocols', { section: 'explanations', explanation: 'network-protocols' }],
        ['/admin/teaching-tools/explanations/network-security', { section: 'explanations', explanation: 'network-security' }],
        ['/admin/teaching-tools/explanations/network-operations', { section: 'explanations', explanation: 'network-operations' }],
        ['/admin/teaching-tools/games/number-systems', { section: 'games', game: 'number-systems' }],
        ['/admin/teaching-tools/games/networks', { section: 'games', game: 'networks' }],
    ])('opens %s with the existing teaching capability', (path, props) => {
        const resolvedRoute = router.resolve(path)

        expect(resolvedRoute.matched).toHaveLength(1)
        expect(resolveAdminRouteAccess(path)).toEqual({ public: false, capability: 'teaching' })
        expect(resolvedRoute.matched[0].props.default).toEqual(props)
    })

    it.each([
        '/admin/teaching-tools',
        '/admin/teaching-tools/multiple-choice',
    ])('protects %s with teaching access', (path) => {
        const resolvedRoute = router.resolve(path)

        expect(resolvedRoute.matched).toHaveLength(1)
        expect(resolveAdminRouteAccess(resolvedRoute.path)).toEqual({ public: false, capability: 'teaching' })
    })

    it('redirects the former simulator address to Multiple Choice', () => {
        const path = '/admin/teaching-tools/simulator'

        expect(router.resolve(path).matched[0].redirect).toBe('/admin/teaching-tools/multiple-choice')
        expect(resolveAdminRouteAccess(path)).toEqual({ public: false, capability: 'teaching' })
    })

    it.each([
        '/admin/teaching-tools/tests/networks/device-questions',
        '/admin/teaching-tools/tests/networks/additional-questions',
    ])('redirects the former questions address %s to the combined questions page with teaching access', (path) => {
        const legacyRoute = routes.find(route => route.path === path)

        expect(legacyRoute?.redirect).toBe('/admin/teaching-tools/tests/networks/questions')
        expect(router.resolve(path).matched[0].redirect).toBe('/admin/teaching-tools/tests/networks/questions')
        expect(resolveAdminRouteAccess(path)).toEqual({ public: false, capability: 'teaching' })
    })

    it('protects the standalone groups page with its dedicated capability', () => {
        expect(router.resolve('/admin/groups?panel=groups_own').matched).toHaveLength(1)
        expect(resolveAdminRouteAccess('/admin/groups')).toEqual({ public: false, capability: 'groups' })
    })

    it('opens the tutoring page with its dedicated capability', async () => {
        const path = '/admin/nachhilfe'
        const route = router.resolve(path)

        expect(route.matched).toHaveLength(1)
        expect(resolveAdminRouteAccess(path)).toEqual({ public: false, capability: 'tutoring_dashboard' })
        const { default: Dashboard } = await route.matched[0].components.default()
        const get = vi.spyOn(axios, 'get').mockResolvedValueOnce({ data: {
            settings: { enabled: true, login_required: true },
            has_guardian: true, student_login_ready: true, can_assign: false, offers: [],
        } })
        const wrapper = mount(Dashboard, {
            global: {
                plugins: [createPinia()],
                stubs: {
                    AdminPageHeader: true,
                    VIcon: true,
                },
            },
        })
        try {
            await flushPromises()
            expect(get).toHaveBeenCalledWith('/api/admin/nachhilfe')
            expect(wrapper.get('[aria-label="Nachhilfe verwalten"]').text()).toContain('Angebote')
        } finally {
            wrapper.unmount()
            get.mockRestore()
        }
    })

    it('registers the restaurant menu plans route', () => {
        const resolvedRoute = router.resolve('/admin/restaurant/menu-plans')

        expect(resolvedRoute.matched).toHaveLength(1)
        expect(resolvedRoute.matched[0]?.path).toBe('/admin/restaurant/:section?')
    })

    it('registers the standalone menu plans route', () => {
        const resolvedRoute = router.resolve('/admin/menu-plans')

        expect(resolvedRoute.matched).toHaveLength(1)
        expect(resolvedRoute.matched[0]?.path).toBe('/admin/menu-plans')
    })

    it('redirects the legacy super admin route to the admin dashboard', () => {
        const legacyRoute = routes.find((route) => route.path === '/admin/super_admin/:section?')

        expect(legacyRoute?.redirect).toBe('/admin')
    })

    it('does not register removed aba legacy routes', () => {
        expect(routes.some((route) => route.path === '/admin/aba/results/:abaId')).toBe(false)
        expect(routes.some((route) => route.path === '/admin/aba/ai-settings')).toBe(false)
    })

    it('registers the aba detail route', () => {
        expect(routes.some((route) => route.path === '/admin/aba/details/:abaId')).toBe(true)
    })

    it('registers the students timetable v2 overview route through the module shell', () => {
        const resolvedRoute = router.resolve('/admin/students-timetables/timetable-v2/overview')

        expect(resolvedRoute.matched).toHaveLength(1)
        expect(resolvedRoute.matched[0]?.path).toBe('/admin/students-timetables/:section?/:subsection?/:detail?/:action?')
    })

    it('resolves every students timetable v3 step to its own URL', () => {
        const selectionRoute = router.resolve('/admin/students-timetables/timetable-v3/overview')
        const moduleSelectionRoute = router.resolve('/admin/students-timetables/timetable-v3/modules')

        expect(selectionRoute.params).toMatchObject({
            section: 'timetable-v3',
            subsection: 'overview',
        })
        expect(moduleSelectionRoute.params).toMatchObject({
            section: 'timetable-v3',
            subsection: 'modules',
        })
    })
})

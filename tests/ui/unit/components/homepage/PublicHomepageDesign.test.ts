import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { createPinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import HomepageIndex from '@/pages/homepage/index/Index.vue'

const homepageStubs = {
    SchoolEntryHeader: true,
    VAlert: true,
    VAutocomplete: true,
    VBtn: true,
    VCheckbox: true,
    VForm: true,
    VIcon: true,
    VOtpInput: true,
    VProgressCircular: true,
    VTextField: true,
}

describe('public homepage design', () => {
    afterEach(() => {
        document.querySelector('meta[name="schooltool-local-admin-login-v4"]')?.remove()
        vi.unstubAllGlobals()
    })

    it.each([
        [true, '/images/school-logo-cdgym-positive.png'],
        [false, '/storage/images/logos/logo_1.png'],
    ])('renders the public school selection without the introduction link with design setting %s', async (homepageDesignEnabled, logoUrl) => {
        vi.stubGlobal('axios', {
            get: vi.fn((url) => Promise.resolve({
                data: url.endsWith('/login_schools') ? {
                    schools: [{
                        id: 1,
                        long_name: 'Christian-Doppler-Gymnasium Salzburg',
                        short_name: 'CDGym',
                        logo: 'logo_1.png',
                    }],
                    homepage_design_enabled: homepageDesignEnabled,
                } : {},
            })),
        })

        render(HomepageIndex, {
            global: {
                plugins: [createPinia()],
                mocks: { $route: { path: '/', query: {} } },
                stubs: {
                    RouterLink: { template: '<a><slot /></a>' },
                    ...homepageStubs,
                },
            },
        })

        const school = await screen.findByRole('button', { name: 'Christian-Doppler-Gymnasium Salzburg auswählen' })

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('stay.tuned')
        expect(school.querySelector('img')).toHaveAttribute('src', logoUrl)
        expect(school.closest('.lichtglas')).toBeTruthy()
        expect(screen.getByRole('searchbox', { name: 'Schule suchen' })).toBeVisible()
        expect(screen.getByRole('status')).toHaveTextContent('1 Schule')
        expect(screen.queryByText('Schooltool entdecken')).toBeNull()
        expect(screen.queryByRole('group', { name: /Nutzer-Layout/ })).toBeNull()
    })

    it('opens the peer tutoring board only at the school that enabled it', async () => {
        const schools = [
            { id: 1, long_name: 'Schule Nord', short_name: 'Nord' },
            { id: 2, long_name: 'Schule Süd', short_name: 'Süd' },
        ]
        vi.stubGlobal('axios', {
            get: vi.fn(async (url, options) => ({
                data: url.endsWith('/login_schools') ? { schools, homepage_design_enabled: true } : {
                    peer_tutoring_enabled: options?.params?.school === 'Süd',
                },
            })),
        })
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [
                { path: '/', component: HomepageIndex },
                { path: '/homepage/nachhilfe', component: { template: '<div />' } },
            ],
        })
        await router.push('/')
        await router.isReady()
        render(HomepageIndex, { global: { plugins: [createPinia(), router], stubs: homepageStubs } })
        await fireEvent.click(await screen.findByRole('button', { name: 'Schule Nord auswählen' }))
        await screen.findByRole('heading', { name: 'Schule Nord' })
        expect(screen.queryByRole('button', { name: /Nachhilfe/ })).toBeNull()
        await fireEvent.click(screen.getByRole('button', { name: /Schule wechseln|Andere Schule|Zurück/ }))
        await fireEvent.click(await screen.findByRole('button', { name: 'Schule Süd auswählen' }))
        await fireEvent.click(await screen.findByRole('button', { name: /Nachhilfe/ }))
        await waitFor(() => expect(router.currentRoute.value.path).toBe('/homepage/nachhilfe'))
        expect(router.currentRoute.value.query.school).toBe('Süd')
    })

    it.each([
        [3, '2027'],
        [100, '2028'],
    ])('searches among %i schools inside the graphic and carries the selection to the Unterricht login', async (schoolCount, layout) => {
        const marker = document.createElement('meta')
        marker.name = 'schooltool-local-admin-login-v4'
        marker.content = 'enabled'
        document.head.append(marker)
        const schools = Array.from({ length: schoolCount - 1 }, (_, index) => ({
            id: index + 1, long_name: `Beispielschule ${index + 1}`, short_name: `BS${index + 1}`,
        }))
        schools.push({ id: schoolCount, long_name: 'Höhere Schule Süd', short_name: 'HSS' })
        vi.stubGlobal('axios', {
            get: vi.fn(async (url) => ({
                data: url.endsWith('/login_schools') ? { schools, homepage_design_enabled: true } : {
                    schoolLicences: [{ name: 'Lehrertool' }],
                    tool_licence_statuses: { Lehrertool: 'active' },
                    tool_module_statuses: { teaching: 'active' },
                },
            })),
        })
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [
                { path: '/', component: HomepageIndex },
                { path: '/homepage/schooltool', name: 'schooltool-introduction', component: { template: '<div />' } },
                { path: '/homepage/student', component: { template: '<div />' } },
            ],
        })
        await router.push({ path: '/', query: { layout } })
        await router.isReady()
        render(HomepageIndex, { global: { plugins: [createPinia(), router], stubs: homepageStubs } })

        const search = await screen.findByRole('searchbox', { name: 'Schule suchen' })
        expect(screen.getByRole('link', { name: 'Schooltool entdecken' })).toHaveAttribute('href', '/homepage/schooltool')
        expect(screen.queryByRole('group', { name: /Nutzer-Layout|Admin-Login-Layout/ })).toBeNull()
        const list = screen.getByRole('list', { name: 'Verfügbare Schulen' })
        expect(search.closest('.lichtglas')).toBe(list.closest('.lichtglas'))
        expect(within(list).getAllByRole('button')).toHaveLength(schoolCount)
        expect(screen.getByRole('status')).toHaveTextContent(`${schoolCount} Schulen`)
        await fireEvent.update(search, 'unbekannt')
        expect(screen.getByText('Keine passende Schule gefunden.')).toBeVisible()
        await fireEvent.update(search, 'HSS')
        expect(within(screen.getByRole('list', { name: 'Verfügbare Schulen' })).getAllByRole('button')).toHaveLength(1)
        expect(screen.getByRole('status')).toHaveTextContent(`1 von ${schoolCount} Schulen`)
        await fireEvent.update(search, 'hohere sud')
        expect(screen.getByRole('button', { name: 'Höhere Schule Süd auswählen' })).toBeVisible()
        await fireEvent.submit(screen.getByRole('search', { name: 'Schulen' }))
        const teaching = await screen.findByRole('button', { name: /Unterricht/ })
        await fireEvent.click(teaching)
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe(`/homepage/student?school=HSS&layout=${layout}`))
    })
})

import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { createPinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import HomepageIndex from '@/pages/homepage/index/Index.vue'

const VBtnStub = {
    props: ['disabled'],
    emits: ['click'],
    template: '<button type="button" :disabled="disabled" v-bind="$attrs" @click="$emit(\'click\', $event)"><slot /></button>',
}

const VAutocompleteStub = {
    props: ['items', 'modelValue', 'label', 'disabled'],
    emits: ['update:modelValue'],
    template: `
        <select :value="modelValue ?? ''" :aria-label="label" :disabled="disabled"
            @change="$emit('update:modelValue', Number($event.target.value))">
            <option value="" disabled>Bitte wählen</option>
            <option v-for="item in items" :key="item.id" :value="item.id">{{ item.long_name }}</option>
        </select>
    `,
}

const homepageStubs = {
    VAlert: true,
    VAutocomplete: VAutocompleteStub,
    'v-autocomplete': VAutocompleteStub,
    VBtn: VBtnStub,
    'v-btn': VBtnStub,
    VCheckbox: true,
    VForm: true,
    VIcon: true,
    VOtpInput: true,
    VProgressCircular: true,
    VTextField: true,
}

function createHomepageRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', component: HomepageIndex },
            { path: '/homepage/schooltool', name: 'schooltool-introduction', component: { template: '<div />' } },
            { path: '/homepage/nachhilfe', component: { template: '<div />' } },
            { path: '/homepage/student', component: { template: '<div />' } },
        ],
    })
}

function expectSelectionVariant(container: HTMLElement, variant: string) {
    if (variant === 'lichtglas') {
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('stay.tuned')
        expect(screen.getByRole('searchbox', { name: 'Schule suchen' })).toBeVisible()
        expect(screen.getByRole('status')).toHaveTextContent('1 Schule')
        expect(screen.queryByText('Schooltool entdecken')).toBeNull()
        expect(container.querySelector('.school-entry--lichtglas .lichtglas')).toBeTruthy()
        expect(container.querySelector('.animated-bg')).toBeNull()
        return
    }

    expect(container.querySelector('.lichtglas')).toBeNull()
    expect(screen.queryByRole('searchbox', { name: 'Schule suchen' })).toBeNull()

    if (variant === 'school-entry') {
        expect(container.querySelector('.school-entry:not(.school-entry--lichtglas)')).toBeTruthy()
        expect(screen.getByRole('heading', { level: 1, name: 'Mehr Zeit für das Wesentliche.' })).toBeVisible()
        expect(screen.getByRole('link', { name: /Schooltool entdecken/ })).toHaveAttribute('href', '/homepage/schooltool')
        expect(container.querySelector('.animated-bg')).toBeNull()
        return
    }

    expect(container.querySelector('.animated-bg .st-cloudflare-bg-image')).toBeTruthy()
    expect(container.querySelector('.hero-section.legacy-homepage .cloud-header')).toBeTruthy()
    expect(screen.getByRole('heading', { name: 'Mehr Zeit für das Wesentliche.' })).toHaveClass('cloud-hero-title')
    expect(screen.queryByRole('heading', { level: 1 })).toBeNull()
    expect(screen.queryByText('Schooltool entdecken')).toBeNull()
}

describe('public homepage design', () => {
    afterEach(() => {
        document.querySelector('meta[name="schooltool-local-admin-login-v4"]')?.remove()
        vi.unstubAllGlobals()
    })

    it.each([
        ['3.59.4', true, 'school-entry'],
        ['3.59.4', false, 'legacy'],
        ['4.0.0', true, 'lichtglas'],
        ['4.0.0', false, 'legacy'],
        [undefined, true, 'school-entry'],
        ['x.x.x', true, 'school-entry'],
    ])('renders the public school selection for version %s with design flag %s as %s', async (version, homepageDesignEnabled, variant) => {
        const logoUrl = homepageDesignEnabled ? '/images/school-logo-cdgym-positive.png' : '/storage/images/logos/logo_1.png'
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
                } : { version },
            })),
        })
        const router = createHomepageRouter()
        await router.push('/')
        await router.isReady()

        const { container } = render(HomepageIndex, {
            global: {
                plugins: [createPinia(), router],
                stubs: homepageStubs,
            },
        })

        const school = await screen.findByRole('button', { name: 'Christian-Doppler-Gymnasium Salzburg auswählen' })

        expect(school.querySelector('img')).toHaveAttribute('src', logoUrl)
        expect(screen.getByRole('link', { name: 'Dokumentation' })).toHaveAttribute('href', '/documentation')
        expect(screen.queryByRole('group', { name: /Nutzer-Layout/ })).toBeNull()
        expectSelectionVariant(container, variant)
    })

    it.each([
        ['public layout query without meta (flag false)', false, { layout: '2027' }, false, 'legacy'],
        ['public layout query without meta (flag true)', false, { layout: '2027' }, true, 'school-entry'],
        ['loopback meta without query on 3.x (flag true)', true, {}, true, 'local-preview'],
        ['loopback meta without query on 3.x (flag false)', true, {}, false, 'local-preview'],
        ['loopback meta with explicit layout query on 3.x', true, { layout: '2027' }, false, 'local-preview'],
    ])('gates local Lichtglas previews for %s', async (_label, withMeta, query, homepageDesignEnabled, expected) => {
        if (withMeta) {
            const marker = document.createElement('meta')
            marker.name = 'schooltool-local-admin-login-v4'
            marker.content = 'enabled'
            document.head.append(marker)
        }
        vi.stubGlobal('axios', {
            get: vi.fn((url) => Promise.resolve({
                data: url.endsWith('/login_schools') ? {
                    schools: [{ id: 1, long_name: 'Beispielschule A', short_name: 'BSA' }],
                    homepage_design_enabled: homepageDesignEnabled,
                } : { version: '3.59.4' },
            })),
        })
        const router = createHomepageRouter()
        await router.push({ path: '/', query })
        await router.isReady()

        const { container } = render(HomepageIndex, {
            global: {
                plugins: [createPinia(), router],
                stubs: homepageStubs,
            },
        })

        const school = await screen.findByRole('button', { name: 'Beispielschule A auswählen' })

        if (expected === 'local-preview') {
            expect(container.querySelector('.lichtglas--2027')).toBeTruthy()
            expect(school.closest('.lichtglas')).toBe(school.closest('.lichtglas--2027'))
            expect(container.querySelector('.intro-page')).toHaveAttribute('data-user-preview-layout', '2027')
            expect(screen.getByRole('link', { name: /Schooltool entdecken/ })).toHaveAttribute('href', '/homepage/schooltool')
            return
        }

        expect(container.querySelector('.intro-page')).not.toHaveAttribute('data-user-preview-layout')
        expectSelectionVariant(container, expected)
    })

    it.each([true, false])('uses the historical autocomplete search mode on 3.x with more than six schools (flag %s)', async (homepageDesignEnabled) => {
        const schools = Array.from({ length: 7 }, (_, index) => ({
            id: index + 1,
            long_name: `Beispielschule ${index + 1}`,
            short_name: `BS${index + 1}`,
        }))
        vi.stubGlobal('axios', {
            get: vi.fn((url) => Promise.resolve({
                data: url.endsWith('/login_schools')
                    ? { schools, homepage_design_enabled: homepageDesignEnabled }
                    : { version: '3.59.4' },
            })),
        })
        const router = createHomepageRouter()
        await router.push('/')
        await router.isReady()

        const { container } = render(HomepageIndex, {
            global: {
                plugins: [createPinia(), router],
                stubs: homepageStubs,
            },
        })

        const search = await screen.findByRole('combobox', { name: 'Schule suchen …' })
        expect(container.querySelector('.lichtglas')).toBeNull()
        expect(screen.queryByRole('searchbox', { name: 'Schule suchen' })).toBeNull()
        const continueButton = screen.getByRole('button', { name: 'Weiter' })
        expect(continueButton).toBeDisabled()

        await fireEvent.change(search, { target: { value: '4' } })
        expect(continueButton).toBeEnabled()
        await fireEvent.click(continueButton)

        await screen.findByRole('heading', { name: 'Beispielschule 4' })
        await waitFor(() => expect(router.currentRoute.value.query.school).toBe('BS4'))
    })

    it.each(['3.59.4', '4.0.0'])('opens the peer tutoring board only at the school that enabled it (version %s)', async (version) => {
        const schools = [
            { id: 1, long_name: 'Schule Nord', short_name: 'Nord' },
            { id: 2, long_name: 'Schule Süd', short_name: 'Süd' },
        ]
        vi.stubGlobal('axios', {
            get: vi.fn(async (url, options) => ({
                data: url.endsWith('/login_schools') ? { schools, homepage_design_enabled: true } : {
                    version,
                    peer_tutoring_enabled: options?.params?.school === 'Süd',
                },
            })),
        })
        const router = createHomepageRouter()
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
        [7, undefined],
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
                    schoolLicences: [{ tool_key: 'Lehrertool' }],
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
        await router.push({ path: '/', query: layout ? { layout } : {} })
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
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe(
            layout ? `/homepage/student?school=HSS&layout=${layout}` : '/homepage/student?school=HSS',
        ))
    })
})

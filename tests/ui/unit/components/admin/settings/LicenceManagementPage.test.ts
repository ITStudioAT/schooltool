import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { describe, expect, it } from 'vitest'
import { routes } from '../../../../../../resources/routes/admin.js'

const VBtnStub = {
    props: ['to'],
    template: '<RouterLink v-if="to" :to="to"><slot /></RouterLink><button v-else type="button"><slot /></button>',
}

const vuetifyStubs = {
    'v-container': { template: '<div><slot /></div>' },
    VContainer: { template: '<div><slot /></div>' },
    'v-sheet': { template: '<div><slot /></div>' },
    VSheet: { template: '<div><slot /></div>' },
    'v-btn': VBtnStub,
    VBtn: VBtnStub,
    'v-btn-group': { template: '<div><slot /></div>' },
    VBtnGroup: { template: '<div><slot /></div>' },
    'v-icon': { template: '<i><slot /></i>' },
    VIcon: { template: '<i><slot /></i>' },
    'v-row': { template: '<div><slot /></div>' },
    VRow: { template: '<div><slot /></div>' },
    'v-col': { template: '<div><slot /></div>' },
    VCol: { template: '<div><slot /></div>' },
}

function createTestRouter(initialUrl: string) {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: routes.filter(({ path }) => ['/admin/lizenzverwaltung', '/admin/userlizenzen'].includes(path)),
    })

    return router.push(initialUrl).then(() => router.isReady()).then(() => router)
}

function renderPage(router: ReturnType<typeof createRouter>, { mobile = false } = {}) {
    return render({ template: '<router-view />' }, {
        global: {
            plugins: [
                router,
                createTestingPinia({
                    stubActions: true,
                    initialState: {
                        AdminAdminStore: {
                            config: { is_auth: true, roles: ['super_admin'], admin_tile_navigation_enabled: mobile },
                        },
                    },
                }),
            ],
            mocks: { $vuetify: { display: { xs: mobile } } },
            stubs: {
                ...vuetifyStubs,
                AdminSectionHero: {
                    props: ['title', 'activeSection'],
                    template: '<header><span>Admin Hero</span><h1>{{ title }}</h1><p>{{ activeSection?.label }}</p></header>',
                },
                AdminTilePageHeader: {
                    props: ['title', 'subtitle'],
                    template: '<header><h1>{{ title }}</h1><p>{{ subtitle }}</p></header>',
                },
                LicenceSchools: { template: '<div>LicenceSchools Component</div>' },
                Licences: { template: '<div>Licences Component</div>' },
                Roles: { template: '<div>Roles Component</div>' },
                SchoolLicencesOverview: { template: '<div>SchoolLicencesOverview Component</div>' },
                UserLicenceOverview: { template: '<h2>User-Lizenzen</h2>' },
            },
        },
    })
}

describe('Licence management page', () => {
    it.each([false, true])('links directly to User-Lizenzen and back to the separate Schullizenzen panel (mobile: %s)', async (mobile) => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=licences')
        renderPage(router, { mobile })

        const menu = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        if (mobile) await fireEvent.click(menu.getByRole('button', { name: 'Lizenzmodelle', expanded: false }))
        const options = mobile ? within(menu.getByRole('group', { name: 'Lizenzbereiche' })) : menu
        const userLicences = options.getByRole('link', { name: 'User-Lizenzen' })
        expect(userLicences).toBeVisible()
        expect(options.getByRole('button', { name: 'Schullizenzen' }).nextElementSibling).toBe(userLicences)

        await fireEvent.click(userLicences)

        expect(await screen.findByRole('heading', { name: 'User-Lizenzen' })).toBeInTheDocument()
        expect(router.currentRoute.value.path).toBe('/admin/userlizenzen')
        const header = within(screen.getByRole('banner'))
        expect(header.getByRole('heading', { name: 'Lizenzverwaltung' })).toBeVisible()
        expect(header.getByText('User-Lizenzen')).toBeVisible()

        const userMenu = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        if (mobile) await fireEvent.click(userMenu.getByRole('button', { name: 'User-Lizenzen', expanded: false }))
        expect(userMenu.getByRole('link', { name: 'User-Lizenzen', current: 'page' })).toBeVisible()
        await fireEvent.click(userMenu.getByRole('button', { name: 'Schullizenzen', pressed: false }))

        expect(await screen.findByText('SchoolLicencesOverview Component')).toBeVisible()
        await waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=school-licences'))
    })

    it.each([false, true])('opens the separate school licence overview without changing Lizenzmodelle (mobile: %s)', async (mobile) => {
        const router = await createTestRouter('/admin/lizenzverwaltung')
        renderPage(router, { mobile })
        expect(await screen.findByText('Licences Component')).toBeVisible()

        const navigation = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        if (mobile) await fireEvent.click(navigation.getByRole('button', { name: 'Lizenzmodelle', expanded: false }))
        await fireEvent.click(navigation.getByRole('button', { name: 'Schullizenzen', pressed: false }))

        expect(await screen.findByText('SchoolLicencesOverview Component')).toBeVisible()
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=school-licences')
        expect(screen.queryByText('Licences Component')).not.toBeInTheDocument()
        expect(screen.queryByText('LicenceSchools Component')).not.toBeInTheDocument()
        if (mobile) {
            await fireEvent.click(navigation.getByRole('button', { name: 'Schullizenzen', expanded: false }))
        }
        expect(navigation.getByRole('button', { name: 'Schullizenzen', pressed: true })).toBeVisible()

        await fireEvent.click(navigation.getByRole('button', { name: 'Lizenzmodelle', pressed: false }))

        expect(await screen.findByText('Licences Component')).toBeVisible()
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
    })

    it('renders the panels and area links in one menu with licence models first and selected by default', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung')
        const { container } = renderPage(router)

        await waitFor(() => expect(screen.getByText('Licences Component')).toBeInTheDocument())

        const navigation = screen.getByRole('navigation', { name: 'Lizenzverwaltung' })
        const items = navigation.querySelectorAll('button, a[href]')
        expect(Array.from(items, (item) => item.textContent?.trim())).toEqual([
            'Lizenzmodelle',
            'Schullizenzen',
            'User-Lizenzen',
            'Rollen',
            'Abrechnung',
        ])
        expect(within(navigation).getByRole('button', { name: 'Lizenzmodelle', pressed: true })).toBeVisible()
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
        expect(container.querySelector('.w-100.ma-0 .settings-licences-wrap')).not.toBeNull()
        expect(screen.getByText('Admin Hero')).toBeInTheDocument()
    })

    it('opens the compact navigation and closes it after selecting a panel', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=licences')
        renderPage(router, { mobile: true })

        const navigation = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        const trigger = navigation.getByRole('button', { name: 'Lizenzmodelle', expanded: false })
        expect(navigation.queryByRole('group', { name: 'Lizenzbereiche' })).not.toBeInTheDocument()

        await fireEvent.click(trigger)
        const options = within(navigation.getByRole('group', { name: 'Lizenzbereiche' }))
        expect(options.getByRole('button', { name: 'Lizenzmodelle', pressed: true })).toBeVisible()

        await fireEvent.click(options.getByRole('button', { name: 'Rollen' }))

        await waitFor(() => expect(screen.getByText('Roles Component')).toBeInTheDocument())
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=roles')
        expect(navigation.getByRole('button', { name: 'Rollen', expanded: false })).toHaveFocus()
    })

    it('closes the compact navigation on Escape without switching panels', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung')
        renderPage(router, { mobile: true })

        const navigation = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        const trigger = navigation.getByRole('button', { name: 'Lizenzmodelle', expanded: false })
        await fireEvent.click(trigger)
        const option = navigation.getByRole('button', { name: 'Rollen' })
        option.focus()

        await fireEvent.keyDown(option, { key: 'Escape' })

        expect(trigger).toHaveAttribute('aria-expanded', 'false')
        expect(trigger).toHaveFocus()
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
    })

    it.each([
        ['licences', 'Licences Component', '.settings-licences-wrap'],
        ['school-licences', 'SchoolLicencesOverview Component', '.settings-licences-wrap'],
        ['roles', 'Roles Component', '.settings-roles-wrap'],
        ['billing', 'E-Rechnungen sind noch nicht angebunden.', '.licence-billing-card'],
    ])('opens the deep link for panel=%s', async (panel, expectedText, expectedSelector) => {
        const router = await createTestRouter(`/admin/lizenzverwaltung?panel=${panel}`)
        const { container } = renderPage(router)

        await waitFor(() => expect(screen.getByText(expectedText)).toBeInTheDocument())
        expect(container.querySelector(expectedSelector)).not.toBeNull()
        expect(router.currentRoute.value.fullPath).toBe(`/admin/lizenzverwaltung?panel=${panel}`)
        expect(screen.queryByText('LicenceSchools Component')).not.toBeInTheDocument()
    })

    it('keeps the billing panel free of fake actions', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=billing')
        const { container } = renderPage(router)

        await waitFor(() => expect(screen.getByText('E-Rechnungen sind noch nicht angebunden.')).toBeInTheDocument())
        const card = container.querySelector('.licence-billing-card')
        expect(card).not.toBeNull()
        expect(card?.querySelector('button')).toBeNull()
        expect(card?.querySelector('a')).toBeNull()
    })

    it('keeps the detailed assignment settings reachable without a separate menu item', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=assignment-details')
        renderPage(router)

        expect(await screen.findByText('LicenceSchools Component')).toBeVisible()
        const navigation = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))
        expect(navigation.getByRole('button', { name: 'Schullizenzen', pressed: true })).toBeVisible()
        expect(navigation.queryByRole('button', { name: /Vergabe/ })).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('link', { name: 'Zurück zu Schullizenzen' }))
        expect(await screen.findByText('SchoolLicencesOverview Component')).toBeVisible()
    })

    it('updates the URL when switching tabs and follows back and forward navigation', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=assignments')
        renderPage(router)

        await waitFor(() => {
            expect(screen.getByText('SchoolLicencesOverview Component')).toBeInTheDocument()
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=school-licences')
        })
        const navigation = within(screen.getByRole('navigation', { name: 'Lizenzverwaltung' }))

        await fireEvent.click(navigation.getByRole('button', { name: 'Lizenzmodelle' }))
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
            expect(screen.getByText('Licences Component')).toBeInTheDocument()
        })

        await fireEvent.click(navigation.getByRole('button', { name: 'Rollen' }))
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=roles')
            expect(screen.getByText('Roles Component')).toBeInTheDocument()
        })

        await fireEvent.click(navigation.getByRole('button', { name: 'Schullizenzen' }))
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=school-licences')
            expect(screen.getByText('SchoolLicencesOverview Component')).toBeInTheDocument()
        })

        await router.back()
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=roles')
            expect(screen.getByText('Roles Component')).toBeInTheDocument()
        })

        await router.back()
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
            expect(screen.getByText('Licences Component')).toBeInTheDocument()
        })

        await router.forward()
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=roles')
            expect(screen.getByText('Roles Component')).toBeInTheDocument()
        })

        await fireEvent.click(navigation.getByRole('button', { name: 'Abrechnung' }))
        await waitFor(() => {
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=billing')
            expect(screen.getByText('E-Rechnungen sind noch nicht angebunden.')).toBeInTheDocument()
        })
    })

    it('falls back to licence models for an unknown panel query and normalizes the URL', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung?panel=unknown')
        renderPage(router)

        await waitFor(() => {
            expect(screen.getByText('Licences Component')).toBeInTheDocument()
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
        })
        expect(screen.queryByText('LicenceSchools Component')).not.toBeInTheDocument()
    })

    it('reacts to external panel query changes after mount', async () => {
        const router = await createTestRouter('/admin/lizenzverwaltung')
        renderPage(router)

        await waitFor(() => expect(screen.getByText('Licences Component')).toBeInTheDocument())

        await router.push('/admin/lizenzverwaltung?panel=assignments')
        await waitFor(() => {
            expect(screen.getByText('SchoolLicencesOverview Component')).toBeInTheDocument()
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung?panel=school-licences')
        })

        await router.push('/admin/lizenzverwaltung?panel=invalid')
        await waitFor(() => {
            expect(screen.getByText('Licences Component')).toBeInTheDocument()
            expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
        })
    })
})

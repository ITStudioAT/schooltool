import { createTestingPinia } from '@pinia/testing'
import { fireEvent, render, screen, waitFor } from '@testing-library/vue'
import { createMemoryHistory, createRouter, isNavigationFailure, NavigationFailureType } from 'vue-router'
import { describe, expect, it } from 'vitest'
import RegisterSystem from '@/pages/admin/registerSystem/RegisterSystem.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useUserStore } from '@/stores/admin/UserStore20'
import { useRegisterStore } from '@/stores/admin/RegisterStore'

async function renderPage(path = '/admin/register_system', stubUsers = true, configOverrides = {}) {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/admin/register_system', component: RegisterSystem },
            { path: '/admin/settings', component: { template: '<div>Anmeldetool-Einstellungen</div>' } },
        ],
    })
    await router.push(path)
    await router.isReady()
    const pinia = createTestingPinia({
        initialState: {
            AdminAdminStore: {
                config: { is_auth: true, roles: ['register_admin'], ...configOverrides },
                selected_schoolyear: { id: 1 },
            },
        },
    })

    render({ template: '<router-view />' }, {
        global: {
            plugins: [pinia, router],
            stubs: {
                VContainer: { template: '<div><slot /></div>' },
                VSheet: { template: '<div><slot /></div>' },
                VDivider: true,
                VBtn: { template: '<button type="button"><slot /></button>' },
                'v-btn': { template: '<button type="button"><slot /></button>' },
                VIcon: true,
                VChip: { template: '<span><slot /></span>' },
                Schoolyears: { template: '<div>Schuljahrauswahl</div>' },
                ActiveRegisters: true,
                Registers: { template: '<div>Anmeldetool-Liste</div>' },
                RegisterUsers: stubUsers ? { template: '<div>Benutzerverwaltung</div>' } : false,
                Synchronisation: {
                    emits: ['applied'],
                    template: '<div>Synchronisationspanel<button type="button" @click="$emit(\'applied\')">Sync angewendet</button></div>',
                },
            },
        },
    })

    return { router, store: useAdminStore(pinia), userStore: useUserStore(pinia), registerStore: useRegisterStore(pinia) }
}

describe('Register system user navigation', () => {
    it('replaces the duplicate page header in V4 while keeping the opening status and both panels', async () => {
        const { store, registerStore, router } = await renderPage()
        store.selected_schoolyear = { id: 1, name: '2030/31' }
        registerStore.active_registers = [{ schoolyear_id: 1 }]
        registerStore.active_registers_status = 'ready'

        await waitFor(() => expect(screen.getByRole('heading', { name: 'Anmeldetool' })).toBeVisible())
        store.config.admin_tile_navigation_enabled = true
        await waitFor(() => expect(screen.queryByRole('heading', { name: 'Anmeldetool' })).not.toBeInTheDocument())
        expect(screen.getByRole('status')).toHaveTextContent('1 Anmeldesystem geöffnet')
        expect(screen.getByText('Schuljahrauswahl')).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Benutzer', exact: true }))
        await waitFor(() => expect(screen.getByText('Benutzerverwaltung')).toBeVisible())
        expect(router.currentRoute.value.query.panel).toBe('users')

        store.config.admin_tile_navigation_enabled = false
        await waitFor(() => expect(screen.getByRole('heading', { name: 'Anmeldetool · Benutzer' })).toBeVisible())
    })

    it('shows the current identity and counts opened systems only in the selected schoolyear', async () => {
        const { store, registerStore } = await renderPage()
        store.config = {
            selected_school: { long_name: 'Testschule Wien' },
            user: { last_name: 'Muster', first_name: 'Alex' },
        }
        store.selected_schoolyear = { id: 1, name: '2030/31' }
        registerStore.active_registers = [{ schoolyear_id: 1 }, { schoolyear_id: 2 }, { schoolyear_id: '1' }]
        registerStore.active_registers_status = 'ready'

        await waitFor(() => expect(screen.getByText('2 Anmeldesysteme geöffnet')).toBeInTheDocument())
        expect(screen.getByText('Testschule Wien')).toBeInTheDocument()
        expect(screen.getByText('Muster Alex')).toBeInTheDocument()
        expect(screen.getByText('2030/31')).toBeInTheDocument()
        expect(screen.getByRole('heading', { name: 'Anmeldetool', exact: true })).toBeInTheDocument()

        store.selected_schoolyear = { id: 3, name: '2032/33' }
        store.config.user = { last_name: 'Vertretung', first_name: 'Kim' }
        await waitFor(() => expect(screen.getByText('Kein Anmeldesystem geöffnet')).toBeInTheDocument())
        expect(screen.getByText('2032/33')).toBeInTheDocument()
        expect(screen.getByText('Vertretung Kim')).toBeInTheDocument()
        expect(screen.queryByText('Muster Alex')).not.toBeInTheDocument()
    })

    it('does not display an unknown or failed opening status as closed', async () => {
        const { store, registerStore } = await renderPage()
        expect(screen.getByText('Öffnungsstatus wird geladen …')).toBeInTheDocument()
        registerStore.active_registers_status = 'error'
        await waitFor(() => expect(screen.getByText('Öffnungsstatus nicht verfügbar')).toBeInTheDocument())
        expect(screen.queryByText('Kein Anmeldesystem geöffnet')).not.toBeInTheDocument()
        registerStore.active_registers_status = 'ready'
        store.selected_schoolyear = null
        await waitFor(() => expect(screen.getByText('Kein Schuljahr ausgewählt')).toBeInTheDocument())
        expect(screen.getByText('Öffnungsstatus nicht verfügbar')).toBeInTheDocument()
    })

    it('loads opening status on a users deep link where the overview is not mounted', async () => {
        const { registerStore } = await renderPage('/admin/register_system?panel=users')
        expect(registerStore.loadActiveRegisters).toHaveBeenCalledOnce()
    })

    it('opens users inside the register tool and supports browser back', async () => {
        const { router } = await renderPage()
        expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument()
        expect(screen.queryByText('Benutzerverwaltung')).not.toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: 'Benutzer', exact: true }))
        await waitFor(() => expect(screen.getByText('Benutzerverwaltung')).toBeInTheDocument())
        expect(router.currentRoute.value.path).toBe('/admin/register_system')
        expect(screen.queryByText('Schuljahrauswahl')).not.toBeInTheDocument()

        router.back()
        await waitFor(() => expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument())
        expect(screen.queryByText('Benutzerverwaltung')).not.toBeInTheDocument()
    })

    it('opens a users deep link without mounting the register overview', async () => {
        await renderPage('/admin/register_system?panel=users')
        expect(screen.getByText('Benutzerverwaltung')).toBeInTheDocument()
        expect(screen.queryByText('Anmeldetool-Liste')).not.toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Benutzer', exact: true })).toHaveAttribute('aria-pressed', 'true')
    })

    it('returns to the overview and preserves unrelated query parameters', async () => {
        const { router } = await renderPage('/admin/register_system?panel=users&filter=active')

        await fireEvent.click(screen.getByRole('button', { name: 'Anmeldesysteme' }))
        await waitFor(() => expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument())
        expect(router.currentRoute.value.query).toEqual({ filter: 'active' })

        await fireEvent.click(screen.getByRole('button', { name: 'Benutzer', exact: true }))
        await waitFor(() => expect(router.currentRoute.value.query).toEqual({ filter: 'active', panel: 'users' }))
    })

    it('uses the overview for an unknown panel', async () => {
        await renderPage('/admin/register_system?panel=unknown')
        expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Anmeldesysteme' })).toHaveAttribute('aria-pressed', 'true')
    })

    it('loads the existing register user management and clears its selection when leaving', async () => {
        const { userStore } = await renderPage('/admin/register_system?panel=users', false)
        await waitFor(() => expect(userStore.index).toHaveBeenCalledOnce())
        expect(userStore.role).toBe('register_user')
        await waitFor(() => expect(screen.getByRole('heading', { name: 'Benutzer verwalten' })).toBeInTheDocument())
        userStore.selected_users = [42]

        await fireEvent.click(screen.getByRole('button', { name: 'Anmeldesysteme' }))
        await waitFor(() => expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument())
        expect(userStore.role).toBe('')
        expect(userStore.selected_users).toEqual([])
    })

    it('preserves an open user dialog on browser back and allows navigation after closing it', async () => {
        const { router, store } = await renderPage()
        await router.push('/admin/register_system?panel=users')
        store.action = 'edit_user'

        const navigation = new Promise((resolve) => {
            const removeHook = router.afterEach((_to, _from, failure) => {
                removeHook()
                resolve(failure)
            })
        })
        router.back()
        expect(isNavigationFailure(await navigation, NavigationFailureType.aborted)).toBe(true)
        expect(router.currentRoute.value.query.panel).toBe('users')
        expect(screen.getByText('Benutzerverwaltung')).toBeInTheDocument()
        expect(store.action).toBe('edit_user')

        store.action = ''
        await router.push('/admin/register_system')
        expect(screen.getByText('Anmeldetool-Liste')).toBeInTheDocument()
    })

    it('prevents leaving the page while editing and allows it after closing the dialog', async () => {
        const { router, store } = await renderPage()
        store.action = 'edit_register'
        const failure = await router.push('/admin/settings')
        expect(isNavigationFailure(failure, NavigationFailureType.aborted)).toBe(true)
        expect(router.currentRoute.value.path).toBe('/admin/register_system')

        store.action = ''
        await router.push('/admin/settings')
        expect(router.currentRoute.value.fullPath).toBe('/admin/settings')
    })

    it('keeps navigation disabled while an edit dialog is open', async () => {
        const { store } = await renderPage()
        store.action = 'edit_register'
        await waitFor(() => expect(screen.getByRole('button', { name: 'Benutzer', exact: true })).toBeDisabled())
        expect(screen.getByRole('button', { name: 'Anmeldesysteme' })).toBeDisabled()
        expect(screen.queryByTitle('Anmeldetool-Einstellungen')).not.toBeInTheDocument()
    })

    it('shows the synchronisation panel for available super_admin config without schoolyear or opening status', async () => {
        const { router } = await renderPage('/admin/register_system?panel=synchronisation&filter=open', true, {
            register_synchronisation_available: true,
            roles: ['super_admin'],
            admin_tile_navigation_enabled: true,
        })

        const syncButton = await screen.findByRole('button', { name: 'Synchronisation' })
        expect(syncButton).toHaveAttribute('aria-pressed', 'true')
        expect(syncButton).toHaveAttribute('prepend-icon', 'mdi-sync')
        expect(screen.getByText('Cloudways → lokal')).toBeVisible()
        expect(screen.getByText('Synchronisationspanel')).toBeVisible()
        expect(screen.queryByText('Schuljahrauswahl')).not.toBeInTheDocument()
        expect(document.querySelector('.register-system-nav__status')).toBeNull()

        await fireEvent.click(screen.getByRole('button', { name: 'Anmeldesysteme' }))
        await waitFor(() => expect(router.currentRoute.value.query).toEqual({ filter: 'open' }))

        await fireEvent.click(screen.getByRole('button', { name: 'Synchronisation' }))
        await waitFor(() => expect(router.currentRoute.value.query).toEqual({ filter: 'open', panel: 'synchronisation' }))
    })

    it.each([
        { register_synchronisation_available: false, roles: ['super_admin'] },
        { register_synchronisation_available: true, roles: ['admin', 'register_admin'] },
        { register_synchronisation_available: true },
    ])('hides synchronisation and guards its deep link for config %o', async (configOverrides) => {
        await renderPage('/admin/register_system?panel=synchronisation', true, configOverrides)

        expect(screen.queryByRole('button', { name: 'Synchronisation' })).not.toBeInTheDocument()
        expect(screen.queryByText('Synchronisationspanel')).not.toBeInTheDocument()
        expect(screen.getByText('Anmeldetool-Liste')).toBeVisible()
        expect(screen.getByRole('button', { name: 'Anmeldesysteme' })).toHaveAttribute('aria-pressed', 'true')
    })

    it('shows only synchronisation in sync-only mode even for users deep links and skips normal store refreshes', async () => {
        const { registerStore } = await renderPage('/admin/register_system?panel=users', true, {
            register_synchronisation_available: true,
            roles: ['super_admin'],
            capabilities: { register_system: false },
        })

        expect(await screen.findByText('Synchronisationspanel')).toBeVisible()
        expect(screen.queryByText('Benutzerverwaltung')).not.toBeInTheDocument()
        expect(screen.queryByText('Anmeldetool-Liste')).not.toBeInTheDocument()
        expect(screen.queryByText('Schuljahrauswahl')).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Anmeldesysteme' })).not.toBeInTheDocument()
        expect(screen.queryByRole('button', { name: 'Benutzer' })).not.toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Synchronisation' })).toHaveAttribute('aria-pressed', 'true')
        expect(registerStore.loadActiveRegisters).not.toHaveBeenCalled()

        await fireEvent.click(screen.getByRole('button', { name: 'Sync angewendet' }))
        expect(registerStore.index).not.toHaveBeenCalled()
        expect(registerStore.loadActiveRegisters).not.toHaveBeenCalled()
    })

    it('keeps normal navigation and refreshes unchanged for users with the register_system capability', async () => {
        const { registerStore } = await renderPage('/admin/register_system?panel=users', true, {
            register_synchronisation_available: true,
            roles: ['super_admin'],
            capabilities: { register_system: true },
        })

        expect(await screen.findByText('Benutzerverwaltung')).toBeVisible()
        expect(screen.getByRole('button', { name: 'Anmeldesysteme' })).toBeVisible()
        expect(screen.getByRole('button', { name: 'Synchronisation' })).toBeVisible()

        await fireEvent.click(screen.getByRole('button', { name: 'Synchronisation' }))
        expect(await screen.findByText('Synchronisationspanel')).toBeVisible()
        await fireEvent.click(screen.getByRole('button', { name: 'Sync angewendet' }))
        await waitFor(() => expect(registerStore.index).toHaveBeenCalledOnce())
        expect(registerStore.loadActiveRegisters).toHaveBeenCalled()
    })
})

import { fireEvent, render, screen, waitFor, within } from '@testing-library/vue'
import { createTestingPinia } from '@pinia/testing'
import { describe, expect, it, vi } from 'vitest'
import AdminAppBar from '@/pages/admin/components/AdminAppBar.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolyearStore } from '@/stores/admin/SchoolyearStore'

const vuetifyStubs = {
    'v-app-bar': {
        props: ['color'],
        template: '<header :data-color="color"><slot name="prepend" /><slot name="title" /><slot name="append" /><slot name="extension" /></header>',
    },
    'v-btn': {
        props: ['disabled', 'loading'],
        emits: ['click'],
        template: '<button v-bind="$attrs" :disabled="disabled" :data-loading="loading" @click="$emit(\'click\')"><slot /></button>',
    },
    'v-dialog': {
        props: {
            modelValue: Boolean,
            persistent: Boolean,
        },
        template: '<div v-if="modelValue" v-bind="$attrs" role="dialog" :data-persistent="persistent"><slot /></div>',
    },
    'v-card': { template: '<section><slot /></section>' },
    'v-card-title': { template: '<h2><slot /></h2>' },
    'v-card-text': { template: '<div><slot /></div>' },
    'v-card-actions': { template: '<footer><slot /></footer>' },
    'v-alert': { template: '<div role="alert"><slot /></div>' },
    'v-divider': { template: '<hr />' },
    'v-icon': { template: '<span />' },
    'v-progress-circular': { template: '<span />' },
    'v-spacer': { template: '<span />' },
}

function renderAppBar(overrides = {}) {
    const pinia = createTestingPinia({
        createSpy: vi.fn,
        initialState: {
            AdminSchoolyearStore: {
                schoolyears: [
                    { id: 2, name: 'Schuljahr 2026/27', concerns: '2026/27' },
                    { id: 1, name: 'Schuljahr 2025/26', concerns: '2025/26' },
                    { id: 3, name: 'Schuljahr 2024/25', concerns: '2024/25' },
                ],
            },
        },
    })
    const rendered = render(AdminAppBar, {
        props: {
            modelValue: true,
            isVisible: true,
            title: 'Testschule',
            schoolwideActiveSchoolyear: {
                id: 2,
                name: 'Schuljahr 2026/27',
                concerns: '2026/27',
            },
            selectedSchoolyear: {
                id: 2,
                name: 'Schuljahr 2026/27',
                concerns: '2026/27',
            },
            ...overrides,
        },
        global: {
            plugins: [pinia],
            stubs: vuetifyStubs,
        },
    })

    return {
        ...rendered,
        adminStore: useAdminStore(pinia),
        schoolyearStore: useSchoolyearStore(pinia),
    }
}

describe('AdminAppBar', () => {
    it('uses the V4 palette on the shared header for Home and subpages', async () => {
        const { rerender } = renderAppBar({
            tileNavigation: true,
            tileDashboard: true,
            previewTitle: 'Home',
            previewHome: true,
            tileColorScheme: 'plum',
            shellColor: '#1976d2',
            shellTextColor: '#fff',
        })

        const header = screen.getByRole('banner')
        expect(header).toHaveAttribute('data-admin-color-scheme', 'plum')
        expect(header).not.toHaveAttribute('data-color')

        await rerender({ previewTitle: 'Unterricht', previewHome: false })
        expect(header).toHaveAttribute('data-admin-color-scheme', 'plum')
        expect(screen.getByRole('heading', { name: 'Unterricht' })).toBeVisible()

        await rerender({ previewTitle: '', tileDashboard: false, tileColorScheme: 'petrol' })
        expect(header).toHaveAttribute('data-admin-color-scheme', 'petrol')
        expect(header).not.toHaveAttribute('data-color')

        await rerender({ tileNavigation: false, tileColorScheme: '' })
        expect(header).not.toHaveAttribute('data-admin-color-scheme')
        expect(header).toHaveAttribute('data-color', '#1976d2')
    })

    it('offers the same admin design switch in both header layouts', async () => {
        const { emitted, rerender } = renderAppBar({ canSwitchAdminDesign: true })
        const control = () => screen.getByRole('switch', { name: 'Admin-Ansicht Version 4' })
        expect(control()).toHaveAttribute('aria-checked', 'false')
        await fireEvent.click(control())
        expect(emitted('update:admin-design')).toEqual([[true]])

        await rerender({ tileNavigation: true, tileDashboard: true, previewTitle: 'Home' })
        expect(control()).toHaveAttribute('aria-checked', 'true')
        await fireEvent.click(control())
        expect(emitted('update:admin-design')).toEqual([[true], [false]])

        await rerender({ adminDesignSaving: true })
        expect(control()).toBeDisabled()

        await rerender({ canSwitchAdminDesign: false })
        expect(screen.queryByRole('switch', { name: 'Admin-Ansicht Version 4' })).not.toBeInTheDocument()
    })

    it('shows the installed version in the V4 title bar', async () => {
        const { rerender } = renderAppBar({
            tileNavigation: true,
            tileDashboard: true,
            installedVersion: '7.8.9',
        })
        expect(screen.getByText('v7.8.9')).toBeVisible()

        await rerender({ installedVersion: 'v7.9.0' })
        expect(screen.getByText('v7.9.0')).toBeVisible()

        await rerender({ installedVersion: 'x.x.x' })
        expect(screen.queryByText('vx.x.x')).not.toBeInTheDocument()
    })

    it('uses the resolved admin shell color', () => {
        renderAppBar({ shellColor: '#336699' })

        expect(screen.getByRole('banner')).toHaveAttribute('data-color', '#336699')
    })

    it('shows the teaching preview title and keeps the navigation and year controls in its header', async () => {
        const { emitted, rerender } = renderAppBar({
            tileNavigation: true,
            tileDashboard: true,
            installedVersion: '7.8.9',
            selectedSchoolLogoSrc: '/storage/images/logo.png',
            previewTitle: 'Lehr-Seite',
        })
        const header = within(screen.getByRole('banner'))
        expect(header.getByRole('heading', { name: 'Lehr-Seite', level: 1 })).toBeVisible()
        expect(header.getByText('v7.8.9')).toBeVisible()
        expect(header.getByRole('img', { name: 'Schullogo' })).toBeVisible()
        expect(header.queryByText('Testschule')).not.toBeInTheDocument()

        const navigation = within(header.getByRole('navigation', { name: 'Schulwechsel und Schuljahre' }))
        expect(await navigation.findByRole('button', { name: 'Schulweit aktives Schuljahr 2026/27' })).toBeVisible()
        expect(navigation.getByRole('button', { name: 'Persönliches Ansichtsjahr 2026/27' })).toBeVisible()
        await fireEvent.click(header.getByRole('button', { name: 'Home' }))
        expect(emitted('navigate-home')).toEqual([[]])

        await rerender({ previewTitle: '' })
        expect(header.queryByRole('heading', { name: 'Lehr-Seite' })).not.toBeInTheDocument()
        expect(header.queryByRole('navigation', { name: 'Schulwechsel und Schuljahre' })).not.toBeInTheDocument()
        expect(header.getByText('v7.8.9')).toBeVisible()
    })

    it('always shows the schoolwide and personal schoolyears', () => {
        renderAppBar()

        expect(screen.getByText('Schulweit:', { exact: false })).toBeInTheDocument()
        expect(screen.getByText('Persönlich:', { exact: false })).toBeInTheDocument()
        expect(screen.getAllByText('2026/27')).toHaveLength(2)
        expect(screen.getByRole('button', { name: 'Schulweit aktives Schuljahr 2026/27' })).toBeInTheDocument()
        expect(screen.getByRole('button', { name: 'Persönliches Ansichtsjahr 2026/27' })).toBeInTheDocument()
    })

    it('shows the Home title and optional role in the common bar without a Home action', async () => {
        const { rerender } = renderAppBar({
            tileNavigation: true,
            tileDashboard: true,
            previewTitle: 'Home',
            previewHome: true,
            previewRole: 'Superadmin',
        })
        const header = within(screen.getByRole('banner'))
        expect(header.getByRole('heading', { name: 'Home', level: 1 })).toBeVisible()
        expect(header.getByText('Superadmin')).toBeVisible()
        expect(header.queryByRole('button', { name: 'Home' })).not.toBeInTheDocument()
        const years = within(header.getByRole('navigation', { name: 'Schuljahre' }))
        expect(await years.findByRole('button', { name: 'Schulweit aktives Schuljahr 2026/27' })).toBeVisible()
        expect(years.getByRole('button', { name: 'Persönliches Ansichtsjahr 2026/27' })).toBeVisible()
        await rerender({ previewRole: '' })
        expect(header.queryByText('Superadmin')).not.toBeInTheDocument()
    })

    it('warns when the personal view uses a different schoolyear', () => {
        renderAppBar({
            selectedSchoolyear: {
                id: 1,
                name: 'Schuljahr 2025/26',
                concerns: '2025/26',
            },
        })

        expect(screen.getByText('2026/27')).toBeInTheDocument()
        expect(screen.getByText('Persönlich:', { exact: false })).toBeInTheDocument()
        expect(screen.getByText('2025/26')).toBeInTheDocument()
    })

    it('shows a clear error when no schoolwide schoolyear is configured', () => {
        renderAppBar({ schoolwideActiveSchoolyear: null })

        expect(screen.getByText('Kein schulweites Schuljahr')).toBeInTheDocument()
        expect(screen.getByText('Persönlich:', { exact: false })).toBeInTheDocument()
        expect(screen.getByText('2026/27')).toBeInTheDocument()
    })

    it('keeps the personal schoolyear button visible when no personal schoolyear is configured', () => {
        renderAppBar({ selectedSchoolyear: null })

        expect(screen.getByRole('button', { name: 'Kein persönliches Ansichtsjahr festgelegt' })).toBeInTheDocument()
        expect(screen.getByText('Kein persönliches Schuljahr')).toBeInTheDocument()
    })

    it('opens a persistent dialog and changes the schoolwide schoolyear via a year button', async () => {
        const { adminStore, schoolyearStore } = renderAppBar({ canManageSchoolwideSchoolyear: true })
        vi.mocked(schoolyearStore.index).mockResolvedValue(true)
        vi.mocked(schoolyearStore.setActiveSchoolyearInSchoolTool).mockResolvedValue(true)
        vi.mocked(adminStore.loadConfig).mockResolvedValue({})

        await fireEvent.click(screen.getByRole('button', { name: 'Schulweit aktives Schuljahr 2026/27' }))

        expect(schoolyearStore.index).toHaveBeenCalledOnce()
        expect(screen.getByRole('dialog')).toHaveAttribute('data-persistent', 'true')
        expect(screen.getByText('Schulweites Schuljahr wählen')).toBeInTheDocument()

        await fireEvent.click(screen.getByRole('button', { name: /2025\/26/ }))

        expect(schoolyearStore.setActiveSchoolyearInSchoolTool).toHaveBeenCalledWith(1)
        expect(schoolyearStore.setActiveSchoolyear).not.toHaveBeenCalled()
        expect(adminStore.loadConfig).toHaveBeenCalledOnce()
        await waitFor(() => {
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
        })
    })

    it('changes only the personal view from the personal schoolyear button', async () => {
        const { adminStore, schoolyearStore } = renderAppBar({
            selectedSchoolyear: {
                id: 1,
                name: 'Schuljahr 2025/26',
                concerns: '2025/26',
            },
        })
        vi.mocked(schoolyearStore.index).mockResolvedValue(true)
        vi.mocked(schoolyearStore.setActiveSchoolyear).mockResolvedValue(true)
        vi.mocked(adminStore.loadConfig).mockResolvedValue({})

        await fireEvent.click(screen.getByRole('button', { name: 'Persönliches Ansichtsjahr 2025/26' }))

        expect(screen.getByText('Persönliches Ansichtsjahr wählen')).toBeInTheDocument()
        await fireEvent.click(screen.getByRole('button', { name: /2024\/25/ }))

        expect(schoolyearStore.setActiveSchoolyear).toHaveBeenCalledWith(3)
        expect(schoolyearStore.setActiveSchoolyearInSchoolTool).not.toHaveBeenCalled()
        expect(adminStore.loadConfig).toHaveBeenCalledOnce()
    })

    it('disables the schoolwide button without the administrator role', () => {
        renderAppBar({ canManageSchoolwideSchoolyear: false })

        expect(screen.getByRole('button', { name: 'Schulweit aktives Schuljahr 2026/27' })).toBeDisabled()
    })
})

import { fireEvent, render, screen, within } from '@testing-library/vue'
import { describe, expect, it } from 'vitest'
import AdminTileNavigation from '@/pages/admin/components/AdminTileNavigation.vue'

const logout = { title: 'Abmelden', click: 'logout', is_active: true }
const switchAccount = { title: 'Beispielschule', click: 'switchHopperAccount', target_user_id: 9, is_active: true }
const teaching = { title: 'Unterricht', to: '/admin/teaching?panel=table', is_active: true }
const menu = [
    { title: 'Home', to: '/admin', is_active: true },
    teaching,
    logout,
    { title: 'Profil', to: '/admin/profile', is_active: true },
    { title: 'Hopp', children: [switchAccount], is_active: true },
    { title: 'Dokumentation', href: '/documentation/index.html', is_active: true },
    { title: 'Restaurant', to: '/admin/restaurant', is_active: false, status_title: 'Restaurant: Lizenz abgelaufen' },
    { title: 'Weiteres Modul', to: '/admin/weiteres-modul', is_active: true },
]

describe('AdminTileNavigation', () => {
    it('opens the Unterricht Tools landing page from the teaching section', async () => {
        const teachingTools = { title: 'Unterricht Tools', to: '/admin/teaching-tools', is_active: true }
        const { emitted } = render(AdminTileNavigation, { props: { menu: [...menu, teachingTools] } })
        const teachingSection = within(screen.getByRole('region', { name: 'Unterricht und Lernen' }))

        await fireEvent.click(teachingSection.getByRole('button', { name: 'Unterricht Tools', exact: true }))

        expect(emitted('navigate-menu-route')).toEqual([['/admin/teaching-tools']])
    })

    it('opens the single Lizenzen tile when it is included in the authorized menu', async () => {
        const licences = { title: 'Lizenzen', to: '/admin/lizenzverwaltung', is_active: true }
        const { emitted, rerender } = render(AdminTileNavigation, { props: { menu } })

        expect(screen.queryByRole('button', { name: 'Lizenzen', exact: true })).not.toBeInTheDocument()

        await rerender({ menu: [...menu, licences] })
        const administration = within(screen.getByRole('region', { name: 'Verwaltung und Hilfe' }))
        await fireEvent.click(administration.getByRole('button', { name: 'Lizenzen', exact: true }))

        expect(emitted('navigate-menu-route')).toEqual([['/admin/lizenzverwaltung']])
    })

    it('opens Verwaltung from Verwaltung und Hilfe when authorized', async () => {
        const administrationItem = { title: 'Verwaltung', to: '/admin/verwaltung', is_active: true }
        const { emitted, rerender } = render(AdminTileNavigation, { props: { menu } })
        const administration = within(screen.getByRole('region', { name: 'Verwaltung und Hilfe' }))

        expect(administration.queryByRole('button', { name: 'Verwaltung', exact: true })).not.toBeInTheDocument()

        await rerender({ menu: [...menu, administrationItem] })
        await fireEvent.click(administration.getByRole('button', { name: 'Verwaltung', exact: true }))

        expect(emitted('navigate-menu-route')).toEqual([['/admin/verwaltung']])
    })

    it('applies SEPP tile visibility to the authorized dashboard menu', async () => {
        const sepp = { title: 'SEPP', to: '/admin/students-timetables', is_active: true }
        const { rerender } = render(AdminTileNavigation, { props: { menu: [...menu, sepp] } })
        const schoolOperations = within(screen.getByRole('region', { name: 'Schulbetrieb' }))

        expect(schoolOperations.getByRole('button', { name: 'SEPP' })).toBeVisible()

        await rerender({ menu: [...menu, { ...sepp, visible_in_v4: false }] })
        expect(screen.queryByRole('button', { name: 'SEPP' })).not.toBeInTheDocument()
        expect(schoolOperations.getByRole('button', { name: /Restaurant/ })).toBeVisible()

        await rerender({ menu: [...menu, { ...sepp, visible_in_v4: true }] })
        expect(schoolOperations.getByRole('button', { name: 'SEPP' })).toBeVisible()
    })

    it('shows the signed-in account name and full email address in the profile shortcut', async () => {
        const firstEmail = 'Anna-Maria.Groß+schule@beispiel.test'
        const nextEmail = 'MAX_MUSTER@andere-schule.test'
        const { rerender } = render(AdminTileNavigation, {
            props: { menu, accountEmail: firstEmail },
        })
        const accountActions = within(screen.getByRole('navigation', { name: 'Kontofunktionen' }))

        const profile = accountActions.getByRole('button', { name: /^Profil Anna-Maria Groß/ })
        expect(within(profile).getByText(firstEmail, { exact: true })).toBeVisible()
        expect(screen.getAllByText(firstEmail, { exact: true })).toHaveLength(1)

        await rerender({ accountEmail: nextEmail })
        const updatedProfile = accountActions.getByRole('button', { name: /^Profil Max Muster/ })
        expect(within(updatedProfile).getByText(nextEmail, { exact: true })).toBeVisible()
        expect(screen.queryByText(firstEmail, { exact: true })).not.toBeInTheDocument()
        expect(accountActions.queryByText('Anna-Maria Groß')).not.toBeInTheDocument()

        await rerender({ accountEmail: '' })
        expect(accountActions.getByRole('button', { name: 'Profil', exact: true })).toBeVisible()
        expect(screen.queryByText(nextEmail, { exact: true })).not.toBeInTheDocument()
    })

    it('selects one of five swatches with accessible names and no visible text', async () => {
        const { emitted, rerender } = render(AdminTileNavigation, { props: { menu: [] } })
        const schemes = within(screen.getByRole('group', { name: 'Farbschema' }))

        const names = ['Hell', 'Nachtblau', 'Sand', 'Petrol', 'Pflaume']
        expect(schemes.getAllByRole('button')).toHaveLength(names.length)
        for (const name of names) {
            expect(schemes.getByRole('button', { name, exact: true }).textContent?.trim()).toBe('')
        }
        expect(schemes.getByRole('button', { name: 'Hell' })).toHaveAttribute('aria-pressed', 'true')

        await fireEvent.click(schemes.getByRole('button', { name: 'Pflaume' }))
        expect(emitted('update:color-scheme')).toEqual([['plum']])

        await rerender({ colorScheme: 'plum' })
        expect(schemes.getByRole('button', { name: 'Pflaume' })).toHaveAttribute('aria-pressed', 'true')
        for (const name of names.slice(0, -1)) {
            expect(schemes.getByRole('button', { name, exact: true })).toHaveAttribute('aria-pressed', 'false')
        }
    })

    it('uses the authorized menu, existing endpoints and account actions', async () => {
        const { emitted, rerender } = render(AdminTileNavigation, {
            props: { menu },
            global: {
                stubs: {
                    'v-menu': { template: '<div><slot name="activator" :props="{}" /><slot /></div>' },
                    'v-list-item': { props: ['title'], template: '<button type="button">{{ title }}</button>' },
                },
            },
        })

        const actions = within(screen.getByRole('navigation', { name: 'Kontofunktionen' }))
        expect(actions.queryByRole('button', { name: /Home|Übersicht/ })).not.toBeInTheDocument()
        const administration = within(screen.getByRole('region', { name: 'Verwaltung und Hilfe' }))
        const overview = administration.getByRole('button', { name: /^Übersicht/ })
        expect(overview).toHaveAccessibleName('Übersicht')
        expect(actions.getByRole('button', { name: 'Profil' })).toBeVisible()
        expect(screen.queryByRole('button', { name: 'Hopp' })).not.toBeInTheDocument()
        expect(screen.getByRole('link', { name: /Dokumentation/ })).toHaveAttribute('target', '_blank')
        expect(screen.getByRole('button', { name: /Lizenz abgelaufen/ })).toBeDisabled()
        expect(screen.getByRole('button', { name: 'Weiteres Modul' })).toBeVisible()
        expect(screen.queryByRole('button', { name: 'Speicher' })).not.toBeInTheDocument()
        const teachingSection = within(screen.getByRole('region', { name: 'Unterricht und Lernen' }))
        expect(teachingSection.queryByRole('button', { name: 'Lehr-Seite', exact: true })).not.toBeInTheDocument()
        await rerender({ showTeachingPreview: true })
        const teachingPreview = teachingSection.getByRole('button', { name: 'Lehr-Seite', exact: true })
        expect(teachingPreview).toBeVisible()

        await fireEvent.click(overview)
        await fireEvent.click(teachingPreview)
        await fireEvent.click(screen.getByRole('button', { name: 'Unterricht', exact: true }))
        await fireEvent.click(actions.getByRole('button', { name: 'Abmelden' }))

        expect(emitted('navigate-menu-route')).toEqual([['/admin'], ['/admin?view=lehr-seite'], [teaching.to]])
        expect(emitted('call-item-click')).toEqual([[logout]])
    })

    it('blocks both navigation and external links while the admin shell is locked', () => {
        render(AdminTileNavigation, {
            props: { menu: menu.filter((item) => item.title !== 'Hopp'), disabled: true },
        })

        expect(screen.getByRole('button', { name: /^Unterricht/ })).toBeDisabled()
        expect(screen.getByRole('button', { name: /^Dokumentation/ })).toBeDisabled()
        expect(screen.queryByRole('link', { name: /^Dokumentation/ })).not.toBeInTheDocument()
    })
})

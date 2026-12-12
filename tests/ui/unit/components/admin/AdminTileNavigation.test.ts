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
    it('shows only the formatted account name in the profile shortcut', async () => {
        const { rerender } = render(AdminTileNavigation, {
            props: { menu, accountEmail: 'Anna-Maria.Groß+schule@beispiel.test' },
        })
        const accountActions = within(screen.getByRole('navigation', { name: 'Kontofunktionen' }))

        expect(accountActions.getByRole('button', { name: 'Profil Anna-Maria Groß' })).toBeVisible()
        expect(accountActions.queryByText(/@|\+schule/)).not.toBeInTheDocument()

        await rerender({ accountEmail: 'MAX_MUSTER@andere-schule.test' })
        expect(accountActions.getByRole('button', { name: 'Profil Max Muster' })).toBeVisible()
        expect(accountActions.queryByText('Anna-Maria Groß')).not.toBeInTheDocument()

        await rerender({ accountEmail: '' })
        expect(accountActions.getByRole('button', { name: 'Profil', exact: true })).toBeVisible()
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
        const { emitted } = render(AdminTileNavigation, {
            props: { menu },
            global: {
                stubs: {
                    'v-menu': { template: '<div><slot name="activator" :props="{}" /><slot /></div>' },
                    'v-list-item': { props: ['title'], template: '<button type="button">{{ title }}</button>' },
                },
            },
        })

        const actions = within(screen.getByRole('navigation', { name: 'Kontofunktionen' }))
        expect(screen.getByRole('heading', { name: 'Home', level: 1 })).toBeVisible()
        expect(actions.queryByRole('button', { name: /Home|Übersicht/ })).not.toBeInTheDocument()
        const administration = within(screen.getByRole('region', { name: 'Verwaltung und Hilfe' }))
        const overview = administration.getByRole('button', { name: /^Übersicht/ })
        expect(overview).toBeVisible()
        expect(actions.getByRole('button', { name: 'Profil' })).toBeVisible()
        expect(actions.getByRole('button', { name: 'Hopp' })).toBeVisible()
        expect(screen.getByRole('link', { name: /Dokumentation/ })).toHaveAttribute('target', '_blank')
        expect(screen.getByRole('button', { name: /Lizenz abgelaufen/ })).toBeDisabled()
        expect(screen.getByRole('button', { name: 'Weiteres Modul' })).toBeVisible()
        expect(screen.queryByRole('button', { name: 'Speicher' })).not.toBeInTheDocument()

        await fireEvent.click(overview)
        await fireEvent.click(screen.getByRole('button', { name: /^Unterricht/ }))
        await fireEvent.click(actions.getByRole('button', { name: 'Abmelden' }))
        await fireEvent.click(actions.getByRole('button', { name: 'Beispielschule' }))

        expect(emitted('navigate-menu-route')).toEqual([['/admin'], [teaching.to]])
        expect(emitted('call-item-click')).toEqual([[logout], [switchAccount]])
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

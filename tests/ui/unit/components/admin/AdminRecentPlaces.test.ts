import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { clearAdminRecentTargets, saveAdminRecentTargets } from '@/helpers/adminRecentPlacesStorage'
import AdminRecentPlaces from '@/pages/admin/components/AdminRecentPlaces.vue'
import { routes } from '../../../../../resources/routes/admin'

async function mountRecentPlaces(start: string, storageScope: string | null = null) {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: routes.map(route => route.redirect ? route : { ...route, component: { template: '<div />' } }),
    })
    await router.push(start)

    const wrapper = mount(AdminRecentPlaces, {
        props: {
            storageScope,
            menu: [
                { title: 'Einstellungen', to: '/admin/settings' },
                { title: 'Materialien', to: '/admin/materials-v2', active_paths: ['/admin/materials-v2'] },
            ],
            onNavigate: (target: string) => router.push(target),
        },
        global: { plugins: [router] },
    })
    const visit = async (target: string) => {
        await router.push(target)
        await flushPromises()
    }

    return { router, wrapper, visit }
}

describe('Recently visited admin places', () => {
    afterEach(clearAdminRecentTargets)

    it('shows up to three named ways with the latest at the end and can reopen an earlier way', async () => {
        const { router, wrapper, visit } = await mountRecentPlaces('/admin')
        expect(wrapper.find('nav').exists()).toBe(false)

        await visit('/admin/profile')
        await visit('/admin/restaurant/foods')
        await visit('/admin/restaurant/menus')
        await visit('/admin/materials-v2')

        const links = wrapper.get('nav[aria-label="Zuletzt besucht"]').findAll('a')
        expect(links.map(link => link.text())).toEqual(['Restaurant · Speisen', 'Restaurant · Menüs', 'Materialien'])
        expect(links[0].attributes('href')).toBe('/admin/restaurant/foods')

        await links[0].trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe('/admin/restaurant/foods')
        expect(wrapper.findAll('a').map(link => link.text())).toEqual(['Restaurant · Menüs', 'Materialien', 'Restaurant · Speisen'])
        wrapper.unmount()
    })

    it('omits Home from stored and new visits while keeping other shortcuts visible on Home', async () => {
        saveAdminRecentTargets('account-school', ['/admin/settings', '/admin', '/admin/profile'])
        const { wrapper, visit } = await mountRecentPlaces('/admin?view=overview', 'account-school')

        await visit('/admin')

        expect(wrapper.findAll('nav a').map(link => link.text())).toEqual(['Profil', 'Einstellungen', 'Übersicht'])
        expect(wrapper.find('nav a[aria-current="page"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('keeps the most recent destination for a place without adding duplicate entries for filters', async () => {
        const { wrapper, visit } = await mountRecentPlaces('/admin/settings?search=first')

        await visit('/admin/settings?search=second')
        await visit('/admin/profile')

        expect(wrapper.findAll('a').map(link => [link.text(), link.attributes('href')])).toEqual([
            ['Einstellungen', '/admin/settings?search=second'],
            ['Profil', '/admin/profile'],
        ])
        wrapper.unmount()
    })

    it('updates rather than duplicating the current way when its menu label changes', async () => {
        const { wrapper, visit } = await mountRecentPlaces('/admin')
        await visit('/admin/settings')

        await wrapper.setProps({ menu: [{ title: 'Verwaltung', to: '/admin/settings' }] })

        expect(wrapper.findAll('a').map(link => link.text())).toEqual(['Verwaltung'])
        expect(wrapper.get('a[aria-current="page"]').text()).toBe('Verwaltung')
        wrapper.unmount()
    })

    it('shows only the resolved timetable destination after SEPP opens its default section', async () => {
        const { wrapper, visit } = await mountRecentPlaces('/admin')

        await visit('/admin/students-timetables')
        await visit('/admin/students-timetables/timetable/v3')
        await visit('/admin/profile')

        expect(wrapper.findAll('a').map(link => [link.text(), link.attributes('href')])).toEqual([
            ['SEPP · Stundenplan', '/admin/students-timetables/timetable/v3'],
            ['Profil', '/admin/profile'],
        ])
        wrapper.unmount()
    })

    it('updates a way in place while drilling down and keeps the deepest destination after going back up', async () => {
        const { wrapper, visit } = await mountRecentPlaces('/admin')
        const lastLink = () => wrapper.findAll('nav a').at(-1)
        const teachingTools = '/admin/teaching-tools'
        const buildNetwork = `${teachingTools}/tests/networks/build-network`
        const roomPlan = `${buildNetwork}/room-plan/1`

        await visit('/admin/profile')
        await visit(teachingTools)
        expect(lastLink()?.text()).toBe('Unterricht Tools')
        await visit(`${teachingTools}/tests`)
        expect(lastLink()?.text()).toBe('Tests')
        await visit(`${teachingTools}/tests/networks/tasks`)
        expect(lastLink()?.text()).toBe('Netzwerke · Aufgabenbereiche')
        await visit(buildNetwork)
        expect(lastLink()?.text()).toBe('Netzwerk bauen')
        await visit(roomPlan)
        expect(lastLink()?.text()).toBe('Netzwerk · Raumplan 1')
        await visit(buildNetwork)

        expect(wrapper.findAll('nav a').map(link => link.attributes('href'))).toEqual([
            '/admin/profile', roomPlan,
        ])
        expect(lastLink()?.attributes('aria-current')).toBeUndefined()
        wrapper.unmount()
    })

    it('keeps network tests and a room plan as separate ways even though they share a URL prefix', async () => {
        const { wrapper, visit } = await mountRecentPlaces('/admin/teaching-tools/tests/networks/tasks')

        await visit('/admin/teaching-tools/tests/networks/build-network/room-plan/1')
        await visit('/admin/teaching-tools/tests/networks')

        expect(wrapper.findAll('nav a').map(link => link.text())).toEqual([
            'Netzwerk · Raumplan 1', 'Netzwerke · Testübersicht',
        ])
        wrapper.unmount()
    })

    it('restores a named licence panel as the deepest place but does not persist extra query filters', async () => {
        const firstDocument = await mountRecentPlaces('/admin/lizenzverwaltung', 'account-school')
        await firstDocument.visit('/admin/lizenzverwaltung?panel=roles&search=not-for-storage')
        await firstDocument.visit('/admin/lizenzverwaltung')
        firstDocument.wrapper.unmount()

        const { wrapper } = await mountRecentPlaces('/admin/profile', 'account-school')
        const licenceLink = wrapper.get('nav a[href="/admin/lizenzverwaltung?panel=roles"]')

        expect(licenceLink.text()).toBe('Lizenzverwaltung · Rollen')
        expect(wrapper.findAll('nav a')).toHaveLength(2)
        wrapper.unmount()
    })

    it('remembers the licence page after a new document without storing filters or fragments', async () => {
        const firstDocument = await mountRecentPlaces('/admin/lizenzverwaltung?search=not-for-storage#details', 'account-school')
        firstDocument.wrapper.unmount()

        const { wrapper, router } = await mountRecentPlaces('/admin/profile', 'account-school')
        const link = wrapper.get('nav[aria-label="Zuletzt besucht"] a')

        expect(link.text()).toBe('Lizenzverwaltung')
        expect(link.attributes('href')).toBe('/admin/lizenzverwaltung')
        await link.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.fullPath).toBe('/admin/lizenzverwaltung')
        wrapper.unmount()
    })

    it('does not restore the previous account or school’s places', async () => {
        const firstDocument = await mountRecentPlaces('/admin/lizenzverwaltung', 'account-school')
        firstDocument.wrapper.unmount()

        const { wrapper } = await mountRecentPlaces('/admin/profile', 'different-context')

        expect(wrapper.findAll('nav a').map(link => link.text())).toEqual(['Profil'])
        wrapper.unmount()
    })

    it('updates the links when the browser restores an earlier document from its page cache', async () => {
        const earlier = await mountRecentPlaces('/admin/profile', 'account-school')
        const latest = await mountRecentPlaces('/admin/lizenzverwaltung', 'account-school')
        latest.wrapper.unmount()

        window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }))
        await flushPromises()

        expect(earlier.wrapper.findAll('nav a').map(link => link.text())).toEqual(['Lizenzverwaltung', 'Profil'])
        earlier.wrapper.unmount()
    })

    it('ignores public and aborted navigation and disables shortcuts while navigation is locked', async () => {
        const { router, wrapper, visit } = await mountRecentPlaces('/admin')
        router.beforeEach(to => to.path !== '/admin/groups')
        await visit('/admin/groups')
        await visit('/admin/unknown_password')
        expect(wrapper.find('nav').exists()).toBe(false)

        await visit('/admin/settings')
        await visit('/admin/profile')
        await wrapper.setProps({ disabled: true })

        expect(wrapper.find('a[href]').exists()).toBe(false)
        const disabledLinks = wrapper.findAll('a[aria-disabled="true"]')
        expect(disabledLinks.map(link => link.text())).toEqual(['Einstellungen', 'Profil'])
        await disabledLinks[0].trigger('click')
        expect(router.currentRoute.value.path).toBe('/admin/profile')
        wrapper.unmount()
    })
})

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { afterEach, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import TeachingExplanationAccess from '@/pages/admin/teachingTools/TeachingExplanationAccess.vue'
import { teachingExplanationComponent, teachingExplanations } from '@/helpers/teachingExplanations'
import { routes } from '../../../../../../resources/routes/admin.js'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

const catalog = [
    { key: 'binary-to-decimal', title: 'Dual auf Dezimal', category: 'Zahlensysteme' },
    { key: 'decimal-to-binary', title: 'Dezimal auf Dual', category: 'Zahlensysteme' },
    { key: 'database-fundamentals', title: 'Datenbank-Labor', category: 'Datenbanken' },
    { key: 'database-workshop', title: 'SQL-Werkstatt', category: 'Datenbanken' },
    { key: 'raspberry-pi', title: 'Raspberry Pi', category: 'Raspberry Pi' },
]

const slot = { template: '<div><slot /></div>' }
const link = 'http://localhost/explanations/guest#synthetic'

function setup(props: { category?: string; explanation?: string } = {}, initialLinks: { id: number; keys: string[]; expires_at: string }[] = []) {
    const axios = {
        get: vi.fn(async (url: string) => {
            if (url.endsWith('guest-links')) return { data: { links: initialLinks } }
            if (url.endsWith('dates')) return { data: { dates: [{ id: 11, date: '2026-12-21', hours: [1] }] } }
            return { data: { catalog, courses: [{ id: 3, title: 'Informatik' }], guest_links_available: true } }
        }),
        post: vi.fn(async (_url: string, payload: { keys: string[] }) => ({ data: { url: link, id: 9, keys: payload.keys,
            expires_at: '2026-12-23T12:00:00Z' } })),
        delete: vi.fn(async () => ({ data: { revoked: true } })),
    }
    vi.stubGlobal('axios', axios)
    const clipboard = { writeText: vi.fn(async () => {}) }
    vi.stubGlobal('navigator', { clipboard })
    const wrapper = mount(TeachingExplanationAccess, {
        props,
        global: { stubs: {
            'v-btn': { template: '<button><slot /></button>' },
            'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" role="dialog"><slot /></div>' },
            'v-card': slot, 'v-card-title': slot, 'v-card-text': slot, 'v-card-actions': slot, 'v-spacer': true,
        } },
    })
    const button = (label: string) => wrapper.findAll('button').find(item => item.text() === label)!
    const checkbox = (key: string) => wrapper.get<HTMLInputElement>(`input[value="${key}"]`)
    return { axios, wrapper, button, checkbox, clipboard }
}

it('provides a whole category on the selected course date', async () => {
    const { axios, wrapper, button, checkbox } = setup({ category: 'Zahlensysteme' })
    await button('Freigaben').trigger('click')
    await flushPromises()
    expect(checkbox('binary-to-decimal').element.checked).toBe(true)
    expect(checkbox('decimal-to-binary').element.checked).toBe(true)
    expect(wrapper.find('input[value="database-workshop"]').exists()).toBe(false)
    await wrapper.findAll('select')[0].setValue('3')
    await flushPromises()
    await wrapper.findAll('select')[1].setValue('11')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/courses/3/assignments',
        { date_id: 11, keys: ['binary-to-decimal', 'decimal-to-binary'] })
    expect(wrapper.get('[role="status"]').text()).toContain('am gewählten Kurstermin verfügbar')
})

it('creates, copies and revokes a guest link for the current explanation', async () => {
    const { axios, wrapper, button, checkbox, clipboard } = setup({ category: 'Zahlensysteme', explanation: 'decimal-to-binary' })
    await button('Freigaben').trigger('click')
    await flushPromises()
    expect(checkbox('decimal-to-binary').element.checked).toBe(true)
    expect(wrapper.findAll('legend').map(item => item.text())).toEqual(['Zahlensysteme'])
    expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1)
    await button('Gastlink erstellen').trigger('click')
    expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(1)
    await wrapper.get('input[type="number"]').setValue('24')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/guest-links',
        { keys: ['decimal-to-binary'], valid_hours: 24 })
    await button('Link kopieren').trigger('click')
    expect(clipboard.writeText).toHaveBeenCalledWith(link)
    await button('Widerrufen').trigger('click')
    await flushPromises()
    expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/guest-links/9')
    expect(wrapper.find('input[type="url"]').exists()).toBe(false)
})

it('keeps content and existing guest links scoped to the current category', async () => {
    const expires_at = '2026-12-23T12:00:00Z'
    const { axios, button, wrapper } = setup({ category: 'Datenbanken' }, [
        { id: 1, keys: ['database-workshop', 'binary-to-decimal'], expires_at },
        { id: 2, keys: ['decimal-to-binary'], expires_at },
    ])
    await button('Freigaben').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('legend').map(item => item.text())).toEqual(['Datenbanken'])
    await button('Gastlink erstellen').trigger('click')
    expect(wrapper.findAll('legend').map(item => item.text())).toEqual(['Datenbanken'])
    const rows = wrapper.findAll('.access-links li')
    expect(rows).toHaveLength(1)
    expect(rows[0].text()).toContain('SQL-Werkstatt', 'Der Widerruf gilt auch für weitere Inhalte dieses Links.')
    expect(rows[0].text()).not.toContain('Dual auf Dezimal')
    await rows[0].get('button').trigger('click')
    await flushPromises()
    expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/guest-links/1')
})

it('can resolve a component for each server-approved explanation', () => {
    const keys = [...teachingExplanations.map(item => item.key), 'database-fundamentals', 'database-workshop']
    for (const key of keys) expect(teachingExplanationComponent(key)).toBeTruthy()
    expect(teachingExplanationComponent('invalid')).toBeNull()
})

it.each([false, true])('opens the same access dialog from the normal explanation route (V4: %s)', async (v4) => {
    const router = createRouter({ history: createMemoryHistory(), routes: routes.filter(route => route.path.startsWith('/admin/teaching-tools')) })
    await router.push('/admin/teaching-tools/explanations/number-systems')
    await router.isReady()
    const get = vi.fn(async (url: string) => url.endsWith('guest-links')
        ? { data: { links: [] } } : { data: { catalog, courses: [], guest_links_available: true } })
    vi.stubGlobal('axios', { get })
    const wrapper = mount(RouterView, {
        global: {
            plugins: [router, createTestingPinia({ createSpy: vi.fn, initialState: {
                AdminAdminStore: { config: {
                    roles: ['teacher'], user: { id: 7, school_id: 1 }, admin_tile_navigation_enabled: v4,
                } },
            } })],
            stubs: { AdminPageHeader: true, 'v-btn': { template: '<button><slot /></button>' }, 'v-card': slot,
                'v-sheet': slot, 'v-container': slot, 'v-overlay': true,
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue" role="dialog"><slot /></div>' } },
        },
    })
    await flushPromises()
    expect(wrapper.find('.teaching-page--v4').exists()).toBe(v4)
    await wrapper.findAll('button').find(button => button.text() === 'Freigaben')!.trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="dialog"]').text()).toContain('Für Unterricht bereitstellen')
    expect(wrapper.get('[role="dialog"]').text()).toContain('Gastlink erstellen')
    expect(wrapper.get<HTMLInputElement>('input[value="decimal-to-binary"]').element.checked).toBe(true)
    expect(wrapper.find('input[value="database-workshop"]').exists()).toBe(false)

    await router.push('/admin/teaching-tools/explanations/databases')
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    await wrapper.findAll('button').find(button => button.text() === 'Freigaben')!.trigger('click')
    await flushPromises()
    expect(wrapper.findAll('legend').map(item => item.text())).toEqual(['Datenbanken'])
    expect(wrapper.get<HTMLInputElement>('input[value="database-workshop"]').element.checked).toBe(true)

    await router.push('/admin/teaching-tools/explanations/raspberry-pi')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'Freigaben')!.trigger('click')
    await flushPromises()
    expect(wrapper.findAll('legend').map(item => item.text())).toEqual(['Raspberry Pi'])
    expect(wrapper.get<HTMLInputElement>('input[value="raspberry-pi"]').element.checked).toBe(true)

    await router.push('/admin/teaching-tools/explanations')
    await flushPromises()
    expect(wrapper.findAll('button').some(button => button.text() === 'Freigaben')).toBe(false)
})

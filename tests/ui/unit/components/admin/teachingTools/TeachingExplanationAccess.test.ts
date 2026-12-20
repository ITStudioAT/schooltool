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
]

const slot = { template: '<div><slot /></div>' }
const link = 'http://localhost/explanations/guest#synthetic'

function setup(props: { category?: string; explanation?: string } = {}) {
    const axios = {
        get: vi.fn(async (url: string) => {
            if (url.endsWith('guest-links')) return { data: { links: [] } }
            if (url.endsWith('dates')) return { data: { dates: [{ id: 11, date: '2026-12-21', hours: [1] }] } }
            return { data: { catalog, courses: [{ id: 3, title: 'Informatik' }], guest_links_available: true } }
        }),
        post: vi.fn(async () => ({ data: { url: link, id: 9, keys: ['decimal-to-binary', 'database-workshop'],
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
    expect(checkbox('database-workshop').element.checked).toBe(false)
    await wrapper.findAll('select')[0].setValue('3')
    await flushPromises()
    await wrapper.findAll('select')[1].setValue('11')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/courses/3/assignments',
        { date_id: 11, keys: ['binary-to-decimal', 'decimal-to-binary'] })
    expect(wrapper.get('[role="status"]').text()).toContain('am gewählten Kurstermin verfügbar')
})

it('creates, copies and revokes a link for specific explanations', async () => {
    const { axios, wrapper, button, checkbox, clipboard } = setup({ explanation: 'decimal-to-binary' })
    await button('Freigaben').trigger('click')
    await flushPromises()
    expect(checkbox('decimal-to-binary').element.checked).toBe(true)
    expect(checkbox('binary-to-decimal').element.checked).toBe(false)
    await checkbox('database-workshop').setValue(true)
    await button('Gastlink erstellen').trigger('click')
    await wrapper.get('input[type="number"]').setValue('24')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/guest-links',
        { keys: ['decimal-to-binary', 'database-workshop'], valid_hours: 24 })
    await button('Link kopieren').trigger('click')
    expect(clipboard.writeText).toHaveBeenCalledWith(link)
    await button('Widerrufen').trigger('click')
    await flushPromises()
    expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching-explanation-access/guest-links/9')
    expect(wrapper.find('input[type="url"]').exists()).toBe(false)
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
})

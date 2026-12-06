import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, expect, it, vi } from 'vitest'
import OvhStorageExplorer from '@/pages/admin/storage/OvhStorageExplorer.vue'
import Storage from '@/pages/admin/storage/Storage.vue'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

afterEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.useRealTimers()
})

it('places the read-only explorer before the existing OVH Cloud Tests navigation', () => {
    const wrapper = mount(Storage, {
        props: { section: 'ovh-explorer' },
        global: { stubs: { 'v-container': { template: '<div><slot /></div>' }, 'v-btn-toggle': { template: '<div><slot /></div>' }, OvhStorageExplorer: true, OvhStorageTest: true } },
    })
    try {
        const nav = wrapper.get('nav')
        expect(nav.findAll('.settings-section-subnav__copy > span:first-child').map(label => label.text())).toEqual(['OVH Explorer', 'OVH Cloud'])
        expect(nav.get('.settings-section-subnav__meta').text()).toBe('Tests')
        expect(wrapper.findComponent(OvhStorageExplorer).exists()).toBe(true)
    } finally {
        wrapper.unmount()
    }
})

it('renders cached folders and files immediately, navigates empty folders and falls back when a folder disappears', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: 1796566220,
        folders: ['Unterricht', 'Unterricht/Übungen', 'Unterricht/Leer'],
        files: [{ path: 'Unterricht/Übungen/Änderung.pdf', bytes: 2048, modified_at: 1796566220 }],
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: true, failed_at: null } })
        .mockResolvedValueOnce({ data: { snapshot: { ...snapshot, folders: ['Unterricht', 'Unterricht/Leer'], files: [] }, refreshing: false } })
    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Wird aktualisiert')
        const select = (name: string) => wrapper.get('nav[aria-label="Ordner"]').findAll('button')
            .find(button => button.text() === name)!.trigger('click')
        await select('Unterricht')
        await select('Leer')
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
        await select('Übungen')
        expect(wrapper.text()).toContain('Änderung.pdf')
        expect(wrapper.text()).toContain('2 KiB')
        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Unterricht')
        expect(wrapper.text()).not.toContain('Änderung.pdf')
    } finally {
        wrapper.unmount()
    }
})

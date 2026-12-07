import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import OvhStorageExplorer from '@/pages/admin/storage/OvhStorageExplorer.vue'
import OvhStorageTest from '@/pages/admin/storage/OvhStorageTest.vue'
import * as statistics from '@/pages/admin/storage/ovhExplorerStatistics'
import { routes } from '../../../../../../resources/routes/admin.js'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

const capturedAt = 1796566220
const totals = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('dl dd').map(value => value.text())
const row = (wrapper: ReturnType<typeof mount>, name: string) => {
    const match = wrapper.findAll('tbody tr').find(entry => entry.get('td').text() === name)
    return match?.findAll('td').map(cell => cell.text())
}
const selectFolder = (wrapper: ReturnType<typeof mount>, name: string) => wrapper.get('nav[aria-label="Ordner"]')
    .findAll('button').find(button => button.text() === name)!.trigger('click')

afterEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.restoreAllMocks()
    vi.useRealTimers()
})

async function openStorage(path: string) {
    const router = createRouter({ history: createMemoryHistory(), routes })
    await router.push(path)

    const wrapper = mount(RouterView, {
        global: {
            plugins: [router],
            stubs: {
                'v-container': { template: '<div><slot /></div>' },
                'v-btn-toggle': { template: '<div><slot /></div>' },
                'v-btn': { props: ['to'], template: '<router-link :to="to"><slot /></router-link>' },
                OvhStorageExplorer: true,
                OvhStorageTest: true,
            },
        },
    })

    return { router, wrapper }
}

it('opens and selects the first storage view from the admin menu and allows switching to Tests', async () => {
    const { router, wrapper } = await openStorage('/admin/speicher')
    try {
        expect(router.currentRoute.value.path).toBe('/admin/speicher/ovh-explorer')
        const nav = wrapper.get('nav')
        const [explorer, tests] = nav.findAll('a')
        expect(explorer.text()).toBe('OVH Explorer')
        expect(explorer.attributes('aria-current')).toBe('page')
        expect(wrapper.findComponent(OvhStorageExplorer).exists()).toBe(true)

        expect(tests.text()).toContain('OVH Cloud')
        expect(tests.text()).toContain('Tests')
        await tests.trigger('click')
        await flushPromises()

        expect(router.currentRoute.value.path).toBe('/admin/speicher/ovh-cloud')
        expect(tests.attributes('aria-current')).toBe('page')
        expect(wrapper.findComponent(OvhStorageTest).exists()).toBe(true)
    } finally {
        wrapper.unmount()
    }
})

it.each([
    ['/admin/speicher/ovh-explorer', OvhStorageExplorer],
    ['/admin/speicher/ovh-cloud', OvhStorageTest],
])('opens the requested view directly at %s', async (path, view) => {
    const { router, wrapper } = await openStorage(path)
    try {
        expect(router.currentRoute.value.path).toBe(path)
        expect(wrapper.get('nav a[aria-current="page"]').attributes('href')).toBe(path)
        expect(wrapper.findComponent(view).exists()).toBe(true)
    } finally {
        wrapper.unmount()
    }
})

it('keeps totals unknown until an empty production snapshot arrives', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot: null, refreshing: true, failed_at: null } })
        .mockResolvedValueOnce({ data: { snapshot: { captured_at: capturedAt, folders: [], files: [] }, refreshing: false } })
    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        expect(wrapper.findAll('dl dt').map(value => value.text())).toEqual(['Ordner', 'Dateien', 'Belegter Speicher'])
        expect(totals(wrapper)).toEqual(['–', '–', '–'])
        expect(wrapper.get('[role="status"]').text()).toContain('OVH-Bestand wird geladen')
        expect(wrapper.find('time').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Dieser Ordner ist leer')
        expect(axios.get).toHaveBeenCalledExactlyOnceWith('/api/admin/speicher/ovh-explorer', expect.any(Object))

        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
        await vi.advanceTimersByTimeAsync(1)
        expect(totals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
    } finally {
        wrapper.unmount()
    }
})

it('uses one cached snapshot for nested folder sizes, bucket totals and capture time through a refresh', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        folders: ['Unterricht', 'Unterricht/Übungen', 'Unterricht/Übungen/Mathe', 'Unterricht/Leer', 'Unterricht-Archiv'],
        files: [
            { path: 'Info.pdf', bytes: 4096, modified_at: capturedAt },
            { path: 'Unterricht/Übersicht.pdf', bytes: 1024, modified_at: capturedAt },
            { path: 'Unterricht/Übungen/Mathe/Änderung.pdf', bytes: 2048, modified_at: capturedAt },
            { path: 'Unterricht-Archiv/Alt.pdf', bytes: 512, modified_at: null },
        ],
    }
    const updatedSnapshot = {
        captured_at: capturedAt + 60,
        folders: ['Unterricht', 'Unterricht/Leer', 'Unterricht-Archiv'],
        files: snapshot.files.filter(file => !file.path.includes('/Mathe/')),
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: true, failed_at: null } })
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false, failed_at: capturedAt + 30 } })
        .mockResolvedValueOnce({ data: { snapshot: updatedSnapshot, refreshing: false, failed_at: null } })
    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Kennzahlen werden berechnet')
        expect(totals(wrapper)).toEqual(['–', '–', '–'])
        expect(row(wrapper, 'Info.pdf')?.slice(0, 2)).toEqual(['Info.pdf', '4 KiB'])
        await selectFolder(wrapper, 'Unterricht')
        expect(row(wrapper, 'Übungen')).toEqual(['Übungen', '–', '–'])

        await vi.advanceTimersByTimeAsync(1)
        expect(totals(wrapper)).toEqual(['5', '4', '7,5 KiB'])
        await selectFolder(wrapper, 'Hauptordner')
        expect(row(wrapper, 'Unterricht')).toEqual(['Unterricht', '3 KiB', '–'])
        expect(row(wrapper, 'Unterricht-Archiv')).toEqual(['Unterricht-Archiv', '512 Byte', '–'])
        await selectFolder(wrapper, 'Unterricht')
        expect(row(wrapper, 'Übungen')).toEqual(['Übungen', '2 KiB', '–'])
        expect(row(wrapper, 'Leer')).toEqual(['Leer', '0 Byte', '–'])
        await selectFolder(wrapper, 'Leer')
        expect(wrapper.text()).toContain('Dieser Ordner ist leer')
        await selectFolder(wrapper, 'Übungen')
        expect(row(wrapper, 'Mathe')).toEqual(['Mathe', '2 KiB', '–'])
        await selectFolder(wrapper, 'Mathe')
        expect(row(wrapper, 'Änderung.pdf')?.slice(0, 2)).toEqual(['Änderung.pdf', '2 KiB'])
        expect(wrapper.get('tbody time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())

        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.get('[role="status"]').text()).toContain('Aktualisierung fehlgeschlagen')
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())
        expect(totals(wrapper)).toEqual(['5', '4', '7,5 KiB'])

        await vi.advanceTimersByTimeAsync(30001)
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Unterricht')
        expect(wrapper.text()).not.toContain('Änderung.pdf')
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date((capturedAt + 60) * 1000).toISOString())
        expect(totals(wrapper)).toEqual(['3', '3', '5,5 KiB'])
        await selectFolder(wrapper, 'Hauptordner')
        expect(row(wrapper, 'Unterricht')).toEqual(['Unterricht', '1 KiB', '–'])
    } finally {
        wrapper.unmount()
    }
})

it('keeps the cached tree usable during a slow calculation and recovers from a statistics error', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        folders: ['Kurs'],
        files: [{ path: 'Kurs/Datei.txt', bytes: 42, modified_at: null }],
    }
    let rejectStatistics!: (error: Error) => void
    vi.spyOn(statistics, 'calculateInventoryStatistics').mockImplementationOnce(() => new Promise((_, reject) => {
        rejectStatistics = reject
    }))
    vi.mocked(axios.get).mockResolvedValue({ data: { snapshot, refreshing: false } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(3000)
        await selectFolder(wrapper, 'Kurs')
        expect(row(wrapper, 'Datei.txt')).toEqual(['Datei.txt', '42 Byte', '–'])
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('true')

        rejectStatistics(new Error('statistics fixture'))
        await flushPromises()
        expect(wrapper.text()).toContain('Kennzahlen konnten nicht berechnet werden.')
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('false')
        expect(row(wrapper, 'Datei.txt')).toEqual(['Datei.txt', '42 Byte', '–'])

        await vi.advanceTimersByTimeAsync(27001)
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])
        expect(wrapper.text()).not.toContain('Kennzahlen konnten nicht berechnet werden.')
    } finally {
        wrapper.unmount()
    }
})

it('updates the displayed time without rebuilding the same inventory or resetting the totals', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        revision: 'initial',
        folders: ['Kurs'],
        files: [{ path: 'Kurs/Datei.txt', bytes: 42, modified_at: null }],
    }
    const refreshed = { ...structuredClone(snapshot), captured_at: capturedAt + 30, revision: 'next' }
    const calculate = vi.spyOn(statistics, 'calculateInventoryStatistics')
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1)
        await selectFolder(wrapper, 'Kurs')
        const fileRow = wrapper.get('tbody tr').element
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])

        await vi.advanceTimersByTimeAsync(30000)
        expect(calculate).toHaveBeenCalledTimes(1)
        expect(wrapper.get('[role="status"] time').attributes('datetime')).toBe(new Date((capturedAt + 30) * 1000).toISOString())
        expect(wrapper.get('tbody tr').element).toBe(fileRow)
        expect(totals(wrapper)).toEqual(['1', '1', '42 Byte'])
    } finally {
        wrapper.unmount()
    }
})

it('requests a fresh inventory on click and keeps the selected folder and last successful tree on failure', async () => {
    vi.useFakeTimers()
    const snapshot = {
        captured_at: capturedAt,
        revision: 'initial',
        folders: ['Kurs', 'Kurs/Alt'],
        files: [{ path: 'Kurs/Alt/Datei.txt', bytes: 42, modified_at: null }],
    }
    const refreshed = {
        ...snapshot,
        revision: 'fresh',
        folders: ['Kurs', 'Kurs/Neu'],
        files: [{ path: 'Kurs/Neu/Datei.txt', bytes: 2048, modified_at: null }],
    }
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: { snapshot, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot, refreshing: true } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: true } })
        .mockResolvedValueOnce({ data: { snapshot: refreshed, refreshing: false, failed_at: capturedAt } })

    const wrapper = mount(OvhStorageExplorer)
    try {
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1)
        await selectFolder(wrapper, 'Kurs')
        const refresh = wrapper.findAll('v-btn').find(button => button.text() === 'Aktualisieren')!
        await refresh.trigger('click')
        await refresh.trigger('click')
        await flushPromises()

        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer?refresh=1', expect.any(Object))
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('true')
        expect(row(wrapper, 'Alt')).toEqual(['Alt', '42 Byte', '–'])
        expect(row(wrapper, 'Neu')).toBeUndefined()

        await vi.advanceTimersByTimeAsync(1801)
        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/speicher/ovh-explorer', expect.any(Object))
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Kurs')
        expect(row(wrapper, 'Neu')).toEqual(['Neu', '2 KiB', '–'])
        expect(row(wrapper, 'Alt')).toBeUndefined()
        expect(totals(wrapper)).toEqual(['2', '1', '2 KiB'])

        await refresh.trigger('click')
        await flushPromises()
        await vi.advanceTimersByTimeAsync(1800)
        expect(wrapper.text()).toContain('Aktualisierung fehlgeschlagen')
        expect(wrapper.get('dl').attributes('aria-busy')).toBe('false')
        expect(row(wrapper, 'Neu')).toEqual(['Neu', '2 KiB', '–'])
        expect(wrapper.get('nav[aria-label="Ordnerpfad"]').get('[aria-current]').text()).toBe('Kurs')
    } finally {
        wrapper.unmount()
    }
})

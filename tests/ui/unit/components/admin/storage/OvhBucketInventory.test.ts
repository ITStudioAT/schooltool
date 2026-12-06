import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, expect, it, vi } from 'vitest'
import OvhBucketInventory from '@/pages/admin/storage/OvhBucketInventory.vue'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

const capturedAt = 1796566220
const inventory = (folders: number, files: number, bytes: number, captured = capturedAt) => ({
    status: 'current',
    snapshot: { folders, files, bytes, captured_at: captured },
    attempted_at: captured,
})
const currentTotals = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('dl dd').map(value => value.text())

afterEach(() => {
    vi.mocked(axios.get).mockReset()
    vi.useRealTimers()
})

it('shows actual counts and capture times for all four measurements alongside the current inventory', async () => {
    vi.mocked(axios.get).mockResolvedValue({ data: inventory(0, 0, 0, capturedAt + 90) })
    const wrapper = mount(OvhBucketInventory, {
        props: {
            enabled: true,
            measurements: {
                standard_before: inventory(0, 0, 0),
                standard_before_cleanup: inventory(2, 5, 2048, capturedAt + 20),
                large_before: inventory(0, 0, 0, capturedAt + 40),
                large_before_cleanup: inventory(3, 1, 3 * 1024 ** 3, capturedAt + 60),
            },
        },
    })
    try {
        await flushPromises()
        const rows = wrapper.findAll('tbody tr')
        expect(wrapper.findAll('dl dt').map(value => value.text())).toEqual(['Ordner', 'Dateien', 'Belegter Speicher'])
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(rows.map(row => row.get('th').element.firstChild?.textContent?.trim())).toEqual([
            'Vor dem Standardtest', 'Standardtest · Vor Bereinigung', 'Vor dem Großdateitest', 'Großdateitest · Vor Bereinigung',
        ])
        expect(rows.map(row => row.findAll('td').map(cell => cell.text()))).toEqual([
            ['0', '0', '0 Byte'], ['2', '5', '2 KiB'], ['0', '0', '0 Byte'], ['3', '1', '3 GiB'],
        ])
        expect(rows.map(row => row.get('time').attributes('datetime')))
            .toEqual([0, 20, 40, 60].map(offset => new Date((capturedAt + offset) * 1000).toISOString()))
    } finally {
        wrapper.unmount()
    }
})

it('refreshes at intervals, keeps older totals on failure and shows unavailable measurements', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get).mockResolvedValueOnce({ data: inventory(2, 5, 2048) })
        .mockRejectedValue({ response: { status: 503 } })
    const wrapper = mount(OvhBucketInventory, {
        props: {
            enabled: true,
            measurements: {
                standard_before_cleanup: { status: 'unavailable', snapshot: null, attempted_at: capturedAt },
                large_before: { status: 'not_recorded', snapshot: null },
                large_before_cleanup: { status: 'aborted', snapshot: null },
            },
        },
    })
    try {
        await flushPromises()
        expect(axios.get).toHaveBeenCalledTimes(1)
        const [before, after, legacy, aborted] = wrapper.findAll('tbody tr')
        expect(before.text()).toContain('Noch nicht erfasst')
        expect(after.text()).toContain('Bestand nicht verfügbar')
        expect(after.get('time').attributes('datetime')).toBe(new Date(capturedAt * 1000).toISOString())
        expect(legacy.text()).toContain('Bei diesem früheren Lauf nicht erfasst')
        expect(aborted.text()).toContain('Phase vor der Messung abgebrochen')
        await vi.advanceTimersByTimeAsync(14000)
        expect(axios.get).toHaveBeenCalledTimes(1)
        await vi.advanceTimersByTimeAsync(1000)
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(wrapper.text()).toContain('Älterer Stand')
        expect(currentTotals(wrapper)).toEqual(['2', '5', '2 KiB'])

        vi.mocked(axios.get).mockResolvedValueOnce({ data: inventory(0, 0, 0, capturedAt + 60) })
        await wrapper.setProps({ measurements: { large_before_cleanup: inventory(0, 0, 0, capturedAt + 60) } })
        await flushPromises()
        expect(axios.get).toHaveBeenCalledTimes(3)
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
    } finally {
        wrapper.unmount()
    }
})

it('shows changes to the bucket without a test run or a page reload', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: inventory(0, 0, 0) })
        .mockResolvedValueOnce({ data: inventory(1, 2, 100, capturedAt + 15) })
        .mockResolvedValueOnce({ data: inventory(0, 0, 0, capturedAt + 30) })
    const wrapper = mount(OvhBucketInventory, { props: { enabled: true } })
    try {
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        await vi.advanceTimersByTimeAsync(14999)
        expect(axios.get).toHaveBeenCalledTimes(1)
        await vi.advanceTimersByTimeAsync(1)
        expect(currentTotals(wrapper)).toEqual(['1', '2', '100 Byte'])
        await vi.advanceTimersByTimeAsync(15000)
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(axios.get).toHaveBeenCalledTimes(3)
    } finally {
        wrapper.unmount()
    }
    await vi.advanceTimersByTimeAsync(15000)
    expect(axios.get).toHaveBeenCalledTimes(3)
})

it('refreshes during uploads and at phase transitions without adding multipart progress to the visible object totals', async () => {
    vi.useFakeTimers()
    vi.mocked(axios.get)
        .mockResolvedValueOnce({ data: inventory(0, 0, 0) })
        .mockResolvedValueOnce({ data: inventory(2, 5, 2048) })
        .mockResolvedValueOnce({ data: inventory(3, 10, 4096) })
        .mockResolvedValueOnce({ data: inventory(0, 0, 0) })
        .mockResolvedValueOnce({ data: inventory(1, 1, 3 * 1024 ** 3) })
        .mockResolvedValueOnce({ data: inventory(0, 0, 0) })
    const wrapper = mount(OvhBucketInventory, { props: { enabled: true } })
    try {
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        await wrapper.setProps({ active: { mode: 'standard', status: 'running', steps: { upload: { status: 'running' } } } })
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['2', '5', '2 KiB'])
        await vi.advanceTimersByTimeAsync(7999)
        expect(axios.get).toHaveBeenCalledTimes(2)
        await vi.advanceTimersByTimeAsync(1)
        expect(currentTotals(wrapper)).toEqual(['3', '10', '4 KiB'])

        await wrapper.setProps({
            active: { mode: 'large', status: 'running', steps: { upload: { status: 'running', bytes: 512 * 1024 ** 2 } }, counts: { upload: 8, total: 48 } },
        })
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(wrapper.text()).toContain('512 MiB von OVH bestätigt')
        expect(wrapper.text()).toContain('8 von 48 Teilen')

        await wrapper.setProps({ active: { mode: 'large', status: 'running', steps: { upload: { status: 'success' }, cleanup: { status: 'running' } } } })
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['1', '1', '3 GiB'])
        expect(wrapper.text()).not.toContain('von OVH bestätigt')
        await wrapper.setProps({ active: null, measurements: { large_before_cleanup: inventory(1, 1, 3 * 1024 ** 3, capturedAt + 60) } })
        await flushPromises()
        expect(currentTotals(wrapper)).toEqual(['0', '0', '0 Byte'])
        expect(axios.get).toHaveBeenCalledTimes(6)
    } finally {
        wrapper.unmount()
    }
})

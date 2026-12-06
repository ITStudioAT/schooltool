import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { expect, it, vi } from 'vitest'
import OvhStorageTest from '@/pages/admin/storage/OvhStorageTest.vue'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

it.each([
    [false, 'Der OVH-Testzugang ist noch nicht eingerichtet.', 1],
    [true, 'Der automatische OVH-Dateitest ist hier nicht freigeschaltet.', 2],
])('keeps the test disabled and stops polling when unavailable (configured: %s)', async (configured, message, calls) => {
    vi.useFakeTimers()
    vi.mocked(axios.get).mockReset()
        .mockResolvedValueOnce({ data: { configured } })
        .mockRejectedValue({ response: { status: 404 } })
    const wrapper = mount(OvhStorageTest, {
        global: {
            stubs: { OvhAutomaticStorageTest: true },
        },
    })
    try {
        await flushPromises()
        expect(wrapper.text()).toContain(message)
        expect(wrapper.get('v-btn').attributes('disabled')).toBe('true')
        await vi.advanceTimersByTimeAsync(20000)
        expect(axios.get).toHaveBeenCalledTimes(calls)
    } finally {
        wrapper.unmount()
        vi.useRealTimers()
    }
})

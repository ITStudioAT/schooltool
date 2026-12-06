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

it('shows cleanup before the first upload and the reason a run was blocked', async () => {
    vi.useFakeTimers()
    const active = { mine: true, mode: 'standard', preflight: { status: 'running', message: 'Reste beendeter Testläufe werden entfernt.' } }
    const preflight = { status: 'error', message: 'OVH hat die Entfernung der alten Testobjekte oder Multipart-Teile nicht bestätigt.' }
    vi.mocked(axios.get).mockReset()
        .mockResolvedValueOnce({ data: { configured: true } })
        .mockResolvedValueOnce({ data: { active, suite: { status: 'running' } } })
        .mockResolvedValue({ data: { active: null, suite: { status: 'failed', preflight } } })
    const wrapper = mount(OvhStorageTest, {
        global: { stubs: { OvhAutomaticStorageTest: true, OvhBucketInventory: true } },
    })
    try {
        await flushPromises()
        expect(wrapper.text()).toContain('Vorprüfung läuft')
        expect(wrapper.text()).toContain(active.preflight.message)
        expect(wrapper.get('v-btn').attributes('disabled')).toBe('true')

        await vi.advanceTimersByTimeAsync(2400)
        expect(wrapper.text()).toContain('Testlauf vor dem Upload angehalten.')
        expect(wrapper.get('[role="alert"]').text()).toBe(preflight.message)
        expect(wrapper.get('v-btn').attributes('disabled')).toBe('false')
    } finally {
        wrapper.unmount()
        vi.useRealTimers()
    }
})

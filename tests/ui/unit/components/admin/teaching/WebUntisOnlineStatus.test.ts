import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import WebUntisOnlineStatus from '@/pages/admin/teaching/overview/components/WebUntisOnlineStatus.vue'

vi.mock('axios', () => ({ default: { get: vi.fn() } }))

const operation = '37f54376-1973-4767-bc9f-bcdc54871b20'
const checking = { id: operation, state: 'checking', message: 'Die WebUntis-Anmeldung wird geprüft.', loginReady: false }
enableAutoUnmount(afterEach)
afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    vi.mocked(axios.get).mockReset()
})

describe('WebUntisOnlineStatus', () => {
    it('keeps the existing loading state through the check and opens a separate login window when needed', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
        vi.mocked(axios.get)
            .mockResolvedValueOnce({ data: checking })
            .mockResolvedValueOnce({ data: { ...checking, loginReady: true } })
        const wrapper = mount(WebUntisOnlineStatus, { props: { courseDateId: 321, started: checking } })
        await flushPromises()

        expect(wrapper.emitted('checking')?.at(-1)).toEqual([true])
        expect(wrapper.find('v-btn').exists()).toBe(false)
        await vi.advanceTimersByTimeAsync(1500)
        expect(wrapper.emitted('checking')?.at(-1)).toEqual([false])
        expect(wrapper.find('img').exists()).toBe(false)
        expect(axios.get).toHaveBeenLastCalledWith('/admin/teaching/course-dates/321/webuntis-stoff', { params: { frame: 0 } })

        const link = wrapper.get('v-btn')
        const navigate = vi.fn()
        const popup = { opener: window, location: { replace: navigate } }
        const open = vi.spyOn(window, 'open').mockReturnValue(popup as unknown as Window)
        await link.trigger('click')

        expect(open).toHaveBeenCalledWith('', '_blank', expect.stringContaining('popup'))
        expect(popup.opener).toBeNull()
        expect(new URL(navigate.mock.calls[0][0]).pathname).toBe('/admin/teaching/course-dates/321/webuntis-stoff/login')
        expect(new URL(navigate.mock.calls[0][0]).searchParams.get('operation')).toBe(operation)
    })

    it('requests the browser image in the dedicated window and closes the image when the transfer is queued', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
        vi.mocked(axios.get)
            .mockResolvedValueOnce({ data: { ...checking, loginReady: true, login: { image: 'dGVzdA==', width: 1024, height: 768 } } })
            .mockResolvedValueOnce({ data: { id: operation, state: 'queued', message: 'Die Stoffübertragung ist eingereiht.' } })
        const wrapper = mount(WebUntisOnlineStatus, { props: { courseDateId: 321, operation } })
        await flushPromises()

        expect(axios.get).toHaveBeenCalledWith('/admin/teaching/course-dates/321/webuntis-stoff', { params: { frame: 1 } })
        expect(wrapper.get('img').attributes('alt')).toBe('WebUntis-Anmeldeansicht')
        await vi.advanceTimersByTimeAsync(750)
        expect(wrapper.find('img').exists()).toBe(false)
        expect(wrapper.text()).toContain('Die Stoffübertragung ist eingereiht.')
    })
})

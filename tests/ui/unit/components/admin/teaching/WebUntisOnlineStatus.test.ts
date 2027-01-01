import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { constants, generateKeyPairSync, privateDecrypt, webcrypto } from 'node:crypto'
import { afterEach, describe, expect, it, vi } from 'vitest'
import WebUntisOnlineStatus from '@/pages/admin/teaching/overview/components/WebUntisOnlineStatus.vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const operation = '37f54376-1973-4767-bc9f-bcdc54871b20'
const checking = { id: operation, state: 'checking', message: 'Die WebUntis-Anmeldung wird geprüft.', loginReady: false }
enableAutoUnmount(afterEach)
afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    vi.mocked(axios.get).mockReset()
    vi.mocked(axios.post).mockReset()
    vi.unstubAllGlobals()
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

        expect(axios.get).toHaveBeenCalledWith('/admin/teaching/course-dates/321/webuntis-stoff', { params: { frame: 1, preferForm: 1 } })
        expect(wrapper.get('img').attributes('alt')).toBe('WebUntis-Anmeldeansicht')
        await vi.advanceTimersByTimeAsync(1000)
        expect(wrapper.find('img').exists()).toBe(false)
        expect(wrapper.text()).toContain('Die Stoffübertragung ist eingereiht.')
    })

    it('types into native fields and sends both credentials in one encrypted request on submit', async () => {
        vi.stubGlobal('crypto', webcrypto)
        const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 })
        const key = publicKey.export({ type: 'spki', format: 'der' }).toString('base64')
        vi.mocked(axios.get).mockResolvedValueOnce({ data: { ...checking, loginReady: true, login: { form: true, key } } })
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { ok: true } })
        const wrapper = mount(WebUntisOnlineStatus, { props: { courseDateId: 321, operation } })
        await flushPromises()

        const username = wrapper.get('input[name="webuntis-username"]')
        const password = wrapper.get<HTMLInputElement>('input[type="password"]')
        await username.setValue('Synthetischer Benutzer')
        await password.setValue('x'.repeat(159) + 'Ä🔐')
        expect(wrapper.find('img').exists()).toBe(false)
        expect(axios.post).not.toHaveBeenCalled()

        await wrapper.get('form').trigger('submit')
        await vi.waitFor(() => expect(axios.post).toHaveBeenCalledTimes(1))
        expect(password.element.value).toBe('')

        const [url, request] = vi.mocked(axios.post).mock.calls[0]
        const decrypt = (parts: string[]) => Buffer.concat(parts.map(part => privateDecrypt({
            key: privateKey, padding: constants.RSA_PKCS1_OAEP_PADDING, oaepHash: 'sha256',
        }, Buffer.from(part, 'base64')))).toString()
        expect(url).toBe('/admin/teaching/course-dates/321/webuntis-stoff/input')
        expect(request).toMatchObject({ type: 'credentials', id: operation })
        expect(decrypt(request.encryptedUsername)).toBe('Synthetischer Benutzer')
        expect(decrypt(request.encryptedPassword)).toBe('x'.repeat(159) + 'Ä🔐')
    })
})

import { createPinia, setActivePinia } from 'pinia'
import { afterEach, expect, it, vi } from 'vitest'
import { useRegisterStore } from '@/stores/homepage/RegisterStore'

afterEach(() => vi.unstubAllGlobals())

it.each(['ENTER_USER_DATA', 'OK'])('keeps the typed code only while the profile form is pending (%s)', async (step) => {
    setActivePinia(createPinia())
    const store = useRegisterStore()
    const address = { school_id: 1, register_id: 2, email: 'booking@example.test' }
    const entered = { ...address, step: 'EMAIL_TOKEN', token_2fa: '123456' }
    const response = { ...address, step, ...(step === 'ENTER_USER_DATA' ? { user_id: 3 } : {}) }
    const post = vi.fn().mockResolvedValue({ data: response })
    vi.stubGlobal('axios', { post })

    expect(await store.confirmEmail(entered)).toBe(true)
    expect(post).toHaveBeenCalledExactlyOnceWith('/api/homepage/register/confirm_email', { data: entered })
    expect(store.data).toEqual(step === 'ENTER_USER_DATA' ? { ...response, token_2fa: entered.token_2fa } : response)
})

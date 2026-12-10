import { createTestingPinia } from '@pinia/testing'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import EmailVerification from '@/pages/admin/auth/EmailVerification.vue'
import { useUserStore } from '@/stores/admin/UserStore'

function openVerification(hash: string, query: Record<string, string> = {}) {
    const pinia = createTestingPinia({
        createSpy: vi.fn,
        initialState: { AdminAdminStore: { config: { version: 'test' } } },
    })
    const store = useUserStore(pinia)
    const replace = vi.fn().mockResolvedValue(undefined)
    vi.mocked(store.emailVerification).mockResolvedValue('VERIFICATION_SUCCESS')
    const wrapper = shallowMount(EmailVerification, {
        global: {
            plugins: [pinia],
            stubs: { 'v-container': true, 'v-img': true, 'v-card-subtitle': true },
            mocks: {
                $route: { path: '/admin/email_verification', hash, query },
                $router: { replace },
            },
        },
    })

    return { store, replace, wrapper }
}

it('clears the fragment before submitting the confirmation token', async () => {
    const token = '42.'.padEnd(67, 'a')
    const { store, replace, wrapper } = openVerification('#token=' + token)
    await flushPromises()

    expect(replace).toHaveBeenCalledWith({ path: '/admin/email_verification' })
    expect(store.emailVerification).toHaveBeenCalledExactlyOnceWith(token)
    expect(replace.mock.invocationCallOrder[0]).toBeLessThan(vi.mocked(store.emailVerification).mock.invocationCallOrder[0])
    wrapper.unmount()
})

it('clears old links and only requests new mail after the user enters an address', async () => {
    const { store, replace, wrapper } = openVerification('', { email: 'legacy@example.test', uuid: 'legacy' })
    await flushPromises()

    expect(replace).toHaveBeenCalledWith({ path: '/admin/email_verification' })
    expect(store.emailVerification).not.toHaveBeenCalled()
    expect(store.sendVerificationEmailInitializedFromUser).not.toHaveBeenCalled()
    expect(wrapper.html()).not.toContain('legacy@example.test')
    wrapper.unmount()
})

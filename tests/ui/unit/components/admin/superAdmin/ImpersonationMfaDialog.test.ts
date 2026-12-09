import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createVuetify } from 'vuetify'
import { VOtpInput } from 'vuetify/components'
import { impersonationMfa, postImpersonation } from '@/helpers/impersonationMfa'
import ImpersonationMfaDialog from '@/pages/admin/components/ImpersonationMfaDialog.vue'

function openDialog() {
    return mount(ImpersonationMfaDialog, {
        global: {
            plugins: [createVuetify({ components: { VOtpInput } })],
            stubs: {
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-spacer': true,
                'v-btn': { props: ['href'], template: '<a v-if="href" :href="href"><slot /></a><button v-else><slot /></button>' },
            },
        },
    })
}

function mfaRequired(requiresPassword: boolean) {
    return { response: { status: 428, data: { code: 'impersonation_mfa_required', requires_password: requiresPassword } } }
}

describe('MFA for account takeover', () => {
    beforeEach(() => vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { width: 1024, height: 768 })))
    afterEach(() => {
        impersonationMfa.value?.finish(null)
        vi.unstubAllGlobals()
    })

    it('asks directly for the code and retries the selected takeover', async () => {
        const dialog = openDialog()
        const accepted = { data: { redirect: '/admin' } }
        const send = vi.fn().mockRejectedValueOnce(mfaRequired(false)).mockResolvedValueOnce(accepted)
        const takeover = postImpersonation(send)
        await flushPromises()

        expect(dialog.find('input[autocomplete="current-password"]').exists()).toBe(false)
        const digits = dialog.findAll('input[autocomplete="one-time-code"]')
        expect(digits).toHaveLength(6)
        expect(digits[0].attributes('autofocus')).toBeDefined()
        for (const [index, digit] of [...'02000'].entries()) {
            await digits[index].trigger('focus')
            await digits[index].setValue(digit)
        }
        expect(send).toHaveBeenCalledTimes(1)
        await digits[5].trigger('focus')
        await digits[5].setValue('1')

        expect(await takeover).toBe(accepted)
        await flushPromises()
        expect(send).toHaveBeenNthCalledWith(1, {})
        expect(send).toHaveBeenNthCalledWith(2, { code: '020001' })
        expect(dialog.find('input').exists()).toBe(false)
        dialog.unmount()
    })

    it('offers the normal login for a session without MFA proof and cancels without retrying', async () => {
        const dialog = openDialog()
        const send = vi.fn().mockRejectedValueOnce(mfaRequired(true))
        const takeover = postImpersonation(send)
        await flushPromises()

        expect(dialog.find('input').exists()).toBe(false)
        expect(dialog.get('a').attributes('href')).toBe('/admin/login?logout=1')
        await dialog.get('button[type="button"]').trigger('click')

        expect(await takeover).toBeNull()
        expect(send).toHaveBeenCalledTimes(1)
        expect(dialog.find('a').exists()).toBe(false)
        dialog.unmount()
    })
})

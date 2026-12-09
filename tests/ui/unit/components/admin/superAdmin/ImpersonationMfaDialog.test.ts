import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { impersonationMfa, postImpersonation } from '@/helpers/impersonationMfa'
import ImpersonationMfaDialog from '@/pages/admin/components/ImpersonationMfaDialog.vue'

function openDialog() {
    return mount(ImpersonationMfaDialog, {
        global: {
            stubs: {
                'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                'v-card': { template: '<div><slot /></div>' },
                'v-card-title': { template: '<div><slot /></div>' },
                'v-card-text': { template: '<div><slot /></div>' },
                'v-card-actions': { template: '<div><slot /></div>' },
                'v-spacer': true,
                'v-btn': { template: '<button><slot /></button>' },
                'v-text-field': {
                    props: ['label', 'modelValue'],
                    emits: ['update:modelValue'],
                    template: `<input :aria-label="label" :value="modelValue"
                        @input="$emit('update:modelValue', $event.target.value)" />`,
                },
            },
        },
    })
}

function mfaRequired(requiresPassword: boolean) {
    return { response: { status: 428, data: { code: 'impersonation_mfa_required', requires_password: requiresPassword } } }
}

describe('MFA for account takeover', () => {
    afterEach(() => impersonationMfa.value?.finish(null))

    it('asks directly for the code and retries the selected takeover', async () => {
        const dialog = openDialog()
        const accepted = { data: { redirect: '/admin' } }
        const send = vi.fn().mockRejectedValueOnce(mfaRequired(false)).mockResolvedValueOnce(accepted)
        const takeover = postImpersonation(send)
        await flushPromises()

        expect(dialog.find('input[autocomplete="current-password"]').exists()).toBe(false)
        const code = dialog.get('input[autocomplete="one-time-code"]')
        expect(code.attributes('autofocus')).toBeDefined()
        await code.setValue('200000')
        await dialog.get('form').trigger('submit')

        expect(await takeover).toBe(accepted)
        expect(send).toHaveBeenNthCalledWith(1, {})
        expect(send).toHaveBeenNthCalledWith(2, { code: '200000' })
        expect(dialog.find('form').exists()).toBe(false)
        dialog.unmount()
    })

    it('asks for the password when required and cancels without sending a second request', async () => {
        const dialog = openDialog()
        const send = vi.fn().mockRejectedValueOnce(mfaRequired(true))
        const takeover = postImpersonation(send)
        await flushPromises()

        expect(dialog.find('input[autocomplete="current-password"]').exists()).toBe(true)
        await dialog.get('button[type="button"]').trigger('click')

        expect(await takeover).toBeNull()
        expect(send).toHaveBeenCalledTimes(1)
        expect(dialog.find('form').exists()).toBe(false)
        dialog.unmount()
    })
})

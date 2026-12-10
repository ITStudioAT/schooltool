import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import TwoFactorAuthentication from '@/pages/admin/profile/components/TwoFactorAuthentication.vue'

const confirmProfileSecurity = vi.hoisted(() => vi.fn())
vi.mock('@/stores/admin/UserStore', () => ({ useUserStore: () => ({ confirmProfileSecurity }) }))

const methods = (TwoFactorAuthentication as any).methods

describe('Two-factor profile component', () => {
    it('sends the existing second factor before continuing a sensitive profile change', async () => {
        confirmProfileSecurity.mockReset()
        confirmProfileSecurity.mockResolvedValueOnce({ confirmed: false, factor: 'email' })
            .mockResolvedValueOnce({ confirmed: true })
        const wrapper = mount(ProfileSecurityConfirmation, {
            props: { modelValue: true, purpose: 'email' },
            global: {
                stubs: {
                    'v-dialog': { template: '<div><slot /></div>' },
                    'v-card': { template: '<div><slot /></div>' },
                    'v-card-title': { template: '<div><slot /></div>' },
                    'v-card-text': { template: '<div><slot /></div>' },
                    'v-card-actions': { template: '<div><slot /></div>' },
                    'v-form': { template: '<form><slot /></form>' },
                    'v-text-field': {
                        props: ['modelValue', 'label'],
                        template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                    },
                    'v-btn': { template: '<button><slot /></button>' },
                    'v-spacer': true,
                },
            },
        })

        await wrapper.get('input').setValue('test-password')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(confirmProfileSecurity).toHaveBeenNthCalledWith(1, 'email', 'test-password', null, null, null)
        expect(wrapper.emitted('confirmed')).toBeUndefined()
        expect(wrapper.get('input').attributes('aria-label')).toContain('bisherigen 2FA-E-Mail-Adresse')

        await wrapper.get('input').setValue('123456')
        await wrapper.get('form').trigger('submit')
        await flushPromises()
        expect(confirmProfileSecurity).toHaveBeenNthCalledWith(2, 'email', 'test-password', '123456', null, null)
        expect(wrapper.emitted('confirmed')).toHaveLength(1)
        expect(wrapper.emitted('update:modelValue')).toEqual([[false]])
        expect(wrapper.get('input').element.value).toBe('')
        wrapper.unmount()
    })

    it('keeps sensitive setup data in component memory and provides all required actions', () => {
        const source = readFileSync(
            join(process.cwd(), 'resources/js/pages/admin/profile/components/TwoFactorAuthentication.vue'),
            'utf8',
        )

        expect(source).toContain('Two-factor authentication')
        expect(source).toContain('qrCodeSvg')
        expect(source).toContain('manualKey')
        expect(source).toContain('Wiederherstellungscodes anzeigen')
        expect(source).toContain('Codes neu erzeugen')
        expect(source).toContain('2FA deaktivieren')
        expect(source).toContain('Einrichtung abbrechen')
        expect(source).not.toContain('localStorage')
        expect(source).not.toContain('sessionStorage')
    })

    it('normalizes a spaced six-digit confirmation code and exposes recovery codes after success', async () => {
        const emit = vi.fn()
        const confirmTwoFactorAuthentication = vi.fn().mockResolvedValue({
            enabled: true,
            pending: false,
            confirmed_at: '2026-07-21T10:00:00+00:00',
            recovery_codes: ['one', 'two'],
        })
        const context: any = {
            confirmationCode: ' 123 456 ',
            submitting: false,
            fieldError: '',
            errorMessage: '',
            successMessage: '',
            setup: { qrCodeSvg: '<svg />', manualKey: 'secret' },
            recoveryCodes: [],
            status: {},
            userStore: { confirmTwoFactorAuthentication },
            $emit: emit,
            applyStatus: methods.applyStatus,
            validationMessage: methods.validationMessage,
            requestPassword: vi.fn(),
        }

        await methods.confirmSetup.call(context)

        expect(confirmTwoFactorAuthentication).toHaveBeenCalledWith('123456')
        expect(context.recoveryCodes).toEqual(['one', 'two'])
        expect(context.setup).toEqual({ qrCodeSvg: '', manualKey: '' })
        expect(emit).toHaveBeenCalledWith('updated', {
            enabled: true,
            pending: false,
            required: false,
            confirmed_at: '2026-07-21T10:00:00+00:00',
        })
    })

    it('clears all sensitive values when the component is destroyed', () => {
        const context: any = {
            confirmationCode: '123456',
            setup: { qrCodeSvg: '<svg />', manualKey: 'secret' },
            recoveryCodes: ['one'],
        }

        methods.clearSensitiveState.call(context)

        expect(context).toMatchObject({
            confirmationCode: '',
            setup: { qrCodeSvg: '', manualKey: '' },
            recoveryCodes: [],
        })
    })
})

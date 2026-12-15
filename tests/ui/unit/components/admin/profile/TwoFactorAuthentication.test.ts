import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PersonalAuthenticatorAccounts from '@/pages/admin/profile/components/PersonalAuthenticatorAccounts.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import TwoFactorAuthentication from '@/pages/admin/profile/components/TwoFactorAuthentication.vue'

const userStore = vi.hoisted(() => ({
    confirmProfileSecurity: vi.fn(),
    personalAuthenticatorOptions: vi.fn(),
    connectPersonalAuthenticator: vi.fn(),
}))
const { confirmProfileSecurity } = userStore
vi.mock('@/stores/admin/UserStore', () => ({ useUserStore: () => userStore }))

const methods = (TwoFactorAuthentication as any).methods

describe('Two-factor profile component', () => {
    it('identifies the app entry to keep and sends separate proofs for the selected school account', async () => {
        userStore.personalAuthenticatorOptions.mockResolvedValue({
            available: true, shared: false, linked_count: 0,
            candidates: [{ id: 2, email: 'second@example.test', school: 'Zweite Schule' }],
        })
        userStore.connectPersonalAuthenticator.mockRejectedValue({
            response: { status: 422, data: { errors: { target_code: ['Der App-Code ist abgelaufen.'] } } },
        })
        const wrapper = mount(PersonalAuthenticatorAccounts, {
            global: {
                stubs: {
                    'v-dialog': { props: ['modelValue'], template: '<div v-if="modelValue"><slot /></div>' },
                    'v-card': { template: '<div><slot /></div>' },
                    'v-card-title': { template: '<h3><slot /></h3>' },
                    'v-card-text': { template: '<div><slot /></div>' },
                    'v-card-actions': { template: '<div><slot /></div>' },
                    'v-form': { template: '<form><slot /></form>' },
                    'v-alert': { template: '<div><slot /></div>' },
                    'v-checkbox': true,
                    'v-text-field': {
                        props: ['modelValue', 'label'],
                        template: '<input :aria-label="label" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                    },
                    'v-select': {
                        props: ['items', 'label'],
                        template: '<select :aria-label="label" @change="$emit(\'update:modelValue\', Number($event.target.value))"><option value="">Bitte wählen</option><option v-for="item in items" :key="item.value" :value="item.value">{{ item.title }}</option></select>',
                    },
                    'v-btn': { template: '<button><slot /></button>' },
                },
            },
        })

        await flushPromises()
        await wrapper.get('button').trigger('click')
        expect(wrapper.text()).toContain('Der App-Eintrag des aktuell angemeldeten Kontos bleibt erhalten.')
        expect(wrapper.get('select').text()).toContain('Zweite Schule · second@example.test')
        await wrapper.get('select').setValue('2')
        await wrapper.get('[aria-label="Kennwort dieses Kontos"]').setValue('first-password')
        await wrapper.get('[aria-label="App-Code dieses Kontos"]').setValue('123456')
        await wrapper.get('[aria-label="Kennwort des ausgewählten Kontos"]').setValue('second-password')
        await wrapper.get('[aria-label="App-Code des ausgewählten Kontos"]').setValue('654321')
        await wrapper.get('form').trigger('submit')
        await flushPromises()

        expect(userStore.connectPersonalAuthenticator).toHaveBeenCalledWith({
            target_id: 2, password: 'first-password', code: '123456',
            target_password: 'second-password', target_code: '654321',
        })
        expect(wrapper.get('[role="alert"]').text()).toContain('Der App-Code ist abgelaufen.')
        expect((wrapper.get<HTMLInputElement>('[aria-label="App-Code dieses Kontos"]').element).value).toBe('')
        wrapper.unmount()
    })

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

        expect(source).toContain('Zwei-Faktor-Authentifizierung')
        expect(source).toContain('qrCodeSvg')
        expect(source).toContain('manualKey')
        expect(source).toContain('Wiederherstellungscodes anzeigen')
        expect(source).toContain('Codes neu erzeugen')
        expect(source).toContain('Authenticator-App entfernen')
        expect(source).toContain('Anmeldeabfrage einschalten')
        expect(source).toContain('Einrichtung abbrechen')
        expect(source).not.toContain('localStorage')
        expect(source).not.toContain('sessionStorage')
    })

    it('normalizes a spaced six-digit confirmation code and exposes recovery codes after success', async () => {
        const emit = vi.fn()
        const confirmTwoFactorAuthentication = vi.fn().mockResolvedValue({
            enabled: true,
            login_choice_available: true,
            login_factor_enabled: false,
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
            loginChoiceAvailable: true,
            loginFactorEnabled: false,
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

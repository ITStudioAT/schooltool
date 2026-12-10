import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Login from '@/pages/admin/auth/Login.vue'

const VBtnStub = {
    props: ['disabled'],
    template: '<button type="button" :disabled="disabled" v-bind="$attrs"><slot /></button>',
}

const vuetifyStubs = {
    'v-icon': { template: '<i><slot /></i>' },
    VIcon: { template: '<i><slot /></i>' },
    'v-form': { template: '<form><slot /></form>' },
    VForm: { template: '<form><slot /></form>' },
    'v-text-field': { template: '<input />' },
    VTextField: { template: '<input />' },
    'v-autocomplete': { template: '<input />' },
    VAutocomplete: { template: '<input />' },
    'v-checkbox': { template: '<input type="checkbox" />' },
    VCheckbox: { template: '<input type="checkbox" />' },
    'v-alert': { template: '<div><slot /></div>' },
    VAlert: { template: '<div><slot /></div>' },
    'v-otp-input': { template: '<input />' },
    VOtpInput: { template: '<input />' },
    'v-progress-circular': { template: '<div />' },
    VProgressCircular: { template: '<div />' },
    'v-btn-toggle': { template: '<div><slot /></div>' },
    VBtnToggle: { template: '<div><slot /></div>' },
    'v-btn': VBtnStub,
    VBtn: VBtnStub,
}

const warningText = '!Anmelden ohne Kennwort derzeit nicht möglich'

function mountLogin(queueWorking: boolean, isAuthenticated = true) {
    return mount(Login, {
        global: {
            plugins: [
                createTestingPinia({
                    stubActions: true,
                    initialState: {
                        AdminAdminStore: {
                            config: {
                                is_auth: isAuthenticated,
                                logo: null,
                                version: 'test',
                                register_admin_allowed: false,
                                health: {
                                    queue_working: queueWorking,
                                },
                            },
                            data: {},
                        },
                    },
                }),
            ],
            stubs: vuetifyStubs,
            mocks: {
                $router: { push: vi.fn() },
                $route: { path: '/admin/login', query: {} },
            },
        },
    })
}

describe('Admin login unknown password availability', () => {
    beforeEach(() => {
        window.sessionStorage.clear()
        globalThis.axios = {
            get: vi.fn().mockResolvedValue({}),
        } as never
    })

    it('shows the guest login form without issuing another logout request', async () => {
        const wrapper = mountLogin(true, false)
        await flushPromises()

        expect((wrapper.vm as any).adminStore.executeLogout).not.toHaveBeenCalled()
        expect(wrapper.find('[data-testid="admin-login-continue-password"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('uses the verified Hopp hint once and keeps both normal login options available', async () => {
        window.sessionStorage.setItem('schooltool.hopper-login', JSON.stringify({
            email: 'ziel@example.test', school_id: 17, school_label: 'Zielschule', expires_at: Date.now() + 60_000,
        }))
        const wrapper = mountLogin(true, false)
        await flushPromises()

        expect(wrapper.find('[data-testid="admin-login-submit-password"]').exists()).toBe(true)
        expect(wrapper.text()).toContain('Zielschule')
        expect(wrapper.text()).toContain('ziel@example.test')
        expect((wrapper.vm as any).data).toMatchObject({ email: 'ziel@example.test', school: { id: 17 }, password: null })
        expect((wrapper.vm as any).adminStore.loginStep2).not.toHaveBeenCalled()
        expect(window.sessionStorage.getItem('schooltool.hopper-login')).toBeNull()
        await wrapper.get('[data-testid="admin-login-hopp-unknown-password"]').trigger('click')
        expect((wrapper.vm as any).$router.push).toHaveBeenCalledWith('/admin/unknown_password')
        await wrapper.get('[data-testid="admin-login-back-from-password"]').trigger('click')
        expect(wrapper.find('[data-testid="admin-login-continue-password"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('discards an expired Hopp hint and keeps the normal email step', async () => {
        window.sessionStorage.setItem('schooltool.hopper-login', JSON.stringify({
            email: 'old@example.test', school_id: 17, expires_at: Date.now() - 1,
        }))
        const wrapper = mountLogin(true, false)
        await flushPromises()

        expect(wrapper.find('[data-testid="admin-login-continue-password"]').exists()).toBe(true)
        expect(wrapper.text()).not.toContain('old@example.test')
        expect(window.sessionStorage.getItem('schooltool.hopper-login')).toBeNull()
        wrapper.unmount()
    })

    it('shows warning and disables unknown password when queue is down', async () => {
        const wrapper = mountLogin(false)
        await flushPromises()

        expect(wrapper.get('[data-testid="admin-login-unknown-password"]').attributes('disabled')).toBeDefined()
        expect(wrapper.text()).toContain(warningText)
    })

    it('keeps unknown password enabled when queue is working', async () => {
        const wrapper = mountLogin(true)
        await flushPromises()

        expect(wrapper.get('[data-testid="admin-login-unknown-password"]').attributes('disabled')).toBeUndefined()
        expect(wrapper.find('[data-testid="admin-login-continue-password"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="admin-login-new-teacher"]').exists()).toBe(false)
        expect(wrapper.find('.alt-sep').exists()).toBe(false)
        expect(wrapper.text()).not.toContain(warningText)
    })
})

describe('Admin two-factor challenge', () => {
    const methods = (Login as any).methods

    beforeEach(() => {
        vi.spyOn(window.location, 'replace').mockImplementation(() => {})
    })

    afterEach(() => vi.restoreAllMocks())

    it.each(['NEW_TEACHER_TOKEN_WRONG', 'NEW_TEACHER_OK'])(
        'opens a fresh admin document only after verified teacher enrollment: %s',
        async outcome => {
            const context: any = {
                data: { school_id: 7, email: 'teacher@example.test', token: '123456' },
                adminStore: {
                    newTeacherStepCode: vi.fn(async () => {
                        context.data = { step: outcome }
                        return true
                    }),
                    loadConfig: vi.fn(),
                },
            }

            await methods.newTeacherStepCode.call(context)
            expect(context.adminStore.newTeacherStepCode).toHaveBeenCalledWith({
                step: 'NEW_TEACHER_INPUT_CODE', school_id: 7, email: 'teacher@example.test', token: '123456',
            })
            if (outcome === 'NEW_TEACHER_OK') {
                expect(window.location.replace).toHaveBeenCalledWith('/admin')
            } else {
                expect(window.location.replace).not.toHaveBeenCalled()
                expect(context.step).toBe('NEW_TEACHER_TOKEN_WRONG')
            }
            expect(context.adminStore.loadConfig).not.toHaveBeenCalled()
        },
    )

    it('does not navigate until new authenticator setup succeeds and recovery codes are shown', async () => {
        const context: any = {
            step: 'LOGIN_ENTER_TOKEN',
            data: { token_2fa: '123456' },
            adminStore: {
                is_loading: 0,
                api_response: {},
                loginStep3: vi.fn(async () => {
                    context.data = { step: 'LOGIN_ENROLL_AUTHENTICATOR', qr_code_svg: '<svg />', manual_key: 'setup-key' }
                    return true
                }),
                confirmAuthenticatorEnrollment: vi.fn().mockResolvedValue({ recovery_codes: ['test-recovery-code'] }),
            },
        }

        await methods.loginStep3.call(context)
        expect(context.step).toBe('LOGIN_ENROLL_AUTHENTICATOR')
        expect(context.enrollment.manualKey).toBe('setup-key')
        expect(context.adminStore.api_response).toBeNull()
        expect(window.location.replace).not.toHaveBeenCalled()

        context.twoFactorCode = ' 123 456 '
        await methods.submitAuthenticatorEnrollment.call(context)
        expect(context.adminStore.confirmAuthenticatorEnrollment).toHaveBeenCalledWith('123456')
        expect(context.enrollment).toEqual({ recoveryCodes: ['test-recovery-code'] })
        expect(context.step).toBe('LOGIN_SAVE_RECOVERY_CODES')
        expect(window.location.replace).not.toHaveBeenCalled()

        methods.finishAuthenticatorEnrollment.call(context)
        expect(context.enrollment).toBeNull()
        expect(window.location.replace).toHaveBeenCalledWith('/admin')
    })

    it.each(['LOGIN_SUCCESS', 'LOGIN_ENTER_TWO_FACTOR', 'LOGIN_ENTER_TOKEN', 'FAILED'])(
        'starts a fresh document only after completed password authentication: %s',
        async outcome => {
            const context: any = {
                is_valid: false,
                data: { password: 'test-password', remember: true },
                $refs: { form: { validate: vi.fn(async () => { context.is_valid = true }) } },
                adminStore: {
                    loginStep2: vi.fn(async () => {
                        context.data.step = outcome
                        return outcome !== 'FAILED'
                    }),
                    loadConfig: vi.fn(),
                },
                $router: { push: vi.fn() },
            }

            await methods.loginStep2.call(context)

            expect(context.adminStore.loadConfig).not.toHaveBeenCalled()
            expect(context.$router.push).not.toHaveBeenCalled()
            if (outcome === 'LOGIN_SUCCESS') {
                expect(window.location.replace).toHaveBeenCalledWith('/admin')
            } else {
                expect(window.location.replace).not.toHaveBeenCalled()
                expect(context.step).toBe(outcome === 'FAILED' ? 'LOGIN_ENTER_PASSWORD' : outcome)
            }
        },
    )

    it.each([true, false])('discards the old document after an explicit logout only on success: %s', async success => {
        const executeLogout = vi.fn().mockResolvedValue(success)
        const wrapper = mountLogin(true)
        await flushPromises()
        const store = (wrapper.vm as any).adminStore
        store.executeLogout = executeLogout
        const context: any = {
            $route: { query: { logout: '1' } },
            $router: { replace: vi.fn() },
            restartLogin: vi.fn(),
        }

        await (Login as any).beforeMount.call(context)

        expect(executeLogout).toHaveBeenCalledTimes(1)
        expect(context.$router.replace).not.toHaveBeenCalled()
        if (success) {
            expect(window.location.replace).toHaveBeenCalledWith('/admin/login')
            expect(context.restartLogin).not.toHaveBeenCalled()
        } else {
            expect(window.location.replace).not.toHaveBeenCalled()
            expect(context.restartLogin).toHaveBeenCalledTimes(1)
        }
        wrapper.unmount()
    })

    it('sends only a normalized authenticator code and immediately opens admin', async () => {
        const push = vi.fn()
        const loginTwoFactorChallenge = vi.fn().mockResolvedValue({
            step: 'LOGIN_SUCCESS',
            auth: true,
            redirect_url: '/admin/teaching?panel=entries',
        })
        const context: any = {
            twoFactorMode: 'code',
            twoFactorCode: ' 123 456 ',
            recoveryCode: 'must-not-be-sent',
            step: 'LOGIN_ENTER_TWO_FACTOR',
            adminStore: {
                loginTwoFactorChallenge,
                loadConfig: vi.fn().mockResolvedValue(true),
            },
            $router: { push },
        }

        await methods.submitTwoFactorChallenge.call(context)

        expect(loginTwoFactorChallenge).toHaveBeenCalledWith({ code: '123456' })
        expect(push).not.toHaveBeenCalled()
        expect(context.adminStore.loadConfig).not.toHaveBeenCalled()
        expect(window.location.replace).toHaveBeenCalledWith('/admin')
        expect(context.twoFactorCode).toBe('')
        expect(context.recoveryCode).toBe('')
    })

    it('sends a recovery code without resubmitting credentials', async () => {
        const loginTwoFactorChallenge = vi.fn().mockResolvedValue(false)
        const context: any = {
            twoFactorMode: 'recovery',
            twoFactorCode: '123456',
            recoveryCode: ' recovery-code ',
            step: 'LOGIN_ENTER_TWO_FACTOR',
            adminStore: { loginTwoFactorChallenge },
            $router: { push: vi.fn() },
        }

        await methods.submitTwoFactorChallenge.call(context)

        expect(loginTwoFactorChallenge).toHaveBeenCalledWith({ recovery_code: 'recovery-code' })
        expect(context.step).toBe('LOGIN_ENTER_TWO_FACTOR')
        expect(window.location.replace).not.toHaveBeenCalled()
    })

    it.each([true, false])('opens admin after the email factor only when successful: %s', async success => {
        const context: any = {
            data: { token_2fa: '123456', remember: true },
            step: 'LOGIN_ENTER_TOKEN',
            adminStore: {
                loginStep3: vi.fn().mockImplementation(async () => {
                    context.data.step = success ? 'LOGIN_SUCCESS' : 'LOGIN_ENTER_TOKEN'
                    return success
                }),
                loadConfig: vi.fn(() => new Promise(() => {})),
            },
            $router: { push: vi.fn() },
        }

        await methods.loginStep3.call(context)

        expect(context.adminStore.loadConfig).not.toHaveBeenCalled()
        expect(context.$router.push).not.toHaveBeenCalled()
        if (success) {
            expect(window.location.replace).toHaveBeenCalledWith('/admin')
        } else {
            expect(window.location.replace).not.toHaveBeenCalled()
            expect(context.step).toBe('LOGIN_ENTER_TOKEN')
        }
    })
})

import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AdminLoginLayoutPicker from '@/pages/admin/auth/AdminLoginLayoutPicker.vue'
import Login from '@/pages/admin/auth/Login.vue'

const VBtnStub = {
    props: ['disabled'],
    template: '<button type="button" :disabled="disabled" v-bind="$attrs"><slot /></button>',
}

const VFormStub = {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    methods: {
        validate() {
            this.$emit('update:modelValue', true)
        },
    },
    template: '<form><slot /></form>',
}

const VInputStub = {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `<input :value="modelValue" @input="$emit('update:modelValue', $event.target.value)" />`,
}

const VAutocompleteStub = {
    props: ['items', 'modelValue'],
    emits: ['update:modelValue'],
    template: `
        <select :value="modelValue" @change="$emit('update:modelValue', Number($event.target.value))">
            <option v-for="item in items" :key="item.id" :value="item.id">{{ item.long_name }}</option>
        </select>
    `,
}

const vuetifyStubs = {
    'v-icon': { template: '<i><slot /></i>' },
    VIcon: { template: '<i><slot /></i>' },
    'v-form': VFormStub,
    VForm: VFormStub,
    'v-text-field': VInputStub,
    VTextField: VInputStub,
    'v-autocomplete': VAutocompleteStub,
    VAutocomplete: VAutocompleteStub,
    'v-checkbox': { template: '<input type="checkbox" />' },
    VCheckbox: { template: '<input type="checkbox" />' },
    'v-alert': { template: '<div><slot /></div>' },
    VAlert: { template: '<div><slot /></div>' },
    'v-otp-input': VInputStub,
    VOtpInput: VInputStub,
    'v-progress-circular': { template: '<div />' },
    VProgressCircular: { template: '<div />' },
    'v-btn-toggle': { template: '<div><slot /></div>' },
    VBtnToggle: { template: '<div><slot /></div>' },
    'v-btn': VBtnStub,
    VBtn: VBtnStub,
}

const warningText = '!Anmelden ohne Kennwort derzeit nicht möglich'

function mountLogin(queueWorking: boolean, isAuthenticated = true, stubActions = true, query = {}) {
    return mount(Login, {
        global: {
            plugins: [
                createTestingPinia({
                    stubActions,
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
                $route: { path: '/admin/login', query },
            },
        },
    })
}

describe('Local admin login layout preview', () => {
    let previewMarker: HTMLMetaElement | undefined

    afterEach(() => {
        previewMarker?.remove()
        previewMarker = undefined
    })

    it('links from the homepage picker to all preview layouts', () => {
        const wrapper = mount(AdminLoginLayoutPicker)

        expect(wrapper.findAll('a').map((link) => [link.text(), link.attributes('href')])).toEqual([
            ['Original', '/admin/login?layout=original'],
            ['Fokus', '/admin/login?layout=focus'],
            ['2027', '/admin/login?layout=2027'],
            ['2028', '/admin/login?layout=2028'],
        ])
        wrapper.unmount()
    })

    it.each([
        ['editorial', 'Original'],
        ['2027', '2027'],
        ['2028', '2028'],
        ['unknown', 'Original'],
    ])('selects the local layout for %s and preserves email input when switching', async (layout, label) => {
        previewMarker = document.createElement('meta')
        previewMarker.name = 'schooltool-local-admin-login-v4'
        previewMarker.content = 'enabled'
        document.head.append(previewMarker)
        const wrapper = mountLogin(true, false, true, { layout })
        const email = wrapper.get('#admin-login-email')
        const focusButton = wrapper.findAll('button').find((button) => button.text() === 'Fokus')

        expect(wrapper.get('[aria-pressed="true"]').text()).toBe(label)
        await email.setValue('preview@example.test')
        await focusButton!.trigger('click')

        expect(wrapper.get('[aria-pressed="true"]').text()).toBe('Fokus')
        expect(wrapper.get('#admin-login-email').element).toBe(email.element)
        expect((email.element as HTMLInputElement).value).toBe('preview@example.test')
        wrapper.unmount()
    })

    it('shows the static 2028 artwork without animation controls', () => {
        previewMarker = document.createElement('meta')
        previewMarker.name = 'schooltool-local-admin-login-v4'
        previewMarker.content = 'enabled'
        document.head.append(previewMarker)
        const wrapper = mountLogin(true, false, true, { layout: '2028' })
        expect(wrapper.find('svg.login-2028-art').exists()).toBe(true)
        expect(wrapper.findAll('button').some((button) => button.text().includes('Animation'))).toBe(false)
        wrapper.unmount()
    })

    it('ignores a preview layout in the URL when the server has not enabled the preview', () => {
        const wrapper = mountLogin(true, false, true, { layout: 'focus' })

        expect(wrapper.find('h1').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Admin-Login-Layout – lokale Vorschau"]').exists()).toBe(false)
        expect(wrapper.find('#admin-login-email').exists()).toBe(true)
        wrapper.unmount()
    })
})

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

    it.each(['direct login', 'Hopp linking'])('submits the email confirmation after %s', async entry => {
        const email = 'target@example.test'
        const school = { id: 17, long_name: 'Zielschule' }
        window.sessionStorage.clear()
        if (entry === 'Hopp linking') {
            window.sessionStorage.setItem('schooltool.hopper-login', JSON.stringify({
                email, school_id: school.id, school_label: school.long_name, expires_at: Date.now() + 60_000,
            }))
        }

        const post = vi.fn()
        if (entry === 'direct login') {
            post.mockResolvedValueOnce({ data: { step: 'LOGIN_SELECT_SCHOOL', email, schools: [school] } })
        }
        post.mockResolvedValueOnce({
            data: { step: 'LOGIN_ENTER_TOKEN', email, school, remember: true, authenticator_enrollment: true },
        })
        post.mockRejectedValueOnce({
            response: { status: 422, data: { message: 'Der E-Mail-Code ist falsch oder abgelaufen.' } },
        })
        post.mockResolvedValueOnce({
            data: { step: 'LOGIN_ENROLL_AUTHENTICATOR', qr_code_svg: '<svg />', manual_key: 'test-key' },
        })
        globalThis.axios = { get: vi.fn().mockResolvedValue({}), post } as never

        const wrapper = mountLogin(true, false, false)
        if (entry === 'direct login') {
            await wrapper.get('[data-testid="admin-login-email"]').setValue(email)
            await wrapper.get('[data-testid="admin-login-continue-password"]').trigger('click')
            await flushPromises()
            await wrapper.get('[data-testid="admin-login-school-select"]').setValue(String(school.id))
            await wrapper.get('[data-testid="admin-login-continue-school"]').trigger('click')
        }
        await wrapper.get('[data-testid="admin-login-password"]').setValue('test-password')
        await wrapper.get('[data-testid="admin-login-submit-password"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('E-Mail für die Einrichtung bestätigen')
        expect(wrapper.text()).toContain(school.long_name)
        const store = (wrapper.vm as any).adminStore
        expect(store.data).not.toHaveProperty('password')
        expect(store.api_response).toBeNull()

        await wrapper.get('[data-testid="admin-login-submit-token"]').trigger('click')
        expect(post.mock.lastCall?.[0]).toBe('/api/admin/login_step_2')

        await wrapper.get('[data-testid="admin-login-token"]').setValue('123456')
        await wrapper.get('[data-testid="admin-login-submit-token"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('E-Mail für die Einrichtung bestätigen')

        await wrapper.get('[data-testid="admin-login-token"]').setValue('654321')
        await wrapper.get('[data-testid="admin-login-submit-token"]').trigger('click')
        await flushPromises()
        expect(post).toHaveBeenLastCalledWith('/api/admin/login_step_3', {
            data: expect.objectContaining({
                step: 'LOGIN_ENTER_TOKEN', email, school: expect.objectContaining({ id: school.id }),
                password: 'test-password', token_2fa: '654321', remember: true,
            }),
        })
        expect(wrapper.text()).toContain('Authenticator-App einrichten')
        expect(window.location.replace).not.toHaveBeenCalled()
        const back = wrapper.findAll('button').find(button => button.text() === 'Zurück')
        expect(back).toBeDefined()
        await back!.trigger('click')
        expect(wrapper.find('[data-testid="admin-login-email"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it.each(['NEW_TEACHER_TOKEN_WRONG', 'LOGIN_ENROLL_AUTHENTICATOR'])(
        'requires authenticator confirmation before opening admin for a new teacher: %s',
        async outcome => {
            const context: any = {
                data: { school_id: 7, email: 'teacher@example.test', token: '123456' },
                teacherActivationCode: 'a'.repeat(32),
                teacherUsesAuthenticator: true,
                adminStore: {
                    newTeacherStepCode: vi.fn(async () => {
                        context.data = { step: outcome, qr_code_svg: '<svg />', manual_key: 'setup-key' }
                        return true
                    }),
                    loadConfig: vi.fn(),
                    is_loading: 0,
                    confirmAuthenticatorEnrollment: vi.fn().mockResolvedValue({ recovery_codes: ['test-recovery-code'] }),
                },
            }

            await methods.newTeacherStepCode.call(context)
            expect(context.adminStore.newTeacherStepCode).toHaveBeenCalledWith({
                step: 'NEW_TEACHER_INPUT_CODE', school_id: 7, email: 'teacher@example.test', token: '123456',
                activation_code: 'a'.repeat(32),
            })
            expect(window.location.replace).not.toHaveBeenCalled()
            expect(context.step).toBe(outcome)
            if (outcome === 'LOGIN_ENROLL_AUTHENTICATOR') {
                expect(context.enrollment).toEqual({ qrCode: '<svg />', manualKey: 'setup-key', teacherEnrollment: true })
                expect(context.teacherActivationCode).toBe('')
                context.twoFactorCode = '654321'
                await methods.submitAuthenticatorEnrollment.call(context)
                expect(context.adminStore.confirmAuthenticatorEnrollment).toHaveBeenCalledWith('654321', true)
                expect(context.step).toBe('LOGIN_SAVE_RECOVERY_CODES')
                expect(window.location.replace).not.toHaveBeenCalled()
                methods.finishAuthenticatorEnrollment.call(context)
                expect(window.location.replace).toHaveBeenCalledWith('/admin')
            }
            expect(context.adminStore.loadConfig).not.toHaveBeenCalled()
        },
    )

    it('does not navigate until new authenticator setup succeeds and recovery codes are shown', async () => {
        const context: any = {
            step: 'LOGIN_ENTER_TOKEN',
            emailConfirmationPassword: 'test-password',
            data: { token_2fa: '123456' },
            adminStore: {
                is_loading: 0,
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
        expect(context.emailConfirmationPassword).toBeNull()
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
                step: 'LOGIN_ENTER_PASSWORD',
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
            emailConfirmationPassword: 'test-password',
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

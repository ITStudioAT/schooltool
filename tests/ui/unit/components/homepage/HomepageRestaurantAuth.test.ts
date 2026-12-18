import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import axios from 'axios'
import { describe, expect, it, vi } from 'vitest'
import Restaurant from '@/pages/homepage/index/Restaurant.vue'

describe('homepage restaurant auth flow', () => {
    it('sends an email code before saving the new restaurant password', async () => {
        const post = vi.spyOn(axios, 'post')
            .mockResolvedValueOnce({ data: { status: 'PASSWORD_CODE_SENT' } })
            .mockResolvedValueOnce({ data: { status: 'PASSWORD_CHANGED' } })
        const password = 'Restaurant-updated-691-station'
        const state = {
            $refs: { restaurantPasswordForm: { validate: async () => ({ valid: true }) } },
            currentSchoolId: 7,
            canSubmitRestaurantPasswordChange: true,
            restaurantPasswordCodeSent: false,
            restaurantPasswordCodeValid: false,
            restaurantPasswordCode: '',
            restaurantPassword: password,
            restaurantPasswordConfirmation: password,
            restaurantPasswordSuccess: '',
        }

        try {
            await Restaurant.methods.submitRestaurantPasswordChange.call(state)
            expect(post).toHaveBeenNthCalledWith(1, '/api/homepage/restaurant/change_password', {
                data: { school_id: 7, new_password: password, confirm_password: password, code: null },
            })
            expect(state.restaurantPasswordCodeSent).toBe(true)
            expect(state.restaurantPasswordSuccess).toBe('')
            await Restaurant.methods.submitRestaurantPasswordChange.call(state)
            expect(post).toHaveBeenCalledTimes(1)

            state.restaurantPasswordCode = '123456'
            state.restaurantPasswordCodeValid = true
            await Restaurant.methods.submitRestaurantPasswordChange.call(state)
            expect(post).toHaveBeenNthCalledWith(2, '/api/homepage/restaurant/change_password', {
                data: { school_id: 7, new_password: password, confirm_password: password, code: '123456' },
            })
            expect(state.restaurantPasswordSuccess).toContain('Passwort erfolgreich geändert')
            expect(state.restaurantPasswordCode).toBe('')
        } finally {
            post.mockRestore()
        }
    })

    it('displays the password form first and keeps email-code login available', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Restaurant.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain("axios.post('/api/homepage/restaurant/check_email'")
        expect(source).toContain('class="restaurant-login-school"')
        expect(source).toContain('{{ schoolInfoName }}')
        expect(source).toContain('<v-form v-if="!loginCheckResult" ref="loginPasswordForm" @submit.prevent="submitRestaurantPasswordLogin">')
        expect(source).toContain('label="Kennwort"')
        expect(source).toContain('Per E-Mail-Code anmelden oder registrieren')
        expect(source).toContain("loginCheckResult?.status === 'VERIFY_PASSWORD_CODE' || loginCheckResult?.status === 'ENROLL_PASSWORD_AUTHENTICATOR'")
        expect(source).toContain('autofocus')
        expect(source).toContain(':rules="[required(), mail(), maxLength(255)]"')
        expect(source).toContain('class="restaurant-login-email mb-3"')
        expect(source).toContain('v-if="loginCheckResult?.email"')
        expect(source).toContain('{{ loginCheckResult.email }}')
        expect(source).toContain("loginCheckResult?.status === 'USER_FOUND'")
        expect(source).toContain("loginCheckResult?.status === 'PENDING_CONFIRMATION'")
        expect(source).toContain('{{ loginCheckResult.message }}')
        expect(source).toContain("loginCheckResult?.status !== 'PENDING_CONFIRMATION' && loginCheckResult?.status !== 'SAVE_PASSWORD_RECOVERY_CODES'")
        expect(source).toContain('Mit Code')
        expect(source).toContain('Mit Passwort')
        expect(source).toContain(":variant=\"loginMode === 'code' ? 'flat' : 'outlined'\"")
        expect(source).toContain(":variant=\"loginMode === 'password' ? 'flat' : 'outlined'\"")
        expect(source).toContain("axios.post('/api/homepage/restaurant/send_login_code'")
        expect(source).toContain("axios.post('/api/homepage/restaurant/login_with_code'")
        expect(source).toContain("axios.post('/api/homepage/restaurant/login_with_password'")
        expect(source).toContain("axios.post('/api/homepage/restaurant/sepa/resend_code'")
        expect(source).toContain('label="Straße und Hausnummer"')
        expect(source).toContain('v-model="sepaForm.postal_code"')
        expect(source).toContain('v-model="sepaForm.city"')
        expect(source).toContain('v-model="sepaForm.country"')
        expect(source).toContain('v-model="sepaFormValid"')
        expect(source).toContain('label="PLZ"')
        expect(source).toContain('label="Ort"')
        expect(source).toContain('label="Land"')
        expect(source).toContain('placeholder="Österreich"')
        expect(source).toContain('placeholder="AT12 3456 7890 1234 5678"')
        expect(source).toContain('inputmode="text"')
        expect(source).toContain('autocapitalize="characters"')
        expect(source).toContain('spellcheck="false"')
        expect(source).toContain('class="mb-3 restaurant-sepa-iban-field"')
        expect(source).toContain(':rules="[required(), iban(), maxLength(64)]"')
        expect(source).toContain('class="restaurant-auth-bookings__item-meta restaurant-auth-bookings__item-meta--inline"')
        expect(source).toContain('class="restaurant-auth-bookings__item-meta-part"')
        expect(source).toContain('{{ sepaForm.postal_code }}')
        expect(source).toContain('{{ sepaForm.city }}')
        expect(source).toContain('{{ sepaForm.country }}')
        expect(source).toContain('sepaApprovalAccepted')
        expect(source).toContain('label="Einverstanden"')
        expect(source).toContain('Genehmigen')
        expect(source).toContain('postal_code: (flow.postal_code || \'\').toString()')
        expect(source).toContain('city: (flow.city || \'\').toString()')
        expect(source).toContain("country: (flow.country || 'Österreich').toString()")
        expect(source).toContain('iban: this.formatSepaIbanDisplayValue(flow.iban || \'\')')
        expect(source).toContain('postal_code: this.sepaForm.postal_code.trim()')
        expect(source).toContain('city: this.sepaForm.city.trim()')
        expect(source).toContain("country: this.sepaForm.country.trim() || 'Österreich'")
        expect(source).toContain('iban: this.normalizeSepaIbanValue(this.sepaForm.iban)')
        expect(source).toContain('onSepaIbanInput(value)')
        expect(source).toContain('formatSepaIbanDisplayValue(value)')
        expect(source).toContain('normalizeSepaIbanValue(value)')
        expect(source).toContain('this.sepaFormValid = false')
        expect(source).toContain('await this.$refs.sepaFormRef?.validate()')
        expect(source).toContain('loginSelectedUserId')
        expect(source).toContain('selectedLoginUser')
        expect(source).toContain('loginCodeToken')
        expect(source).toContain('loginPassword')
        expect(source).toContain('startCodeLogin')
        expect(source).toContain('startPasswordLogin')
        expect(source).toContain('sendRestaurantLoginCode')
        expect(source).toContain('submitRestaurantCodeLogin')
        expect(source).toContain('submitRestaurantPasswordLogin')
        expect(source).toContain('resendRestaurantSepaCode')
        expect(source).toContain('window.location.href = `/homepage/restaurant?school=${this.currentSchoolShortName}`')
        expect(source).toContain('loginPrimaryActionLabel')
        expect(source).toContain("return 'Schließen'")
    })

    it('sets up an authenticator and displays recovery codes in the restaurant dialog', async () => {
        const enrollment = { status: 'ENROLL_PASSWORD_AUTHENTICATOR', email: 'lunch@example.test', manual_key: 'test-key' }
        const post = vi.spyOn(axios, 'post')
            .mockResolvedValueOnce({ data: enrollment })
            .mockResolvedValueOnce({ data: { status: 'LOGGED_IN', recovery_codes: ['recovery-code'] } })
        const state = {
            canSubmitPasswordCode: true,
            currentSchoolId: 7,
            loginCheckResult: { status: 'VERIFY_PASSWORD_CODE', email: enrollment.email, enrollment: true },
            loginCodeToken: '123456',
            handleRestaurantLoginResult: vi.fn(),
        }

        try {
            await Restaurant.methods.submitRestaurantPasswordCode.call(state)
            expect(state.loginCheckResult).toEqual(enrollment)
            expect(state.loginCodeToken).toBe('')

            state.loginCodeToken = '234567'
            await Restaurant.methods.submitRestaurantPasswordCode.call(state)
            expect(state.loginCheckResult).toEqual({
                status: 'SAVE_PASSWORD_RECOVERY_CODES', recoveryCodes: ['recovery-code'], result: { status: 'LOGGED_IN' },
            })
            expect(state.handleRestaurantLoginResult).not.toHaveBeenCalled()
        } finally {
            post.mockRestore()
        }
    })

    it('shows the second factor only after the password request succeeds', async () => {
        const post = vi.spyOn(axios, 'post')
            .mockResolvedValueOnce({ data: { status: 'RETRY_PASSWORD' } })
            .mockResolvedValueOnce({ data: { status: 'VERIFY_PASSWORD_CODE', email: 'lunch@example.test', authenticator: false } })
            .mockResolvedValueOnce({ data: { status: 'LOGGED_IN' } })
        const state = {
            $refs: { loginPasswordForm: { validate: async () => ({ valid: true }) } },
            canSubmitLoginPassword: true,
            canSubmitPasswordCode: true,
            currentSchoolId: 7,
            selectedLoginUser: null,
            loginEmail: 'lunch@example.test',
            loginPassword: 'restaurant-secret',
            loginCheckResult: null,
            loginCodeToken: '',
            handleRestaurantLoginResult: vi.fn(),
        }

        try {
            await Restaurant.methods.submitRestaurantPasswordLogin.call(state)
            expect(state.loginCheckResult).toBeNull()
            expect(post).toHaveBeenCalledTimes(1)

            await Restaurant.methods.submitRestaurantPasswordLogin.call(state)
            expect(post).toHaveBeenNthCalledWith(2, '/api/homepage/restaurant/login_with_password', {
                data: { school_id: 7, email: 'lunch@example.test', password: 'restaurant-secret' },
            })
            expect(state.loginCheckResult?.status).toBe('VERIFY_PASSWORD_CODE')
            expect(state.loginPassword).toBe('')

            state.loginCodeToken = '012345'
            await Restaurant.methods.submitRestaurantPasswordCode.call(state)
            expect(post).toHaveBeenNthCalledWith(3, '/api/homepage/restaurant/verify_password_code', {
                data: { school_id: 7, email: 'lunch@example.test', token_2fa: '012345' },
            })
            expect(state.handleRestaurantLoginResult).toHaveBeenLastCalledWith({ status: 'LOGGED_IN' })
        } finally {
            post.mockRestore()
        }
    })

    it('offers registration when the restaurant email is unknown', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Restaurant.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain('Anmelden/Registrieren')
        expect(source).not.toContain('@click="openRegisterDialog">Registrieren</v-btn>')
        expect(source).toContain("loginCheckResult?.status === 'REGISTER_REQUIRED'")
        expect(source).toContain('Möchten Sie sich registrieren?')
        expect(source).toContain(':disabled="loginLoading || loginCheckLoading"')
        expect(source).toContain('@click="handleLoginPrimaryAction"')
        expect(source).toContain('{{ loginPrimaryActionLabel }}')
        expect(source).toContain("return 'Registrieren'")
        expect(source).toContain('switchToRegisterDialog')
        expect(source).toContain('await this.switchToRegisterDialog()')
        expect(source).toContain("if (this.registerSource === 'new_user')")
        expect(source).toContain('await this.$nextTick()')
        expect(source).toContain("axios.post('/api/homepage/restaurant/register'")
        expect(source).toContain("axios.post('/api/homepage/restaurant/confirm_email'")
        expect(source).toContain('<div v-if="registerEmail" class="restaurant-login-email mb-3">')
        expect(source).toContain('<div class="restaurant-login-email__value">{{ registerEmail }}</div>')
        expect(source).toContain("registerSource === 'new_user'")
        expect(source).toContain("registerResult?.status === 'ENTER_USER_DATA'")
        expect(source).toContain("registerResult?.status !== 'REGISTERED'")
        expect(source).toContain('registerEmailToken')
        expect(source).toContain('registerConfirmationToken')
        expect(source).toContain('registerPasswordChoicePrompted')
        expect(source).toContain("Möchten Sie jetzt ein Passwort für spätere Anmeldungen festlegen?")
        expect(source).toContain("setRegisterPasswordIntent('yes')")
        expect(source).toContain("setRegisterPasswordIntent('no')")
        expect(source).toContain('registerShouldAskForPasswordInput')
        expect(source).toContain('label="Passwort"')
        expect(source).toContain(':rules="[required(), minLength(8), maxLength(255)]"')
        expect(source).toContain('password: this.registerShouldAskForPasswordInput ? this.registerPassword : null')
        expect(source).toContain('retryRestaurantRegistrationEmail')
        expect(source).toContain('handleRegisterPrimaryAction')
        expect(source).toContain('registerPrimaryActionLabel')
        expect(source).toContain('submitRestaurantRegistration')
        expect(source).toContain('openRegisterDialog() {')
        expect(source).toContain('this.openLoginDialog()')
        expect(source).toContain("return this.config?.restaurant?.new_users_must_confirm_email === true")
        expect(source).toContain('wird ein neuer lunch_user angelegt und direkt angemeldet')
    })

    it('shows the logged-in restaurant user and logout action', () => {
        const componentPath = resolve(process.cwd(), 'resources/js/pages/homepage/index/Restaurant.vue')
        const source = readFileSync(componentPath, 'utf8')

        expect(source).toContain('v-if="restaurantAuthUser" class="restaurant-auth-stack"')
        expect(source).toContain('<div class="restaurant-auth-card">')
        expect(source).toContain('{{ restaurantAuthDisplayName }}')
        expect(source).toContain('{{ restaurantAuthEmail }}')
        expect(source).toContain('E-Mail: {{ restaurantAuthEmail }}')
        expect(source).toContain('Sie sind angemeldet und können jetzt Menüs bestellen.')
        expect(source).toContain('openRestaurantPasswordDialog')
        expect(source).toContain("axios.post('/api/homepage/restaurant/change_password'")
        expect(source).toContain('Passwort ändern')
        expect(source).toContain('Passwort speichern')
        expect(source).toContain('>Abmelden</v-btn>')
        expect(source).toContain('logoutRestaurantUser')
        expect(source).toContain("return this.config?.auth_check === true ? this.config?.auth_user || null : null")
        expect(source).toContain("return this.restaurantAuthUser?.email?.trim?.() || ''")
        expect(source).toContain('await this.homepageStore.logout()')
    })
})

<template>
    <div
        class="login-page"
        :class="{
            'login-page--v4': showV4Preview,
            'login-page--focus': showV4Preview && previewLayout === 'focus',
            'login-page--2027': showV4Preview && previewLayout === '2027',
            'login-page--2028': showV4Preview && previewLayout === '2028',
        }"
        :data-admin-color-scheme="showV4Preview ? 'navy' : undefined">
        <!-- Animated Background (same as homepage) -->
        <div v-if="!showV4Preview" class="animated-bg">
            <div class="hero-bg-image"></div>
        </div>

        <div class="login-layout" v-if="config">
            <div class="login-shell">
                <!-- Header -->
                <header v-if="showV4Preview" class="login-v4-header">
                    <a href="/" class="login-v4-brand" aria-label="Schooltool – Startseite">
                        <img src="/storage/images/schooltool/schooltool-mark.svg" alt="" width="32" height="32" />
                        <span>schooltool<span class="login-v4-brand-dot">.</span></span>
                    </a>
                    <AdminLoginLayoutPicker v-model="previewLayout" />
                </header>
                <header v-else class="cloud-header">
                    <div class="cloud-header-left">
                        <div class="login-brand-link">
                            <img :src="'/storage/images/schooltool/schooltool-wordmark.svg'" alt="SchoolTool" class="st-header-logo" />
                        </div>

                    </div>
                </header>

                <!-- Login Card -->
                <div class="login-main">
                    <svg
                        v-if="showV4Preview && previewLayout === '2027'"
                        class="login-2027-art"
                        viewBox="0 0 1440 820"
                        preserveAspectRatio="xMidYMid slice"
                        aria-hidden="true"
                        focusable="false">
                        <defs>
                            <pattern id="login-2027-lines" width="5" height="5" patternUnits="userSpaceOnUse">
                                <path d="M.5 0v5" stroke="#151310" stroke-opacity=".48" />
                            </pattern>
                            <path
                                id="login-2027-fold"
                                d="M-98 812 278 350C398 203 500 222 608 308l105 84c65 52 117 44 179-28L1289-95h-86L845 313c-41 47-80 51-125 15l-104-84c-154-123-315-121-470 64L-274 812Z" />
                        </defs>
                        <path d="M0 217h1440M0 602h1440M274 0v820m892-820v820" fill="none" stroke="#e8e1ce" stroke-opacity=".13" />
                        <circle cx="1166" cy="602" r="152" fill="none" stroke="#e8e1ce" stroke-opacity=".32" />
                        <circle cx="274" cy="217" r="152" fill="none" stroke="#e8e1ce" stroke-opacity=".32" />
                        <g transform="translate(1440 820) rotate(180)">
                            <use href="#login-2027-fold" fill="#d9d3be" />
                            <use href="#login-2027-fold" fill="url(#login-2027-lines)" />
                        </g>
                        <use href="#login-2027-fold" fill="#fb6532" />
                        <use href="#login-2027-fold" fill="url(#login-2027-lines)" />
                        <path d="M274 205v24m-12-12h24m880 373v24m-12-12h24" stroke="#e8e1ce" />
                    </svg>
                    <div v-else-if="showV4Preview" class="login-v4-hero">
                        <svg
                            v-if="previewLayout === '2028'"
                            class="login-2028-art"
                            viewBox="0 0 640 330"
                            preserveAspectRatio="xMaxYMid slice"
                            aria-hidden="true"
                            focusable="false">
                            <defs>
                                <pattern id="login-2028-grid" width="32" height="32" patternUnits="userSpaceOnUse">
                                    <path d="M32 0H0v32" fill="none" stroke="#1b4b42" stroke-opacity=".19" />
                                </pattern>
                            </defs>
                            <path fill="url(#login-2028-grid)" d="M0 0h640v330H0z" />
                            <path d="M99 315 350 22l226 52-242 244Z" fill="#ecfdf5" fill-opacity=".72" />
                            <path d="m212 287 194-242 148 41-183 203Z" fill="#18554b" />
                            <path d="m406 45 47 9-190 234-51-1Z" fill="#0b332d" />
                            <path d="m207 218 212-22 158 44-229 36Z" fill="#e1fc64" />
                            <path d="m207 218 141 58 229-36v21l-229 36-141-61Z" fill="#3c796f" />
                            <path d="m314 191 152-169 97 25-145 148Z" fill="#fbfff9" />
                            <path d="m418 195 145-148v17L418 216l-104-12v-13Z" fill="#75ada3" />
                            <path d="M93 70h58m-29-29v58M582 304h24m-12-12v24" fill="none" stroke="#18554b" />
                            <circle cx="605" cy="106" r="13" fill="#e1fc64" stroke="#18554b" />
                        </svg>
                        <div v-else class="login-v4-art" aria-hidden="true">
                            <span class="login-v4-art-frame login-v4-art-frame--far"></span>
                            <span class="login-v4-art-frame login-v4-art-frame--near"></span>
                            <span class="login-v4-art-tile"></span>
                        </div>
                        <div class="login-v4-copy">
                            <p v-if="previewLayout !== 'original'" class="login-preview-eyebrow">Schooltool · Verwaltung</p>
                            <h1>Admin-Bereich</h1>
                            <p>Mehr Zeit für das Wesentliche.</p>
                        </div>
                    </div>
                    <div v-else class="login-hero-copy" aria-hidden="true">
                        <h2 class="login-hero-title">
                            <div>Mehr Zeit für das Wesentliche.</div>
                            <div class="mt-4"><span class="login-hero-title-accent">Admin-Bereich</span></div>
                        </h2>
                    </div>

                    <div class="login-card-wrap" :data-admin-color-scheme="showV4Preview ? 'petrol' : undefined">
                        <div class="login-card">
                    <div v-if="showV4Preview && previewLayout === '2027'" class="login-2027-card-heading">
                        <h1>Admin-Bereich</h1>
                    </div>
                    <!-- Logo -->
                    <div v-if="!showV4Preview" class="school-logo-area">
                        <img :src="'/storage/images/schooltool/schooltool-mark.svg'" alt="SchoolTool" class="st-card-mark hover" @click="homepage" />
                    </div>

                    <!-- Step: Enter Email -->
                    <div class="card-body" v-if="step == 'LOGIN_ENTER_EMAIL'">
                        <h2 class="step-title">Willkommen zurück</h2>
                        <p class="step-hint">Bitte die E-Mail-Adresse eingeben</p>
                        <v-form ref="form" v-model="is_valid" @submit.prevent="loginStepEmail()" class="mb-3">
                            <v-text-field
                                autofocus
                                v-model="data.email"
                                label="E-Mail"
                                variant="outlined"
                                density="comfortable"
                                :rules="[required(), mail()]"
                                data-testid="admin-login-email"
                                id="admin-login-email" />
                        </v-form>
                        <v-btn block color="success" flat size="large" data-testid="admin-login-continue-password" @click="loginStepEmail()" class="mb-4">Weiter</v-btn>
                        <div class="alt-actions">
                            <v-btn variant="text" size="small" color="#14293b" data-testid="admin-login-unknown-password" :disabled="!isPasswordUnknownAvailable" @click="passwordUnknown">Kennwort unbekannt</v-btn>
                            <template v-if="config.register_admin_allowed">
                                <span class="alt-sep">·</span>
                                <v-btn variant="text" size="small" color="success" data-testid="admin-login-register" @click="register">Neu registrieren</v-btn>
                            </template>
                        </div>
                        <v-alert
                            v-if="!isPasswordUnknownAvailable"
                            class="queue-down-hint-alert"
                            density="comfortable"
                            type="warning"
                            variant="tonal"
                            border="start">
                            !Anmelden ohne Kennwort derzeit nicht möglich
                        </v-alert>
                    </div>

                    <!-- Step: Select School -->
                    <div class="card-body" v-if="step == 'LOGIN_SELECT_SCHOOL'">
                        <h2 class="step-title">Schule auswählen</h2>
                        <p class="step-hint">Bitte die Schule auswählen</p>
                        <v-autocomplete
                            v-model="selected_school_id"
                            :items="data.schools"
                            item-title="long_name"
                            item-value="id"
                            label="Auswahl Schule"
                            variant="outlined"
                            density="comfortable"
                            data-testid="admin-login-school-select"
                            class="mb-3" />
                        <v-text-field v-if="!selected_school_id" v-model="manualSchoolId" label="Schul-ID für nicht gelistete Schulen" inputmode="numeric" />
                        <v-btn block color="success" flat size="large" data-testid="admin-login-continue-school" @click="loginStepSchool()" :disabled="!school && !validManualSchoolId" class="mb-3">Weiter</v-btn>
                        <v-btn block variant="text" color="warning" data-testid="admin-login-back-from-school" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <SpecialistSetup v-if="step === 'SPECIALIST_SETUP'" :invitation="setupInvitation"
                        @cancel="restartLogin" @completed="completeSpecialistSetup" />

                    <!-- Step: Enter Password -->
                    <div class="card-body" v-if="step == 'LOGIN_ENTER_PASSWORD'">
                        <h2 class="step-title">Kennwort eingeben</h2>
                        <v-alert v-if="setupCompleted" type="success" class="mb-3">
                            Kennwort gesetzt. Sie können sich jetzt anmelden.
                        </v-alert>
                        <p class="step-hint school-name">{{ data?.school?.long_name }}</p>
                        <p v-if="hopperLogin" class="step-hint mb-3">Hopp-Konto · {{ data.email }}</p>
                        <v-form ref="form" v-model="is_valid" @submit.prevent="loginStep2()" class="mb-3">
                            <v-text-field
                                autofocus
                                label="Kennwort"
                                variant="outlined"
                                density="comfortable"
                                :append-icon="is_password_visible ? 'mdi-eye' : 'mdi-eye-off'"
                                :type="is_password_visible ? 'text' : 'password'"
                                @click:append="() => (is_password_visible = !is_password_visible)"
                                :rules="[required(), minLength(8), maxLength(255)]"
                                v-model="data.password"
                                data-testid="admin-login-password"
                                id="admin-login-password" />
                            <v-checkbox
                                v-model="data.remember"
                                label="Angemeldet bleiben"
                                color="primary"
                                density="comfortable"
                                hide-details
                                class="mt-1"
                                data-testid="admin-login-remember"
                            />
                        </v-form>
                        <v-btn block color="success" flat size="large" data-testid="admin-login-submit-password" @click="loginStep2()" class="mb-3">Anmelden</v-btn>
                        <v-btn v-if="hopperLogin" block variant="text" data-testid="admin-login-hopp-unknown-password" :disabled="!isPasswordUnknownAvailable" @click="passwordUnknown">Kennwort unbekannt</v-btn>
                        <v-btn block variant="text" color="warning" data-testid="admin-login-back-from-password" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <!-- Step: Login Processing -->
                    <div class="card-body" v-if="step == 'LOGIN_PROCESSING'" data-testid="login-processing">
                        <div class="login-processing">
                            <v-progress-circular indeterminate color="success" size="48" width="4" class="mb-5" />
                            <h2 class="step-title text-center">Login wird durchgeführt</h2>
                            <p class="step-hint text-center mb-0">Bitte einen Moment Geduld …</p>
                        </div>
                    </div>

                    <!-- Step: Logout Processing -->
                    <div class="card-body" v-if="step == 'LOGOUT_PROCESSING'" data-testid="logout-processing">
                        <div class="login-processing">
                            <v-progress-circular indeterminate color="warning" size="48" width="4" class="mb-5" />
                            <h2 class="step-title text-center">Abmeldung wird durchgeführt</h2>
                            <p class="step-hint text-center mb-0">Bitte einen Moment Geduld …</p>
                        </div>
                    </div>

                    <!-- Step: Enter 2FA Token -->
                    <div class="card-body" v-if="step == 'LOGIN_ENTER_TOKEN'">
                        <h2 class="step-title">{{ data?.authenticator_enrollment ? 'E-Mail für die Einrichtung bestätigen' : 'Zwei-Faktor-Code' }}</h2>
                        <p class="step-hint school-name">{{ data?.school?.long_name }}</p>
                        <v-form ref="form" v-model="is_valid" @submit.prevent="loginStep3()">
                            <v-alert closable color="success" type="info" density="compact" text="Bitte prüfen Sie Ihre E-Mails" class="mb-3" />
                            <p class="step-hint">Bitte den Code laut E-Mail eingeben</p>
                            <v-otp-input autofocus v-model="data.token_2fa" data-testid="admin-login-token" id="admin-login-token" class="mb-3" />
                        </v-form>
                        <v-btn block color="success" flat size="large" data-testid="admin-login-submit-token" @click="loginStep3()" class="mb-3">Anmelden</v-btn>
                        <v-btn block variant="text" color="warning" data-testid="admin-login-back-from-token" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <div class="card-body" v-if="step === 'LOGIN_ENROLL_AUTHENTICATOR'">
                        <h2 class="step-title">Authenticator-App einrichten</h2>
                        <p class="step-hint">Scannen Sie den QR-Code mit Ihrer App oder geben Sie den Einrichtungsschlüssel ein.</p>
                        <div class="d-flex justify-center mb-3" v-html="enrollment.qrCode" />
                        <p class="text-center text-break mb-4"><code>{{ enrollment.manualKey }}</code></p>
                        <v-form @submit.prevent="submitAuthenticatorEnrollment">
                            <v-otp-input v-model="twoFactorCode" autofocus length="6" type="number" />
                            <v-btn block type="submit" color="success" :loading="adminStore.is_loading > 0">Einrichtung bestätigen</v-btn>
                        </v-form>
                        <v-btn block variant="text" color="warning" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <div class="card-body" v-if="step === 'LOGIN_SAVE_RECOVERY_CODES'">
                        <h2 class="step-title">Wiederherstellungscodes speichern</h2>
                        <p class="step-hint">Bewahren Sie diese Einmalcodes getrennt von Ihrer Authenticator-App auf.</p>
                        <ul class="pl-5 mb-4">
                            <li v-for="code in enrollment.recoveryCodes" :key="code"><code>{{ code }}</code></li>
                        </ul>
                        <v-btn block color="success" @click="finishAuthenticatorEnrollment">Weiter zu Schooltool</v-btn>
                    </div>

                    <!-- Step: Enter authenticator or recovery code -->
                    <div class="card-body" v-if="step == 'LOGIN_ENTER_TWO_FACTOR'">
                        <h2 class="step-title">Zwei-Faktor-Authentifizierung</h2>
                        <p class="step-hint school-name">{{ data?.school?.long_name }}</p>
                        <v-btn-toggle v-model="twoFactorMode" mandatory color="primary" variant="outlined" divided class="mb-4 w-100">
                            <v-btn v-if="data.passkey_required" value="passkey" class="flex-1-1">Passkey</v-btn>
                            <v-btn v-else value="code" class="flex-1-1">Authenticator-Code</v-btn>
                            <v-btn value="recovery" class="flex-1-1">Wiederherstellungscode</v-btn>
                        </v-btn-toggle>

                        <v-form v-if="twoFactorMode === 'code'" @submit.prevent="submitTwoFactorChallenge">
                            <p class="step-hint">Geben Sie den sechsstelligen Code aus Ihrer Authenticator-App ein.</p>
                            <v-otp-input
                                v-model="twoFactorCode"
                                autofocus
                                length="6"
                                type="number"
                                data-testid="admin-login-two-factor-code"
                                class="mb-3"
                                @finish="submitTwoFactorChallenge" />
                        </v-form>

                        <v-form v-else-if="twoFactorMode === 'recovery'" @submit.prevent="submitTwoFactorChallenge">
                            <v-text-field
                                v-model="recoveryCode"
                                autofocus
                                label="Wiederherstellungscode"
                                variant="outlined"
                                autocomplete="one-time-code"
                                data-testid="admin-login-recovery-code"
                                class="mb-3" />
                        </v-form>

                        <v-btn block color="success" flat size="large" data-testid="admin-login-submit-two-factor" @click="submitTwoFactorChallenge" class="mb-3">
                            Anmeldung abschließen
                        </v-btn>
                        <v-btn block variant="text" color="warning" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <!-- New Teacher: Select School -->
                    <div class="card-body" v-if="step == 'NEW_TEACHER_SELECT_SCHOOL'">
                        <h2 class="step-title">Neue:r Lehrer:in</h2>
                        <p class="step-hint">{{ data.email }}</p>
                        <p class="step-hint">Bitte die Schule auswählen</p>
                        <v-autocomplete
                            v-model="selected_school_id"
                            :items="data.schools"
                            item-title="long_name"
                            item-value="id"
                            label="Auswahl Schule"
                            variant="outlined"
                            density="comfortable"
                            class="mb-3" />
                        <v-text-field v-if="!selected_school_id" v-model="manualSchoolId" label="Schul-ID für nicht gelistete Schulen" inputmode="numeric" />
                        <v-btn block color="success" flat size="large" @click="newTeacherStepSchool"
                            :disabled="!school && !validManualSchoolId" class="mb-3">Weiter</v-btn>
                        <v-btn block variant="text" color="warning" @click="restartLogin">Zurück</v-btn>
                    </div>

                    <!-- New Teacher: Enter Code -->
                    <div class="card-body" v-if="step == 'NEW_TEACHER_INPUT_CODE' || step == 'NEW_TEACHER_TOKEN_WRONG'">
                        <h2 class="step-title">Neue:r Lehrer:in</h2>
                        <p class="step-hint">{{ data.email }}</p>
                        <v-alert v-if="step == 'NEW_TEACHER_TOKEN_WRONG'" closable type="error" density="compact" text="Der Code ist falsch oder abgelaufen." class="mb-3" />
                        <v-form ref="form" v-model="is_valid" @submit.prevent="newTeacherStepCode()">
                            <v-alert type="info" density="compact" text="Wenn für diese Schule eine Ersteinrichtung möglich ist, erhalten Sie einen Code per E-Mail." class="mb-3" />
                            <p class="step-hint">Bitte den Code laut E-Mail eingeben</p>
                            <v-otp-input autofocus v-model="data.token" class="mb-3" />
                            <v-text-field v-model="teacherActivationCode" label="Freigabecode der Schuladministration"
                                type="password" autocomplete="off" :maxlength="32" />
                            <v-checkbox v-model="teacherUsesAuthenticator" label="Authenticator-App für meine Anmeldung aktivieren" />
                            <v-text-field v-if="!teacherUsesAuthenticator" v-model="teacherPassword" label="Eigenes Kennwort"
                                type="password" autocomplete="new-password" />
                            <v-btn block color="success" flat size="large" type="submit">Konto einrichten</v-btn>
                        </v-form>
                        <v-btn block variant="text" color="warning" @click="restartLogin" class="mt-3">Zurück</v-btn>
                    </div>

                        </div>

                        <div class="card-version">{{ config.version }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import { consumeHopperLoginHint } from '@/helpers/hopperLogin'
import { adminLoginPasskey } from '@/helpers/adminPasskeys'
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminLoginLayoutPicker, { hasLocalAdminLoginPreview, resolveAdminLoginLayout } from './AdminLoginLayoutPicker.vue'
import SpecialistSetup from './SpecialistSetup.vue'

export default {
    setup() {
        return useValidationRulesSetup()
    },

    components: { AdminLoginLayoutPicker, SpecialistSetup },

    async beforeMount() {
        this.adminStore = useAdminStore()
        const hopperHint = consumeHopperLoginHint()

        if (this.$route.query.logout === '1') {
            this.step = 'LOGOUT_PROCESSING'
            if (await this.adminStore.executeLogout()) {
                window.location.replace('/admin/login')
                return
            }
            this.restartLogin()
            return
        }

        this.restartLogin()
        const invitation = /^#onboarding=(\d+)\.([a-z0-9]{48})$/i.exec(window.location.hash)
        if (invitation) {
            this.setupInvitation = { user_id: Number(invitation[1]), token: invitation[2] }
            history.replaceState(history.state, '', window.location.pathname + window.location.search)
            this.step = 'SPECIALIST_SETUP'
        } else if (hopperHint) {
            const school = { id: hopperHint.school_id, long_name: hopperHint.school_label }
            this.data.email = hopperHint.email
            this.data.schools = [school]
            this.data.school = school
            this.school = school
            this.selected_school_id = school.id
            this.hopperLogin = true
            this.step = 'LOGIN_ENTER_PASSWORD'
        }
    },

    data() {
        return {
            adminStore: null,
            showV4Preview: hasLocalAdminLoginPreview(),
            previewLayout: resolveAdminLoginLayout(this.$route.query.layout),
            is_valid: false,
            step: null,
            is_password_visible: false,
            twoFactorMode: 'code',
            twoFactorCode: '',
            emailConfirmationPassword: null,
            enrollment: null,
            teacherActivationCode: '',
            teacherPassword: '',
            teacherUsesAuthenticator: false,
            recoveryCode: '',
            manualSchoolId: '',
            setupInvitation: null,
            setupCompleted: false,
            hopperLogin: false,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config', 'is_loading', 'error', 'api_response', 'load_config', 'school', 'selected_school_id', 'data']),
        isPasswordUnknownAvailable() {
            return this.config?.health?.queue_working !== false
        },
        validManualSchoolId() {
            return /^[1-9]\d{0,14}$/.test(String(this.manualSchoolId))
        },
    },

    watch: {
        selected_school_id() {
            if (this.selected_school_id) {
                this.school = this.data.schools?.find((school) => school.id === this.selected_school_id) ?? null
                this.data.school = this.school
            } else {
                this.school = null
                this.data.school = null
            }
        },
    },

    methods: {
        async newTeacherStepEmail() {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) return

            if (!(await this.adminStore.newTeacherStepEmail({ step: 'NEW_TEACHER', email: this.data.email }))) return

            this.selected_school_id = null
            this.manualSchoolId = ''
            this.step = this.data.step
        },

        async newTeacherStepSchool() {
            if (!this.school && !this.validManualSchoolId) return
            if (!(await this.adminStore.newTeacherStepSchool({
                step: 'NEW_TEACHER_SELECT_SCHOOL',
                school_id: this.school?.id ?? Number(this.manualSchoolId),
                email: this.data.email,
            }))) return
            this.step = this.data.step
        },

        async newTeacherStepCode() {
            const token = String(this.data.token ?? '')
            if (!/^\d{6}$/.test(token)) return

            const activation_code = this.teacherActivationCode.trim().toLowerCase()
            if (!/^[a-f0-9]{32}$/.test(activation_code)) return
            if (!this.teacherUsesAuthenticator && !this.teacherPassword) return
            if (!(await this.adminStore.newTeacherStepCode({
                step: 'NEW_TEACHER_INPUT_CODE', school_id: this.data.school_id, email: this.data.email, token, activation_code,
                ...(!this.teacherUsesAuthenticator ? { password: this.teacherPassword } : {}),
            }))) return

            this.teacherPassword = ''
            if (this.data.step === 'LOGIN_SUCCESS') {
                window.location.replace('/admin')
                return
            }
            if (this.data.step === 'LOGIN_ENROLL_AUTHENTICATOR') {
                this.teacherActivationCode = ''
                this.enrollment = { qrCode: this.data.qr_code_svg, manualKey: this.data.manual_key, teacherEnrollment: true }
                this.step = 'LOGIN_ENROLL_AUTHENTICATOR'
                this.adminStore.data = null
                this.adminStore.api_response = null
                return
            }
            this.step = this.data.step
        },
        homepage() {
            window.location.href = '/'
        },

        passwordUnknown() {
            this.$router.push('/admin/unknown_password')
        },

        register() {
            this.$router.push('/admin/register')
        },

        restartLogin() {
            this.data ??= {}
            this.data.password = null
            this.data.token_2fa = null
            this.emailConfirmationPassword = null
            this.teacherActivationCode = ''
            this.teacherPassword = ''
            this.teacherUsesAuthenticator = false
            this.data.token = null
            this.twoFactorCode = ''
            this.enrollment = null
            this.recoveryCode = ''
            this.twoFactorMode = 'code'
            this.data.remember = true
            this.setupInvitation = null
            this.setupCompleted = false
            this.hopperLogin = false
            this.selected_school_id = null
            this.manualSchoolId = ''
            this.step = 'LOGIN_ENTER_EMAIL'
        },

        completeSpecialistSetup({ email, school_id }) {
            this.restartLogin()
            this.data.email = email
            this.data.school = { id: school_id }
            this.setupCompleted = true
            this.step = 'LOGIN_ENTER_PASSWORD'
        },

        loginStepSchool() {
            if (!this.school && !this.validManualSchoolId) return
            this.data.school = this.school ?? { id: Number(this.manualSchoolId) }
            this.step = 'LOGIN_ENTER_PASSWORD'
        },

        async loginStepEmail() {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) return
            const remember = typeof this.data?.remember === 'boolean' ? this.data.remember : true
            this.data.step = 'LOGIN_ENTER_EMAIL'
            if (!(await this.adminStore.loginStepEmail(this.data))) return

            if (!this.data.school) this.selected_school_id = null
            this.data.remember = remember
            this.step = this.data.step
        },

        async loginStep2() {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid || this.step !== 'LOGIN_ENTER_PASSWORD') return
            const password = this.data.password
            this.data.step = 'LOGIN_ENTER_PASSWORD'
            this.data.remember = !!this.data.remember
            this.step = 'LOGIN_PROCESSING'

            if (!(await this.adminStore.loginStep2(this.data))) {
                this.step = 'LOGIN_ENTER_PASSWORD'
                return
            }

            if (this.data.step == 'LOGIN_SUCCESS') {
                window.location.replace('/admin')
            } else if (this.data.step == 'LOGIN_ENTER_TWO_FACTOR') {
                this.data.password = null
                this.twoFactorMode = this.data.passkey_required ? 'passkey' : 'code'
                this.step = 'LOGIN_ENTER_TWO_FACTOR'
            } else {
                this.emailConfirmationPassword = password
                this.step = 'LOGIN_ENTER_TOKEN'
            }
        },

        async submitTwoFactorChallenge() {
            if (this.twoFactorMode === 'passkey') {
                this.step = 'LOGIN_PROCESSING'
                try {
                    const passkey = await adminLoginPasskey()
                    if (await this.adminStore.loginTwoFactorChallenge({ passkey })) window.location.replace('/admin')
                    else this.step = 'LOGIN_ENTER_TWO_FACTOR'
                } catch (error) {
                    this.error = error.response?.data?.message || error.message
                    this.step = 'LOGIN_ENTER_TWO_FACTOR'
                }
                return
            }
            const payload = this.twoFactorMode === 'recovery'
                ? { recovery_code: String(this.recoveryCode || '').trim() }
                : { code: String(this.twoFactorCode || '').replace(/\s+/g, '') }

            if (this.twoFactorMode === 'code' && !/^\d{6}$/.test(payload.code)) return
            if (this.twoFactorMode === 'recovery' && !payload.recovery_code) return

            this.step = 'LOGIN_PROCESSING'
            const response = await this.adminStore.loginTwoFactorChallenge(payload)
            this.twoFactorCode = ''
            this.recoveryCode = ''

            if (!response) {
                this.step = 'LOGIN_ENTER_TWO_FACTOR'
                return
            }

            window.location.replace('/admin')
        },

        async loginStep3() {
            if (this.step !== 'LOGIN_ENTER_TOKEN' || !this.emailConfirmationPassword) return

            const token = String(this.data.token_2fa ?? '')
            if (!/^\d{6}$/.test(token)) return

            this.step = 'LOGIN_PROCESSING'
            if (!(await this.adminStore.loginStep3({
                step: 'LOGIN_ENTER_TOKEN',
                email: this.data.email,
                school: this.data.school,
                password: this.emailConfirmationPassword,
                token_2fa: token,
                remember: Boolean(this.data.remember),
            }))) {
                this.step = 'LOGIN_ENTER_TOKEN'
                return
            }

            this.emailConfirmationPassword = null
            if (this.data.step == 'LOGIN_SUCCESS') {
                window.location.replace('/admin')
            } else if (this.data.step === 'LOGIN_ENROLL_AUTHENTICATOR') {
                this.enrollment = { qrCode: this.data.qr_code_svg, manualKey: this.data.manual_key }
                this.step = this.data.step
                this.adminStore.data = null
            } else {
                this.step = 'LOGIN_ENTER_TOKEN'
            }
        },

        async submitAuthenticatorEnrollment() {
            const code = String(this.twoFactorCode || '').replace(/\s+/g, '')
            if (!/^\d{6}$/.test(code) || this.adminStore.is_loading > 0) return

            const response = this.enrollment?.teacherEnrollment
                ? await this.adminStore.confirmAuthenticatorEnrollment(code, true)
                : await this.adminStore.confirmAuthenticatorEnrollment(code)
            this.twoFactorCode = ''
            if (!response) return

            this.enrollment = { recoveryCodes: response.recovery_codes }
            this.step = 'LOGIN_SAVE_RECOVERY_CODES'
        },

        finishAuthenticatorEnrollment() {
            this.enrollment = null
            window.location.replace('/admin')
        },
    },
}
</script>

<style scoped>
/* Base */
.login-page {
    min-height: 100vh;
    position: relative;
    background: #f7901e;
}

/* Animated Background */
.animated-bg {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    z-index: 0;
    pointer-events: none;
}

.hero-bg-image {
    position: absolute;
    inset: 0;
    background-image: url('../../../../images/backgrounds/cloudflare-hero-orange.svg');
    background-repeat: no-repeat;
    background-position: center top;
    background-size: cover;
}

.hero-bg-image::after {
    content: '';
    position: absolute;
    inset: 0;
    background: radial-gradient(650px 220px at 50% 16%, rgba(255, 220, 145, 0.16), transparent 70%),
        linear-gradient(180deg, rgba(255, 170, 68, 0.05), rgba(232, 103, 28, 0.05));
}

/* Layout */
.login-layout {
    position: relative;
    z-index: 1;
    min-height: 100vh;
    display: flex;
    justify-content: center;
    padding: 28px 20px 48px;
}

.login-shell {
    width: 100%;
    max-width: 1440px;
    min-height: calc(100vh - 76px);
    margin: 0 auto;
    display: flex;
    flex-direction: column;
}

/* Header (same as homepage) */
.cloud-header {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    width: 100%;
    gap: 12px;
    padding: 6px 4px;
    margin-bottom: 18px;
    animation: fadeInDown 0.6s ease-out;
}

.cloud-header-left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    flex-wrap: wrap;
}

.login-brand-link {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: default;
}

.st-header-logo {
    height: 28px;
    width: auto;
}

.cloud-header-nav {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-left: 34px;
}

.cloud-nav-item {
    display: inline-flex;
    align-items: center;
    gap: 0;
    border: 0;
    background: transparent;
    color: #233645;
    padding: 4px 8px;
    border-radius: 8px;
    font-size: 0.98rem;
    font-weight: 400;
    cursor: default;
    box-shadow: none;
    opacity: 0.95;
}

.cloud-nav-item:hover {
    background: rgba(255, 255, 255, 0.18);
}

@keyframes pulse-glow {
    0%,
    100% {
        box-shadow: 0 10px 40px rgba(58, 170, 53, 0.3);
    }
    50% {
        box-shadow: 0 10px 60px rgba(243, 146, 0, 0.4);
    }
}

/* Card Wrap */
.login-main {
    flex: 1;
    width: 100%;
    max-width: 1120px;
    margin: 0 auto;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 26px;
}

.login-card-wrap {
    width: 100%;
    max-width: 480px;
    animation: scaleIn 0.4s ease-out;
    flex-shrink: 0;
}

.login-hero-copy {
    position: relative;
    top: -150px;
    width: 100%;
    max-width: 900px;
    color: #14293b;
    text-align: center;
    margin-bottom: -150px;
    animation: fadeInUp 0.8s ease-out 0.1s both;
}

.login-hero-title {
    margin: 0;
    font-size: clamp(2.1rem, 4.8vw, 4.1rem);
    line-height: 0.98;
    letter-spacing: 0.015em;
    font-weight: 700;
    color: #10263a;
    text-shadow: 0 8px 22px rgba(27, 15, 6, 0.12);
}

.login-hero-title-accent {
    color: #fff;
}

/* Card */
.login-card {
    background: white;
    border-radius: 24px;
    box-shadow:
        0 24px 60px rgba(68, 33, 4, 0.2),
        0 4px 16px rgba(68, 33, 4, 0.1);
    border: 1px solid rgba(255, 255, 255, 0.5);
    overflow: hidden;
}

/* School Logo */
.school-logo-area {
    padding: 24px 28px 0;
    display: flex;
    align-items: center;
}

.school-logo {
    max-height: 56px;
    max-width: 180px;
    object-fit: contain;
}

.st-card-mark {
    width: 48px;
    height: 48px;
}

/* Card Body */
.card-body {
    padding: 24px 28px 28px;
}

/* Step Title & Hint */
.step-title {
    font-size: 1.45rem;
    font-weight: 700;
    color: #10263a;
    margin: 0 0 6px 0;
    line-height: 1.2;
}

.step-hint {
    font-size: 0.92rem;
    color: rgba(16, 38, 58, 0.65);
    margin: 0 0 16px 0;
    line-height: 1.4;
}

.step-hint.school-name {
    font-weight: 600;
    color: #10263a;
}

/* Alt Actions */
.alt-actions {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 2px;
}

.alt-sep {
    color: rgba(16, 38, 58, 0.3);
    font-size: 0.9rem;
    line-height: 1;
}

.queue-down-hint-alert {
    margin: 10px 0 0;
}

.login-processing {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 32px 0 16px;
}

/* Version */
.card-version {
    text-align: center;
    font-size: 0.75rem;
    color: rgba(255, 255, 255, 0.6);
    margin-top: 14px;
    margin-bottom: 2px;
}

/* Animations */
@keyframes fadeInDown {
    from {
        opacity: 0;
        transform: translateY(-20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@keyframes scaleIn {
    from {
        opacity: 0;
        transform: scale(0.96);
    }
    to {
        opacity: 1;
        transform: scale(1);
    }
}

@keyframes fadeInUp {
    from {
        opacity: 0;
        transform: translateY(24px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@media (max-width: 1400px) {
    .login-hero-copy {
        top: -120px;
        margin-bottom: -120px;
        max-width: 780px;
    }
}

@media (max-width: 1200px) {
    .login-hero-copy {
        top: -80px;
        margin-bottom: -80px;
        max-width: 720px;
    }

    .login-hero-title {
        font-size: clamp(1.9rem, 4.1vw, 3.2rem);
    }
}

@media (max-width: 1100px) {
    .login-main {
        justify-content: center;
        align-items: center;
    }

    .login-hero-copy {
        top: -40px;
        margin-bottom: -40px;
        max-width: 640px;
    }

    .login-hero-title {
        font-size: clamp(1.7rem, 3.8vw, 2.6rem);
    }
}

@media (max-width: 860px) {
    .login-main {
        gap: 16px;
    }

    .login-hero-copy {
        display: block;
        top: -18px;
        margin-bottom: -18px;
        max-width: 560px;
    }

    .login-hero-title {
        font-size: clamp(1.35rem, 4.8vw, 2rem);
        line-height: 1.02;
    }
}

/* Responsive */
@media (max-width: 600px) {
    .login-layout {
        padding: 20px 16px 40px;
    }

    .login-shell {
        min-height: calc(100vh - 60px);
    }

    .login-main {
        max-width: 100%;
        gap: 12px;
    }

    .login-hero-copy {
        top: 0;
        margin-bottom: 2px;
        max-width: 100%;
    }

    .login-hero-title {
        font-size: 1.35rem;
        line-height: 1.05;
        letter-spacing: 0.01em;
    }

    .cloud-header {
        margin-bottom: 12px;
    }

    .cloud-header-nav {
        margin-left: 14px;
        gap: 10px;
    }

    .cloud-nav-item {
        font-size: 0.92rem;
    }

    .school-logo-area {
        padding: 20px 20px 0;
    }

    .card-body {
        padding: 20px;
    }

    .login-card {
        border-radius: 20px;
    }
}
.login-page--v4 {
    --login-v4-gutter: clamp(18px, 5vw, 72px);
    min-height: 100svh;
    background:
        radial-gradient(ellipse at 18% 22%, #285d64 0%, transparent 52%),
        linear-gradient(125deg, var(--v4-hero) 0%, var(--v4-canvas) 75%);
    color: var(--v4-ink);
}

.login-page--v4 .login-layout {
    min-height: 100svh;
    padding: 0 var(--login-v4-gutter);
}

.login-page--v4 .login-shell {
    max-width: 1264px;
    min-height: 100svh;
}

.login-v4-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 24px;
    min-height: 81px;
    padding-block: 10px;
    border-bottom: 1px solid var(--v4-hero-grid);
}

.login-v4-brand {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    color: inherit;
    font-size: 1.4rem;
    font-weight: 750;
    letter-spacing: -0.035em;
    text-decoration: none;
}

.login-v4-brand:focus-visible {
    outline: 2px solid var(--v4-emphasis);
    outline-offset: 6px;
}

.login-v4-brand-dot { color: #ff812f; }

.login-page--v4 .login-main {
    display: grid;
    grid-template-columns: minmax(0, 1.24fr) minmax(0, 0.88fr);
    gap: clamp(30px, 6vw, 92px);
    max-width: none;
    padding-block: clamp(26px, 5vh, 68px);
}

.login-v4-hero { min-width: 0; }

.login-v4-art {
    position: relative;
    isolation: isolate;
    display: grid;
    place-items: center;
    height: clamp(250px, 37vw, 410px);
    overflow: hidden;
    border: 1px solid var(--v4-hero-grid);
    border-radius: 22px;
    background:
        radial-gradient(ellipse at 52% 46%, #37767b92, transparent 62%),
        linear-gradient(152deg, #1d394e, #112536 76%);
}

.login-v4-art::before {
    position: absolute;
    inset: 0;
    z-index: -1;
    background:
        repeating-linear-gradient(90deg, transparent 0 39px, #bce7e61c 39px 40px),
        repeating-linear-gradient(0deg, transparent 0 39px, #bce7e61c 39px 40px);
    mask-image: radial-gradient(ellipse, #000 32%, transparent 86%);
    content: '';
}

.login-v4-art-frame,
.login-v4-art-tile {
    position: absolute;
    width: clamp(116px, 19vw, 245px);
    aspect-ratio: 1;
    border-radius: 17%;
    transform: translate(var(--tile-x, 0), var(--tile-y, 0)) rotate(-16deg) skewY(4deg);
}

.login-v4-art-frame--far {
    --tile-x: 29%;
    --tile-y: -18%;
    border: 1px solid #82c9bf63;
    background: linear-gradient(150deg, #80c4b62e, #356c6612);
}

.login-v4-art-frame--near {
    --tile-x: -28%;
    --tile-y: 16%;
    border: 1px solid #89c9e06e;
    background: linear-gradient(150deg, #83b4cb3e, #3552721a);
}

.login-v4-art-tile {
    display: grid;
    place-items: center;
    border: 1px solid #a9ddd079;
    background: linear-gradient(148deg, #3a5f62 0%, #16373a 53%, #112c35 100%);
    box-shadow: inset 0 1px #e4fff33b, inset 0 -7px #101f2966, 12px 25px 48px #080f1c99;
}

.login-v4-art-tile::after {
    width: 43%;
    aspect-ratio: 1;
    border: 1px solid #ffbc79;
    border-radius: 9%;
    background: linear-gradient(143deg, #ffae5d, #ff751f 49%, #ed5718);
    box-shadow: 0 7px 0 #9c3d20, 0 10px 24px #ff761961, inset 0 1px #fff2d88c;
    content: '';
}

.login-v4-copy { margin-top: clamp(16px, 3vw, 30px); }

.login-v4-copy h1 {
    margin: 0;
    color: var(--v4-ink);
    font-size: clamp(2.2rem, 5.3vw, 4.7rem);
    font-weight: 750;
    line-height: 1.02;
    letter-spacing: -0.055em;
}

.login-v4-copy p {
    margin: 10px 0 0;
    color: var(--v4-hero-muted);
    font-size: clamp(1rem, 1.8vw, 1.35rem);
    line-height: 1.45;
}

.login-page--v4 .login-card-wrap {
    justify-self: center;
    max-width: 440px;
    animation: none;
}

.login-page--v4 .login-card {
    border: 1px solid var(--v4-line);
    border-radius: 18px;
    color: var(--v4-ink);
    background: var(--v4-card);
    box-shadow: 0 24px 64px #0a162b6b;
}

.login-page--v4 .card-body { padding: clamp(23px, 4vw, 36px); }
.login-page--v4 .step-title { color: var(--v4-ink); }
.login-page--v4 .step-hint { color: var(--v4-muted); }
.login-page--v4 .login-card :deep(.v-field--variant-outlined) { border-radius: 8px; }
.login-page--v4 .login-card :deep(.v-btn.bg-success) { background: var(--v4-emphasis) !important; color: #fff !important; }
.login-page--v4 .card-version { color: var(--v4-hero-muted, #dbeaff); }

@media (max-width: 760px) {
    .login-v4-header { min-height: 62px; }

    .login-page--v4 .login-main {
        grid-template-columns: minmax(0, 1fr);
        align-content: center;
        gap: 24px;
        max-width: 480px;
    }

    .login-v4-art { height: clamp(120px, 28vw, 205px); border-radius: 14px; }
    .login-v4-art-frame,
    .login-v4-art-tile { width: clamp(68px, 16vw, 128px); }
    .login-v4-copy p { margin-top: 6px; }
}
</style>

<style scoped src="./admin-login-preview.css"></style>

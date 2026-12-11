<template>
    <!-- NUR FÜR SUPER_ADMIN -->
    <v-col cols="12" v-if="config.roles.includes('super_admin')">
        <div class="sa-overview-grid">
            <section class="sa-card sa-card-school">
                <div class="sa-card-head">
                    <div>
                        <div class="sa-card-eyebrow">Aktive Schule</div>
                        <h3 class="sa-card-title">{{ effectiveSchool.long_name || effectiveSchool.short_name || 'Schule' }}</h3>
                    </div>
                    <v-btn
                        v-if="action == ''"
                        color="white"
                        variant="flat"
                        rounded="xl"
                        class="sa-switch-btn"
                        prepend-icon="mdi-swap-horizontal"
                        @click="openSwitchSchool">
                        Schule wechseln
                    </v-btn>
                </div>

                <template v-if="action == ''">
                    <div class="sa-school-block">
                        <div class="sa-school-avatar" :title="effectiveSchool.short_name || effectiveSchool.long_name || 'Schule'">
                            {{ effectiveSchool.short_name || effectiveSchool.long_name || 'Schule' }}
                        </div>
                        <div class="sa-school-copy">
                            <div class="sa-school-name">{{ effectiveSchool.long_name || '-' }}</div>
                            <div class="sa-school-short">{{ effectiveSchool.short_name || '-' }}</div>
                            <div class="sa-school-email" v-if="effectiveSchool.email">✉ {{ effectiveSchool.email }}</div>
                        </div>
                    </div>

                    <div class="sa-kpi-grid" v-if="!hideDetails">
                        <div class="sa-kpi-card">
                            <div class="sa-kpi-label">Lizenzen aktiv</div>
                            <div class="sa-kpi-value">{{ activeLicenceCount }}</div>
                            <div class="sa-kpi-sub" v-if="expiredLicenceCount > 0">{{ expiredLicenceCount }} abgelaufen</div>
                            <div class="sa-kpi-sub" v-else>Keine abgelaufen</div>
                        </div>
                        <div class="sa-kpi-card">
                            <div class="sa-kpi-label">Admins</div>
                            <div class="sa-kpi-value">{{ (school_admins || []).length }}</div>
                            <div class="sa-kpi-sub">zugeordnet</div>
                        </div>
                        <div class="sa-kpi-card">
                            <div class="sa-kpi-label">Auswahl</div>
                            <div class="sa-kpi-value">{{ (switchable_schools || []).length }}</div>
                            <div class="sa-kpi-sub">wechselbare Schulen</div>
                        </div>
                    </div>
                </template>

                <div v-else-if="action == 'switch_school'" class="sa-switch-shell">
                    <div class="sa-inline-banner">Schule wechseln</div>
                    <v-form ref="form" v-model="is_valid" @submit.prevent="doSwitch(selected_school_id)">
                        <v-autocomplete
                            v-model="selected_school_id"
                            :items="switchable_schools"
                            item-title="long_name"
                            item-value="id"
                            label="Schule des eigenen Kontos"
                            variant="outlined"
                            hide-details="auto"
                            class="mt-3"
                            v-if="switchable_schools" />
                        <div class="text-caption mt-2">Verknüpfen Sie Ihre Konten zuerst unter „Hopp“.</div>

                        <div class="d-flex flex-row align-center justify-space-between mt-4 ga-2">
                            <v-btn color="warning" variant="tonal" rounded="lg" @click="action = ''">Abbruch</v-btn>
                            <v-btn color="primary" variant="flat" rounded="lg" type="submit" :disabled="!selected_school_id">Wechseln</v-btn>
                        </div>
                    </v-form>
                </div>
            </section>

            <section class="sa-card sa-card-licences" v-if="action == '' && !hideDetails">
                <div class="sa-card-head">
                    <div>
                        <div class="sa-card-eyebrow">Abrechnung / Zugriff</div>
                        <h3 class="sa-card-title">Lizenzen</h3>
                    </div>
                </div>

                <div class="sa-list" v-if="school_licences && school_licences.length > 0">
                    <div v-for="licence in school_licences" :key="licence.id" class="sa-list-item sa-licence-item">
                        <div class="sa-licence-main">
                            <div class="sa-licence-left">
                                <span class="sa-status-dot" :class="isLicenceActive(licence) ? 'is-success' : 'is-error'"></span>
                                <div>
                                    <div class="sa-item-title">{{ licence.name }}</div>
                                    <div class="sa-item-sub" v-if="licence.long_name">{{ licence.long_name }}</div>
                                </div>
                            </div>
                            <div class="sa-licence-right">
                                <div class="sa-item-meta">{{ licenceValidityText(licence) }}</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div v-else class="sa-empty">Keine gültigen Lizenzen</div>
            </section>

            <section class="sa-card sa-card-admins" v-if="action == '' && !hideDetails">
                <div class="sa-card-head">
                    <div>
                        <div class="sa-card-eyebrow">Team</div>
                        <h3 class="sa-card-title">Admins</h3>
                    </div>
                    <v-btn v-if="config?.selected_schoolyear?.id" variant="tonal" prepend-icon="mdi-account-plus-outline" @click="addAdmin">
                        Admin hinzufügen
                    </v-btn>
                </div>

                <div class="sa-list" v-if="school_admins && school_admins.length > 0">
                    <div v-for="admin in school_admins" :key="admin.id" class="sa-list-item sa-admin-item">
                        <div class="sa-user-avatar" :class="{ 'is-short-name': !!adminBadgeShortName(admin) }" :title="adminBadgeText(admin)">
                            {{ adminBadgeText(admin) }}
                        </div>
                        <div class="sa-admin-copy">
                            <div class="sa-item-title">{{ admin.last_name + ' ' + admin.first_name }}</div>
                            <div class="sa-item-sub">{{ admin.email }}</div>
                            <div class="sa-role-list">
                                <span v-for="role in admin.roles || []" :key="`${admin.id}-${role}`" class="sa-role-pill">{{ role }}</span>
                            </div>
                        </div>
                        <v-btn
                            v-if="admin.id !== 1 && admin.id !== config?.user?.id && revocableRoles(admin).length"
                            variant="text"
                            prepend-icon="mdi-shield-edit-outline"
                            @click="deleteAdmin(admin)">
                            Verwalten
                        </v-btn>
                    </div>
                </div>
                <div v-else class="sa-empty">Keine Admins zugeordnet</div>
            </section>
        </div>

        <v-dialog :model-value="admin_dialog !== ''" persistent max-width="540">
            <v-card rounded="xl">
                <v-card-title>{{ admin_dialog === 'create' ? 'Schuladmin hinzufügen' : 'Schuladmin verwalten' }}</v-card-title>
                <v-form ref="adminForm" @submit.prevent="prepareAdminChange">
                    <v-card-text>
                        <p class="mb-3">{{ config?.selected_school?.long_name }} (Nr. {{ config?.selected_school?.id }})</p>
                        <template v-if="admin_dialog === 'create'">
                            <v-text-field v-model="data.last_name" label="Nachname" :rules="[value => !!value || 'Nachname eingeben.']" />
                            <v-text-field v-model="data.first_name" label="Vorname" />
                            <v-text-field v-model="data.email" label="E-Mail-Adresse" type="email" :rules="[value => !!value || 'E-Mail-Adresse eingeben.']" />
                            <v-select v-model="selected_roles" :items="schoolAdminRoles" label="Rollen" multiple chips />
                        </template>
                        <template v-else-if="admin">
                            <p>{{ admin.first_name }} {{ admin.last_name }} · {{ admin.email }} (Konto {{ admin.id }})</p>
                            <v-select v-model="selected_roles" :items="revocableRoles(admin)" label="Rollen entziehen" multiple chips :disabled="is_delete_complete" />
                            <v-checkbox
                                v-if="revocableRoles(admin).length === admin.roles.length"
                                v-model="is_delete_complete"
                                label="Konto vollständig löschen"
                                hide-details />
                            <p v-if="is_delete_complete" class="mt-2">Das Konto und alle aufgeführten Rollen werden gelöscht.</p>
                        </template>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer />
                        <v-btn variant="text" @click="admin_dialog = ''">Abbrechen</v-btn>
                        <v-btn type="submit" color="primary" variant="flat" :disabled="!is_delete_complete && selected_roles.length === 0">Weiter</v-btn>
                    </v-card-actions>
                </v-form>
            </v-card>
        </v-dialog>
        <ProfileSecurityConfirmation
            v-model="confirmation_open"
            purpose="school-admin-change"
            :context="pending_admin_change?.context"
            :target-id="pending_admin_change?.targetId"
            :title="adminConfirmationTitle"
            @confirmed="applyAdminChange" />
        <SchoolAdminSetupPassword :details="setup_details" @close="setup_details = null" />
    </v-col>
</template>
<script>
import { useValidationRulesSetup } from '@/helpers/rules'
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'

import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useLicenceStore } from '@/stores/admin/LicenceStore'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import SchoolAdminSetupPassword from './SchoolAdminSetupPassword.vue'

export default {
    props: {
        hideDetails: {
            type: Boolean,
            default: false,
        },
    },

    setup() {
        return useValidationRulesSetup()
    },

    components: { ProfileSecurityConfirmation, SchoolAdminSetupPassword },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.schoolStore = useSchoolStore()
        this.licenceStore = useLicenceStore()

        if (this.config.roles.includes('super_admin')) {
            await this.schoolStore.loadSwitchableSchools()
            if (this.config.selected_school.id) await this.schoolStore.loadSchoolInfos(this.config.selected_school.id)
            await this.licenceStore.loadLicences()
            await this.adminStore.loadRoles()
            if (['add_admin', 'delete_admin', 'add_licence'].includes(this.action)) {
                this.action = ''
            }
        }
    },

    unmounted() {},

    data() {
        return {
            adminStore: null,
            schoolStore: null,
            selected_school_id: null,
            is_valid: false,
            selected_licence_id: null,
            data: {},
            selected_roles: [],
            admin: null,
            is_delete_complete: false,
            admin_dialog: '',
            confirmation_open: false,
            pending_admin_change: null,
            setup_details: null,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['action', 'config', 'roles', 'main_action']),
        ...mapWritableState(useSchoolStore, ['selected_school', 'switchable_schools', 'school_licences', 'school_admins', 'teachers']),
        ...mapWritableState(useLicenceStore, ['licences']),
        effectiveSchool() {
            return this.selected_school && Object.keys(this.selected_school).length ? this.selected_school : this.config?.selected_school || {}
        },
        schoolAdminRoles() {
            return ['super_admin', 'admin', 'register_admin', 'teaching_admin', 'materials_admin', 'lunch_admin', 'studentstimetables_admin']
        },
        adminConfirmationTitle() {
            const change = this.pending_admin_change?.context
            if (change?.action === 'create') return 'Schuladmin hinzufügen'
            return change?.action === 'delete' ? 'Konto löschen' : 'Rollen entziehen'
        },
        activeLicenceCount() {
            return (this.school_licences || []).filter((licence) => this.isLicenceActive(licence)).length
        },
        expiredLicenceCount() {
            return (this.school_licences || []).filter((licence) => !this.isLicenceActive(licence)).length
        },
    },

    methods: {
        async openSwitchSchool() {
            this.selected_school_id = null
            this.action = 'switch_school'
            await this.schoolStore.loadSwitchableSchools()
        },
        revocableRoles(admin) {
            return (admin.roles || []).filter(role => role !== 'super_admin' && this.schoolAdminRoles.includes(role))
        },
        addAdmin() {
            this.data = {}
            this.selected_roles = []
            this.is_delete_complete = false
            this.admin_dialog = 'create'
        },
        deleteAdmin(admin) {
            this.admin = admin
            this.is_delete_complete = false
            this.selected_roles = this.revocableRoles(admin)
            this.admin_dialog = 'change'
        },
        async prepareAdminChange() {
            const result = await this.$refs.adminForm.validate()
            if (!result.valid) return
            const school_id = this.config.selected_school.id
            if (this.admin_dialog === 'create') {
                this.pending_admin_change = {
                    targetId: null,
                    context: {
                        action: 'create',
                        school_id,
                        schoolyear_id: this.config.selected_schoolyear.id,
                        data: { ...this.data },
                        roles: [...this.selected_roles],
                    },
                }
            } else {
                this.pending_admin_change = {
                    targetId: this.admin.id,
                    context: {
                        action: this.is_delete_complete ? 'delete' : 'revoke',
                        school_id,
                        account_email: this.admin.email ?? null,
                        roles: [...(this.is_delete_complete ? this.admin.roles : this.selected_roles)],
                    },
                }
            }
            this.confirmation_open = true
        },
        async applyAdminChange() {
            const { targetId, context } = this.pending_admin_change
            if (context.action === 'create') {
                const { action, ...data } = context
                const setup = await this.schoolStore.addAdmin(data)
                if (!setup) return
                this.setup_details = setup
            } else if (!(await this.schoolStore.deleteAdmin({ ...context, admin_id: targetId }))) {
                return
            }
            this.admin_dialog = ''
            this.pending_admin_change = null
            await this.schoolStore.loadSchoolInfos(context.school_id)
        },

        async deleteLicence(school_licence_id) {
            await this.schoolStore.deleteLicence(school_licence_id)
        },

        async doSwitch(schoolId) {
            if (!schoolId) return
            if (!(await this.schoolStore.switchSchool(schoolId))) return
            const nextConfig = await this.adminStore.loadConfig({ navigationOnly: true })
            window.location.assign(nextConfig?.roles?.includes('super_admin') ? this.$route.fullPath : '/admin')
        },

        async doAddLicence(data) {
            this.is_valid = false
            await this.$refs.form.validate()
            if (!this.is_valid) return

            if (!(await this.schoolStore.addLicence(data))) return
            this.action = ''
        },
        localDateKey(date = new Date()) {
            const year = date.getFullYear()
            const month = String(date.getMonth() + 1).padStart(2, '0')
            const day = String(date.getDate()).padStart(2, '0')
            return `${year}-${month}-${day}`
        },
        isSchoolLicenceNotNeeded(licence) {
            const model = this.normalizeLicenceModel(licence?.licence_model || null)
            return model.school_licence_required === false
        },
        isLicenceActive(licence) {
            if (this.isSchoolLicenceNotNeeded(licence)) return true
            const validUntil = licence?.valid_until
            if (!validUntil) return true
            return String(validUntil) >= this.localDateKey()
        },
        licenceValidityText(licence) {
            if (this.isSchoolLicenceNotNeeded(licence)) return 'nicht erforderlich'
            if (this.isLicenceActive(licence)) return licence?.valid_until ? `aktiv bis ${licence.valid_until}` : 'aktiv (unbegrenzt)'
            return licence?.valid_until ? `${licence.valid_until} (abgelaufen)` : 'abgelaufen'
        },
        normalizeLicenceModel(licenceModel) {
            const fallback = {
                school_licence_required: true,
                affected_roles: [],
                user_licence_required_by_role: {},
            }

            if (typeof licenceModel === 'string') {
                try {
                    licenceModel = JSON.parse(licenceModel)
                } catch (_) {
                    return fallback
                }
            }

            if (!licenceModel || typeof licenceModel !== 'object') return fallback

            return {
                school_licence_required: this.toBool(licenceModel.school_licence_required, true),
                affected_roles: Array.isArray(licenceModel.affected_roles) ? licenceModel.affected_roles : [],
                user_licence_required_by_role:
                    licenceModel.user_licence_required_by_role && typeof licenceModel.user_licence_required_by_role === 'object'
                        ? licenceModel.user_licence_required_by_role
                        : {},
            }
        },
        toBool(value, fallback = false) {
            if (typeof value === 'boolean') return value
            if (typeof value === 'number') return value === 1
            if (typeof value === 'string') {
                const normalized = value.trim().toLowerCase()
                if (['1', 'true', 'yes', 'ja'].includes(normalized)) return true
                if (['0', 'false', 'no', 'nein'].includes(normalized)) return false
            }
            return fallback
        },
        adminBadgeShortName(admin) {
            const shortName = String(admin?.short ?? admin?.short_name ?? '').trim()
            return shortName || ''
        },
        adminBadgeText(admin) {
            const shortName = this.adminBadgeShortName(admin)
            if (shortName) return shortName
            return ((admin?.first_name || '').slice(0, 1) + (admin?.last_name || '').slice(0, 1)).toUpperCase()
        },
    },
}
</script>
<style scoped src="../../../../../css/admin-overview-card-foundation.css"></style>
<style scoped src="../../../../../css/admin-superadmin-overview-cards.css"></style>

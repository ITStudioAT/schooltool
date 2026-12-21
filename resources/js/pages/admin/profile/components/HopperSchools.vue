<template>
    <div class="hopper-grid">
        <v-card rounded="xl" class="hopper-card" flat>
            <v-card-text class="pa-5">
                <div class="hopper-card__header mb-4">
                    <div class="hopper-card__header-icon-wrap">
                        <v-icon size="20" icon="mdi-account-switch-outline" />
                    </div>
                    <div>
                        <div class="hopper-card__header-title">Gespeicherte Hopper-Schulen</div>
                        <div class="hopper-card__header-sub">Konten für den schnellen Wechsel zwischen Schulen.</div>
                    </div>
                </div>

                <div v-if="hopper_accounts.length > 0" class="hopper-list">
                    <div v-for="account in hopper_accounts" :key="`hopper-account-${account.id}`" class="hopper-item">
                        <div class="hopper-item__copy">
                            <div class="hopper-item__title">{{ account.full_name || account.email }}</div>
                            <div class="hopper-item__meta">{{ account.email }}</div>
                            <div class="hopper-item__school">{{ account.school_label }}</div>
                        </div>

                        <div class="hopper-item__actions">
                            <v-btn color="primary" variant="flat" rounded="lg" size="small" @click="switchAccount(account)">
                                Wechseln
                            </v-btn>
                            <v-btn color="warning" variant="tonal" rounded="lg" size="small" @click="removeAccount(account)">
                                Entfernen
                            </v-btn>
                        </div>
                    </div>
                </div>

                <div v-else class="hopper-empty">
                    Noch keine Hopper-Konten gespeichert.
                </div>
            </v-card-text>

            <v-card-actions class="pa-5 pt-0">
                <v-btn color="primary" variant="flat" rounded="lg" @click="openAddForm">
                    <v-icon size="16" class="mr-1">mdi-plus</v-icon>
                    Konto hinzufügen
                </v-btn>
            </v-card-actions>
        </v-card>

        <v-card v-if="show_add_form" rounded="xl" class="hopper-card" flat>
            <v-card-text class="pa-5">
                <div class="hopper-card__header mb-4">
                    <div class="hopper-card__header-icon-wrap hopper-card__header-icon-wrap--accent">
                        <v-icon size="20" icon="mdi-account-search-outline" />
                    </div>
                    <div>
                        <div class="hopper-card__header-title">Hopper-Konto hinzufügen</div>
                        <div class="hopper-card__header-sub">E-Mail-Adresse und Schule des Zielkontos eingeben. Die Verknüpfung wird bei der Anmeldung im Zielkonto bestätigt.</div>
                    </div>
                </div>

                <v-form @submit.prevent="saveAccount">
                    <v-text-field
                        v-model="email"
                        variant="outlined"
                        density="comfortable"
                        rounded="lg"
                        type="email"
                        label="E-Mail-Adresse des Zielkontos"
                        prepend-inner-icon="mdi-email-outline"
                        class="mb-3" />

                    <v-autocomplete
                        v-if="!use_manual_school"
                        v-model="selected_school_id"
                        :items="hopper_enrollment_schools"
                        item-title="long_name"
                        item-value="id"
                        variant="outlined"
                        density="comfortable"
                        rounded="lg"
                        label="Auswahl Schule"
                        hide-details="auto" />
                    <v-text-field
                        v-else
                        v-model="manual_school_id"
                        variant="outlined"
                        density="comfortable"
                        rounded="lg"
                        label="Schulnummer"
                        inputmode="numeric"
                        maxlength="15"
                        hide-details="auto" />

                    <v-btn type="button" variant="text" size="small" @click="use_manual_school = !use_manual_school">
                        {{ use_manual_school ? 'Schule aus Liste wählen' : 'Schulnummer eingeben' }}
                    </v-btn>
                </v-form>
            </v-card-text>

            <v-card-actions class="pa-5 pt-0 ga-2">
                <v-btn color="success" variant="flat" rounded="lg" :loading="saving" :disabled="!targetSchoolId || !email.trim()" @click="saveAccount" class="flex-1-1">
                    Verknüpfen
                </v-btn>
                <v-btn color="warning" variant="text" rounded="lg" @click="cancelAddForm" class="flex-1-1">
                    Abbruch
                </v-btn>
            </v-card-actions>
        </v-card>
        <ProfileSecurityConfirmation
            v-model="linkConfirmationOpen"
            purpose="hopper-link"
            title="Hopp-Verknüpfung bestätigen"
            :context="pendingLink"
            @confirmed="submitLink">
            <p class="mb-3">Bestätigen Sie Ihr Ausgangskonto. Danach melden Sie sich im Zielkonto an.</p>
        </ProfileSecurityConfirmation>
    </div>
</template>

<script>
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import ProfileSecurityConfirmation from './ProfileSecurityConfirmation.vue'
import { resolveAdminRouteAccess } from '../../../../../routes/admin.js'

export default {
    components: { ProfileSecurityConfirmation },
    async beforeMount() {
        this.adminStore = useAdminStore()
        this.schoolStore = useSchoolStore()

        await this.schoolStore.loadHopperAccounts()
    },

    data() {
        return {
            adminStore: null,
            schoolStore: null,
            show_add_form: false,
            email: '',
            selected_school_id: null,
            manual_school_id: '',
            use_manual_school: false,
            saving: false,
            linkConfirmationOpen: false,
            pendingLink: null,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config']),
        ...mapWritableState(useSchoolStore, ['hopper_accounts', 'hopper_enrollment_schools']),
        currentUserEmail() {
            return String(this.config?.user?.email || '').trim()
        },
        targetSchoolId() {
            const value = this.use_manual_school ? String(this.manual_school_id ?? '').trim() : String(this.selected_school_id ?? '')

            return /^[1-9]\d{0,14}$/.test(value) ? Number(value) : null
        },
    },

    methods: {
        async openAddForm() {
            this.show_add_form = true
            this.email = this.currentUserEmail
            this.selected_school_id = null
            this.manual_school_id = ''
            this.use_manual_school = false
            await this.schoolStore.loadHopperEnrollmentSchools()
        },
        cancelAddForm() {
            this.show_add_form = false
            this.email = ''
            this.selected_school_id = null
            this.manual_school_id = ''
            this.use_manual_school = false
            this.pendingLink = null
        },
        async saveAccount() {
            if (this.saving || !this.targetSchoolId || !this.email.trim()) {
                return
            }

            this.pendingLink = { school_id: this.targetSchoolId, email: this.email.trim() }
            await this.submitLink()
        },
        async submitLink() {
            if (this.saving || !this.pendingLink) return

            this.saving = true
            try {
                const saved = await this.schoolStore.storeHopperAccount(this.pendingLink, () => {
                    this.linkConfirmationOpen = true
                })
                if (saved) this.cancelAddForm()
            } finally {
                this.saving = false
            }
        },
        async removeAccount(account) {
            await this.schoolStore.deleteHopperAccount(account.id)
        },
        async switchAccount(account) {
            const currentRouteTarget = this.$route?.fullPath || '/admin'

            if (!(await this.schoolStore.switchHopperAccount(account.id))) {
                return
            }

            const nextConfig = await this.adminStore.loadConfig({ navigationOnly: true })
            this.redirectToPostHopTarget(currentRouteTarget, nextConfig || {})
        },
        resolvePostHopTarget(target, config = this.adminStore?.config) {
            if (typeof target !== 'string' || target.trim() === '') {
                return '/admin'
            }

            const resolvedRoute = this.$router?.resolve(target)
            const normalizedPath = resolvedRoute?.path || target
            const routeAccess = resolveAdminRouteAccess(normalizedPath)

            if (!routeAccess) {
                return '/admin'
            }

            if (routeAccess.public || !routeAccess.capability) {
                return target
            }

            return config?.capabilities?.[routeAccess.capability] === true ? target : '/admin'
        },
        redirectToPostHopTarget(target, config) {
            window.location.assign(this.resolvePostHopTarget(target, config))
        },
    },
}
</script>

<style scoped>
.hopper-grid {
    display: grid;
    gap: 16px;
    width: 100%;
}

.hopper-card {
    border: 1px solid rgba(16, 38, 58, 0.08);
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.78), rgba(255, 255, 255, 0.68)) !important;
    box-shadow: 0 18px 48px rgba(16, 38, 58, 0.08), inset 0 1px 0 rgba(255, 255, 255, 0.65);
    backdrop-filter: blur(10px);
    color: #112536 !important;
}

.hopper-card__header {
    display: flex;
    align-items: center;
    gap: 14px;
}

.hopper-card__header-icon-wrap {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    border-radius: 10px;
    background: linear-gradient(180deg, #4f88b8, #2f628c);
    color: #fff;
    box-shadow: 0 8px 18px rgba(36, 76, 109, 0.22);
    flex-shrink: 0;
}

.hopper-card__header-icon-wrap--accent {
    background: rgba(63, 99, 255, 0.1);
    color: #3049b5;
    box-shadow: none;
}

.hopper-card__header-title {
    font-size: 1rem;
    font-weight: 700;
    color: #10263a;
    line-height: 1.2;
}

.hopper-card__header-sub {
    font-size: 0.78rem;
    color: rgba(16, 38, 58, 0.86);
    margin-top: 2px;
}

.hopper-list {
    display: grid;
    gap: 12px;
}

.hopper-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 14px 16px;
    border: 1px solid rgba(16, 38, 58, 0.1);
    border-radius: 14px;
    background: rgba(255, 255, 255, 0.78);
    transition: background-color 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
}

.hopper-item:hover {
    background: rgba(46, 104, 171, 0.045);
    border-color: rgba(46, 104, 171, 0.1);
    transform: translateY(-1px);
}

.hopper-item__copy {
    min-width: 0;
}

.hopper-item__title {
    font-weight: 700;
    color: #10263a;
}

.hopper-item__meta,
.hopper-item__school {
    font-size: 0.82rem;
    color: rgba(16, 38, 58, 0.86);
}

.hopper-item__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: flex-end;
}

.hopper-empty {
    border: 1px dashed rgba(16, 38, 58, 0.14);
    border-radius: 14px;
    padding: 18px 16px;
    color: rgba(16, 38, 58, 0.92);
    background: rgba(255, 255, 255, 0.72);
}

.hopper-card :deep(.v-card-actions) {
    border-top: 1px solid rgba(16, 38, 58, 0.08);
}

.hopper-card :deep(.v-field) {
    border-radius: 12px !important;
    background: rgba(255, 255, 255, 0.8);
}

.hopper-card :deep(.v-field__input),
.hopper-card :deep(.v-label) {
    color: #112536 !important;
}

@media (max-width: 700px) {
    .hopper-item {
        flex-direction: column;
        align-items: flex-start;
    }

    .hopper-item__actions {
        width: 100%;
        justify-content: flex-start;
    }
}
</style>

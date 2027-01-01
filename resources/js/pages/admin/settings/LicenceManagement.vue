<template>
    <div class="settings-page licence-management-page" :class="{ 'settings-page--tiles': config?.admin_tile_navigation_enabled }" v-if="config && config.is_auth">
        <div class="settings-bg">
            <div class="settings-bg-image"></div>
            <div class="settings-bg-glow settings-bg-glow-left"></div>
            <div class="settings-bg-glow settings-bg-glow-right"></div>
        </div>

        <v-container fluid class="ma-0 w-100 pa-2 settings-page-inner">
            <AdminTilePageHeader
                v-if="config.admin_tile_navigation_enabled"
                class="mb-3"
                :title="pageTitle"
                :subtitle="legacyOnly ? 'Bestehende persönliche Vergaben pflegen' : activeSubSection"
                compact />
            <AdminSectionHero
                v-else
                class="mb-3"
                eyebrow="Verwaltung"
                :title="pageTitle"
                :active-section="legacyOnly ? undefined : activeSection"
                :chips="headerChips"
                :show-current-user-chip="true" />

            <nav
                v-if="!legacyOnly"
                class="licence-nav mb-2"
                aria-label="Lizenzverwaltung"
                @keydown.esc="handleNavigationEscape">
                <template v-if="showMobileNavigation">
                    <v-btn
                        ref="mobileNavigationTrigger"
                        block
                        variant="text"
                        class="licence-nav__trigger text-none"
                        :prepend-icon="activeItem.icon"
                        :append-icon="mobileNavigationOpen ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                        :aria-expanded="mobileNavigationOpen"
                        aria-controls="licence-nav-options"
                        @click="mobileNavigationOpen = !mobileNavigationOpen">
                        {{ activeItem.label }}
                    </v-btn>
                    <div
                        v-show="mobileNavigationOpen"
                        id="licence-nav-options"
                        class="licence-nav__options"
                        role="group"
                        aria-label="Lizenzbereiche">
                        <v-btn
                            v-for="item in subNavigationItems"
                            :key="item.key"
                            block
                            variant="text"
                            class="licence-nav__button text-none"
                            :to="item.to"
                            :active="activeItem.key === item.key"
                            :prepend-icon="item.icon"
                            :aria-pressed="item.to ? undefined : activeItem.key === item.key"
                            @click="selectNavigationItem(item)">
                            {{ item.label }}
                        </v-btn>
                    </div>
                </template>

                <v-btn-group
                    v-else
                    divided
                    variant="text"
                    class="licence-nav__buttons">
                    <v-btn
                        v-for="item in subNavigationItems"
                        :key="item.key"
                        :to="item.to"
                        :active="activeItem.key === item.key"
                        :prepend-icon="item.icon"
                        :aria-pressed="item.to ? undefined : activeItem.key === item.key"
                        class="licence-nav__button text-none"
                        @click="selectNavigationItem(item)">
                        {{ item.label }}
                    </v-btn>
                </v-btn-group>
            </nav>

            <div class="settings-content">
                <v-row class="w-100 ma-0" dense>
                    <div v-if="legacyOnly" class="settings-licences-wrap">
                        <v-btn class="text-none mb-3" variant="text" prepend-icon="mdi-arrow-left" to="/admin/userlizenzen">
                            Zurück zu User-Lizenzen
                        </v-btn>
                        <LicenceSchools scope="legacy-personal" />
                    </div>

                    <div v-else-if="selectedPanel === 'school-licences'" class="settings-licences-wrap">
                        <SchoolLicencesOverview />
                    </div>

                    <div v-else-if="selectedPanel === 'user-licences'" class="settings-licences-wrap">
                        <UserLicenceOverview />
                    </div>

                    <div v-else-if="selectedPanel === 'assignment-details'" class="settings-licences-wrap">
                        <v-btn
                            :to="urlForPanel('school-licences')"
                            variant="text"
                            prepend-icon="mdi-arrow-left"
                            min-height="44"
                            class="text-none mb-3">
                            Zurück zu Schullizenzen
                        </v-btn>
                        <LicenceSchools scope="school" />
                    </div>

                    <div v-else-if="selectedPanel === 'licences'" class="settings-licences-wrap">
                        <Licences school-only />
                    </div>

                    <div v-else-if="selectedPanel === 'roles'" class="settings-roles-wrap">
                        <Roles />
                    </div>

                    <v-col v-else-if="selectedPanel === 'billing'" cols="12">
                        <v-sheet rounded="xl" class="pa-6 licence-billing-card">
                            E-Rechnungen sind noch nicht angebunden.
                        </v-sheet>
                    </v-col>
                </v-row>
            </div>
        </v-container>
    </div>
</template>

<script>
import { mapState } from 'pinia'
import { defineAsyncComponent } from 'vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminSectionHero from '@/pages/admin/components/AdminSectionHero.vue'
import AdminTilePageHeader from '@/pages/admin/components/AdminTilePageHeader.vue'

const LicenceSchools = defineAsyncComponent(() => import('@/pages/admin/superAdmin/components/LicenceSchools.vue'))
const Licences = defineAsyncComponent(() => import('@/pages/admin/superAdmin/components/Licences.vue'))
const Roles = defineAsyncComponent(() => import('@/pages/admin/superAdmin/components/Roles.vue'))
const SchoolLicencesOverview = defineAsyncComponent(() => import('./components/SchoolLicencesOverview.vue'))
const UserLicenceOverview = defineAsyncComponent(() => import('./UserLicenceOverview.vue'))

const defaultPanelKey = 'licences'
const schoolLicencesPanelKey = 'school-licences'
const userLicencesPanelKey = 'user-licences'
const assignmentDetailsPanelKey = 'assignment-details'
const panelQueryKeys = [defaultPanelKey, schoolLicencesPanelKey, assignmentDetailsPanelKey, 'roles', 'billing']
const licenceManagementPath = '/admin/lizenzverwaltung'

export default {
    components: {
        AdminSectionHero,
        AdminTilePageHeader,
        LicenceSchools,
        Licences,
        Roles,
        SchoolLicencesOverview,
        UserLicenceOverview,
    },

    props: {
        legacyOnly: Boolean,
        userLicencesPage: Boolean,
    },

    data() {
        return { mobileNavigationOpen: false }
    },

    mounted() {
        this.normalizePanelQuery()
    },

    watch: {
        '$route.query.panel'() {
            this.normalizePanelQuery()
        },
        showMobileNavigation(visible) {
            if (!visible) this.mobileNavigationOpen = false
        },
    },

    computed: {
        ...mapState(useAdminStore, ['config']),
        pageTitle() {
            return this.legacyOnly ? 'User-Lizenzen: Altbestand' : 'Lizenzverwaltung'
        },
        headerChips() {
            const chips = []
            if (this.config?.selected_school?.long_name || this.config?.selected_school?.name) {
                chips.push({
                    label: this.config.selected_school.long_name || this.config.selected_school.name,
                    icon: 'mdi-school',
                })
            }
            return chips
        },
        subNavigationItems() {
            const items = [
                { key: defaultPanelKey, label: 'Lizenzmodelle', icon: 'mdi-card-account-details' },
                { key: schoolLicencesPanelKey, label: 'Schullizenzen', icon: 'mdi-domain' },
                { key: userLicencesPanelKey, label: 'User-Lizenzen', icon: 'mdi-account-key-outline', to: '/admin/userlizenzen' },
                { key: 'roles', label: 'Rollen', icon: 'mdi-badge-account-horizontal-outline' },
                { key: 'billing', label: 'Abrechnung', icon: 'mdi-receipt-text-outline' },
            ]

            return this.userLicencesPage ? items.filter((item) => item.key !== defaultPanelKey) : items
        },
        showMobileNavigation() {
            return this.config?.admin_tile_navigation_enabled === true && this.$vuetify?.display.xs
        },
        selectedPanel: {
            get() {
                if (this.userLicencesPage) return userLicencesPanelKey

                const panel = this.$route.query?.panel
                if (panel === 'assignments') return schoolLicencesPanelKey

                return panelQueryKeys.includes(panel) ? panel : defaultPanelKey
            },
            set(value) {
                const target = this.urlForPanel(value)
                if (this.$route.fullPath !== target) {
                    this.$router.push(target)
                }
            },
        },
        activeItem() {
            const menuKey = this.selectedPanel === assignmentDetailsPanelKey ? schoolLicencesPanelKey : this.selectedPanel

            return this.subNavigationItems.find((item) => item.key === menuKey)
                || this.subNavigationItems.find((item) => item.key === defaultPanelKey)
        },
        activeSubSection() {
            return this.activeItem ? this.activeItem.label : ''
        },
        activeSection() {
            return this.activeItem
                ? { icon: this.activeItem.icon, label: this.activeItem.label }
                : { icon: 'mdi-card-account-details', label: 'Lizenzmodelle' }
        },
    },

    methods: {
        selectNavigationItem(item) {
            if (this.showMobileNavigation) this.closeMobileNavigation()
            if (!item.to) this.selectedPanel = item.key
        },
        handleNavigationEscape(event) {
            if (!this.mobileNavigationOpen) return

            event.preventDefault()
            event.stopPropagation()
            this.closeMobileNavigation()
        },
        closeMobileNavigation() {
            this.mobileNavigationOpen = false
            this.$refs.mobileNavigationTrigger?.$el.focus()
        },
        urlForPanel(panel) {
            return panel !== defaultPanelKey && panelQueryKeys.includes(panel)
                ? `${licenceManagementPath}?panel=${panel}`
                : licenceManagementPath
        },
        normalizePanelQuery() {
            if (this.legacyOnly || this.userLicencesPage) return

            const panel = this.$route.query?.panel
            if (panel === 'assignments') {
                this.$router.replace(this.urlForPanel(schoolLicencesPanelKey))
            } else if (panel !== undefined && !panelQueryKeys.includes(panel)) {
                this.$router.replace(licenceManagementPath)
            }
        },
    },
}
</script>

<style scoped>
.v-main.admin-workspace .settings-page--tiles > .settings-page-inner {
    max-width: 1440px;
    margin-inline: auto !important;
    padding: 26px clamp(15px, 4vw, 56px) 18px !important;
}

.settings-page {
    position: relative;
    min-height: 100vh;
}

.settings-bg {
    position: absolute;
    inset: 0;
    z-index: 0;
    overflow: hidden;
    pointer-events: none;
}

.settings-bg-image {
    position: absolute;
    inset: 0;
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 50%, #0f172a 100%);
}

.settings-bg-glow {
    position: absolute;
    width: 600px;
    height: 600px;
    border-radius: 50%;
    filter: blur(120px);
    opacity: 0.18;
}

.settings-bg-glow-left {
    top: -200px;
    left: -100px;
    background: #6366f1;
}

.settings-bg-glow-right {
    bottom: -200px;
    right: -100px;
    background: #818cf8;
}

.settings-page-inner {
    position: relative;
    z-index: 1;
}

.licence-nav {
    border: 1px solid var(--v4-line, var(--admin-page-border));
    border-radius: 12px;
    padding: 10px;
    background: var(--v4-card, var(--admin-page-surface));
    color: var(--v4-ink, var(--admin-page-text));
}

.licence-nav__buttons {
    width: 100%;
    height: auto !important;
    flex-wrap: wrap;
    row-gap: 6px;
}

.licence-nav .licence-nav__button,
.licence-nav .licence-nav__trigger {
    font-size: 0.875rem;
}

.licence-nav .licence-nav__button {
    min-height: 44px;
    height: auto !important;
    background: var(--v4-card, var(--admin-page-surface));
    color: var(--v4-ink, var(--admin-page-text));
    letter-spacing: 0;
    font-weight: 650;
}

.licence-nav__button[aria-pressed='true'],
.licence-nav__button[aria-current='page'] {
    background: var(--v4-teaching-tint, #eaf3fa) !important;
    color: var(--v4-teaching-ink, #205576) !important;
}

.licence-nav .v-btn:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}

.licence-nav__trigger {
    min-height: 44px;
    justify-content: space-between;
    letter-spacing: 0;
}

.licence-nav__options {
    display: grid;
    gap: 2px;
    padding: 4px;
    border-top: 1px solid var(--v4-line);
}

.settings-licences-wrap {
    width: 1000px;
    max-width: 100%;
}

.settings-roles-wrap {
    width: 1000px;
    max-width: 100%;
}

@media (max-width: 700px) {
    .licence-nav__buttons {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .licence-nav__buttons .licence-nav__button {
        min-width: 0;
        padding-inline: 8px;
    }
}

@media (max-width: 480px) {
    .licence-nav__buttons {
        grid-template-columns: minmax(0, 1fr);
    }

    .licence-management-page :deep(.crud-head) {
        flex-wrap: wrap;
    }

    .licence-management-page :deep(.crud-kpis) {
        min-width: 0;
        margin-left: 0;
    }
}

.licence-billing-card {
    background: rgba(255, 255, 255, 0.06) !important;
    border: 1px solid rgba(255, 255, 255, 0.08);
}
</style>

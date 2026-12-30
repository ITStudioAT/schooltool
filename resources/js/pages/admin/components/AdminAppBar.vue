<template>
    <v-app-bar
        v-if="isVisible"
        ref="toolbar"
        flat
        class="admin-app-bar"
        :class="{
            'admin-app-bar--tiles': tileNavigation,
            'admin-app-bar--dashboard': tileDashboard,
            'admin-app-bar--preview': previewTitle,
            'admin-app-bar--preview-rolling': previewRolling,
        }"
        :data-admin-color-scheme="tileColorScheme || undefined"
        :height="$vuetify?.display.xs ? (tileDashboard ? 68 : 104) : (tileDashboard ? 76 : 64)"
        :extended="Boolean(previewTitle)"
        :extension-height="$vuetify?.display.xs ? 120 : ($vuetify?.display.smAndDown ? 108 : 68)"
        :color="tileColorScheme ? undefined : (tileNavigation && !shellTextColor ? 'white' : shellColor)"
        :style="!tileColorScheme && shellTextColor ? { color: shellTextColor } : undefined">
        <template #prepend>
            <template v-if="tileNavigation">
                <div v-if="tileDashboard" class="admin-app-bar__tile-brand">
                    <div class="admin-app-bar__wordmark" :style="!tileColorScheme && shellTextColor ? { color: shellTextColor } : undefined">
                        <img src="/storage/images/schooltool/schooltool-mark.svg" width="32" height="32" alt="" />
                        <span>schooltool<b>.</b></span>
                    </div>
                    <span v-if="installedVersionLabel" class="admin-app-bar__tile-version">{{ installedVersionLabel }}</span>
                </div>
                <v-btn
                    v-else
                    class="text-none"
                    variant="text"
                    prepend-icon="mdi-arrow-left"
                    :disabled="homeDisabled"
                    @click="$emit('navigate-home')">Home</v-btn>
            </template>
            <template v-else>
                <v-btn icon="mdi-menu-open" v-if="!isDrawerOpen" @click="isDrawerOpen = true" />
                <img
                    :src="`${selectedSchoolLogoSrc}?t=${Date.now()}`"
                    alt="Logo"
                    height="60px"
                    class="admin-app-bar__logo pl-2"
                    v-if="selectedSchoolLogoSrc" />
            </template>
        </template>
        <template #title>
            <span v-if="!tileDashboard" class="d-none d-sm-inline">{{ title }}</span>
        </template>
        <template #append>
            <v-btn
                v-if="canSwitchAdminDesign"
                class="admin-app-bar__design-switch text-none"
                variant="outlined"
                size="small"
                role="switch"
                aria-label="Admin-Ansicht Version 4"
                :aria-checked="tileNavigation"
                :disabled="adminDesignSaving || homeDisabled"
                :loading="adminDesignSaving"
                @click="$emit('update:admin-design', !tileNavigation)">
                <span class="d-none d-md-inline">Admin-Ansicht Version 4</span>
                <span class="d-md-none">V4</span>
                <strong class="ms-1">{{ tileNavigation ? 'Ja' : 'Nein' }}</strong>
            </v-btn>
            <div v-if="tileNavigation" class="admin-app-bar__tile-account">
                <template v-if="tileDashboard">
                    <img v-if="selectedSchoolLogoSrc" :src="selectedSchoolLogoSrc" :alt="previewTitle ? 'Schullogo' : title || 'Schullogo'" />
                    <span v-else-if="!previewTitle">{{ title }}</span>
                </template>
                <div v-if="!tileDashboard" class="admin-app-bar__hop"><slot name="account-switch" /></div>
            </div>
            <Teleport
                v-if="!tileDashboard || (previewTitle && previewSchoolyearTarget)"
                :to="previewSchoolyearTarget || 'body'"
                :disabled="!previewTitle">
                <div
                    class="admin-app-bar__schoolyears d-flex align-center ga-1 ga-sm-2"
                    :class="previewTitle ? 'admin-app-bar__schoolyears--preview' : 'pr-2 pr-sm-4'">
                    <v-btn
                        v-if="schoolwideActiveSchoolyearLabel"
                        :aria-label="`Schulweit aktives Schuljahr ${schoolwideActiveSchoolyearLabel}`"
                        :title="schoolwideSchoolyearButtonTitle"
                        :disabled="!canManageSchoolwideSchoolyear"
                        :append-icon="canManageSchoolwideSchoolyear ? 'mdi-chevron-down' : undefined"
                        :color="yearButtonColor"
                        prepend-icon="mdi-calendar-month-outline"
                        size="small"
                        variant="outlined"
                        class="text-none font-weight-bold"
                        @click="openSchoolyearDialog('schoolwide')">
                        <span>Schulweit:&nbsp;</span>
                        <span>{{ schoolwideActiveSchoolyearLabel }}</span>
                    </v-btn>
                    <v-btn
                        v-else
                        aria-label="Kein schulweites Schuljahr festgelegt"
                        :title="schoolwideSchoolyearButtonTitle"
                        :disabled="!canManageSchoolwideSchoolyear"
                        :append-icon="canManageSchoolwideSchoolyear ? 'mdi-chevron-down' : undefined"
                        color="error"
                        prepend-icon="mdi-calendar-alert-outline"
                        size="small"
                        variant="flat"
                        class="text-none font-weight-bold"
                        @click="openSchoolyearDialog('schoolwide')">
                        <span class="d-none d-md-inline">Kein schulweites Schuljahr</span>
                        <span class="d-md-none">Schulweit: fehlt</span>
                    </v-btn>
                    <v-btn
                        :aria-label="personalSchoolyearButtonAriaLabel"
                        :title="personalSchoolyearButtonTitle"
                        append-icon="mdi-chevron-down"
                        :color="hasDifferentSelectedSchoolyear || !selectedSchoolyearLabel ? 'warning' : yearButtonColor"
                        :prepend-icon="selectedSchoolyearLabel ? 'mdi-eye-outline' : 'mdi-eye-alert-outline'"
                        size="small"
                        :variant="hasDifferentSelectedSchoolyear || !selectedSchoolyearLabel ? 'flat' : 'outlined'"
                        class="text-none font-weight-bold"
                        @click="openSchoolyearDialog('personal')">
                        <template v-if="selectedSchoolyearLabel">
                            <span>Persönlich:&nbsp;</span>
                            <span>{{ selectedSchoolyearLabel }}</span>
                        </template>
                        <template v-else>
                            <span class="d-none d-md-inline">Kein persönliches Schuljahr</span>
                            <span class="d-md-none">Persönlich: fehlt</span>
                        </template>
                    </v-btn>
                </div>
            </Teleport>
        </template>
        <template #extension v-if="previewTitle">
            <div class="admin-app-bar__preview-workspace" :class="{ 'admin-app-bar__preview-workspace--home': previewHome }">
                <div class="admin-app-bar__preview-heading">
                    <v-btn
                        v-if="!previewHome"
                        class="admin-app-bar__preview-home text-none"
                        variant="text"
                        prepend-icon="mdi-arrow-left"
                        :disabled="homeDisabled"
                        @click="$emit('navigate-home')">Home</v-btn>
                    <div class="admin-app-bar__preview-title-copy">
                        <Transition name="admin-preview-title" :css="previewRolling">
                            <h1 :key="previewTitle" ref="previewHeading" class="admin-app-bar__preview-title" tabindex="-1">{{ previewTitle }}</h1>
                        </Transition>
                        <p v-if="previewRole" class="admin-app-bar__preview-role">{{ previewRole }}</p>
                    </div>
                </div>
                <nav class="admin-app-bar__preview-controls" :aria-label="previewHome && !$slots['account-switch'] ? 'Schuljahre' : 'Schulwechsel und Schuljahre'">
                    <div v-if="$slots['account-switch']" class="admin-app-bar__hop">
                        <slot name="account-switch" />
                    </div>
                    <div :ref="setPreviewSchoolyearTarget" class="admin-app-bar__preview-years"></div>
                </nav>
            </div>
        </template>
    </v-app-bar>

    <v-dialog
        v-model="schoolyearDialogOpen"
        persistent
        max-width="560"
        aria-labelledby="schoolyear-dialog-title">
        <v-card rounded="lg" class="schoolyear-dialog">
            <v-card-title id="schoolyear-dialog-title" class="d-flex align-center ga-2">
                <v-icon :icon="schoolyearDialogIcon" color="primary" />
                {{ schoolyearDialogTitle }}
            </v-card-title>

            <v-divider />

            <v-card-text>
                <p class="text-body-2 text-medium-emphasis mb-4">
                    {{ schoolyearDialogDescription }}
                </p>

                <div v-if="schoolyearsLoading" class="d-flex justify-center py-6">
                    <v-progress-circular indeterminate color="primary" aria-label="Schuljahre werden geladen" />
                </div>

                <div v-else-if="availableSchoolyears.length" class="d-flex flex-column ga-2">
                    <v-btn
                        v-for="schoolyear in availableSchoolyears"
                        :key="schoolyear.id"
                        block
                        :color="isDialogSchoolyearActive(schoolyear) ? 'primary' : undefined"
                        :prepend-icon="isDialogSchoolyearActive(schoolyear) ? 'mdi-check-circle' : 'mdi-calendar-outline'"
                        :variant="isDialogSchoolyearActive(schoolyear) ? 'flat' : 'tonal'"
                        :loading="schoolyearSaving && Number(schoolyear.id) === savingSchoolyearId"
                        :disabled="schoolyearSaving"
                        class="schoolyear-option text-none justify-start"
                        @click="selectSchoolyear(schoolyear)">
                        <span class="text-left">
                            <span class="d-block font-weight-bold">{{ schoolyearLabel(schoolyear) }}</span>
                            <span
                                v-if="schoolyearName(schoolyear) !== schoolyearLabel(schoolyear)"
                                class="d-block text-caption">
                                {{ schoolyearName(schoolyear) }}
                            </span>
                        </span>
                    </v-btn>
                </div>

                <v-alert v-else type="warning" variant="tonal" density="comfortable">
                    Es sind keine Schuljahre verfügbar.
                </v-alert>
            </v-card-text>

            <v-divider />

            <v-card-actions>
                <v-spacer />
                <v-btn
                    variant="text"
                    :disabled="schoolyearSaving"
                    @click="closeSchoolyearDialog">
                    Abbrechen
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script>
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolyearStore } from '@/stores/admin/SchoolyearStore'

export default {
    props: {
        modelValue: {
            type: Boolean,
            required: true,
        },
        isVisible: {
            type: Boolean,
            required: true,
        },
        selectedSchoolLogoSrc: {
            type: String,
            default: null,
        },
        shellColor: {
            type: String,
            default: 'primary',
        },
        shellTextColor: {
            type: String,
            default: null,
        },
        schoolwideActiveSchoolyear: {
            type: Object,
            default: null,
        },
        selectedSchoolyear: {
            type: Object,
            default: null,
        },
        canManageSchoolwideSchoolyear: {
            type: Boolean,
            default: false,
        },
        title: {
            type: String,
            default: '',
        },
        tileNavigation: Boolean,
        tileDashboard: Boolean,
        previewTitle: { type: String, default: '' },
        previewRolling: Boolean,
        previewHome: Boolean,
        tileColorScheme: { type: String, default: '' },
        previewRole: { type: String, default: '' },
        installedVersion: { type: String, default: '' },
        homeDisabled: Boolean,
        canSwitchAdminDesign: Boolean,
        adminDesignSaving: Boolean,
    },

    emits: ['update:modelValue', 'navigate-home', 'update:admin-design'],

    data() {
        return {
            schoolyearDialogOpen: false,
            schoolyearDialogScope: 'personal',
            schoolyearsLoading: false,
            schoolyearSaving: false,
            savingSchoolyearId: null,
            previewSchoolyearTarget: null,
        }
    },

    computed: {
        isDrawerOpen: {
            get() {
                return this.modelValue
            },
            set(value) {
                this.$emit('update:modelValue', value)
            },
        },
        installedVersionLabel() {
            const version = this.installedVersion.trim().replace(/^v/, '')
            return /^\d/.test(version) ? `v${version}` : ''
        },
        schoolwideActiveSchoolyearLabel() {
            return this.schoolyearLabel(this.schoolwideActiveSchoolyear)
        },
        yearButtonColor() {
            if (!this.tileNavigation || this.tileColorScheme) return 'white'

            return this.shellTextColor || 'primary'
        },
        schoolwideActiveSchoolyearName() {
            return this.schoolyearName(this.schoolwideActiveSchoolyear)
        },
        selectedSchoolyearLabel() {
            return this.schoolyearLabel(this.selectedSchoolyear)
        },
        selectedSchoolyearName() {
            return this.schoolyearName(this.selectedSchoolyear)
        },
        availableSchoolyears() {
            return useSchoolyearStore().schoolyears
        },
        schoolwideSchoolyearButtonTitle() {
            if (!this.canManageSchoolwideSchoolyear) {
                return 'Das schulweit aktive Schuljahr kann nur von Administratoren geändert werden.'
            }

            if (!this.schoolwideActiveSchoolyearName) {
                return 'Schulweites Schuljahr festlegen'
            }

            return `Schulweit aktives Schuljahr ändern: ${this.schoolwideActiveSchoolyearName}`
        },
        personalSchoolyearButtonAriaLabel() {
            return this.selectedSchoolyearLabel
                ? `Persönliches Ansichtsjahr ${this.selectedSchoolyearLabel}`
                : 'Kein persönliches Ansichtsjahr festgelegt'
        },
        personalSchoolyearButtonTitle() {
            return this.selectedSchoolyearName
                ? `Persönliche Ansicht ändern: ${this.selectedSchoolyearName}`
                : 'Persönliches Ansichtsjahr festlegen'
        },
        schoolyearDialogTitle() {
            return this.schoolyearDialogScope === 'schoolwide'
                ? 'Schulweites Schuljahr wählen'
                : 'Persönliches Ansichtsjahr wählen'
        },
        schoolyearDialogDescription() {
            return this.schoolyearDialogScope === 'schoolwide'
                ? 'Diese Auswahl gilt für die gesamte Schule. Wählen Sie das neue schulweit aktive Schuljahr.'
                : 'Diese Auswahl gilt nur für Ihre persönliche Ansicht. Wählen Sie das gewünschte Schuljahr.'
        },
        schoolyearDialogIcon() {
            return this.schoolyearDialogScope === 'schoolwide'
                ? 'mdi-calendar-sync-outline'
                : 'mdi-eye-outline'
        },
        dialogActiveSchoolyearId() {
            const schoolyear = this.schoolyearDialogScope === 'schoolwide'
                ? this.schoolwideActiveSchoolyear
                : this.selectedSchoolyear

            return Number(schoolyear?.id || 0)
        },
        hasDifferentSelectedSchoolyear() {
            if (!this.selectedSchoolyearLabel) return false

            const schoolwideId = Number(this.schoolwideActiveSchoolyear?.id || 0)
            const selectedId = Number(this.selectedSchoolyear?.id || 0)

            return schoolwideId === 0 || selectedId === 0 || schoolwideId !== selectedId
        },
    },

    methods: {
        getPreviewBarElement() {
            return this.$refs.toolbar?.$el
        },
        setPreviewSchoolyearTarget(target) {
            this.previewSchoolyearTarget = target
        },
        focusPreviewTitle() {
            this.$refs.previewHeading?.focus({ preventScroll: true })
        },
        schoolyearLabel(schoolyear) {
            const concerns = String(schoolyear?.concerns || '').trim()
            if (concerns) return concerns

            return String(schoolyear?.name || '').trim() || null
        },
        schoolyearName(schoolyear) {
            return String(schoolyear?.name || '').trim() || this.schoolyearLabel(schoolyear)
        },
        async openSchoolyearDialog(scope) {
            if (scope === 'schoolwide' && !this.canManageSchoolwideSchoolyear) return

            this.schoolyearDialogScope = scope
            this.schoolyearDialogOpen = true
            this.schoolyearsLoading = true

            try {
                await useSchoolyearStore().index()
            } finally {
                this.schoolyearsLoading = false
            }
        },
        closeSchoolyearDialog() {
            if (this.schoolyearSaving) return

            this.schoolyearDialogOpen = false
        },
        isDialogSchoolyearActive(schoolyear) {
            return Number(schoolyear?.id || 0) === this.dialogActiveSchoolyearId
        },
        async selectSchoolyear(schoolyear) {
            const schoolyearId = Number(schoolyear?.id || 0)
            if (!schoolyearId || this.schoolyearSaving) return

            if (schoolyearId === this.dialogActiveSchoolyearId) {
                this.closeSchoolyearDialog()
                return
            }

            const schoolyearStore = useSchoolyearStore()
            const adminStore = useAdminStore()
            this.schoolyearSaving = true
            this.savingSchoolyearId = schoolyearId

            try {
                const wasSaved = this.schoolyearDialogScope === 'schoolwide'
                    ? await schoolyearStore.setActiveSchoolyearInSchoolTool(schoolyearId)
                    : await schoolyearStore.setActiveSchoolyear(schoolyearId)

                if (!wasSaved) return

                await adminStore.loadConfig()
                this.schoolyearDialogOpen = false
            } finally {
                this.schoolyearSaving = false
                this.savingSchoolyearId = null
            }
        },
    },
}
</script>

<style scoped>
.admin-app-bar__logo {
    max-width: 180px;
    object-fit: contain;
}

.schoolyear-dialog .v-card-title {
    white-space: normal;
    overflow-wrap: anywhere;
}

.schoolyear-option {
    height: auto;
    min-height: 44px;
    padding-block: 8px;
}

.schoolyear-option :deep(.v-btn__content) {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
}

.admin-app-bar--tiles { border-bottom: 1px solid #dfe7e2; }

.admin-app-bar--tiles :deep(.v-toolbar__content) {
    max-width: 1440px;
    margin-inline: auto;
    padding-inline: clamp(15px, 4vw, 56px);
}

.admin-app-bar__tile-brand {
    display: flex;
    align-items: center;
    gap: 12px;
}

.admin-app-bar__tile-version {
    font-size: .78rem;
    font-weight: 650;
    white-space: nowrap;
}

.admin-app-bar__wordmark {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #0a3509;
    font-size: 1.48rem;
    font-weight: 720;
    letter-spacing: -.025em;
}

.admin-app-bar__wordmark b { color: #ff5a00; }
.admin-app-bar__tile-account { display: flex; align-items: center; gap: 12px; }
.admin-app-bar__design-switch {
    min-width: 0;
    min-height: 44px;
    margin-inline: 5px 8px;
    letter-spacing: 0;
}
.admin-app-bar__design-switch[aria-checked='true'] {
    background: color-mix(in srgb, currentColor 12%, transparent);
}
.admin-app-bar__design-switch:focus-visible { outline: 2px solid currentColor; outline-offset: -3px; }
.admin-app-bar__tile-account + .admin-app-bar__schoolyears { padding-inline-start: 10px; }
.admin-app-bar__hop:empty { display: none; }
.admin-app-bar__tile-account img { max-width: 220px; height: 64px; object-fit: contain; }
.admin-app-bar--preview :deep(.v-toolbar__content) { justify-content: space-between; }
.admin-app-bar--preview :deep(.v-toolbar-title) { display: none; }
.admin-app-bar--tiles[data-admin-color-scheme] {
    color: #fff;
    background: linear-gradient(105deg, var(--v4-hero), var(--v4-home-accent));
}
.admin-app-bar--tiles[data-admin-color-scheme] .admin-app-bar__wordmark { color: inherit; }
.admin-app-bar--preview-rolling :deep(.v-toolbar__content),
.admin-app-bar--preview-rolling :deep(.v-toolbar__extension) {
    transition: height 180ms cubic-bezier(.35, .15, .65, .85) !important;
}
.admin-app-bar__preview-workspace {
    display: flex;
    width: 100%;
    max-width: 1440px;
    margin-inline: auto;
    padding: 8px clamp(15px, 4vw, 56px) 12px;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.admin-app-bar__preview-heading {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 16px;
}
.admin-app-bar__preview-home { padding-inline: 8px; }
.admin-app-bar__preview-title {
    margin: 0;
    font-size: clamp(1.5rem, 3vw, 2.15rem);
    font-weight: 720;
    line-height: 1.15;
    letter-spacing: -.025em;
}
.admin-app-bar__preview-role { margin: 2px 0 0; font-size: .79rem; font-weight: 650; }
.admin-app-bar__preview-workspace:not(.admin-app-bar__preview-workspace--home) .admin-app-bar__preview-title-copy {
    padding-inline-start: 16px;
    border-inline-start: 1px solid color-mix(in srgb, currentColor 32%, transparent);
}
.admin-preview-title-enter-active {
    transition:
        transform calc(440ms / 1.69) cubic-bezier(.25, .6, .35, 1),
        opacity calc(380ms / 1.69) ease-out;
}
.admin-preview-title-enter-from { transform: translateY(-14px); opacity: 0; }
.admin-app-bar__preview-controls {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 4px;
    padding: 3px 4px;
    border: 1px solid color-mix(in srgb, currentColor 25%, transparent);
    border-radius: 9px;
    background: color-mix(in srgb, currentColor 7%, transparent);
}
.admin-app-bar__preview-years { min-width: 0; }
.admin-app-bar__preview-controls :deep(.admin-menu-tile--header) {
    min-height: 34px;
    padding: 4px 8px;
    border-color: transparent;
    border-radius: 5px;
    color: inherit;
    background: transparent;
    box-shadow: none;
}
.admin-app-bar__preview-controls :deep(.admin-menu-tile--header:hover:not(:disabled)) {
    background: color-mix(in srgb, currentColor 15%, transparent);
}
.admin-app-bar__preview-controls :deep(.admin-menu-tile__icon),
.admin-app-bar__preview-controls :deep(.admin-menu-tile__trailing) { color: inherit; }
.admin-app-bar__schoolyears--preview > .v-btn { min-height: 34px; border-color: transparent; letter-spacing: .01em; }

@media (max-width: 959px) {
    .admin-app-bar__logo {
        max-width: min(180px, 17vw);
    }

    .admin-app-bar__schoolyears:not(.admin-app-bar__schoolyears--preview) > .v-btn {
        min-height: 44px;
    }

    .admin-app-bar__schoolyears:not(.admin-app-bar__schoolyears--preview) :deep(.v-btn__content) {
        flex-direction: column;
        line-height: 1.2;
    }

    .admin-app-bar__schoolyears > .bg-warning {
        --v-theme-on-warning: 33, 20, 0;
    }

    .admin-app-bar__schoolyears > .bg-error {
        --v-theme-error: var(--v-theme-error-darken-1);
    }

    .admin-app-bar__schoolyears > .v-btn--disabled.v-btn--variant-outlined {
        opacity: 1;
    }

    .admin-app-bar__schoolyears > .v-btn--disabled.bg-error :deep(.v-btn__overlay) {
        opacity: 0;
    }

    .admin-app-bar__preview-workspace { flex-direction: column; align-items: stretch; justify-content: center; gap: 6px; }
    .admin-app-bar__preview-controls { align-self: flex-end; }
    .admin-app-bar__preview-workspace--home {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: center;
    }
    .admin-app-bar__preview-workspace--home .admin-app-bar__preview-controls { grid-column: 1 / -1; justify-self: end; }
}

@media (max-width: 599px) {
    .admin-app-bar__logo {
        max-width: 48px;
        height: 44px;
    }

    .admin-app-bar :deep(.v-toolbar-title) {
        display: none;
    }

    .admin-app-bar :deep(.v-toolbar__append) {
        min-width: 0;
        flex: 1 1 0;
    }

    .admin-app-bar__schoolyears {
        flex-direction: column;
        width: 100%;
        min-width: 0;
        padding-left: 8px;
    }

    .admin-app-bar__schoolyears > .v-btn {
        width: 100%;
        min-width: 0;
        height: 44px;
        padding-inline: 8px;
    }

    .admin-app-bar__schoolyears :deep(.v-btn__content) {
        min-width: 0;
        white-space: normal;
        overflow-wrap: anywhere;
        line-height: 1.2;
    }

    .admin-app-bar--dashboard :deep(.v-toolbar__content) { justify-content: space-between; }
    .admin-app-bar--dashboard :deep(.v-toolbar__append) { flex: 0 1 auto; }
    .admin-app-bar--tiles:not(.admin-app-bar--dashboard) :deep(.v-toolbar__content) { padding-inline: 8px; }
    .admin-app-bar__design-switch { margin-inline: 3px; padding-inline: 6px; }
    .admin-app-bar__tile-brand { align-items: flex-start; flex-direction: column; gap: 0; }
    .admin-app-bar__tile-version { font-size: .72rem; }
    .admin-app-bar__wordmark { font-size: 1.1rem; gap: 7px; }
    .admin-app-bar__wordmark img { width: 25px; height: 25px; }
    .admin-app-bar__tile-account img { max-width: 118px; height: 54px; }
    .admin-app-bar__preview-heading { gap: 10px; }
    .admin-app-bar__preview-workspace:not(.admin-app-bar__preview-workspace--home) .admin-app-bar__preview-title-copy {
        padding-inline-start: 10px;
    }
    .admin-app-bar__preview-controls {
        width: min(100%, 360px);
    }
    .admin-app-bar__preview-years { flex: 1 1 0; }
    .admin-app-bar__preview-controls :deep(.admin-menu-tile--header strong) { font-size: .92rem; }
    .admin-app-bar__schoolyears--preview {
        flex-direction: row;
        padding-left: 0;
    }
    .admin-app-bar__schoolyears--preview > .v-btn {
        flex: 1 1 0;
        width: auto;
        justify-content: start;
        text-align: start;
    }
    .admin-app-bar__schoolyears--preview > .v-btn--variant-outlined {
        border-color: color-mix(in srgb, currentColor 55%, transparent);
    }
    .admin-app-bar__schoolyears--preview :deep(.v-btn__content) { flex-direction: column; align-items: start; }
    .admin-app-bar__schoolyears--preview :deep(.v-btn__prepend) { display: none; }
}

</style>

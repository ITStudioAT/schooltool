<template>
    <v-col v-if="active_panel !== 'display'" cols="12" class="pb-1">
        <section class="teaching-section-nav teaching-section-nav--settings" aria-label="Unterrichtseinstellungen">
            <v-btn-toggle
                v-model="mirroredPanelSelection"
                mandatory
                divided
                class="teaching-section-nav__group"
                color="primary"
                :disabled="isLocked">
                <v-btn
                    v-for="panel in availablePanels"
                    :key="`mirror-${panel.id}`"
                    class="teaching-section-nav__button"
                    :value="panel.id"
                    :prepend-icon="panel.icon">
                    <span class="teaching-section-nav__label">{{ panel.label }}</span>
                </v-btn>
            </v-btn-toggle>
        </section>
    </v-col>

    <v-col cols="12" :md="fullWidthPanel ? 12 : 6" :lg="fullWidthPanel ? 12 : 7" :xl="fullWidthPanel ? 12 : 4">
        <section :class="{ 'teaching-settings-content-shell': !['backup', 'display'].includes(active_panel) }">
            <v-window v-model="active_panel" class="w-100" :touch="false">
                <v-window-item value="basic">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <ItsGridBox variant="overview" color="primary" title="Grundeinstellungen" icon="mdi-cog-outline" class="w-100">
                                <BasicSettings />
                            </ItsGridBox>
                        </v-col>
                    </v-row>
                </v-window-item>

                <v-window-item v-if="usesLegacyTeachingSettings && showBehaviourEnabled" value="behaviour">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <Behaviour />
                        </v-col>
                    </v-row>
                </v-window-item>

                <v-window-item v-if="usesLegacyTeachingSettings" value="notifications">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <Notifications />
                        </v-col>
                    </v-row>
                </v-window-item>

                <v-window-item value="entries">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <Entries :key="config?.selected_schoolyear?.id || 'no-schoolyear'" />
                        </v-col>
                    </v-row>
                </v-window-item>

                <v-window-item v-if="usesLegacyTeachingSettings" value="schemas">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <ItsGridBox variant="overview" color="primary" title="Benotungsschemas" icon="mdi-book-cog-outline" class="w-100">
                                <template #header-actions>
                                    <div class="d-flex align-center ga-1">
                                        <v-btn
                                            size="small"
                                            color="warning"
                                            variant="text"
                                            prepend-icon="mdi-restore"
                                            :disabled="isLocked || !selected_schema_id"
                                            @click="openSchemaResetDialog">
                                            Reset
                                        </v-btn>
                                        <v-btn
                                            size="small"
                                            color="primary"
                                            variant="text"
                                            prepend-icon="mdi-import"
                                            :disabled="isLocked || !selected_schema_id"
                                            @click="openSchemaImportDialog">
                                            Import
                                        </v-btn>
                                    </div>
                                </template>

                                <div class="d-flex flex-wrap align-center ga-2 mt-2">
                                    <v-chip
                                        v-for="schema in schemas"
                                        :key="schema.id"
                                        :color="selected_schema_id === schema.id ? 'primary' : 'secondary'"
                                        variant="flat"
                                        :disabled="isLocked"
                                        :class="isLocked ? '' : 'cursor-pointer'"
                                        @click="selectSchema(schema.id)">
                                        {{ schema.name }}
                                    </v-chip>
                                    <v-btn icon="mdi-plus" size="small" color="primary" variant="tonal" :loading="schema_settings_saving_action === 'new-schema'" :disabled="isLocked" @click="newSchema" />
                                </div>

                                <div v-if="selected_schema_id" class="d-flex flex-row align-center mt-3 ga-2 flex-wrap">
                                    <v-btn v-if="!is_renaming && !selectedSchemaIsStandard" flat tile size="small" color="primary" prepend-icon="mdi-pencil" :disabled="isLocked" @click="startRename">Umbenennen</v-btn>
                                    <v-btn
                                        v-if="!is_renaming && !is_deleting && !selectedSchemaIsStandard && !selectedSchemaInUse"
                                        flat
                                        tile
                                        size="small"
                                        color="warning"
                                        prepend-icon="mdi-delete"
                                        :disabled="isLocked"
                                        @click="is_deleting = true">
                                        Löschen
                                    </v-btn>
                                    <v-btn v-if="is_deleting" flat tile size="small" color="success" prepend-icon="mdi-delete-off" :disabled="isLocked" @click="is_deleting = false">Abbruch</v-btn>
                                    <v-btn v-if="is_deleting" flat tile size="small" color="error" prepend-icon="mdi-delete" :loading="schema_settings_saving_action === 'delete-schema'" :disabled="isLocked" @click="deleteSchema">Endgültig löschen</v-btn>
                                    <v-spacer />
                                    <v-btn v-if="is_renaming" icon="mdi-check" size="x-small" color="success" variant="flat" :loading="schema_settings_saving_action === 'rename-schema'" :disabled="isLocked" @click="saveRename" />
                                    <v-btn v-if="is_renaming" icon="mdi-close" size="x-small" color="warning" variant="flat" :disabled="isLocked" @click="is_renaming = false" />
                                </div>

                                <v-text-field v-if="is_renaming" v-model="rename_value" label="Name" density="compact" hide-details autofocus class="mt-2" @keyup.enter="saveRename" />

                                <template v-if="selected_schema_id">
                                    <v-btn-toggle
                                        v-model="active_schema_panel"
                                        mandatory
                                        color="primary"
                                        divided
                                        class="settings-schema-panel-toggles mt-4"
                                        :disabled="isLocked">
                                        <v-btn
                                            rounded="pill"
                                            class="teaching-settings-toolbar-btn"
                                            value="works"
                                            prepend-icon="mdi-test-tube">
                                            Arbeiten & Noten
                                        </v-btn>
                                        <v-btn
                                            v-if="calculationsEnabled"
                                            rounded="pill"
                                            class="teaching-settings-toolbar-btn"
                                            value="grading"
                                            prepend-icon="mdi-calculator-variant-outline">
                                            Benotung
                                        </v-btn>
                                        <v-btn
                                            rounded="pill"
                                            class="teaching-settings-toolbar-btn"
                                            value="category_evaluation"
                                            prepend-icon="mdi-format-list-bulleted-square">
                                            Kategoriebewertung
                                        </v-btn>
                                    </v-btn-toggle>

                                    <v-row class="w-100 ma-0 mt-2" dense>
                                        <v-col cols="12" v-if="isSchemaPanelActive('works')">
                                            <WorksAndGrades :key="`works-${selected_schema_id}-${schema_panel_revision}`" :schema-id="selected_schema_id" />
                                        </v-col>
                                        <v-col cols="12" v-if="calculationsEnabled && isSchemaPanelActive('grading')">
                                            <Grading :key="`grading-${selected_schema_id}-${schema_panel_revision}`" :schema-id="selected_schema_id" />
                                        </v-col>
                                        <v-col cols="12" v-if="isSchemaPanelActive('category_evaluation')">
                                            <CategoryEvaluation :key="`category-evaluation-${selected_schema_id}-${schema_panel_revision}`" :schema-id="selected_schema_id" />
                                        </v-col>
                                    </v-row>
                                </template>

                                <v-col v-else-if="!schemas.length" cols="12">
                                    <v-alert type="info" variant="tonal">
                                        Noch kein Benotungsschema vorhanden. Erstellen Sie ein neues Schema, um Arbeiten und Benotung zu konfigurieren.
                                    </v-alert>
                                </v-col>

                                <v-dialog v-model="schema_import_dialog_open" persistent max-width="560">
                                    <v-card>
                                        <v-card-title class="d-flex align-center justify-space-between">
                                            <span>Benotungsschema importieren</span>
                                            <v-btn icon="mdi-close" variant="text" @click="closeSchemaImportDialog" />
                                        </v-card-title>
                                        <v-card-text>
                                            <v-alert
                                                v-if="selectedSchemaUsageWarningVisible"
                                                type="warning"
                                                variant="tonal"
                                                class="mb-4">
                                                <div class="font-weight-medium mb-2">
                                                    Dieses Benotungsschema wird bereits verwendet.
                                                </div>
                                                <div class="d-flex flex-wrap ga-2">
                                                    <v-chip
                                                        v-for="item in selectedSchemaUsageItems"
                                                        :key="item.label"
                                                        color="warning"
                                                        variant="flat"
                                                        size="small">
                                                        {{ item.count }} {{ item.label }}
                                                    </v-chip>
                                                </div>
                                            </v-alert>
                                            <div class="text-body-2 text-medium-emphasis">
                                                <strong>Wenn Sie ein Benotungsschema importieren, werden alle bisherigen Benotungen gelöscht!</strong>
                                            </div>
                                            <div class="text-body-2 mt-3">
                                                <strong>{{ schoolyearImportLabel }}</strong>
                                            </div>
                                        </v-card-text>
                                        <v-card-actions class="justify-end">
                                            <v-btn
                                                color="primary"
                                                variant="flat"
                                                :disabled="!selected_schema_id || !previousSchoolyear"
                                                :loading="schema_import_loading"
                                                @click="importSchema">
                                                Importieren
                                            </v-btn>
                                            <v-btn color="primary" variant="text" @click="closeSchemaImportDialog">Schliessen</v-btn>
                                        </v-card-actions>
                                    </v-card>
                                </v-dialog>

                                <v-dialog v-model="schema_reset_dialog_open" persistent max-width="560">
                                    <v-card>
                                        <v-card-title class="d-flex align-center justify-space-between">
                                            <span>Benotungsschema zurücksetzen</span>
                                            <v-btn icon="mdi-close" variant="text" @click="closeSchemaResetDialog" />
                                        </v-card-title>
                                        <v-card-text>
                                            <v-alert
                                                v-if="selectedSchemaUsageWarningVisible"
                                                type="warning"
                                                variant="tonal"
                                                class="mb-4">
                                                <div class="font-weight-medium mb-2">
                                                    Dieses Benotungsschema wird bereits verwendet.
                                                </div>
                                                <div class="d-flex flex-wrap ga-2">
                                                    <v-chip
                                                        v-for="item in selectedSchemaUsageItems"
                                                        :key="`reset-${item.label}`"
                                                        color="warning"
                                                        variant="flat"
                                                        size="small">
                                                        {{ item.count }} {{ item.label }}
                                                    </v-chip>
                                                </div>
                                            </v-alert>
                                            <div class="text-body-2 text-medium-emphasis">
                                                <strong>Wenn Sie das Benotungsschema resetten, werden alle Schüler:innen-Benotungen gelöscht!</strong>
                                            </div>
                                        </v-card-text>
                                        <v-card-actions class="justify-end">
                                            <v-btn
                                                color="error"
                                                variant="flat"
                                                :disabled="!selected_schema_id"
                                                :loading="schema_reset_loading"
                                                @click="resetSchema">
                                                Reset
                                            </v-btn>
                                            <v-btn color="primary" variant="text" @click="closeSchemaResetDialog">Schliessen</v-btn>
                                        </v-card-actions>
                                    </v-card>
                                </v-dialog>
                            </ItsGridBox>
                        </v-col>
                    </v-row>
                </v-window-item>

                <v-window-item v-if="canManageOwnHolidays" value="my_holidays">
                    <v-row class="w-100 ma-0" dense>
                        <v-col cols="12" class="teaching-settings-panel-col">
                            <MyHolidays />
                        </v-col>
                    </v-row>
                </v-window-item>
                <v-window-item value="backup">
                    <section class="teaching-backup" aria-label="Datensicherung">
                        <div v-if="canManageSchoolBackups" class="teaching-section-nav mb-3">
                            <v-btn-toggle
                                v-model="backupScope"
                                class="teaching-section-nav__group"
                                aria-label="Umfang der Datensicherung"
                                :disabled="isLocked"
                                mandatory divided color="primary">
                                <v-btn value="personal" prepend-icon="mdi-account-outline" class="teaching-section-nav__button">Persönlich</v-btn>
                                <v-btn value="school" prepend-icon="mdi-school-outline" class="teaching-section-nav__button">Schule</v-btn>
                            </v-btn-toggle>
                        </div>
                        <v-window :model-value="backupScope" :touch="false">
                            <v-window-item value="personal">
                                <PersonalDataBackup :locked="isLocked" :can-review-recovery="config?.roles?.some((role) => ['admin', 'super_admin'].includes(role))" />
                            </v-window-item>
                            <v-window-item v-if="canManageSchoolBackups" value="school">
                                <v-row class="w-100 ma-0">
                                    <DataBackup />
                                </v-row>
                            </v-window-item>
                        </v-window>
                    </section>
                </v-window-item>
                <v-window-item value="display">
                    <section class="teaching-display-panel admin-tile-panel admin-tile-panel--blue" aria-labelledby="teaching-display-heading">
                        <h2 id="teaching-display-heading" class="admin-tile-panel__heading">Anzeige</h2>
                        <ul class="teaching-display-list">
                            <li v-for="option in displayOptions" :key="option.id" class="teaching-display-row">
                                <v-icon class="teaching-display-row__icon" :icon="option.icon" aria-hidden="true" />
                                <div class="teaching-display-row__copy">
                                    <h3 :id="`teaching-display-${option.id}-label`">{{ option.label }}</h3>
                                    <p :id="`teaching-display-${option.id}-description`">{{ option.description }}</p>
                                    <p v-if="option.unavailableHint">{{ option.unavailableHint }}</p>
                                </div>
                                <v-switch
                                    role="switch"
                                    :model-value="option.enabled"
                                    :disabled="isLocked || !option.available"
                                    :loading="option.saving"
                                    :aria-labelledby="`teaching-display-${option.id}-label`"
                                    :aria-describedby="`teaching-display-${option.id}-description`"
                                    hide-details
                                    density="compact"
                                    color="primary"
                                    @update:model-value="option.toggle" />
                            </li>
                        </ul>
                    </section>
                </v-window-item>
            </v-window>
        </section>
    </v-col>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { mapWritableState } from 'pinia'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolyearStore } from '@/stores/admin/SchoolyearStore'
import WorksAndGrades from './components/WorksAndGrades.vue'
import Grading from './components/Grading.vue'
import CategoryEvaluation from './components/CategoryEvaluation.vue'
import BasicSettings from './components/BasicSettings.vue'
import Behaviour from './components/Behaviour.vue'
import Entries from './components/Entries.vue'
import Notifications from './components/Notifications.vue'
import MyHolidays from './components/MyHolidays.vue'
import PersonalDataBackup from './components/PersonalDataBackup.vue'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'

const DataBackup = defineAsyncComponent(() => import('../backup/DataBackup.vue'))

export default {
    components: { WorksAndGrades, Grading, CategoryEvaluation, BasicSettings, Behaviour, Entries, Notifications, MyHolidays, PersonalDataBackup, DataBackup, ItsGridBox },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.teachingStore = useTeachingStore()
        this.courseStore = useCourseStore()
        this.schoolyearStore = useSchoolyearStore()
        await this.teachingStore.loadSettings()

        if (this.usesLegacyTeachingSettings) {
            await Promise.all([this.courseStore.index(), this.schoolyearStore.index()])
        }

        if (this.usesLegacyTeachingSettings && this.schemas.length) {
            this.selected_schema_id = this.schemas[0].id
        }

        this.ensureActivePanelAvailable()
    },

    data() {
        return {
            adminStore: null,
            teachingStore: null,
            courseStore: null,
            schoolyearStore: null,
            selected_schema_id: null,
            active_panel: this.$route?.query?.panel || 'behaviour',
            active_schema_panel: 'works',
            is_renaming: false,
            rename_value: '',
            is_deleting: false,
            schema_import_dialog_open: false,
            schema_reset_dialog_open: false,
            schema_import_loading: false,
            schema_reset_loading: false,
            schema_panel_revision: 0,
            schema_settings_saving_action: null,
            curriculaSaving: false,
            attendanceSaving: false,
            calculationsSaving: false,
            courseRowSaving: null,
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config', 'action']),
        fullWidthPanel() {
            return ['entries', 'backup', 'display', 'my_holidays'].includes(this.active_panel)
        },
        canManageSchoolBackups() {
            return this.config?.roles?.some((role) => ['admin', 'teaching_admin', 'super_admin'].includes(role)) === true
        },
        backupScope: {
            get() {
                return this.canManageSchoolBackups && this.$route?.query?.scope === 'school' ? 'school' : 'personal'
            },
            set(scope) {
                if (!this.canManageSchoolBackups || !['personal', 'school'].includes(scope) || scope === this.backupScope) return

                const query = { ...this.$route.query, panel: 'backup' }
                if (scope === 'school') query.scope = 'school'
                else delete query.scope

                this.$router.replace({ query }).catch(() => {})
            },
        },
        isLocked() {
            return this.action === 'teaching_work_new_or_edit' || this.schema_settings_saving_action !== null
                || this.curriculaSaving || this.attendanceSaving || this.calculationsSaving || this.courseRowSaving !== null
        },
        curriculaEnabled() {
            return this.settings?.teaching_curricula_enabled !== false
        },
        attendanceVisible() {
            return this.settings?.teaching_show_attendance !== false
        },
        calculationsEnabled() {
            return this.settings?.teaching_calculations_enabled !== false
        },
        displayOptions() {
            const courseRowsAvailable = this.settings?.teaching_course_rows_available === true
            return [
                {
                    id: 'curricula',
                    label: 'Curricula',
                    icon: 'mdi-book-education-outline',
                    description: 'Curricula für deine Kurse und deren Schüleransichten verwenden. Beim Ausschalten bleiben alle Daten erhalten.',
                    enabled: this.curriculaEnabled,
                    available: Boolean(this.settings),
                    saving: this.curriculaSaving,
                    toggle: this.toggleCurricula,
                },
                {
                    id: 'calculations',
                    label: 'Berechnungen',
                    icon: 'mdi-calculator-variant-outline',
                    description: 'Notenberechnungen und ihre Optionen verwenden. Beim Ausschalten bleiben alle Einstellungen und Einträge erhalten.',
                    enabled: this.calculationsEnabled,
                    available: Boolean(this.settings),
                    saving: this.calculationsSaving,
                    toggle: this.toggleCalculations,
                },
                {
                    id: 'attendance',
                    label: 'Anwesenheiten',
                    icon: 'mdi-account-check-outline',
                    description: 'Anwesenheiten im Kursdetail anzeigen. Die erfassten Anwesenheiten bleiben erhalten.',
                    enabled: this.attendanceVisible,
                    available: this.settings?.teaching_show_attendance_available === true,
                    unavailableHint: this.settings && this.settings.teaching_show_attendance_available !== true
                        ? 'Diese Einstellung ist derzeit nicht verfügbar.'
                        : '',
                    saving: this.attendanceSaving,
                    toggle: this.toggleAttendanceDisplay,
                },
                ...[
                    { id: 'works', label: 'Arbeiten', icon: 'mdi-clipboard-text-outline', preference: 'teaching_show_works' },
                    { id: 'games', label: 'Spiele', icon: 'mdi-gamepad-variant-outline', preference: 'teaching_show_games' },
                ].map(({ id, label, icon, preference }) => ({
                    id,
                    label,
                    icon,
                    description: `${label} in der Tabelle im Kursdetail anzeigen.`,
                    enabled: this.settings?.[preference] !== false,
                    available: courseRowsAvailable,
                    unavailableHint: this.settings && !courseRowsAvailable ? 'Diese Einstellung ist derzeit nicht verfügbar.' : '',
                    saving: this.courseRowSaving === preference,
                    toggle: (enabled) => this.saveCourseRowVisibility(preference, enabled),
                })),
            ]
        },
        ...mapWritableState(useTeachingStore, ['settings']),
        ...mapWritableState(useCourseStore, ['courses']),
        ...mapWritableState(useSchoolyearStore, ['schoolyears']),
        schemas() {
            return this.settings?.teaching_schemas || []
        },
        activeSchoolyearConcern() {
            return this.normalizeSchoolyearConcern(this.config?.selected_schoolyear?.concerns)
        },
        previousSchoolyearConcern() {
            const parsedConcern = this.parseSchoolyearConcern(this.activeSchoolyearConcern)

            if (!parsedConcern) {
                return null
            }

            return `${parsedConcern.startYear - 1}/${String(parsedConcern.endYear - 1).slice(-2)}`
        },
        previousSchoolyear() {
            const previousConcern = this.previousSchoolyearConcern

            if (!previousConcern) {
                return null
            }

            return (this.schoolyears || []).find((schoolyear) => this.normalizeSchoolyearConcern(schoolyear?.concerns) === previousConcern) || null
        },
        schoolyearImportLabel() {
            if (!this.previousSchoolyear) {
                return 'Import nicht möglich!'
            }

            return `Import vom Schuljahr: ${this.previousSchoolyear.concerns}`
        },
        selectedSchema() {
            return this.schemas.find((schema) => schema.id === this.selected_schema_id) || null
        },
        selectedSchemaInUse() {
            return (this.courses || []).some((c) => c.teaching_schema_id === this.selected_schema_id)
        },
        selectedSchemaCourseUsageCount() {
            return (this.courses || []).filter((course) => course.teaching_schema_id === this.selected_schema_id).length
        },
        selectedSchemaWorkCount() {
            return this.selectedSchema?.works?.length || 0
        },
        selectedSchemaCategoryCount() {
            return this.selectedSchema?.grading?.categories?.length || 0
        },
        selectedSchemaUsageItems() {
            return [
                { count: this.selectedSchemaCourseUsageCount, label: 'Kurse' },
                { count: this.selectedSchemaWorkCount, label: 'Arbeiten' },
                { count: this.selectedSchemaCategoryCount, label: 'Kategorien' },
            ].filter((item) => item.count > 0)
        },
        selectedSchemaUsageWarningVisible() {
            return this.selectedSchemaUsageItems.length > 0
        },
        selectedSchemaIsStandard() {
            const schema = this.schemas.find((s) => s.id === this.selected_schema_id)
            return schema?.name === 'Standard'
        },
        canManageOwnHolidays() {
            const roles = this.config?.roles || []
            return roles.includes('teacher') || roles.includes('admin') || roles.includes('super_admin')
        },
        showBehaviourEnabled() {
            return this.settings?.teaching_show_behaviour !== false
        },
        usesLegacyTeachingSettings() {
            const schoolyear = this.parseSchoolyearConcern(this.activeSchoolyearConcern)

            return !schoolyear || schoolyear.startYear <= 2025
        },
        availablePanels() {
            const panels = [
                { id: 'basic', label: 'Grundeinstellungen', icon: 'mdi-cog-outline' },
                { id: 'entries', label: 'Noten & Einträge', icon: 'mdi-format-list-bulleted-type' },
            ]

            if (this.usesLegacyTeachingSettings) {
                if (this.showBehaviourEnabled) {
                    panels.push({ id: 'behaviour', label: 'Verhalten', icon: 'mdi-account-alert-outline' })
                }

                panels.push(
                    { id: 'notifications', label: 'Verständigungen', icon: 'mdi-bell-outline' },
                    { id: 'schemas', label: 'Benotungsschemas', icon: 'mdi-book-cog-outline' },
                )
            }

            if (this.canManageOwnHolidays) {
                panels.push({ id: 'my_holidays', label: 'Eigene freie Tage', icon: 'mdi-calendar-heart' })
            }

            panels.push({ id: 'backup', label: 'Datensicherung', icon: 'mdi-database-check-outline' })

            return panels
        },
        mirroredPanelSelection: {
            get() {
                return this.active_panel
            },
            set(value) {
                const selectedPanel = Array.isArray(value) ? value[0] : value
                if (!selectedPanel) {
                    return
                }
                this.activatePanel(selectedPanel)
            },
        },
    },

    watch: {
        active_panel(newPanel) {
            if (this.$route?.query?.panel !== newPanel) {
                this.$router.replace({ path: this.$route.path, query: { panel: newPanel } }).catch(() => {})
            }
        },
        canManageOwnHolidays(newValue) {
            if (!newValue && this.active_panel === 'my_holidays') {
                this.active_panel = this.showBehaviourEnabled ? 'behaviour' : 'basic'
            }
        },
        'settings.teaching_show_behaviour'(newValue) {
            if (newValue === false && this.active_panel === 'behaviour') {
                this.active_panel = 'basic'
            }
        },
        usesLegacyTeachingSettings() {
            this.ensureActivePanelAvailable()
        },
    },

    methods: {
        async saveCourseRowVisibility(preference, enabled) {
            if (this.isLocked || this.settings?.teaching_course_rows_available !== true) return

            this.courseRowSaving = preference
            try {
                await this.teachingStore.saveSettings({ [preference]: enabled })
            } finally {
                this.courseRowSaving = null
            }
        },
        async toggleCalculations() {
            if (this.isLocked || !this.settings) return

            this.calculationsSaving = true
            try {
                await this.teachingStore.saveSettings({ teaching_calculations_enabled: !this.calculationsEnabled })
            } finally {
                this.calculationsSaving = false
            }
        },
        async toggleAttendanceDisplay() {
            if (this.isLocked || this.settings?.teaching_show_attendance_available !== true || this.attendanceSaving) return

            this.attendanceSaving = true
            try {
                await this.teachingStore.saveSettings({ teaching_show_attendance: !this.attendanceVisible })
            } finally {
                this.attendanceSaving = false
            }
        },
        async toggleCurricula() {
            if (this.isLocked || !this.settings || this.curriculaSaving) return

            this.curriculaSaving = true
            try {
                const saved = await this.teachingStore.saveSettings({ teaching_curricula_enabled: !this.curriculaEnabled })
                if (saved) await this.courseStore.index()
            } finally {
                this.curriculaSaving = false
            }
        },
        async runSchemaSettingsMutation(action, callback) {
            if (this.schema_settings_saving_action) {
                return false
            }

            this.schema_settings_saving_action = action
            await this.$nextTick()

            try {
                return await callback()
            } finally {
                this.schema_settings_saving_action = null
            }
        },
        isPanelActive(panel) {
            return this.active_panel === panel
        },
        activatePanel(panel) {
            const panelExists = this.availablePanels.some((availablePanel) => availablePanel.id === panel)
            if (!panelExists) {
                return
            }
            this.active_panel = panel
        },
        ensureActivePanelAvailable() {
            const activePanelIsAvailable = this.active_panel === 'display' || this.availablePanels.some((panel) => panel.id === this.active_panel)

            if (activePanelIsAvailable) {
                return
            }

            this.active_panel = this.availablePanels.some((panel) => panel.id === 'entries') ? 'entries' : 'basic'
        },
        isSchemaPanelActive(panel) {
            return this.active_schema_panel === panel
        },
        activateSchemaPanel(panel) {
            this.active_schema_panel = panel
        },
        normalizeSchoolyearConcern(value) {
            if (typeof value !== 'string') {
                return ''
            }

            const match = value.match(/(\d{4})\/(\d{2}|\d{4})/)

            return match ? `${match[1]}/${match[2].slice(-2)}` : ''
        },
        parseSchoolyearConcern(value) {
            const normalizedValue = this.normalizeSchoolyearConcern(value)
            const match = normalizedValue.match(/^(\d{4})\/(\d{2})$/)

            if (!match) {
                return null
            }

            const startYear = Number(match[1])
            const endYear = Number(`${String(startYear).slice(0, 2)}${match[2]}`)

            if (!Number.isFinite(startYear) || !Number.isFinite(endYear)) {
                return null
            }

            return { startYear, endYear }
        },
        openSchemaImportDialog() {
            this.schema_import_dialog_open = true
        },
        closeSchemaImportDialog() {
            this.schema_import_dialog_open = false
        },
        openSchemaResetDialog() {
            this.schema_reset_dialog_open = true
        },
        closeSchemaResetDialog() {
            this.schema_reset_dialog_open = false
        },
        async importSchema() {
            this.schema_import_loading = true

            try {
                const imported = await this.teachingStore.importSchema(this.selected_schema_id)

                if (imported) {
                    this.refreshSelectedSchemaPanels()
                    this.closeSchemaImportDialog()
                }
            } finally {
                this.schema_import_loading = false
            }
        },
        async resetSchema() {
            this.schema_reset_loading = true

            try {
                const reset = await this.teachingStore.resetSchema(this.selected_schema_id)

                if (reset) {
                    this.refreshSelectedSchemaPanels()
                    this.closeSchemaResetDialog()
                }
            } finally {
                this.schema_reset_loading = false
            }
        },
        refreshSelectedSchemaPanels() {
            this.schema_panel_revision += 1
        },
        selectSchema(id) {
            this.selected_schema_id = id
            this.is_renaming = false
            this.is_deleting = false
        },

        async newSchema() {
            await this.runSchemaSettingsMutation('new-schema', async () => {
                const standard = this.schemas.find((s) => s.name === 'Standard')
                const schemas = [...this.schemas]
                const newId = crypto.randomUUID()
                schemas.push({
                    id: newId,
                    name: 'Neues Schema',
                    works: JSON.parse(JSON.stringify(standard?.works || [])),
                    grading: JSON.parse(JSON.stringify(standard?.grading || {})),
                })
                await this.teachingStore.saveSettings({ teaching_schemas: schemas })
                this.selected_schema_id = newId
            })
        },

        startRename() {
            const schema = this.schemas.find((s) => s.id === this.selected_schema_id)
            if (!schema) return
            this.rename_value = schema.name
            this.is_renaming = true
            this.is_deleting = false
        },

        async saveRename() {
            if (!this.rename_value.trim()) return
            await this.runSchemaSettingsMutation('rename-schema', async () => {
                const schemas = this.schemas.map((s) => (s.id === this.selected_schema_id ? { ...s, name: this.rename_value.trim() } : s))
                await this.teachingStore.saveSettings({ teaching_schemas: schemas })
                this.is_renaming = false
            })
        },

        async deleteSchema() {
            await this.runSchemaSettingsMutation('delete-schema', async () => {
                const schemas = this.schemas.filter((s) => s.id !== this.selected_schema_id)
                await this.teachingStore.saveSettings({ teaching_schemas: schemas })
                this.selected_schema_id = schemas.length ? schemas[0].id : null
                this.is_deleting = false
            })
        },
    },
}
</script>

<style scoped>
.teaching-settings-toolbar-btn {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 650;
}

.teaching-settings-content-shell {
    border-radius: 16px;
    border: 1px solid rgba(16, 38, 58, 0.08);
    background: rgba(255, 255, 255, 0.66);
    padding: 8px;
}

.settings-schema-panel-toggles {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    border-radius: 14px;
    border: 1px solid rgba(16, 38, 58, 0.09);
    background: rgba(255, 255, 255, 0.76);
    padding: 10px;
}

.teaching-display-panel {
    --tile-ink: var(--v4-teaching-ink, #205576);
    --tile-tint: var(--v4-teaching-tint, #eaf3fa);

    max-width: 660px;
    margin-inline: calc(-1 * var(--teaching-content-gutter, 0px));
    color: var(--v4-ink, #162822);
    border: 1px solid var(--v4-line, #d7e1da);
    background: var(--v4-card, #fff);
}

.teaching-display-list {
    margin: 0;
    padding: 2px 18px;
    list-style: none;
}

.teaching-display-row {
    display: grid;
    grid-template-columns: 38px minmax(0, 1fr) auto;
    align-items: center;
    gap: 14px;
    min-height: 76px;
    padding-block: 12px;
}

.teaching-display-row + .teaching-display-row {
    border-top: 1px solid var(--v4-line, #d7e1da);
}

.teaching-display-row__icon {
    width: 38px;
    height: 38px;
    border-radius: 9px;
    background: var(--tile-tint);
    color: var(--tile-ink);
    font-size: 20px;
}

.teaching-display-row__copy h3 {
    font-size: 1rem;
    font-weight: 650;
    line-height: 1.25;
}

.teaching-display-row__copy p {
    margin-top: 4px;
    color: var(--v4-muted, #4a6057);
    font-size: .875rem;
    line-height: 1.4;
}

@media (max-width: 480px) {
    .teaching-display-list { padding-inline: 12px; }
    .teaching-display-row { grid-template-columns: 32px minmax(0, 1fr) auto; gap: 8px; }
    .teaching-display-row__icon { width: 32px; height: 32px; }
}
</style>

<template>
    <section class="basic-settings" aria-labelledby="basic-settings-heading">
        <header class="basic-settings__header">
            <h2 id="basic-settings-heading" class="basic-settings__title">Grundeinstellungen</h2>
            <p class="basic-settings__subtitle">Persönliche Einstellungen für deinen Unterricht</p>
        </header>

        <v-row class="w-100 ma-0" dense align="start">
            <v-col cols="12" md="7" class="basic-settings__col">
                <section class="basic-settings-card basic-settings-card--model" aria-labelledby="basic-settings-model-heading">
                    <h3 id="basic-settings-model-heading" class="basic-settings-card__heading">Notenberechnung</h3>
                    <p class="basic-settings-card__intro">
                        Wähle die Berechnung für die automatisch ermittelten Noten in deinen Kursen.
                    </p>

                    <fieldset class="basic-settings-fieldset" aria-describedby="basic-settings-model-notes">
                        <legend class="basic-settings-legend">Rechenmodell</legend>
                        <label
                            v-for="option in gradeModeOptions"
                            :key="option.value"
                            class="basic-settings-option"
                            :class="{ 'basic-settings-option--disabled': gradeModeDisabled }">
                            <input
                                type="radio"
                                name="teaching_grade_calculation_mode"
                                :value="option.value"
                                :checked="gradeCalculationMode === option.value"
                                :disabled="gradeModeDisabled"
                                @change="selectGradeCalculationMode(option.value, $event)">
                            <span class="basic-settings-option__copy">
                                <strong>{{ option.label }}</strong>
                                <span class="basic-settings-option__description">{{ option.description }}</span>
                            </span>
                        </label>
                    </fieldset>

                    <p
                        v-if="calculationsDisabled"
                        id="basic-settings-calculations-disabled"
                        class="basic-settings-notice"
                        role="status">
                        Notenberechnungen sind deaktiviert. Aktiviere „Berechnungen“ unter „Anzeige“, um das Rechenmodell zu ändern.
                    </p>

                    <div id="basic-settings-model-notes" class="basic-settings-notes">
                        <p class="basic-settings-note">Manuell eingetragene Noten bleiben unverändert.</p>
                        <p class="basic-settings-note">
                            Unvollständig konfigurierte Kurse liefern möglicherweise keine berechnete Note.
                        </p>
                    </div>
                </section>
            </v-col>

            <v-col cols="12" md="5" class="basic-settings__col">
                <section class="basic-settings-card" aria-label="Schuljahr und Anzeige">
                    <div>
                        <h3 class="basic-settings-card__heading">Semesterbeginn</h3>
                        <p class="basic-settings-card__intro">
                            Beginn des 2. Semesters laut Schuljahr:
                            <strong>{{ semester2DateFallback ? formatDate(semester2DateFallback) : 'Nicht hinterlegt' }}</strong>
                        </p>

                        <div class="basic-settings-date-row">
                            <v-date-input
                                v-model="semester2DateInput"
                                label="Persönliches Ersatzdatum"
                                :readonly="!is_editing"
                                class="flex-grow-1" />
                            <v-btn
                                v-if="!is_editing"
                                icon="mdi-pencil"
                                color="primary"
                                variant="tonal"
                                aria-label="Persönliches Ersatzdatum bearbeiten"
                                @click="is_editing = true" />
                            <template v-else>
                                <v-btn
                                    icon="mdi-check"
                                    color="success"
                                    variant="flat"
                                    aria-label="Persönliches Ersatzdatum speichern"
                                    @click="save" />
                                <v-btn
                                    icon="mdi-close"
                                    color="warning"
                                    variant="flat"
                                    aria-label="Bearbeitung abbrechen"
                                    @click="cancel" />
                            </template>
                        </div>

                        <div v-if="is_editing" class="d-flex flex-wrap ga-1 mt-1">
                            <v-chip size="small" variant="outlined" class="cursor-pointer" @click="semester2DateInput = new Date()">
                                Heute: {{ formatDate(new Date()) }}
                            </v-chip>
                            <v-chip
                                v-if="semester2DateFallback"
                                size="small"
                                variant="outlined"
                                class="cursor-pointer"
                                @click="semester2DateInput = toDate(semester2DateFallback)">
                                2. Sem (Schuljahr): {{ formatDate(semester2DateFallback) }}
                            </v-chip>
                        </div>
                        <p class="basic-settings-note mt-2">Ein Datum aus dem Schuljahr hat Vorrang.</p>
                    </div>

                    <div class="basic-settings-group-divided">
                        <h3 class="basic-settings-card__heading">Anzeige</h3>
                        <div class="d-flex flex-wrap align-center justify-space-between ga-2 mt-2">
                            <span id="basic-settings-behaviour-label" class="basic-settings-behaviour-label">Verhalten anzeigen</span>
                            <v-btn-toggle
                                :model-value="showBehaviourEnabled ? 'yes' : 'no'"
                                aria-labelledby="basic-settings-behaviour-label"
                                mandatory
                                color="primary"
                                density="compact"
                                :disabled="is_saving_show_behaviour"
                                @update:model-value="saveShowBehaviour">
                                <v-btn value="yes">JA</v-btn>
                                <v-btn value="no">NEIN</v-btn>
                            </v-btn-toggle>
                        </div>
                    </div>
                </section>
            </v-col>
        </v-row>
    </section>
</template>

<script>
import { mapWritableState } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { parseLocalDate } from '@/helpers/date'

export default {
    beforeMount() {
        this.syncInput()
    },

    data() {
        return {
            is_editing: false,
            semester2DateInput: null,
            originalValue: null,
            is_saving_show_behaviour: false,
            is_saving_grade_mode: false,
            gradeModeOptions: [
                {
                    value: 'legacy',
                    label: 'Berechnung',
                    description: 'Bisherige Regeln und Gewichtungen.',
                },
                {
                    value: 'proposed',
                    label: 'Berechnung neu',
                    description: 'Teilnoten nach der neuen Berechnung. Prüfungen wirken über die Prüfungstabelle.',
                },
            ],
        }
    },

    computed: {
        ...mapWritableState(useAdminStore, ['config']),
        ...mapWritableState(useTeachingStore, ['settings']),
        semester2DateFallback() {
            return this.config?.selected_schoolyear?.sem_2_start || ''
        },
        showBehaviourEnabled() {
            return this.settings?.teaching_show_behaviour !== false
        },
        gradeCalculationMode() {
            return this.settings?.teaching_grade_calculation_mode ?? 'legacy'
        },
        calculationsDisabled() {
            return this.settings?.teaching_calculations_enabled === false
        },
        gradeModeDisabled() {
            return !this.settings || this.is_saving_grade_mode || this.calculationsDisabled
        },
    },

    watch: {
        'config.user.teaching_count_for_semester_2_date'() {
            this.syncInput()
        },
        gradeCalculationMode() {
            this.$nextTick(() => this.syncGradeModeRadios())
        },
    },

    methods: {
        syncInput() {
            const override = this.config?.user?.teaching_count_for_semester_2_date
            const dateStr = override || this.semester2DateFallback || ''
            this.semester2DateInput = dateStr ? this.toDate(dateStr) : null
            this.originalValue = this.semester2DateInput
        },
        syncGradeModeRadios() {
            if (!this.$el?.querySelectorAll) return

            this.$el.querySelectorAll('input[name="teaching_grade_calculation_mode"]').forEach((radio) => {
                radio.checked = radio.value === this.gradeCalculationMode
            })
        },
        async selectGradeCalculationMode(mode, event) {
            if (event?.target) {
                event.target.checked = mode === this.gradeCalculationMode
            }
            this.syncGradeModeRadios()

            if (this.gradeModeDisabled || mode === this.gradeCalculationMode) {
                this.$nextTick(() => this.syncGradeModeRadios())
                return
            }

            this.is_saving_grade_mode = true
            try {
                await useTeachingStore().saveSettings({
                    teaching_grade_calculation_mode: mode,
                })
            } catch {
                // Der Store meldet Fehler und behält die bisherigen Einstellungen.
            } finally {
                this.is_saving_grade_mode = false
                this.$nextTick(() => this.syncGradeModeRadios())
            }
        },
        async save() {
            const value = this.semester2DateInput ? this.toDateString(this.semester2DateInput) : null
            await useTeachingStore().saveSemester2Date(value)
            this.is_editing = false
            this.originalValue = this.semester2DateInput
        },
        async saveShowBehaviour(value) {
            const enabled = value === 'yes'
            if (enabled === this.showBehaviourEnabled || this.is_saving_show_behaviour) {
                return
            }

            this.is_saving_show_behaviour = true
            try {
                await useTeachingStore().saveSettings({
                    teaching_show_behaviour: enabled,
                })
            } finally {
                this.is_saving_show_behaviour = false
            }
        },
        cancel() {
            this.semester2DateInput = this.originalValue
            this.is_editing = false
        },
        toDate(str) {
            return parseLocalDate(str)
        },
        toDateString(date) {
            const d = parseLocalDate(date)
            const year = d.getFullYear()
            const month = String(d.getMonth() + 1).padStart(2, '0')
            const day = String(d.getDate()).padStart(2, '0')
            return `${year}-${month}-${day}`
        },
        formatDate(date) {
            if (!date) return ''
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
    },
}
</script>

<style scoped>
.basic-settings {
    width: 100%;
    min-width: 0;
    color: var(--v4-ink, #17243b);
}

.basic-settings__header {
    margin: 0 0 14px;
    padding-inline: 2px;
}

.basic-settings__title {
    margin: 0;
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.25;
    color: var(--v4-ink, #17243b);
}

.basic-settings__subtitle {
    margin: 3px 0 0;
    font-size: .9rem;
    line-height: 1.5;
    color: var(--v4-muted, #4c5870);
}

.basic-settings__col {
    align-self: flex-start;
}

.basic-settings-card {
    min-width: 0;
    padding: clamp(16px, 2.4vw, 24px);
    border: 1px solid var(--v4-line, #dfe3ec);
    border-radius: var(--v4-teaching-panel-radius, 12px);
    background: var(--v4-card, #fff);
    color: var(--v4-ink, #17243b);
}

.basic-settings-card--model {
    border-top: 3px solid var(--v4-teaching-ink, var(--v-theme-primary, #5664ba));
}

.basic-settings-card__heading {
    margin: 0 0 4px;
    font-size: 1.12rem;
    font-weight: 700;
    line-height: 1.35;
    color: var(--v4-ink, #17243b);
}

.basic-settings-card__intro {
    margin: 0;
    font-size: .9rem;
    line-height: 1.5;
    color: var(--v4-muted, #4c5870);
}

.basic-settings-fieldset {
    display: grid;
    gap: 8px;
    min-width: 0;
    margin: 16px 0 12px;
    padding: 0;
    border: 0;
}

.basic-settings-legend {
    margin-bottom: 6px;
    padding: 0;
    font-size: .9rem;
    font-weight: 650;
    color: var(--v4-ink, #17243b);
}

.basic-settings-option {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    min-height: 60px;
    padding: 12px 14px;
    border: 1px solid var(--v4-line, #dfe3ec);
    border-radius: 8px;
    background: var(--v4-card, #fff);
    cursor: pointer;
    transition: background-color .15s ease, border-color .15s ease;
}

.basic-settings-option:not(.basic-settings-option--disabled):hover {
    border-color: var(--v4-teaching-ink, #4654a7);
    background: var(--v4-hover, #f7f9fc);
}

.basic-settings-option:has(input:checked) {
    border-color: var(--v4-teaching-ink, #4654a7);
    background: var(--v4-teaching-tint, #edf0fc);
}

.basic-settings-option--disabled {
    cursor: not-allowed;
}

.basic-settings-option:has(input:focus-visible) {
    outline: 2px solid var(--v4-teaching-ink, #3c50ab);
    outline-offset: 3px;
}

.basic-settings-option input[type='radio'] {
    flex-shrink: 0;
    width: 18px;
    height: 18px;
    margin: 3px 0 0;
    accent-color: var(--v4-teaching-ink, #4654a7);
    cursor: inherit;
}

.basic-settings-option input[type='radio']:focus-visible {
    outline: 2px solid var(--v4-teaching-ink, #3c50ab);
    outline-offset: 2px;
}

.basic-settings-option__copy {
    min-width: 0;
}

.basic-settings-option__copy strong {
    display: block;
    font-size: .95rem;
    color: var(--v4-ink, #17243b);
}

.basic-settings-option__description {
    display: block;
    margin-top: 2px;
    font-size: .875rem;
    line-height: 1.45;
    color: var(--v4-muted, #4c5870);
}

.basic-settings-notes {
    display: grid;
    gap: 2px;
    margin-top: 8px;
}

.basic-settings-note {
    margin: 0;
    font-size: .8125rem;
    line-height: 1.45;
    color: var(--v4-muted, #4c5870);
}

.basic-settings-notice {
    margin: 0 0 12px;
    padding: 8px 10px;
    border: 1px solid rgba(var(--v-theme-warning, 237 108 2), .45);
    border-radius: 6px;
    background: rgba(var(--v-theme-warning, 237 108 2), .1);
    font-size: .85rem;
    line-height: 1.45;
    color: var(--v4-ink, #17243b);
}

.basic-settings-date-row {
    display: flex;
    flex-direction: row;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
}

.basic-settings-group-divided {
    margin-top: 20px;
    padding-top: 16px;
    border-top: 1px solid var(--v4-line, #e3e7ed);
}

.basic-settings-behaviour-label {
    font-size: .9rem;
    color: var(--v4-ink, #17243b);
}
</style>

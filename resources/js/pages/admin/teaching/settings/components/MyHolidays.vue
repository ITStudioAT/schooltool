<template>
    <section class="my-holidays" aria-labelledby="my-holidays-heading">
        <header class="my-holidays__header">
            <h2 id="my-holidays-heading" class="my-holidays__title">Eigene freie Tage</h2>
            <p class="my-holidays__subtitle">Persönliche freie Tage eintragen und allgemeine freie Tage der Schule einsehen.</p>
        </header>

        <div class="my-holidays__stack">
            <section class="my-holidays__card my-holidays__entry" aria-labelledby="holiday-create-heading">
                <h3 id="holiday-create-heading" class="my-holidays__card-title">Freie Tage eintragen</h3>
                <p class="my-holidays__card-subtitle">Für einen einzelnen Tag genügt das Startdatum.</p>

                <v-form ref="form" v-model="is_valid" class="holiday-form" :disabled="isSavingMyHolidays" @submit.prevent="createHolidays">
                    <div class="holiday-fields">
                        <v-date-input
                            v-model="data.date_from"
                            label="Startdatum"
                            hide-details="auto"
                            :disabled="isSavingMyHolidays" />
                        <v-date-input
                            v-model="data.date_until"
                            label="Enddatum (optional)"
                            hide-details="auto"
                            :disabled="isSavingMyHolidays" />
                        <v-text-field
                            v-model="data.reason"
                            label="Grund (optional)"
                            :rules="[maxLength(255)]"
                            hide-details="auto"
                            :disabled="isSavingMyHolidays" />
                    </div>
                    <div class="holiday-form-actions">
                        <v-btn type="button" variant="text" min-height="44" :disabled="isSavingMyHolidays" @click="resetForm">
                            Zurücksetzen
                        </v-btn>
                        <v-btn
                            color="primary"
                            variant="flat"
                            min-height="44"
                            type="submit"
                            :loading="my_holidays_save_action === 'create'"
                            :disabled="!data.date_from || isSavingMyHolidays">
                            Freie Tage eintragen
                        </v-btn>
                    </div>
                </v-form>
            </section>

            <section class="my-holidays__card my-holidays__overview" aria-labelledby="holiday-overview-heading">
                <div class="holiday-overview-head">
                    <div class="holiday-overview-heading">
                        <h3 id="holiday-overview-heading" class="my-holidays__card-title">Übersicht der freien Tage</h3>
                        <p v-if="!isLoadingHolidays && !holidaysLoadError" class="holiday-overview-count" aria-live="polite">
                            {{ overviewCountLabel }}
                        </p>
                    </div>
                    <div class="holiday-filters" role="group" aria-label="Freie Tage filtern">
                        <v-btn
                            v-for="option in scopeFilterOptions"
                            :key="option.value"
                            class="holiday-filter"
                            :class="{ 'holiday-filter--active': scopeFilter === option.value }"
                            size="small"
                            min-height="44"
                            color="primary"
                            :variant="scopeFilter === option.value ? 'tonal' : 'text'"
                            :aria-pressed="scopeFilter === option.value"
                            @click="scopeFilter = option.value">
                            {{ option.label }}
                        </v-btn>
                    </div>
                </div>

                <div class="holiday-overview-body" :aria-busy="isLoadingHolidays ? 'true' : 'false'">
                    <div v-if="isLoadingHolidays" class="holiday-state" role="status">Freie Tage werden geladen …</div>
                    <div v-else-if="holidaysLoadError" class="holiday-state holiday-state--error" role="alert">
                        <p class="holiday-state__text">Die freien Tage konnten nicht geladen werden.</p>
                        <v-btn color="primary" variant="tonal" min-height="44" :disabled="isLoadingHolidays" @click="loadMyHolidays">
                            Erneut versuchen
                        </v-btn>
                    </div>
                    <template v-else>
                        <div v-if="visibleHolidays.length" class="holiday-column-head" aria-hidden="true">
                            <span>Datum</span>
                            <span>Art</span>
                            <span>Grund</span>
                            <span></span>
                        </div>
                        <ul v-if="visibleHolidays.length" class="holiday-rows">
                            <li
                                v-for="holiday in visibleHolidays"
                                :key="holiday.id"
                                class="holiday-row"
                                :class="{ 'holiday-row--readonly': holiday.scope !== 'teacher' }">
                                <div class="holiday-date">
                                    <span class="holiday-date__value">{{ formatDate(holiday.date) }}</span>
                                    <span class="holiday-weekday">{{ getWeekday(holiday.date) }}</span>
                                </div>
                                <v-chip
                                    size="small"
                                    variant="tonal"
                                    :class="['holiday-type', holiday.scope === 'teacher' ? 'holiday-type--own' : 'holiday-type--school']">
                                    {{ holiday.scope === 'school' ? 'Allgemein' : 'Eigener Tag' }}
                                </v-chip>
                                <p class="holiday-reason" :class="{ 'holiday-reason--empty': !holiday.reason }">
                                    {{ holiday.reason || 'Kein Grund angegeben' }}
                                </p>
                                <div v-if="holiday.scope === 'teacher'" class="holiday-actions">
                                    <v-btn
                                        size="small"
                                        color="primary"
                                        variant="text"
                                        min-height="44"
                                        min-width="44"
                                        title="Grund bearbeiten"
                                        aria-haspopup="dialog"
                                        :disabled="isSavingMyHolidays"
                                        @click="editHoliday(holiday)">
                                        Bearbeiten
                                    </v-btn>
                                    <v-btn
                                        size="small"
                                        color="error"
                                        variant="text"
                                        min-height="44"
                                        min-width="44"
                                        title="Eigenen freien Tag löschen"
                                        :loading="my_holidays_save_action === `delete:${holiday.id}`"
                                        :disabled="isSavingMyHolidays"
                                        @click="deleteHoliday(holiday)">
                                        Löschen
                                    </v-btn>
                                </div>
                            </li>
                        </ul>
                        <p v-else class="holiday-state holiday-state--empty">{{ emptyOverviewMessage }}</p>
                    </template>
                </div>
            </section>
        </div>

        <v-dialog :model-value="!!holidayEdit" persistent max-width="480" aria-label="Grund bearbeiten">
            <v-card v-if="holidayEdit">
                <v-form @submit.prevent="saveHolidayReason">
                    <v-card-title>Grund bearbeiten</v-card-title>
                    <v-card-text>
                        <div class="mb-3">{{ formatDate(holidayEdit.date) }}</div>
                        <v-text-field v-model="holidayEdit.reason" label="Grund" autofocus
                            :rules="[maxLength(255)]" hide-details="auto" :disabled="isSavingMyHolidays" />
                    </v-card-text>
                    <v-card-actions>
                        <v-btn min-height="44" :disabled="isSavingMyHolidays" @click="holidayEdit = null">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn min-height="44" color="primary" variant="flat" type="submit"
                            :loading="isSavingMyHolidays" :disabled="isSavingMyHolidays || holidayEdit.reason.length > 255">
                            Speichern
                        </v-btn>
                    </v-card-actions>
                </v-form>
            </v-card>
        </v-dialog>
    </section>
</template>

<script>
import { mapWritableState } from 'pinia'
import { useValidationRulesSetup } from '@/helpers/rules'
import { parseLocalDate } from '@/helpers/date'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useHolidayStore } from '@/stores/admin/teaching/HolidayStore'

export default {
    setup() {
        return useValidationRulesSetup()
    },

    async beforeMount() {
        this.courseStore = useCourseStore()
        this.holidayStore = useHolidayStore()
        await this.loadMyHolidays()
    },

    data() {
        return {
            courseStore: null,
            holidayStore: null,
            is_valid: false,
            data: {
                date_from: '',
                date_until: '',
                reason: '',
            },
            my_holidays_save_action: null,
            holidayEdit: null,
            scopeFilter: 'all',
            scopeFilterOptions: [
                { value: 'all', label: 'Alle' },
                { value: 'teacher', label: 'Eigene' },
                { value: 'school', label: 'Allgemeine' },
            ],
            isLoadingHolidays: true,
            holidaysLoadError: false,
        }
    },

    computed: {
        ...mapWritableState(useHolidayStore, ['my_holidays']),
        isSavingMyHolidays() {
            return this.my_holidays_save_action !== null
        },
        visibleHolidays() {
            const holidays = this.my_holidays || []
            if (this.scopeFilter === 'all') {
                return holidays
            }
            return holidays.filter((holiday) => holiday.scope === this.scopeFilter)
        },
        overviewCountLabel() {
            const count = this.visibleHolidays.length
            return `${count} ${count === 1 ? 'Eintrag' : 'Einträge'}`
        },
        emptyOverviewMessage() {
            if (!this.my_holidays?.length) {
                return 'Es sind noch keine freien Tage eingetragen.'
            }
            if (this.scopeFilter === 'teacher') {
                return 'Keine eigenen freien Tage vorhanden.'
            }
            if (this.scopeFilter === 'school') {
                return 'Keine allgemeinen freien Tage vorhanden.'
            }
            return 'Keine freien Tage in dieser Ansicht.'
        },
    },

    watch: {
        'data.date_from'(val) {
            if (val && val instanceof Date) {
                this.data.date_from = this.toDateString(val)
            }
        },
        'data.date_until'(val) {
            if (val && val instanceof Date) {
                this.data.date_until = this.toDateString(val)
            }
        },
    },

    methods: {
        async loadMyHolidays() {
            this.isLoadingHolidays = true
            this.holidaysLoadError = false

            try {
                const loaded = await this.holidayStore.indexMine()
                this.holidaysLoadError = !loaded
            } catch {
                this.holidaysLoadError = true
            } finally {
                this.isLoadingHolidays = false
            }
        },
        async runMyHolidayMutation(action, callback) {
            if (this.my_holidays_save_action) {
                return false
            }

            this.my_holidays_save_action = action
            await this.$nextTick()

            try {
                return await callback()
            } finally {
                this.my_holidays_save_action = null
            }
        },
        toDateString(date) {
            const parsed = parseLocalDate(date)
            const year = parsed.getFullYear()
            const month = String(parsed.getMonth() + 1).padStart(2, '0')
            const day = String(parsed.getDate()).padStart(2, '0')
            return `${year}-${month}-${day}`
        },
        formatDate(date) {
            if (!date) return ''
            const parsed = parseLocalDate(date)
            if (Number.isNaN(parsed.getTime())) return ''
            return parsed.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        getWeekday(date) {
            if (!date) return ''
            const parsed = parseLocalDate(date)
            if (Number.isNaN(parsed.getTime())) return ''
            return parsed.toLocaleDateString('de-DE', { weekday: 'long' })
        },
        resetForm() {
            this.data = {
                date_from: '',
                date_until: '',
                reason: '',
            }
        },
        async createHolidays() {
            if (!this.data.date_from) return
            await this.runMyHolidayMutation('create', async () => {
                const payload = {
                    date_from: this.data.date_from,
                    date_until: this.data.date_until || null,
                    reason: this.data.reason?.trim() || null,
                }

                const ok = await this.holidayStore.storeMine(payload)
                if (!ok) return

                await this.holidayStore.indexMine()
                await this.courseStore.index()
                this.resetForm()
            })
        },
        async deleteHoliday(holiday) {
            await this.runMyHolidayMutation(`delete:${holiday.id}`, async () => {
                const ok = await this.holidayStore.destroyMine(holiday.id)
                if (!ok) return

                await this.holidayStore.indexMine()
                await this.courseStore.index()
            })
        },
        editHoliday(holiday) {
            this.holidayEdit = { id: holiday.id, date: holiday.date, reason: holiday.reason || '' }
        },
        async saveHolidayReason() {
            const edit = this.holidayEdit
            if (!edit || edit.reason.length > 255) return

            await this.runMyHolidayMutation(`edit:${edit.id}`, async () => {
                const saved = await this.holidayStore.updateMineReason(edit.id, edit.reason.trim() || null)
                if (!saved) return

                this.holidayEdit = null
                await this.courseStore.index()
            })
        },
    },
}
</script>

<style scoped>
.my-holidays {
    --holiday-surface: var(--v4-card, #ffffff);
    --holiday-ink: var(--v4-ink, #162822);
    --holiday-muted: var(--v4-muted, #4a5b63);
    --holiday-line: var(--v4-line, #dce3e8);
    --holiday-row-line: rgba(var(--v-theme-primary), 0.1);
    --holiday-head-bg: var(--v4-canvas, #f3f6f7);
    --holiday-accent: var(--v4-teaching-ink, #205576);
    --holiday-accent-tint: var(--v4-teaching-tint, #eaf3fa);

    min-width: 0;
    padding: 12px clamp(4px, 1.5vw, 16px) 8px;
    color: var(--holiday-ink);
}

.my-holidays button:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.my-holidays__header {
    margin-bottom: 20px;
}

.my-holidays__title,
.my-holidays__card-title {
    margin: 0;
    color: var(--holiday-ink);
    line-height: 1.25;
}

.my-holidays__title {
    font-size: 1.5rem;
    font-weight: 700;
}

.my-holidays__subtitle {
    margin: 6px 0 0;
    color: var(--holiday-muted);
    font-size: 0.95rem;
    line-height: 1.45;
}

.my-holidays__stack {
    display: grid;
    gap: 16px;
}

.my-holidays__card {
    min-width: 0;
    border: 1px solid var(--holiday-line);
    border-radius: 12px;
    background: var(--holiday-surface);
}

.my-holidays__entry {
    padding: 20px;
    container-type: inline-size;
}

.my-holidays__card-title {
    font-size: 1.1rem;
    font-weight: 650;
}

.my-holidays__card-subtitle {
    margin: 5px 0 0;
    color: var(--holiday-muted);
    font-size: 0.875rem;
    line-height: 1.4;
}

.holiday-form {
    margin-top: 16px;
}

.holiday-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr)) minmax(0, 1.6fr);
    gap: 12px;
}

.holiday-fields > * {
    min-width: 0;
}

.holiday-form-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 12px;
}

.my-holidays__overview {
    container-type: inline-size;
    overflow: hidden;
}

.holiday-overview-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 16px 20px;
}

.holiday-overview-heading {
    min-width: 0;
}

.holiday-overview-count {
    margin: 5px 0 0;
    color: var(--holiday-muted);
    font-size: 0.875rem;
}

.holiday-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}

.holiday-filter {
    border: 1px solid transparent;
    border-radius: 6px;
}

.holiday-filter--active {
    border-color: rgba(var(--v-theme-primary), 0.3);
}

.holiday-column-head,
.holiday-row {
    display: grid;
    grid-template-columns: 8.5rem 7.5rem minmax(0, 1fr) 11rem;
    align-items: center;
    gap: 12px;
    padding: 10px 20px;
}

.holiday-rows {
    margin: 0;
    padding: 0;
    list-style: none;
}

.holiday-column-head {
    background: var(--holiday-head-bg);
    color: var(--holiday-ink);
    font-size: 0.875rem;
    font-weight: 600;
}

.holiday-row {
    grid-template-areas: 'date type reason actions';
    min-height: 62px;
    border-top: 1px solid var(--holiday-row-line);
}

.holiday-date {
    grid-area: date;
    min-width: 0;
    color: var(--holiday-ink);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.holiday-date__value {
    display: block;
}

.holiday-weekday {
    display: block;
    color: var(--holiday-muted);
    font-size: 0.8125rem;
    font-weight: 400;
}

.holiday-type {
    grid-area: type;
    justify-self: start;
    max-width: 100%;
    border-radius: 6px;
    font-size: 0.8rem;
    font-weight: 600;
}

.holiday-type--own {
    background-color: var(--holiday-accent-tint);
    color: var(--holiday-accent);
}

.holiday-type--school {
    background-color: var(--v4-disabled, #eef2f4);
    color: var(--holiday-ink);
}

.holiday-reason {
    grid-area: reason;
    min-width: 0;
    margin: 0;
    color: var(--holiday-ink);
    font-size: 0.875rem;
    line-height: 1.45;
    white-space: normal;
    overflow-wrap: anywhere;
}

.holiday-reason--empty {
    color: var(--holiday-muted);
    font-weight: 400;
}

.holiday-actions {
    grid-area: actions;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 4px;
}

.holiday-state {
    margin: 0;
    padding: 20px;
    border-top: 1px solid var(--holiday-row-line);
    color: var(--holiday-muted);
    font-size: 0.875rem;
}

.holiday-state--error {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    color: var(--holiday-ink);
}

.holiday-state__text {
    margin: 0;
}

@media (max-width: 41.25rem) {
    .my-holidays__entry {
        padding: 16px;
    }
}

@container (max-width: 41.25rem) {
    .holiday-fields {
        grid-template-columns: 1fr;
    }

    .holiday-overview-head {
        padding: 16px;
    }

    .holiday-column-head {
        display: none;
    }

    .holiday-row {
        grid-template-columns: minmax(0, 1fr) auto;
        grid-template-areas:
            'date type'
            'reason reason'
            'actions actions';
        gap: 6px 10px;
        padding: 12px 16px;
    }

    .holiday-row--readonly {
        grid-template-areas:
            'date type'
            'reason reason';
    }

    .holiday-type {
        align-self: start;
    }

    .holiday-state {
        padding: 16px;
    }
}
</style>

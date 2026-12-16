<template>
    <v-col cols="12">
        <v-card variant="outlined" class="sepp-weeks">
            <header class="sepp-weeks__heading">
                <v-icon icon="mdi-calendar-week" size="21" />
                <h2>Erste Schulwoche</h2>
                <span v-if="settings?.schoolyear">{{ settings.schoolyear }}</span>
            </header>

            <v-card-text v-if="loading" role="status">Wochen werden geladen …</v-card-text>
            <v-card-text v-else-if="!settings">
                <v-alert type="error" variant="tonal">{{ error }}</v-alert>
                <v-btn class="mt-3" min-height="44" variant="text" @click="load">Erneut versuchen</v-btn>
            </v-card-text>
            <v-card-text v-else-if="!settings.earliest_monday || !settings.latest_monday">
                <v-alert type="info" variant="tonal">Für dieses Schuljahr fehlen Beginn oder Ende.</v-alert>
            </v-card-text>
            <v-card-text v-else>
                <form class="sepp-weeks__form" @submit.prevent="save">
                    <p class="mb-4">
                        Die Zuordnung gilt für die Schule im ausgewählten Schuljahr. A- und B-Wochen wechseln ab diesem Montag fortlaufend.
                    </p>
                    <div class="sepp-weeks__fields">
                        <div>
                            <v-text-field
                                v-model="monday"
                                label="Montag der ersten Schulwoche"
                                type="date"
                                variant="outlined"
                                density="comfortable"
                                required
                                :min="settings.earliest_monday"
                                :max="settings.latest_monday"
                                :disabled="saving"
                                :error-messages="dateError"
                                hide-details="auto" />
                            <p v-if="weekRange" class="sepp-weeks__period" aria-live="polite">{{ weekRange }}</p>
                        </div>
                        <v-radio-group
                            v-model="firstWeek"
                            label="Die erste Schulwoche ist eine"
                            inline
                            hide-details
                            :disabled="saving">
                            <v-radio label="A-Woche" value="A" />
                            <v-radio label="B-Woche" value="B" />
                        </v-radio-group>
                    </div>
                    <p class="mb-3">
                        {{ settings.first_week ? `Gespeichert als ${settings.first_week}-Woche` : 'Noch keine Zuordnung gespeichert.' }}
                    </p>
                    <v-alert v-if="error" class="mb-3" type="error" variant="tonal">{{ error }}</v-alert>
                    <v-btn
                        color="primary"
                        type="submit"
                        variant="flat"
                        min-height="44"
                        :loading="saving"
                        :disabled="!monday || !firstWeek || (monday === settings.monday && firstWeek === settings.first_week)">
                        Speichern
                    </v-btn>
                    <span v-if="saved" class="ml-3" role="status">Zuordnung gespeichert.</span>
                </form>
            </v-card-text>
        </v-card>
    </v-col>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { show, update } from '@/actions/App/Http/Controllers/Admin/StudentsTimetables/SeppWeekController'

const settings = ref(null)
const monday = ref('')
const firstWeek = ref(null)
const loading = ref(false)
const saving = ref(false)
const saved = ref(false)
const error = ref('')
const dateError = ref('')
const formatDate = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeZone: 'UTC' })

const weekRange = computed(() => {
    if (!monday.value) return ''

    const start = new Date(`${monday.value}T00:00:00Z`)
    if (Number.isNaN(start.getTime()) || start.getUTCDay() !== 1) return ''

    const end = new Date(start)
    end.setUTCDate(end.getUTCDate() + 6)

    return `Montag, ${formatDate.format(start)} bis Sonntag, ${formatDate.format(end)}`
})

function applySettings(data) {
    settings.value = data
    monday.value = data.monday || ''
    firstWeek.value = data.first_week
}

async function load() {
    loading.value = true
    error.value = ''

    try {
        const response = await axios.get(show.url())
        applySettings(response.data.data)
    } catch (requestError) {
        error.value = requestError.response?.data?.message || 'Die Wochen konnten nicht geladen werden.'
    } finally {
        loading.value = false
    }
}

async function save() {
    if (saving.value || !settings.value || !monday.value || !firstWeek.value) return

    saving.value = true
    error.value = ''
    dateError.value = ''

    try {
        const response = await axios.put(update.url(), {
            schoolyear_id: settings.value.schoolyear_id,
            monday: monday.value,
            first_week: firstWeek.value,
        })
        applySettings(response.data.data)
        saved.value = true
    } catch (requestError) {
        const validation = requestError.response?.data
        dateError.value = validation?.errors?.monday?.[0] || ''
        if (!dateError.value) {
            error.value = validation?.message || 'Die Zuordnung konnte nicht gespeichert werden.'
        }
    } finally {
        saving.value = false
    }
}

watch([monday, firstWeek], () => {
    saved.value = false
    dateError.value = ''
}, { flush: 'sync' })

onMounted(load)
</script>

<style scoped>
.sepp-weeks {
    border-color: var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
    color: var(--v4-ink);
}

.sepp-weeks__heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    padding: 14px 16px;
    border-bottom: 1px solid var(--v4-line);
}

.sepp-weeks__heading h2 {
    font-size: 1.15rem;
    font-weight: 700;
}

.sepp-weeks__heading .v-icon {
    color: var(--v4-teaching-ink);
}

.sepp-weeks__heading span,
.sepp-weeks__period {
    color: var(--v4-muted);
}

.sepp-weeks__fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr));
    gap: 16px 24px;
    max-width: 660px;
    margin-bottom: 16px;
}

.sepp-weeks__period {
    margin-top: 6px;
}
</style>

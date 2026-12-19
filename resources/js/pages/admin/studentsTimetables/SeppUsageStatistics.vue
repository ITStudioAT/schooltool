<template>
    <v-col cols="12">
        <v-card rounded="lg">
            <v-card-title>Nutzungsstatistik</v-card-title>
            <v-card-text>
                <p class="mb-4">Ereignisse dieser Schule ab Einführung der Statistik. Zeitangaben in Wiener Ortszeit.</p>

                <form class="d-flex flex-wrap align-center ga-3 mb-4" @submit.prevent="applyFilters">
                    <v-text-field
                        v-model="fromInput" label="Von" type="date" density="compact"
                        variant="outlined" :max="untilInput || undefined" hide-details />
                    <v-text-field
                        v-model="untilInput" label="Bis" type="date" density="compact"
                        variant="outlined" :min="fromInput || undefined" hide-details />
                    <v-select
                        v-model="roleInput" label="Ansicht" density="compact" variant="outlined"
                        :items="roleOptions" hide-details />
                    <v-btn type="submit" variant="outlined">Anwenden</v-btn>
                    <v-btn v-if="from || until" :to="location({ from: null, until: null, page: null, group_page: null, time_page: null })" variant="text">
                        Gesamter Zeitraum
                    </v-btn>
                </form>

                <div v-if="mode === 'summary'" class="d-flex flex-wrap ga-2 mb-4">
                    <v-btn :to="location({ view: 'person' })" color="primary" variant="flat" prepend-icon="mdi-account-search-outline">
                        Details pro Person
                    </v-btn>
                    <v-btn :to="location({ view: 'action' })" color="primary" variant="outlined" prepend-icon="mdi-format-list-bulleted">
                        Details pro Aktion
                    </v-btn>
                </div>
                <div v-else class="d-flex flex-wrap align-center ga-3 mb-4">
                    <v-btn :to="backLink" variant="outlined" prepend-icon="mdi-arrow-left">{{ backLabel }}</v-btn>
                    <h2 class="text-subtitle-1 font-weight-bold">{{ detailTitle }}</h2>
                </div>

                <form v-if="canSearch" class="d-flex flex-wrap align-center ga-2 mb-4" @submit.prevent="applySearch">
                    <v-text-field
                        v-model="searchInput" label="Name oder Kontonummer" density="compact"
                        variant="outlined" hide-details maxlength="80" clearable />
                    <v-btn type="submit" variant="outlined" prepend-icon="mdi-magnify">Suchen</v-btn>
                </form>

                <v-progress-linear v-if="loading" indeterminate aria-label="Statistik wird geladen" />
                <v-alert v-else-if="failed" type="error" variant="tonal">
                    {{ failed }}
                    <v-btn class="ms-2" variant="text" @click="reload++">Erneut laden</v-btn>
                </v-alert>
                <template v-else-if="mode === 'summary'">
                    <p v-if="!hasSummaryEvents">Keine Ereignisse {{ from || until ? 'im gewählten Zeitraum' : 'vorhanden' }}.</p>
                    <v-row v-else>
                        <v-col v-for="context in visibleRoles" :key="context" cols="12" :sm="visibleRoles.length === 2 ? 6 : 12">
                            <v-sheet border rounded="lg" class="pa-4 fill-height">
                                <h2 class="text-subtitle-1 font-weight-bold mb-3">{{ roleLabel(context) }}</h2>
                                <p v-if="!summary[context]?.events">Keine Ereignisse.</p>
                                <dl v-else class="sepp-usage-totals">
                                    <dt>Konten mit SEPP-Nutzung</dt>
                                    <dd>{{ countFormat.format(summary[context].users) }}</dd>
                                    <dt>SEPP-Einstiege</dt>
                                    <dd>{{ countFormat.format(summary[context].entries) }}</dd>
                                    <dt>{{ context === 'teacher' ? 'Schooltool-Anmeldungen' : 'Manuelle Speicherungen' }}</dt>
                                    <dd>{{ countFormat.format(context === 'teacher' ? summary[context].logins : summary[context].manual_saves) }}</dd>
                                </dl>
                            </v-sheet>
                        </v-col>
                    </v-row>
                </template>
                <p v-else-if="!rows.length">Keine passenden Ereignisse vorhanden.</p>
                <v-table v-else-if="timestamps">
                    <thead><tr><th scope="col">Zeitpunkt</th></tr></thead>
                    <tbody>
                        <tr v-for="(timestamp, index) in rows" :key="index">
                            <td><time :datetime="timestamp">{{ dateFormat.format(new Date(timestamp)) }}</time></td>
                        </tr>
                    </tbody>
                </v-table>
                <v-table v-else>
                    <thead>
                        <tr>
                            <th v-if="showAccountColumn" scope="col">Konto</th>
                            <th v-if="showActionColumns" scope="col">Ansicht</th>
                            <th v-if="showActionColumns" scope="col">Aktion</th>
                            <th scope="col" class="text-end">Anzahl</th>
                            <th scope="col">{{ drilldown ? 'Zeitpunkte' : 'Details' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="`${row.user_id}-${row.context}-${row.action}`">
                            <td v-if="showAccountColumn">{{ accountLabel(row.user_id, row.name) }}</td>
                            <td v-if="showActionColumns">{{ roleLabel(row.context) }}</td>
                            <td v-if="showActionColumns">{{ actionLabel(row.action) }}</td>
                            <td class="text-end">{{ countFormat.format(row.total) }}</td>
                            <td>
                                <v-btn variant="text" :to="rowLink(row)" :aria-label="rowButtonLabel(row)">
                                    {{ drilldown ? 'Zeitpunkte' : mode === 'person' ? 'Aktionen' : 'Konten' }}
                                </v-btn>
                            </td>
                        </tr>
                    </tbody>
                </v-table>
                <v-pagination v-if="!loading && !failed && lastPage > 1" v-model="page" :length="lastPage" :total-visible="5" />
            </v-card-text>
        </v-card>
    </v-col>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { index } from '@/actions/App/Http/Controllers/Admin/StudentsTimetables/SeppUsageController'

const route = useRoute()
const router = useRouter()
const roleOptions = [
    { title: 'Alle Ansichten', value: '' },
    { title: 'Lehrpersonenansicht', value: 'teacher' },
    { title: 'Studierendenansicht', value: 'student' },
]
const labels = {
    login: 'Schooltool-Anmeldung',
    entry: 'SEPP geöffnet',
    student_selected: 'Studierenden ausgewählt',
    create_timetable: 'Stundenplan erstellen',
    manual_timetable: 'Manueller Stundenplan',
    without_student: 'Ohne Studierenden / Kein Student',
    without_student_continue: 'Weiter / Aktualisieren (ohne Studierenden)',
    availability: 'Freie Zeiten',
    empty_timetable: 'Leerer Stundenplan',
    personal_timetable: 'Mein gespeicherter Stundenplan',
    published_timetable: 'Stundenplan der Lehrperson',
    manual_saved: 'Eigenen manuellen Stundenplan gespeichert',
}
const dateFormat = new Intl.DateTimeFormat('de-AT', {
    dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Europe/Vienna',
})
const countFormat = new Intl.NumberFormat('de-AT')
const actionLabel = key => labels[key] || key
const roleLabel = key => roleOptions.find(option => option.value === key)?.title
const accountLabel = (id, name) => name ? `${name} (#${id})` : `Konto #${id}`

const queryValue = key => typeof route.query[key] === 'string' ? route.query[key] : ''
const from = computed(() => queryValue('from'))
const until = computed(() => queryValue('until'))
const role = computed(() => queryValue('role'))
const userId = computed(() => queryValue('user_id'))
const action = computed(() => queryValue('action'))
const actionContext = computed(() => queryValue('context'))
const search = computed(() => queryValue('search'))
const mode = computed(() => {
    const view = queryValue('view')
    if (view === 'action' || (!view && action.value && !userId.value)) return 'action'
    if (view === 'person' || (!view && userId.value)) return 'person'
    return 'summary'
})
const timestamps = computed(() => Boolean(userId.value && action.value && actionContext.value))
const drilldown = computed(() => mode.value === 'person' ? Boolean(userId.value) : Boolean(action.value))
const canSearch = computed(() => !timestamps.value && (mode.value === 'person' ? !drilldown.value : mode.value === 'action' && drilldown.value))
const showAccountColumn = computed(() => mode.value === 'person' ? !drilldown.value : drilldown.value)
const showActionColumns = computed(() => !showAccountColumn.value)
const visibleRoles = computed(() => role.value ? [role.value] : ['teacher', 'student'])
const pageKey = computed(() => timestamps.value ? 'time_page' : drilldown.value ? 'group_page' : 'page')
const page = computed({
    get: () => Math.max(1, Number.parseInt(queryValue(pageKey.value), 10) || 1),
    set: number => router.push(location({ [pageKey.value]: number > 1 ? String(number) : null })),
})

const fromInput = ref('')
const untilInput = ref('')
const roleInput = ref('')
const searchInput = ref('')
const rows = ref([])
const summary = ref({})
const accountName = ref('')
const lastPage = ref(1)
const loading = ref(false)
const failed = ref('')
const reload = ref(0)
const hasSummaryEvents = computed(() => visibleRoles.value.some(context => summary.value[context]?.events > 0))
const detailTitle = computed(() => {
    const person = accountLabel(userId.value, accountName.value)
    if (timestamps.value) return `${person} · ${actionLabel(action.value)}`
    if (drilldown.value) return mode.value === 'person' ? person : `${actionLabel(action.value)} · ${roleLabel(actionContext.value)}`
    return mode.value === 'person' ? 'Details pro Person' : 'Details pro Aktion'
})
const backLabel = computed(() => {
    if (!drilldown.value) return 'Zur Übersicht'
    if (timestamps.value) return mode.value === 'person' ? 'Zur Person' : 'Zur Aktion'
    return mode.value === 'person' ? 'Zur Personenliste' : 'Zur Aktionsliste'
})
const backLink = computed(() => {
    // Keep the chosen entry point even when opening a direct link without a view parameter.
    const view = mode.value
    if (!drilldown.value) return location({ view: null, page: null, search: null })
    if (!timestamps.value) return location({ view, user_id: null, action: null, context: null, group_page: null, search: mode.value === 'person' ? search.value : null })
    return view === 'person'
        ? location({ view, action: null, context: null, time_page: null })
        : location({ view, user_id: null, time_page: null })
})

function location(changes) {
    const query = { ...route.query }
    for (const [key, value] of Object.entries(changes)) {
        if (value) query[key] = value
        else delete query[key]
    }
    return { path: route.path, query }
}

function applyFilters() {
    const changes = {
        from: fromInput.value, until: untilInput.value, role: roleInput.value,
        view: mode.value === 'summary' ? null : mode.value,
        page: null, group_page: null, time_page: null,
    }
    if (roleInput.value && actionContext.value && roleInput.value !== actionContext.value) {
        Object.assign(changes, { action: null, context: null })
        if (mode.value === 'action') changes.user_id = null
    }
    void router.push(location(changes))
}

function applySearch() {
    void router.push(location({ search: (searchInput.value ?? '').trim(), [pageKey.value]: null }))
}

function rowLink(row) {
    if (drilldown.value) {
        return location({ user_id: String(row.user_id), action: row.action, context: row.context, time_page: null })
    }
    return mode.value === 'person'
        ? location({ user_id: String(row.user_id), group_page: null })
        : location({ action: row.action, context: row.context, search: null, group_page: null })
}

function rowButtonLabel(row) {
    const person = accountLabel(row.user_id, row.name)
    if (drilldown.value) return `Zeitpunkte für ${person}, ${actionLabel(row.action)}`
    if (mode.value === 'person') return `Aktionen für ${person}`
    return `Konten für ${actionLabel(row.action)}, ${roleLabel(row.context)}`
}

watch([from, until, role, search], ([start, end, context, term]) => {
    fromInput.value = start
    untilInput.value = end
    roleInput.value = context
    searchInput.value = term
}, { immediate: true })

const usageQuery = computed(() => {
    const params = { page: page.value }
    if (from.value) params.from = from.value
    if (until.value) params.until = until.value
    if (role.value) params.context = role.value
    if (mode.value === 'summary') return { ...params, view: 'summary' }
    if (canSearch.value && search.value) params.search = search.value
    if (userId.value) params.user_id = userId.value
    if (action.value) {
        params.action = action.value
        params.context = actionContext.value
    }
    if (!drilldown.value) params.view = mode.value === 'person' ? 'people' : 'actions'
    return params
})

watch([usageQuery, reload], async ([params], _, onCleanup) => {
    const request = new AbortController()
    onCleanup(() => request.abort())
    loading.value = true
    failed.value = ''

    try {
        const { data } = await axios.get(index.url(), { params, signal: request.signal })
        if (request.signal.aborted) return

        if (params.view === 'summary') summary.value = data.data
        else rows.value = data.data
        lastPage.value = data.last_page ?? 1
        accountName.value = data.account_name ?? (Array.isArray(data.data) && params.user_id ? data.data[0]?.name : '') ?? ''
    } catch (error) {
        if (request.signal.aborted) return

        failed.value = error?.response?.status === 422
            ? 'Die Filter sind ungültig. Bitte prüfen Sie den Zeitraum und die gewählte Ansicht.'
            : 'Die Nutzungsdaten konnten nicht geladen werden.'
    } finally {
        if (!request.signal.aborted) loading.value = false
    }
}, { immediate: true })
</script>

<style scoped>
.sepp-usage-totals {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 0.5rem 1rem;
}

.sepp-usage-totals dd {
    text-align: end;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}
</style>

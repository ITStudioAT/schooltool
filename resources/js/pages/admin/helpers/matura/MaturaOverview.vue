<template>
    <v-alert v-if="error" type="error" variant="tonal" class="mb-4" role="alert">
        {{ error }}
        <v-btn v-if="!creating" variant="text" @click="loadSessions">Erneut laden</v-btn>
    </v-alert>
    <v-alert v-if="!ready" type="info" variant="tonal">Die Freischaltung durch die Administration steht noch aus.</v-alert>
    <template v-else-if="creating">
        <div class="mb-4" aria-label="Zurücknavigation">
            <v-btn color="primary" variant="text" prepend-icon="mdi-arrow-left" :disabled="saving" @click="cancelCreation">Übersicht</v-btn>
        </div>
        <p v-if="draftWarning" class="text-body-2 mb-3" role="status">{{ draftWarning }}</p>
        <MaturaSetup :key="draftKey ?? schoolyearId" :schoolyear-id="schoolyearId" :draft="initialDraft" :busy="saving || loading"
            basics-only @draft="persistDraft" @cancel="cancelCreation" @save="saveMatura" />
    </template>
    <section v-else aria-labelledby="matura-list-heading">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <h2 id="matura-list-heading" class="text-h6">Maturen</h2>
            <v-btn color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="!schoolyearId || loading || saving" @click="openCreation">Neu anlegen</v-btn>
        </div>
        <p v-if="loading" class="text-body-2 pa-4" role="status">Maturen werden geladen …</p>
        <v-sheet v-else-if="!sessions.length && !error" border rounded="lg" class="pa-4 text-body-2 text-medium-emphasis">
            {{ schoolyearId ? 'Für dieses Schuljahr sind noch keine Maturen angelegt.' : 'Bitte zuerst ein Schuljahr auswählen.' }}
        </v-sheet>
        <template v-else-if="sessions.length">
            <v-sheet border rounded="lg">
                <ul class="matura-list" aria-label="Maturen" role="list">
                    <li v-for="session in visibleSessions" :key="session.id" class="matura-row">
                        <div class="matura-row-name">
                            <strong>{{ session.name }}</strong>
                            <div class="text-body-2 text-medium-emphasis">
                                <time :datetime="session.exam_date.slice(0, 10)">{{ dateFormatter.format(new Date(session.exam_date)) }}</time>
                            </div>
                        </div>
                        <span class="text-body-2 text-medium-emphasis">{{ session.rooms_count }} Räume · {{ session.students_count }} Schüler im Raum</span>
                        <v-chip size="small" variant="tonal" :color="session.status === 'active' ? 'success' : undefined">{{ lifecycleLabels[session.status] }}</v-chip>
                        <div v-if="session.can_manage" class="matura-row-actions d-flex flex-wrap justify-end">
                            <v-btn :id="`matura-classes-${session.id}`" variant="text" color="primary"
                                :aria-label="`Klassen für ${session.name}`" @click="openSelection(session, 'classes')">Klassen</v-btn>
                            <v-btn :id="`matura-students-${session.id}`" variant="text" color="primary"
                                :aria-label="`Schüler für ${session.name}`" @click="openSelection(session, 'students')">Schüler</v-btn>
                            <v-btn :id="`matura-rooms-${session.id}`" variant="text" color="primary"
                                :aria-label="`Räume für ${session.name}`" @click="openSelection(session, 'rooms')">Räume</v-btn>
                        </div>
                    </li>
                </ul>
            </v-sheet>
            <nav v-if="pageCount > 1" class="d-flex justify-center align-center flex-wrap ga-3 mt-4" aria-label="Matura-Seiten">
                <v-btn variant="text" prepend-icon="mdi-chevron-left" :disabled="currentPage === 1" @click="currentPage--">Zurück</v-btn>
                <span role="status">Seite {{ currentPage }} von {{ pageCount }}</span>
                <v-btn variant="text" append-icon="mdi-chevron-right" :disabled="currentPage === pageCount" @click="currentPage++">Weiter</v-btn>
            </nav>
        </template>
    </section>
    <MaturaRoomsDialog v-if="selectionTarget?.mode === 'rooms'" :key="selectionTarget.session.id"
        :session="selectionTarget.session" @close="closeSelection" @saved="updateRoomCount" />
    <MaturaSelectionEditor v-else-if="selectionTarget" :key="`${selectionTarget.mode}-${selectionTarget.session.id}`"
        :session="selectionTarget.session" :mode="selectionTarget.mode" @close="closeSelection" @saved="finishSelection" />
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import { index, store } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import MaturaRoomsDialog from './MaturaRoomsDialog.vue'
import MaturaSelectionEditor from './MaturaSelectionEditor.vue'
import MaturaSetup from './MaturaSetup.vue'
import { errorMessage } from './maturaFormat'
import { readActiveSetup, readSetupDraft, removeSetupDraft, setupDraftKey, setupDraftScope, writeSetupDraft } from './maturaSetupDraft'
import '../../../../../css/matura-manager.css'

const adminStore = useAdminStore()
const route = useRoute()
const router = useRouter()
const panelPath = route.path
const schoolyearId = computed(() => Number((adminStore.selected_schoolyear ?? adminStore.config?.selected_schoolyear)?.id) || null)
const draftScope = computed(() => setupDraftScope(
    adminStore.config?.user?.id,
    (adminStore.selected_school ?? adminStore.config?.selected_school)?.id ?? adminStore.config?.user?.school_id,
    schoolyearId.value,
))
const draftKey = computed(() => setupDraftKey(draftScope.value))
const creating = computed(() => schoolyearId.value && route.query.matura_setup === 'new' && !('matura' in route.query))
const initialDraft = ref(null)
const draftWarning = ref('')
const sessions = ref([])
const currentPage = ref(1)
const sessionsPerPage = 10
const pageCount = computed(() => Math.max(1, Math.ceil(sessions.value.length / sessionsPerPage)))
const visibleSessions = computed(() => {
    const start = (currentPage.value - 1) * sessionsPerPage
    return sessions.value.slice(start, start + sessionsPerPage)
})
const lifecycleLabels = { draft: 'Vorbereitung', active: 'Läuft', closed: 'Abgeschlossen' }
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeZone: 'Europe/Vienna' })
const selectionTarget = ref(null)
const ready = ref(true)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let contextVersion = 0
let listRequest = 0

async function loadSessions() {
    const request = ++listRequest
    const year = schoolyearId.value
    loading.value = Boolean(year)
    error.value = ''
    if (!year) return

    try {
        const { data } = await axios.get(index.url({ query: { schoolyear_id: year } }))
        if (request !== listRequest) return
        sessions.value = data.sessions
        ready.value = data.ready
        currentPage.value = Math.min(currentPage.value, pageCount.value)
    } catch (failure) {
        if (request === listRequest) error.value = errorMessage(failure)
    } finally {
        if (request === listRequest) loading.value = false
    }
}

function openSelection(session, mode) {
    error.value = ''
    selectionTarget.value = { session, mode }
}

async function closeSelection() {
    const target = selectionTarget.value
    if (!target) return
    selectionTarget.value = null
    await nextTick()
    document.getElementById(`matura-${target.mode}-${target.session.id}`)?.focus()
}

function finishSelection(data) {
    if (selectionTarget.value?.mode === 'classes') updateRow({ students_count: data.students_count })
    void closeSelection()
}

function updateRoomCount(count) {
    if (selectionTarget.value?.mode === 'rooms') updateRow({ rooms_count: count })
}

function updateRow(fields) {
    const id = selectionTarget.value.session.id
    sessions.value = sessions.value.map((session) => session.id === id ? { ...session, ...fields } : session)
}

function openCreation() {
    error.value = ''
    return router.push({ query: { ...route.query, matura_setup: 'new' } })
}

function returnToOverview() {
    const { matura_setup, ...query } = route.query
    return router.replace({ query })
}

function clearDraft(key, scope) {
    if (readActiveSetup(scope)?.sessionId === null) removeSetupDraft(`${scope}:active`)
    removeSetupDraft(key)
}

function cancelCreation() {
    clearDraft(draftKey.value, draftScope.value)
    error.value = ''
    return returnToOverview()
}

function persistDraft(draft) {
    if (initialDraft.value && !initialDraft.value.basicsOnly) {
        const { name, exam_date, exam_start_time, exam_end_time } = draft.form
        draft = { ...initialDraft.value, form: { ...initialDraft.value.form, name, exam_date, exam_start_time, exam_end_time } }
    }
    draftWarning.value = writeSetupDraft(draftKey.value, draft) ? '' : 'Der Browser kann den Entwurf nicht sichern.'
}

async function saveMatura(payload) {
    if (saving.value) return
    const version = contextVersion
    const key = draftKey.value
    const scope = draftScope.value
    const draft = readSetupDraft(key)
    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.post(store.url(), payload)
        if (JSON.stringify(readSetupDraft(key)) === JSON.stringify(draft)) {
            if (draft && !draft.basicsOnly) {
                const legacyKey = setupDraftKey(scope, Number(data.id))
                writeSetupDraft(legacyKey, draft)
                if (readSetupDraft(legacyKey)) clearDraft(key, scope)
            } else {
                clearDraft(key, scope)
            }
        }
        if (version !== contextVersion) return
        if (creating.value) await returnToOverview()
        if (version === contextVersion) await loadSessions()
    } catch (failure) {
        if (version === contextVersion) error.value = errorMessage(failure)
    } finally {
        if (version === contextVersion) saving.value = false
    }
}

watch(() => route.fullPath, () => {
    selectionTarget.value = null
    if (route.path === panelPath && 'matura' in route.query) {
        const { matura, matura_setup, ...query } = route.query
        void router.replace({ query })
    }
}, { immediate: true })

watch(creating, (isCreating) => {
    initialDraft.value = isCreating ? readSetupDraft(draftKey.value) : null
    draftWarning.value = ''
}, { immediate: true, flush: 'sync' })

watch([schoolyearId, draftScope], (_, previous) => {
    contextVersion++
    selectionTarget.value = null
    sessions.value = []
    ready.value = true
    currentPage.value = 1
    saving.value = false
    if (previous.length && creating.value) void returnToOverview()
    void loadSessions()
}, { immediate: true, flush: 'sync' })

onBeforeUnmount(() => { contextVersion++; listRequest++ })
</script>

<style scoped>
.matura-list { list-style: none; padding: 0; }
.matura-row { display: grid; grid-template-columns: minmax(0, 1fr) max-content max-content 260px; gap: 16px; align-items: center; padding: 12px 16px; }
.matura-row + .matura-row { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-row-name { overflow-wrap: anywhere; }
.matura-row-actions { justify-self: end; }
@media (max-width: 1000px) {
    .matura-row { grid-template-columns: minmax(0, 1fr) max-content; gap: 4px 12px; }
    .matura-row > .v-chip { justify-self: start; }
    .matura-row-actions { grid-column: 2; grid-row: 1 / span 3; max-width: 260px; }
}
@media (max-width: 520px) {
    .matura-row-actions { grid-column: 1 / -1; grid-row: auto; }
}
</style>

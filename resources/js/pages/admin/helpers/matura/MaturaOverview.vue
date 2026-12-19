<template>
    <v-alert v-if="error" type="error" variant="tonal" class="mb-4" role="alert">
        {{ error }}
        <v-btn v-if="!creating" variant="text" @click="loadSessions()">Erneut laden</v-btn>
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
    <section v-else aria-labelledby="matura-list-heading" :class="{ 'matura-overview--tiles': colorScheme }">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <h2 id="matura-list-heading" class="text-h6">Maturen</h2>
            <v-btn v-if="canPlan || !schoolyearId" color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="!schoolyearId || loading || saving" @click="openCreation">Neu anlegen</v-btn>
        </div>
        <p v-if="loading" class="text-body-2 pa-4" role="status">Maturen werden geladen …</p>
        <v-sheet v-else-if="!sessions.length && !error" border rounded="lg" class="pa-4 text-body-2 text-medium-emphasis">
            {{ schoolyearId ? 'Für dieses Schuljahr sind noch keine Maturen angelegt.' : 'Bitte zuerst ein Schuljahr auswählen.' }}
        </v-sheet>
        <template v-else-if="sessions.length">
            <v-sheet border rounded="lg" :class="{ 'admin-tile-panel matura-list-panel': colorScheme }">
                <ul class="matura-list" aria-label="Maturen" role="list">
                    <li v-for="session in visibleSessions" :key="session.id" class="matura-row">
                        <div class="matura-row-name d-flex justify-space-between align-center ga-2">
                            <div class="matura-row-heading">
                                <strong>{{ session.name }}</strong>
                                <div class="text-body-2 text-medium-emphasis">
                                    <time :datetime="session.examDay">{{ dateFormatter.format(new Date(`${session.examDay}T00:00:00Z`)) }}</time>
                                    <template v-if="session.exam_start_time && session.exam_end_time"> · {{ session.exam_start_time }}–{{ session.exam_end_time }}</template>
                                </div>
                            </div>
                            <v-btn v-if="session.can_manage && session.can_edit_metadata !== false" :id="`matura-metadata-${session.id}`" type="button" icon="mdi-pencil-outline"
                                variant="text" width="44" height="44" aria-haspopup="dialog" :aria-label="`${session.name} bearbeiten`"
                                title="Matura bearbeiten" @click="openSelection(session, 'metadata')" />
                        </div>
                        <div class="matura-sections mt-3">
                            <div v-for="section in sections" v-show="session.can_manage || section.mode === 'classes'"
                                :key="section.mode" class="matura-section">
                                <v-btn v-if="session.can_manage" :id="`matura-${section.mode}-${session.id}`" type="button"
                                    variant="outlined" aria-haspopup="dialog"
                                    :color="needsAttention(session, section.mode) ? 'error' : 'primary'"
                                    :class="{ 'matura-assignment-action': ['assignments', 'seats'].includes(section.mode) }"
                                    :aria-label="`${section.label} für ${session.name}`"
                                    :aria-describedby="`matura-summary-${section.mode}-${session.id}`"
                                    @click="openSelection(session, section.mode)">{{ section.label }}</v-btn>
                                <span v-else class="text-body-2 text-medium-emphasis">{{ section.label }}</span>
                                <span v-if="section.mode === 'classes'" :id="`matura-summary-classes-${session.id}`"
                                    class="matura-section-summary text-body-2">
                                    <template v-if="session.selected_classes?.length">{{ session.selected_classes.join(', ') }}</template>
                                    <span v-else :class="warningText">keine Klasse ausgewählt</span>
                                </span>
                                <span v-else-if="section.mode === 'students' && session.can_manage"
                                    :id="`matura-summary-students-${session.id}`" class="matura-section-summary text-body-2">
                                    <span :class="{ [warningText]: session.selected_students_count === 0 }">
                                        {{ session.selected_students_count }} von {{ session.available_students_count }} SchülerInnen nehmen teil
                                    </span>
                                </span>
                                <span v-else-if="section.mode === 'rooms' && session.can_manage"
                                    :id="`matura-summary-rooms-${session.id}`" class="matura-section-summary text-body-2">
                                    <template v-if="session.roomNames">{{ session.roomNames }}<template v-if="session.needs_rooms">, <span
                                        :class="warningText">zu wenig Plätze</span></template></template>
                                    <span v-else :class="warningText">keine Räume zugeordnet</span>
                                </span>
                                <span v-else-if="section.mode === 'assignments' && session.can_manage"
                                    :id="`matura-summary-assignments-${session.id}`" class="matura-section-summary text-body-2">
                                    {{ session.students_count }} zugeordnet<template v-if="session.unassigned_students_count > 0">, <span
                                        :class="warningText">{{ session.unassigned_students_count }} ohne Raum</span></template>
                                    <template v-else> · {{ session.unassigned_students_count }} ohne Raum</template>
                                </span>
                                <span v-else-if="section.mode === 'seats' && session.can_manage"
                                    :id="`matura-summary-seats-${session.id}`" class="matura-section-summary text-body-2">
                                    {{ session.seated_students_count ?? 0 }} zugeordnet ·
                                    <span :class="{ [warningText]: session.unseated_students_count > 0 }">{{ session.unseated_students_count ?? 0 }} ohne Sitzplatz</span>
                                </span>
                            </div>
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
        :session="selectionTarget.session" :color-scheme="colorScheme" @close="closeSelection" @rooms-changed="loadSessions(false)" />
    <MaturaRoomAssignmentsDialog v-else-if="selectionTarget?.mode === 'assignments'" :key="selectionTarget.session.id"
        :session="selectionTarget.session" :color-scheme="colorScheme" @close="closeSelection" @saved="closeSelection" />
    <MaturaSeatAssignmentsDialog v-else-if="selectionTarget?.mode === 'seats'" :key="selectionTarget.session.id"
        :session="selectionTarget.session" :color-scheme="colorScheme" @close="closeSelection" @saved="closeSelection" />
    <MaturaMetadataDialog v-else-if="selectionTarget?.mode === 'metadata'" :key="selectionTarget.session.id"
        :session="selectionTarget.session" :color-scheme="colorScheme" @close="closeSelection" @saved="closeSelection" />
    <MaturaSelectionEditor v-else-if="selectionTarget" :key="`${selectionTarget.mode}-${selectionTarget.session.id}`"
        :session="selectionTarget.session" :mode="selectionTarget.mode" :color-scheme="colorScheme" @close="closeSelection" @saved="closeSelection"
        @class-renamed="updateClassLabel" />
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import { index, store } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import MaturaMetadataDialog from './MaturaMetadataDialog.vue'
import MaturaRoomAssignmentsDialog from './MaturaRoomAssignmentsDialog.vue'
import MaturaRoomsDialog from './MaturaRoomsDialog.vue'
import MaturaSeatAssignmentsDialog from './MaturaSeatAssignmentsDialog.vue'
import MaturaSelectionEditor from './MaturaSelectionEditor.vue'
import MaturaSetup from './MaturaSetup.vue'
import { compareRoomNames, errorMessage } from './maturaFormat'
import { readActiveSetup, readSetupDraft, removeSetupDraft, retainTabDraftsForScope, scrubSetupDraftStorage, setupDraftKey, setupDraftScope, writeSetupDraft } from './maturaSetupDraft'
import '../../../../../css/matura-manager.css'

const props = defineProps({ colorScheme: String })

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
const canPlan = ref(false)
const creating = computed(() => canPlan.value && schoolyearId.value && route.query.matura_setup === 'new' && !('matura' in route.query))
const initialDraft = ref(null)
const draftWarning = ref('')
const sessions = ref([])
const currentPage = ref(1)
const sessionsPerPage = 10
const pageCount = computed(() => Math.max(1, Math.ceil(sessions.value.length / sessionsPerPage)))
const visibleSessions = computed(() => {
    const start = (currentPage.value - 1) * sessionsPerPage
    return sessions.value.slice(start, start + sessionsPerPage).map((session) => ({
        ...session,
        examDay: session.exam_day ?? session.exam_date.slice(0, 10),
        roomNames: session.room_occupancy
            ? [...session.room_occupancy].sort((first, second) => compareRoomNames(first.name, second.name)).map(roomLabel).join(', ')
            : [...(session.room_names ?? [])].sort(compareRoomNames).join(', '),
    }))
})
const dateFormatter = new Intl.DateTimeFormat('de-AT', { weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' })
const warningText = computed(() => props.colorScheme === 'navy' ? 'text-red-lighten-3' : 'text-red-darken-3')
const sections = computed(() => [
    { mode: 'classes', label: 'Klassen' },
    { mode: 'students', label: 'Schüler' },
    { mode: 'rooms', label: props.colorScheme ? 'Räume auswählen' : 'Räume' },
    { mode: 'assignments', label: 'Schüler zuordnen' },
    { mode: 'seats', label: 'Sitzplätze zuordnen' },
])
const selectionTarget = ref(null)
const ready = ref(true)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let contextVersion = 0
let listRequest = 0

async function loadSessions(showLoading = true) {
    const request = ++listRequest
    const year = schoolyearId.value
    if (showLoading) loading.value = Boolean(year)
    error.value = ''
    if (!year) return

    try {
        const { data } = await axios.get(index.url({ query: { schoolyear_id: year } }))
        if (request !== listRequest) return
        sessions.value = data.sessions
        ready.value = data.ready
        canPlan.value = data.can_plan === true
        currentPage.value = Math.min(currentPage.value, pageCount.value)
    } catch (failure) {
        if (request === listRequest) error.value = errorMessage(failure)
    } finally {
        if (request === listRequest) loading.value = false
    }
}

function needsAttention(session, mode) {
    switch (mode) {
        case 'classes': return !session.selected_classes?.length
        case 'students': return session.selected_students_count === 0
        case 'rooms': return session.needs_rooms === true
        case 'assignments': return session.unassigned_students_count > 0
        case 'seats': return session.unseated_students_count > 0
        default: return false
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
    if (target.mode !== 'rooms') void loadSessions(false)
}

function roomLabel(room) {
    if (room.free_places === null) return `${room.name} (Kapazität offen)`
    if (room.free_places === 0) return `${room.name} (voll)`
    return `${room.name} (${room.free_places} frei)`
}

function updateClassLabel(previous, next) {
    sessions.value = sessions.value.map((session) => ({
        ...session,
        selected_classes: session.selected_classes?.map((name) => name === previous ? next : name),
    }))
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

scrubSetupDraftStorage()

watch(creating, (isCreating) => {
    initialDraft.value = isCreating ? readSetupDraft(draftKey.value) : null
    draftWarning.value = ''
}, { immediate: true, flush: 'sync' })

watch([schoolyearId, draftScope], (_, previous) => {
    retainTabDraftsForScope(draftScope.value)
    contextVersion++
    selectionTarget.value = null
    sessions.value = []
    ready.value = true
    currentPage.value = 1
    saving.value = false
    if (previous.length && creating.value) void returnToOverview()
    canPlan.value = false
    void loadSessions()
}, { immediate: true, flush: 'sync' })

onBeforeUnmount(() => { contextVersion++; listRequest++ })
</script>

<style scoped>
.matura-list { list-style: none; padding: 0; }
.matura-row { padding: 16px; }
.matura-row + .matura-row { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-row-name { overflow-wrap: anywhere; }
.matura-sections { --matura-action-width: 7rem; display: grid; gap: 8px; }
.matura-overview--tiles .matura-sections { --matura-action-width: 9.5rem; }
.matura-section { display: grid; grid-template-columns: var(--matura-action-width) minmax(0, 1fr); align-items: center; gap: 4px 12px; }
.matura-section .v-btn { justify-content: flex-start; min-height: 44px; max-width: 100%; font-weight: 650; text-transform: none; letter-spacing: normal; }
.matura-assignment-action :deep(.v-btn__content) { white-space: normal; text-align: start; }
.matura-section .v-btn:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
.matura-section-summary { overflow-wrap: anywhere; }
.matura-row-heading { min-width: 0; overflow-wrap: anywhere; }
.matura-overview--tiles .matura-row-name {
    margin: -16px -16px 0;
    padding: 12px 16px;
    background: var(--v4-school-tint);
    color: var(--v4-school-ink);
}
.matura-list-panel { overflow: hidden; }
.matura-overview--tiles .matura-row-name time { color: var(--v4-school-ink); }
.matura-overview--tiles .matura-section .v-btn:not(.text-error) { color: var(--v4-emphasis) !important; }
.matura-overview--tiles .matura-section .v-btn:focus-visible { outline-color: var(--v4-emphasis); }
@media (max-width: 520px) {
    .matura-section { grid-template-columns: minmax(0, 1fr); }
    .matura-section .v-btn { width: min(100%, var(--matura-action-width)); }
    .matura-section-summary { padding: 2px 0 4px; }
}
</style>

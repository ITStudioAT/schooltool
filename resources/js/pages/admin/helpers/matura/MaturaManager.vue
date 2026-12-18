<template>
    <div class="zero-manager">
        <header v-if="state && !setupOpen" class="zero-hero">
            <div><div class="zero-eyebrow">MATURA · GEMEINSAM KOORDINIERT</div><h1>00-Manager<span class="zero-hero-dot">.</span></h1><p>Ruhiger Ablauf. Klare Wege. Alles im Blick.</p></div>
            <div class="zero-live" :class="{ 'zero-live--offline': stale }"><span></span>{{ state ? (stale ? 'Verbindung unterbrochen' : 'Gemeinsamer Stand') : 'Bereit für die Prüfung' }}<small v-if="state">Aktualisiert {{ time(lastUpdated) }}</small></div>
        </header>
        <div v-if="error" class="zero-error" role="alert">{{ error }} <button class="zero-link" @click="refresh">Erneut laden</button></div>
        <div v-if="!ready" class="zero-empty"><h2>Der 00-Manager ist vorbereitet.</h2><p>Die einmalige Freischaltung durch die Administration steht noch aus.</p></div>
        <template v-else>
            <div v-if="!setupOpen && state" class="mb-4" aria-label="Zurücknavigation">
                <v-btn color="primary" variant="text" prepend-icon="mdi-arrow-left" @click="selectedId = null">Übersicht</v-btn>
            </div>
            <p v-if="loading && !state" class="zero-loading" role="status">Koordination wird geladen …</p>
            <p v-if="setupOpen && !classesOnly && !roomsOnly && (editing || draftWarning)" class="zero-help mb-3" role="status">{{ editingRoomId ? 'Änderungen speichern gilt nur für diesen Raum. Abbruch lässt die gespeicherten Angaben unverändert.' : draftWarning || 'Prüfungsdaten und Raumaufbau werden als Entwurf gesichert. Ungespeicherte Namen und Zuteilungen bleiben nur im geöffneten Tab erhalten.' }}</p>
            <MaturaSetup v-if="setupOpen" :key="setupKey || setupYear" :roster="roster.students" :schoolyear-id="setupYear" :existing="editing ? state : null" :busy="busy" :draft="editingRoomId || classesOnly || roomsOnly ? null : setupDraft" :basics-only="!editing" :classes-only="classesOnly" :rooms-only="roomsOnly" :initial-step="editing ? editingSetupStep : null" :room-only="Boolean(editingRoomId)" :initial-room-index="editingRoomIndex" @draft="persistDraft" @save="saveSetup" @cancel="cancelSetup" />
            <template v-else-if="state && state.actor.manager">
                <nav class="zero-tabs" aria-label="00-Manager Ansichten"><button :class="{ active: tab === 'setup' }" :aria-pressed="tab === 'setup'" @click="tab = 'setup'">Vorbereitung</button><button :class="{ active: tab === 'access' }" :aria-pressed="tab === 'access'" @click="openAccess">Aufsichten & Start</button><button :class="{ active: tab === 'live' }" :aria-pressed="tab === 'live'" @click="tab = 'live'">Live-Übersicht</button><button :class="{ active: tab === 'report' }" :aria-pressed="tab === 'report'" @click="tab = 'report'">Protokoll & PDF</button></nav>
                <MaturaSetup v-if="tab === 'setup'" :key="state.session.id" :existing="state" :busy="busy" :initial-step="selectedSetupStep" view-only @step="selectedSetupStep = $event">
                <template #heading><div class="zero-matura-heading"><h2>{{ state.session.name }}</h2><span>{{ date(state.session.exam_date, true) }}<template v-if="state.session.exam_start_time && state.session.exam_end_time"> · {{ state.session.exam_start_time }}–{{ state.session.exam_end_time }} Uhr</template></span><button v-if="canEditRooms" type="button" class="zero-heading-edit" aria-label="Name und Datum bearbeiten" title="Name und Datum bearbeiten" :disabled="busy || stale" @click="editMetadata"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m16 3 5 5-12 12-6 1 1-6L16 3Z M13 6l5 5" /></svg></button></div></template>
                <template #header-editor>
                    <form v-if="metadataOpen" ref="metadataForm" class="zero-panel zero-metadata-editor" aria-label="Name und Datum bearbeiten" @submit.prevent="saveMetadata">
                        <p v-if="metadataError" class="zero-error" role="alert">{{ metadataError }}</p>
                        <div class="zero-form-grid"><label>Name der Matura<input ref="metadataNameInput" v-model="metadata.name" required maxlength="160" :disabled="busy"></label><label>Prüfungsdatum<input v-model="metadata.exam_date" type="date" required :disabled="busy"></label></div>
                        <div class="zero-form-grid mt-3"><label>Von (optional)<input v-model="metadata.exam_start_time" type="time" :disabled="busy"></label><label>Bis (optional)<input v-model="metadata.exam_end_time" type="time" :disabled="busy"></label></div>
                        <div class="zero-dialog-actions mt-3"><button type="button" class="zero-button zero-cancel" :disabled="busy" @click="metadataOpen = false">Abbruch</button><button type="submit" class="zero-button" :disabled="busy || stale || !canEditRooms">Speichern</button></div>
                    </form>
                </template>
                <template #edit><button v-if="canEditRooms" class="zero-button mt-4" :disabled="busy || stale" @click="editSetup(selectedSetupStep)">Matura bearbeiten</button><p v-else class="zero-help mt-3">Die Vorbereitung ist nach Vergabe von Zugängen oder dem Start geschützt.</p></template>
                <template #room-actions="{ room }"><div v-if="canEditRooms" class="zero-actions mt-3"><button class="zero-button zero-button--secondary" :disabled="busy || stale" @click="editRoom(room.id)">Bearbeiten</button></div></template>
                <template #rooms-edit><button v-if="canEditRooms" class="zero-button my-4" :disabled="busy || stale" @click="editSetup(1)">Räume bearbeiten</button><p v-else class="zero-help my-3">Räume und Zuordnungen sind nach Vergabe von Zugängen oder dem Start geschützt.</p></template>
                <template #flow>
                    <h3>Kapazität und Ablauf</h3><p class="zero-confirmed-value my-3">{{ state.session.toilet_places ?? 1 }} gleichzeitig auf der Toilette · {{ state.session.waiting_places }} Warteplätze an der Zwischenstation</p>
                    <p class="zero-help mb-4">Anmelden → Platz freigeben → Losschicken → Ankunft → Toilette → Rückkehr. Freigegebene Personen reservieren bereits einen Platz.</p>
                    <button class="zero-button" :disabled="busy || stale" @click="openAccess">{{ state.session.status === 'draft' ? 'Aufsichten zuordnen und Matura starten' : 'Aufsichten und Kapazität anzeigen' }}</button>
                </template>
                </MaturaSetup>
                <MaturaBoard v-if="tab === 'live'" :key="state.session.id" :state="state" :disabled="busy || stale" @action="runAction" />
                <MaturaReport v-if="tab === 'report'" :key="state.session.id" :state="state" :busy="busy" @action="runAction" />
                <section v-if="tab === 'access'" class="zero-panel">
                    <div class="zero-section-title"><div><span class="zero-eyebrow">PRÜFUNGSLEITUNG</span><h2>Einrichtung & Betrieb</h2></div><button v-if="state.session.status === 'draft' && !state.accesses.length" class="zero-link" @click="editSetup(1)">Räume bearbeiten</button></div>
                    <p class="zero-help mb-4">Prüfe die Kapazität, ordne Aufsichten den Räumen und der Zwischenstation zu und starte anschließend die Matura. Die Leitung kann alle Stationen bedienen.</p>
                    <div class="zero-actions">
                        <label>Gleichzeitig auf der Toilette<input v-model.number="toiletPlaces" type="number" min="1" max="10" :disabled="state.session.status === 'closed'"></label>
                        <label>Warteplätze an der Zwischenstation<input v-model.number="waitingPlaces" type="number" min="0" max="10" :disabled="state.session.status === 'closed'"></label>
                        <button v-if="state.session.status !== 'closed'" class="zero-button" :disabled="busy || stale" @click="changeLifecycle('active')">{{ state.session.status === 'draft' ? 'Matura starten' : 'Kapazität speichern' }}</button>
                        <button v-if="state.session.status === 'active'" class="zero-button zero-button--secondary" :disabled="busy || state.visits.length > 0" @click="closeDialog = true">Matura abschließen</button>
                    </div>
                    <p class="zero-help mt-3">{{ toiletPlaces + waitingPlaces }} Plätze insgesamt. Anfragen warten im Prüfungsraum, sobald alle Plätze reserviert sind. Aufsichten können auch nach dem Start ergänzt werden.</p>
                    <p v-if="state.visits.length" class="zero-help mt-2">Abschluss möglich, sobald alle offenen Gänge beendet sind.</p>
                    <template v-if="state.session.status !== 'closed'">
                        <hr class="zero-divider"><h2>Aufsicht zuordnen</h2>
                        <p v-if="needsRoomForAccess" class="zero-help mt-3">Lege zuerst einen Raum an, um eine Aufsicht zuzuordnen.</p>
                        <form class="zero-form-grid mt-4" @submit.prevent="inviteAccess">
                            <label>Station<select v-model="invitation.room_id"><option :value="null">Zwischenstation / Toilette</option><option v-for="room in state.rooms" :key="room.id" :value="room.id">{{ room.name }}</option></select></label>
                            <label>Bestehendes Konto<select v-model="invitation.user_id"><option :value="null">Gast ohne Lehrerkonto</option><option v-for="person in roster.supervisors" :key="person.id" :value="person.id">{{ person.name }}</option></select></label>
                            <label v-if="!invitation.user_id">Name der Aufsicht<input v-model="invitation.name" required maxlength="180" placeholder="Vorname Nachname"></label>
                            <label>Gültig ab jetzt (Stunden)<input v-model.number="invitation.hours" type="number" min="1" max="72" required></label>
                            <div class="zero-actions"><button class="zero-button" :disabled="busy || needsRoomForAccess">Zugang erstellen</button></div>
                        </form>
                    </template>
                    <div v-if="invitationUrl" class="zero-share" role="status"><h3>Persönlicher Stationszugang</h3><p>Diesen Link an die zugeordnete Aufsicht weitergeben. Er wird nur jetzt angezeigt.</p><input :value="invitationUrl" readonly aria-label="Persönlicher Zugangslink" @focus="$event.target.select()"><div class="zero-actions mt-3"><button class="zero-button" @click="copyLink">{{ copied ? 'Kopiert ✓' : 'Link kopieren' }}</button><a class="zero-link" :href="invitationUrl" target="_blank" rel="noreferrer">Zugang öffnen</a></div><small>Am Handy eine im Schulnetz erreichbare Adresse verwenden. localhost ist nur auf diesem Computer erreichbar.</small></div>
                    <h3 class="mt-6 mb-3">Zugeordnete Aufsichten</h3>
                    <div v-if="!state.accesses.length" class="zero-help">Noch keine Aufsichten zugeordnet.</div>
                    <article v-for="access in state.accesses" :key="access.id" class="zero-access-row"><div><strong>{{ access.name }}</strong><small>{{ roomName(access.matura_room_id) }} · {{ access.user_id ? 'Schulkonto' : 'Gastzugang' }} · gültig bis {{ time(access.expires_at, true) }}</small></div><span class="zero-badge">{{ access.valid ? 'Gültig' : 'Abgelaufen / widerrufen' }}</span><button v-if="access.valid" class="zero-link" :disabled="busy" @click="revokeAccess(access.id)">Widerrufen</button></article>
                </section>
            </template>
            <template v-else-if="state">
                <div class="zero-section-title"><div><h2>{{ state.session.name }}</h2><p class="zero-help">{{ date(state.session.exam_date) }} · {{ lifecycleLabels[state.session.status] }}</p></div><span class="zero-badge">{{ state.actor.name }}</span></div>
                <MaturaBoard :key="state.session.id" :state="state" :disabled="busy || stale" @action="runAction" />
            </template>
            <section v-else-if="!loading" aria-labelledby="matura-list-heading">
                <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
                    <h2 id="matura-list-heading" class="matura-list-heading">Maturen</h2>
                    <v-btn v-if="canPlan || !schoolyearId" color="primary" variant="flat" prepend-icon="mdi-plus" :disabled="!schoolyearId || busy" @click="newSession">Neu anlegen</v-btn>
                </div>
                <v-sheet v-if="!sessions.length && !error" border rounded="lg" class="pa-4 text-body-2 text-medium-emphasis">
                    <p>{{ schoolyearId ? 'Für dieses Schuljahr sind noch keine Maturen angelegt.' : 'Bitte zuerst ein Schuljahr auswählen.' }}</p>
                </v-sheet>
                <template v-if="sessions.length">
                    <v-sheet border rounded="lg" class="overflow-hidden">
                    <ul class="zero-session-list" aria-label="Maturen" role="list">
                        <li v-for="session in visibleSessions" :key="session.id">
                            <button type="button" class="zero-session-row" @click="selectedId = session.id">
                                <span><strong>{{ session.name }}</strong><time :datetime="session.exam_date">{{ date(session.exam_date) }}</time></span>
                                <span class="zero-session-counts">{{ session.rooms_count }} Räume · {{ session.students_count }} Schüler</span>
                                <v-chip size="small" variant="tonal" :color="session.status === 'active' ? 'success' : undefined">{{ lifecycleLabels[session.status] }}</v-chip>
                            </button>
                        </li>
                    </ul>
                    </v-sheet>
                    <nav v-if="pageCount > 1" class="zero-session-pagination" aria-label="Matura-Seiten">
                        <v-btn variant="text" prepend-icon="mdi-chevron-left" :disabled="currentPage === 1" @click="currentPage--">Zurück</v-btn>
                        <span role="status">Seite {{ currentPage }} von {{ pageCount }}</span>
                        <v-btn variant="text" append-icon="mdi-chevron-right" :disabled="currentPage === pageCount" @click="currentPage++">Weiter</v-btn>
                    </nav>
                </template>
            </section>
        </template>
        <v-dialog v-model="closeDialog" max-width="480"><v-card class="pa-5"><h2>Matura abschließen?</h2><p class="my-4">Alle Stationszugänge werden beendet. Das Protokoll und die PDF-Auswertung bleiben für die Leitung verfügbar.</p><div class="zero-dialog-actions"><button class="zero-button zero-cancel" @click="closeDialog = false">Abbruch</button><button class="zero-button" :disabled="busy" @click="changeLifecycle('closed')">Abschließen</button></div></v-card></v-dialog>
    </div>
</template>
<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { index, roster as rosterRoute, show, store, update, action, lifecycle, invite, revoke } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaBoard from './MaturaBoard.vue'
import MaturaSetup from './MaturaSetup.vue'
import MaturaReport from './MaturaReport.vue'
import { errorMessage, operationKey, time } from './maturaFormat'
import { setupDraftScope, setupDraftKey, readSetupDraft, readActiveSetup, writeSetupDraft, removeSetupDraft, retainTabDraftsForScope, scrubSetupDraftStorage } from './maturaSetupDraft'
import '../../../../../css/matura-manager.css'
const adminStore = useAdminStore()
const route = useRoute()
const router = useRouter()
const schoolyearId = computed(() => Number((adminStore.selected_schoolyear ?? adminStore.config?.selected_schoolyear)?.id) || null)
const draftScope = computed(() => setupDraftScope(adminStore.config?.user?.id, (adminStore.selected_school ?? adminStore.config?.selected_school)?.id ?? adminStore.config?.user?.school_id, schoolyearId.value))
const selectedId = ref(Number(route.query.matura) || null)
const sessions = ref([])
const sessionsPerPage = 10
const currentPage = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil(sessions.value.length / sessionsPerPage)))
const visibleSessions = computed(() => {
    const start = (currentPage.value - 1) * sessionsPerPage
    return sessions.value.slice(start, start + sessionsPerPage)
})
const state = ref(null)
const roster = ref({ students: [], supervisors: [] })
const ready = ref(true)
const canPlan = ref(false)
const loading = ref(false)
const busy = ref(false)
const stale = ref(false)
const error = ref('')
const lastUpdated = ref(null)
const tab = ref('live')
const setupOpen = ref(false)
const selectedSetupStep = ref(0)
const editingSetupStep = ref(null)
const editingRoomId = ref(null)
const editingRoomIndex = ref(0)
const canEditRooms = computed(() => Boolean(state.value?.actor.manager && state.value.session.status === 'draft' && !state.value.accesses.length))
const needsRoomForAccess = computed(() => state.value?.session.status === 'draft' && !state.value.rooms.length)
const editing = ref(false)
const classesOnly = computed(() => editing.value && editingSetupStep.value === 0 && !editingRoomId.value)
const roomsOnly = computed(() => editing.value && editingSetupStep.value === 1 && !editingRoomId.value)
const setupYear = ref(null)
const setupKey = ref(null)
const setupDraft = ref(null)
const draftWarning = ref('')
const waitingPlaces = ref(1)
const toiletPlaces = ref(1)
const invitation = reactive({ room_id: null, user_id: null, name: '', hours: 24 })
const invitationUrl = ref('')
const copied = ref(false)
const closeDialog = ref(false)
const metadataOpen = ref(false)
const metadata = reactive({ name: '', exam_date: '', exam_start_time: '', exam_end_time: '' })
const metadataForm = ref(null)
const metadataNameInput = ref(null)
const metadataError = ref('')
const lifecycleLabels = { draft: 'Vorbereitung', active: 'Läuft', closed: 'Abgeschlossen' }
let timer
let destroyed = false
let loadingState = null
let contextVersion = 0
let listedYear = null
function date(value, weekday = false) { return new Intl.DateTimeFormat('de-AT', { timeZone: 'Europe/Vienna', ...(weekday ? { weekday: 'long' } : {}), day: '2-digit', month: '2-digit', year: 'numeric' }).format(new Date(value)) }
function roomName(id) { return id === null ? 'Zwischenstation' : state.value.rooms.find((room) => room.id === id)?.name }
function isCurrent(version) { return version === contextVersion && !destroyed }
function isListed(id) { return schoolyearId.value && listedYear === schoolyearId.value && sessions.value.some((session) => Number(session.id) === Number(id)) }
function resetDetails() {
    metadataOpen.value = false
    metadataError.value = ''
    state.value = null
    roster.value = { students: [], supervisors: [] }
    tab.value = 'live'
    setupOpen.value = false
    selectedSetupStep.value = 0
    editingSetupStep.value = null
    editingRoomId.value = null
    editingRoomIndex.value = 0
    editing.value = false
    setupYear.value = null
    setupKey.value = null
    setupDraft.value = null
    draftWarning.value = ''
    closeDialog.value = false
    waitingPlaces.value = 1
    toiletPlaces.value = 1
    Object.assign(invitation, { room_id: null, user_id: null, name: '', hours: 24 })
    invitationUrl.value = ''
    copied.value = false
    stale.value = false
    lastUpdated.value = null
    error.value = ''
}
async function list() {
    const year = schoolyearId.value
    const version = contextVersion
    if (!year) { sessions.value = []; listedYear = null; selectedId.value = null; return }
    const response = await axios.get(index.url({ query: { schoolyear_id: year } }))
    if (!isCurrent(version)) return
    sessions.value = response.data.sessions
    currentPage.value = Math.min(currentPage.value, pageCount.value)
    ready.value = response.data.ready
    canPlan.value = response.data.can_plan === true
    listedYear = year
    if (selectedId.value && !isListed(selectedId.value)) selectedId.value = null
}
async function loadState() {
    if (!selectedId.value || !isListed(selectedId.value)) return
    const id = selectedId.value
    const version = contextVersion
    if (loadingState?.id === id && loadingState?.version === version) return
    const request = { id, version }
    loadingState = request
    try {
        const response = await axios.get(show.url(id), { timeout: 12000 })
        if (id === selectedId.value && isCurrent(version)) { if (stale.value) error.value = ''; if (!state.value) tab.value = response.data.session.status === 'draft' ? 'setup' : 'live'; state.value = response.data; stale.value = false; lastUpdated.value = response.data.server_time }
    } catch (failure) { if (id === selectedId.value && isCurrent(version)) { stale.value = true; error.value = errorMessage(failure); if ([401, 403, 404].includes(failure.response?.status)) state.value = null } }
    finally { if (loadingState === request) loadingState = null }
}
async function refresh() {
    const version = contextVersion
    error.value = ''
    loading.value = Boolean(schoolyearId.value)
    try { await list(); if (isCurrent(version)) await loadState(); if (isCurrent(version) && !setupOpen.value) await resumeSetup() }
    catch (failure) { if (isCurrent(version)) { sessions.value = []; listedYear = null; resetDetails(); error.value = errorMessage(failure) } }
    finally { if (isCurrent(version)) loading.value = false }
}
async function loadRoster(year) {
    const version = contextVersion
    const response = await axios.get(rosterRoute.url(), { params: { schoolyear_id: year } })
    if (!isCurrent(version)) return false
    roster.value = response.data
    return true
}
function openSetup(isEditing) {
    editing.value = isEditing
    setupYear.value = schoolyearId.value
    setupKey.value = setupDraftKey(draftScope.value, isEditing ? selectedId.value : null)
    setupDraft.value = readSetupDraft(setupKey.value)
    draftWarning.value = setupKey.value ? '' : 'Der Entwurf kann noch nicht lokal gesichert werden. Bitte vor dem Neuladen speichern.'
    setupOpen.value = true
}
function persistDraft(data) {
    if (!setupOpen.value || editingRoomId.value || classesOnly.value || roomsOnly.value) return
    const key = setupDraftKey(draftScope.value, editing.value ? selectedId.value : null)
    if (key !== setupKey.value) return
    const previousDraft = setupDraft.value
    if (!editing.value && previousDraft && !previousDraft.basicsOnly) {
        const { name, exam_date, exam_start_time, exam_end_time } = data.form
        data = { ...previousDraft, form: { ...previousDraft.form, name, exam_date, exam_start_time, exam_end_time } }
    }
    const draftStored = writeSetupDraft(key, data)
    const activeStored = writeSetupDraft(draftScope.value ? `${draftScope.value}:active` : null, { sessionId: editing.value ? selectedId.value : null })
    const stored = draftStored && activeStored
    draftWarning.value = stored ? '' : 'Der Browser kann den Entwurf nicht sichern. Bitte vor dem Neuladen speichern.'
}
function cancelSetup() {
    if (!editingRoomId.value && !classesOnly.value && !roomsOnly.value) removeSetupDraft(setupKey.value)
    if (!editingRoomId.value && !classesOnly.value && !roomsOnly.value) removeSetupDraft(draftScope.value ? `${draftScope.value}:active` : null)
    setupOpen.value = false
    editingRoomId.value = null
    if (route.query.matura_setup === 'new') void router.replace({ query: { ...route.query, matura_setup: undefined } })
}
async function resumeSetup() {
    if (!ready.value || !draftScope.value) return
    const active = readActiveSetup(draftScope.value)
    if (canPlan.value && route.query.matura_setup === 'new' && !selectedId.value) { newSession(); return }
    if (!active?.sessionId || active.sessionId !== selectedId.value) return
    const version = contextVersion
    const session = sessions.value.find((item) => Number(item.id) === active.sessionId)
    if (!session || session.status !== 'draft' || !session.can_manage) return
    let detail = state.value
    if (detail?.session.id !== active.sessionId) {
        try { detail = (await axios.get(show.url(active.sessionId), { timeout: 12000 })).data }
        catch (failure) {
            if (isCurrent(version)) {
                if ([403, 404].includes(failure.response?.status)) removeSetupDraft(`${draftScope.value}:active`)
                else error.value = errorMessage(failure)
            }
            return
        }
    }
    if (!isCurrent(version) || !detail.actor.manager || detail.session.status !== 'draft' || detail.accesses.length || Number(detail.session.schoolyear_id) !== schoolyearId.value) return
    selectedId.value = active.sessionId
    await nextTick()
    if (!isCurrent(version)) return
    state.value = detail
    await editSetup()
}
function newSession() {
    if (!canPlan.value || !schoolyearId.value) return
    error.value = ''
    openSetup(false)
    if (route.query.matura_setup !== 'new') void router.replace({ query: { ...route.query, matura_setup: 'new' } })
}
async function editSetup(step = null) {
    const version = contextVersion
    const year = schoolyearId.value
    try { if (!await loadRoster(year)) return; editingRoomId.value = null; editingSetupStep.value = step; openSetup(true) }
    catch (failure) { if (isCurrent(version)) error.value = errorMessage(failure) }
}
async function editRoom(id) {
    if (!canEditRooms.value || busy.value || stale.value) return
    const sessionId = selectedId.value
    const version = contextVersion
    try {
        if (!await loadRoster(schoolyearId.value) || sessionId !== selectedId.value || !canEditRooms.value) return
        const index = state.value.rooms.findIndex((room) => room.id === id)
        if (index === -1) return
        selectedSetupStep.value = 1
        editingSetupStep.value = 1
        editingRoomId.value = id
        editingRoomIndex.value = index
        openSetup(true)
    } catch (failure) { if (isCurrent(version)) error.value = errorMessage(failure) }
}
function savedSetupData(rooms = state.value.rooms) {
    const detail = state.value
    return {
        schoolyear_id: detail.session.schoolyear_id, name: detail.session.name,
        exam_date: detail.session.exam_date.slice(0, 10), waiting_places: detail.session.waiting_places,
        ...(detail.session.selected_classes ? { selected_classes: [...detail.session.selected_classes] } : {}),
        ...(detail.session.toilet_places ? { toilet_places: detail.session.toilet_places } : {}),
        rooms: rooms.map((room) => {
            const students = detail.students.filter((student) => student.matura_room_id === room.id)
            return { name: room.name, student_ids: students.filter((student) => student.import116_id).map((student) => student.import116_id),
                manual_students: students.filter((student) => !student.import116_id && !student.matura_additional_student_id)
                    .map((student) => ({ name: student.name, class_name: student.class_name })) }
        }),
    }
}
async function editMetadata() {
    if (!canEditRooms.value || busy.value || stale.value) return
    const session = state.value.session
    Object.assign(metadata, { name: session.name, exam_date: session.exam_date.slice(0, 10), exam_start_time: session.exam_start_time ?? '', exam_end_time: session.exam_end_time ?? '' })
    metadataError.value = ''
    metadataOpen.value = true
    await nextTick()
    metadataNameInput.value?.focus()
}
async function saveMetadata() {
    if (!canEditRooms.value || busy.value || stale.value) return
    metadataError.value = ''
    if (!metadata.name.trim()) { metadataError.value = 'Bitte gib der Matura einen Namen.'; return }
    if (!metadataForm.value.reportValidity()) return
    const { exam_start_time: startTime, exam_end_time: endTime } = metadata
    if ((startTime || endTime) && (!startTime || !endTime || startTime >= endTime)) {
        metadataError.value = 'Bitte gib beide Uhrzeiten an. „Bis“ muss nach „Von“ liegen.'
        return
    }
    const sessionId = selectedId.value
    const data = { ...savedSetupData(), name: metadata.name.trim(), exam_date: metadata.exam_date }
    if (startTime !== (state.value.session.exam_start_time ?? '') || endTime !== (state.value.session.exam_end_time ?? '')) {
        Object.assign(data, { exam_start_time: startTime || null, exam_end_time: endTime || null })
    }
    await mutate(async (current) => {
        await axios.put(update.url(sessionId), data)
        if (!current() || selectedId.value !== sessionId) return
        metadataOpen.value = false
        await list()
    })
}
async function mutate(callback) {
    if (busy.value || !schoolyearId.value) return
    const version = contextVersion
    busy.value = true
    error.value = ''
    try { await callback(() => isCurrent(version)) } catch (failure) { if (isCurrent(version)) error.value = errorMessage(failure) }
    finally { if (isCurrent(version)) { await loadState(); if (isCurrent(version)) busy.value = false } }
}
async function saveSetup(data) {
    const roomId = editingRoomId.value
    const savingClasses = classesOnly.value
    const savingRooms = roomsOnly.value
    if (savingRooms) {
        if (!canEditRooms.value || data.rooms.some((room) => room.room_id !== null && !state.value.rooms.some((savedRoom) => savedRoom.id === room.room_id))) return
        const editedRooms = data.rooms
        data = savedSetupData()
        data.rooms = editedRooms.map((room) => {
            const savedRoom = state.value.rooms.find((item) => item.id === room.room_id)
            return savedRoom
                ? { ...savedSetupData([savedRoom]).rooms[0], room_id: savedRoom.id, name: room.name }
                : { room_id: null, name: room.name, student_ids: [], manual_students: [] }
        })
    }
    if (savingClasses) {
        if (!canEditRooms.value) return
        const selectedClasses = data.selected_classes
        data = savedSetupData()
        data.selected_classes = selectedClasses
        for (const room of data.rooms) {
            room.student_ids = room.student_ids.filter((id) => state.value.students.some((student) => student.import116_id === id && selectedClasses.includes(student.class_name)))
        }
    }
    if (roomId) {
        if (!canEditRooms.value || !state.value.rooms.some((room) => room.id === roomId)) {
            error.value = 'Dieser Raum kann nicht mehr bearbeitet werden. Bitte die Matura neu öffnen.'
            return
        }
        const editedRoom = data.rooms[editingRoomIndex.value]
        data = savedSetupData()
        const roomIndex = state.value.rooms.findIndex((room) => room.id === roomId)
        editedRoom.manual_students = editedRoom.manual_students.map((student) => {
            const existingStudent = state.value.students.find((existing) => existing.matura_room_id === roomId
                && !existing.import116_id && !existing.matura_additional_student_id && existing.name === student.name)
            return existingStudent?.class_name ? { ...student, class_name: existingStudent.class_name } : student
        })
        data.rooms[roomIndex] = editedRoom
    }
    const key = setupKey.value
    const scope = draftScope.value
    const sessionId = editing.value ? selectedId.value : null
    const savedDraft = readSetupDraft(key)
    await mutate(async (current) => {
        const response = sessionId ? await axios.put(update.url(sessionId), data) : await axios.post(store.url(), data)
        if (!roomId && !savingClasses && !savingRooms && JSON.stringify(readSetupDraft(key)) === JSON.stringify(savedDraft)) {
            const activeKey = `${scope}:active`
            const wasActive = readActiveSetup(scope)?.sessionId === sessionId
            const legacyPreparation = !sessionId && savedDraft && !savedDraft.basicsOnly
            if (legacyPreparation) {
                const newKey = setupDraftKey(scope, Number(response.data.id))
                writeSetupDraft(newKey, savedDraft)
                if (readSetupDraft(newKey)) {
                    if (wasActive) writeSetupDraft(activeKey, { sessionId: Number(response.data.id) })
                    removeSetupDraft(key)
                }
            } else {
                if (wasActive) removeSetupDraft(activeKey)
                removeSetupDraft(key)
            }
        }
        if (!current()) return
        setupOpen.value = false
        editingRoomId.value = null
        if (!sessionId) await router.replace({ query: { ...route.query, matura_setup: undefined } })
        if (!current()) return
        await list()
    })
}
async function runAction(data) { await mutate(async () => { await axios.post(action.url(selectedId.value), { ...data, operation_key: operationKey() }) }) }
async function changeLifecycle(status) {
    if (!Number.isInteger(toiletPlaces.value) || toiletPlaces.value < 1 || toiletPlaces.value > 10 || !Number.isInteger(waitingPlaces.value) || waitingPlaces.value < 0 || waitingPlaces.value > 10) { error.value = 'Bitte 1 bis 10 Toilettenplätze und 0 bis 10 Warteplätze angeben.'; return }
    await mutate(async (current) => { await axios.put(lifecycle.url(selectedId.value), { status, waiting_places: waitingPlaces.value, toilet_places: toiletPlaces.value }); if (!current()) return; closeDialog.value = false; await list(); if (current() && status === 'active') tab.value = 'live' })
}
async function openAccess() { const version = contextVersion; tab.value = 'access'; waitingPlaces.value = state.value.session.waiting_places; toiletPlaces.value = state.value.session.toilet_places ?? 1; try { await loadRoster(schoolyearId.value) } catch (failure) { if (isCurrent(version)) error.value = errorMessage(failure) } }
async function inviteAccess() { await mutate(async (current) => { const response = await axios.post(invite.url(selectedId.value), { ...invitation }); if (!current()) return; invitationUrl.value = response.data.url || ''; copied.value = false; invitation.name = '' }) }
async function revokeAccess(id) { await mutate(async () => { await axios.delete(revoke.url({ matura: selectedId.value, access: id })) }) }
async function copyLink() { const version = contextVersion; try { await navigator.clipboard.writeText(invitationUrl.value); if (isCurrent(version)) copied.value = true } catch { if (isCurrent(version)) error.value = 'Bitte den Link im Feld markieren und kopieren.' } }
watch(selectedId, async (id) => { resetDetails(); await router.replace({ query: { ...route.query, matura: id || undefined, matura_setup: undefined } }); await loadState(); if (state.value && selectedId.value === id) { waitingPlaces.value = state.value.session.waiting_places; await resumeSetup() } })
watch(() => route.query.matura, (id) => {
    const value = Number(id) || null
    selectedId.value = value && isListed(value) ? value : null
    if (value && !selectedId.value) void router.replace({ query: { ...route.query, matura: undefined } })
})
watch(() => `${schoolyearId.value}:${draftScope.value}`, () => {
    retainTabDraftsForScope(draftScope.value)
    contextVersion++
    sessions.value = []
    canPlan.value = false
    currentPage.value = 1
    listedYear = null
    selectedId.value = null
    busy.value = false
    resetDetails()
    void router.replace({ query: { ...route.query, matura: undefined, matura_setup: undefined } })
    void refresh()
}, { flush: 'sync' })
async function poll() { if (destroyed) return; if (!document.hidden && !busy.value) await loadState(); timer = setTimeout(poll, 3000) }
onMounted(async () => { scrubSetupDraftStorage(); await refresh(); poll() })
onBeforeUnmount(() => { destroyed = true; clearTimeout(timer) })
</script>
<style scoped>
.zero-manager .matura-list-heading { font-size: 1.15rem; font-weight: 650; color: var(--admin-page-text, #243447); letter-spacing: normal; }
.zero-session-list { padding: 0; list-style: none; }
.zero-session-list li + li { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.zero-session-row { display: grid; grid-template-columns: minmax(0, 1fr) max-content max-content; align-items: center; gap: 20px; width: 100%; padding: 12px 16px; text-align: left; }
.zero-session-row:hover, .zero-session-row:focus-visible { background: rgba(var(--v-theme-primary), 0.06); }
.zero-session-row:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: -2px; }
.zero-session-row strong { display: block; overflow-wrap: anywhere; }
.zero-session-row time, .zero-session-counts { color: #516770; font-size: .85rem; }
.zero-session-pagination { display: flex; justify-content: center; align-items: center; flex-wrap: wrap; gap: 12px; margin-top: 16px; }
@media (max-width: 600px) {
    .zero-session-row { grid-template-columns: minmax(0, 1fr) max-content; gap: 4px 12px; }
    .zero-session-counts { grid-column: 1; grid-row: 2; }
    .zero-session-row .zero-badge { grid-column: 2; grid-row: 1 / span 2; }
}
.zero-matura-heading { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; }
.zero-matura-heading > span { font-size: 1rem; color: #516770; }
.zero-heading-edit { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 6px; color: var(--zero-teal); }
.zero-heading-edit:hover:not(:disabled) { background: #edf7f3; }
.zero-heading-edit:disabled { opacity: .45; }
.zero-metadata-editor { max-width: 600px; padding: 18px; }
</style>

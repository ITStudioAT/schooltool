<template>
    <tr class="course-games-row" :class="{ 'course-games-row--v4': v4Layout }">
        <th scope="row" class="course-games-label">
            <span>Spiele</span>
            <div v-if="loading && !sessionsLoaded" class="text-caption" role="status">Wird geladen …</div>
            <button v-if="error" type="button" class="course-game-link" @click="load">Spiele erneut laden</button>
            <v-dialog v-model="dialogOpen" :persistent="saving" scrollable
                :max-width="dateOverview ? 440 : 1200" @after-leave="restoreFocus">
                <v-card>
                    <v-card-title>Spiele · {{ course.title }}<template v-if="selectedDate"> · {{ dateLabel(selectedDate) }}</template></v-card-title>
                    <v-card-text>
                        <p v-if="assignmentError" role="alert" class="text-error">{{ assignmentError }}</p>
                        <p v-if="saving" role="status">Änderung wird gespeichert …</p>
                        <TeachingGames v-if="selecting" selection :busy="saving" :assigned="gamesForDate(selectedDate)" @select="selectGame" />
                        <NetworksGame v-else-if="selectedGame === 'networks'" />
                        <NumberSystemsGame v-else-if="selectedGame === 'number-systems'" :key="selectedDate.id" :course-id="Number(course.id)" :course-date-id="selectedDate.id" />
                        <template v-else-if="dateOverview">
                            <ul v-if="selectedDateEntries?.games.length || selectedDateEntries?.rounds.length" class="course-game-list">
                                <li v-for="game in selectedDateEntries.games" :key="game">
                                    <v-btn variant="text" color="primary" @click="showGame(game, selectedDate)">
                                        {{ courseDateGameTitles.get(game) }} öffnen
                                    </v-btn>
                                </li>
                                <li v-for="session in selectedDateEntries.rounds" :key="session.id">
                                    <v-btn variant="text" color="primary" @click="showSession(session, selectedDate)">
                                        {{ session.title }} · Ergebnisse
                                    </v-btn>
                                </li>
                            </ul>
                            <p v-else-if="!loading && !error">Für diesen Termin sind keine Spiele vorhanden.</p>
                            <p v-if="loading" role="status">Spielrunden werden geladen …</p>
                            <button v-if="error" type="button" class="course-game-link" @click="load">Spiele erneut laden</button>
                        </template>
                        <template v-else-if="!selectedSessionId">
                            <p v-if="!sessions.length">Für diesen Kurs sind noch keine Spielrunden vorhanden.</p>
                            <ul v-else class="course-game-list">
                                <li v-for="session in orderedSessions" :key="session.id">
                                    <button type="button" class="course-game-card" @click="showSession(session)">
                                        <span class="course-game-type">Zahlensysteme</span>
                                        <span class="course-game-title">{{ session.title }}</span>
                                        <span class="course-game-time">{{ numberSystemSessionDates(session) }}</span>
                                    </button>
                                    <p>{{ states[session.status] }} · {{ session.runs_count ?? 0 }} Spielstände</p>
                                </li>
                            </ul>
                        </template>
                        <NumberSystemsGame v-else-if="dialogOpen" :key="selectedSessionId" :session-id="selectedSessionId" @deleted="dialogOpen = false" />
                    </v-card-text>
                    <v-card-actions>
                        <v-btn v-if="selectedSessionId" variant="text" @click="selectedSessionId = null">Alle Runden</v-btn>
                        <v-btn v-else-if="sessionsLoaded && (dateOverview || selecting)" variant="text"
                            :disabled="saving" @click="resetSelection">Alle Runden ({{ sessions.length }})</v-btn>
                        <v-btn v-if="assignmentToRemove" variant="text" color="error" :disabled="saving" @click="confirmRemoval = true">Spiel vom Termin entfernen</v-btn>
                        <v-spacer />
                        <v-btn variant="text" :disabled="saving" @click="dialogOpen = false">{{ selecting ? 'Abbrechen' : 'Schließen' }}</v-btn>
                        <v-btn v-if="dateOverview && selectedDate.id" variant="tonal" color="primary" @click="showSelection(selectedDate)">
                            Spiel hinzufügen
                        </v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
            <v-dialog v-model="confirmRemoval" :persistent="saving" max-width="520">
                <v-card>
                    <v-card-title>Spiel vom Termin entfernen?</v-card-title>
                    <v-card-text>{{ courseDateGameTitles.get(assignmentToRemove) }} wird vom Termin {{ dateLabel(selectedDate) }} entfernt. Bereits angelegte Spielrunden und Spielstände bleiben erhalten und werden weiterhin angezeigt.</v-card-text>
                    <v-card-actions><v-spacer /><v-btn :disabled="saving" @click="confirmRemoval = false">Abbrechen</v-btn><v-btn color="error" :disabled="saving" @click="removeAssignment">Entfernen</v-btn></v-card-actions>
                </v-card>
            </v-dialog>
        </th>
        <td v-for="{ courseDate, games, rounds } in dateEntries" :key="courseDate.id || courseDate.date"
            class="course-games-cell" :class="dateCellClasses?.(courseDate)"
            @click="v4Layout && showDateOverview(courseDate, $event)">
            <CourseDateCellAction
                v-if="v4Layout"
                :label="`Spiele am ${dateLabel(courseDate) || 'Termin ohne Datum'} öffnen`"
                :empty="!games.length && !rounds.length"
                hide-more />
            <component v-for="game in games" :is="v4Layout ? 'div' : 'button'" :key="game"
                :type="v4Layout ? undefined : 'button'" class="course-game-card"
                :aria-label="v4Layout ? undefined : `${courseDateGameTitles.get(game)} für ${dateLabel(courseDate)} öffnen`"
                @click="!v4Layout && showGame(game, courseDate)">
                <span class="course-game-type">{{ courseDateGameTitles.get(game) }}</span>
                <span v-if="!v4Layout" class="course-game-title">Spiel öffnen</span>
            </component>
            <component v-for="session in rounds" :is="v4Layout ? 'div' : 'button'" :key="session.id"
                :type="v4Layout ? undefined : 'button'" class="course-game-card"
                :aria-label="v4Layout ? undefined : `Ergebnisse von ${session.title} ansehen`"
                @click="!v4Layout && showSession(session, courseDate)">
                <span class="course-game-type">Zahlensysteme</span>
                <span class="course-game-title">{{ session.title }}</span>
                <span class="course-game-time">{{ numberSystemSessionDates(session) }}</span>
            </component>
            <button v-if="!v4Layout && courseDate.id" type="button" class="course-game-add" :aria-label="`Spiel am ${dateLabel(courseDate)} hinzufügen`"
                :title="`Spiel am ${dateLabel(courseDate)} hinzufügen`" @click="showSelection(courseDate)"><span aria-hidden="true">+</span></button>
        </td>
    </tr>
</template>

<script setup>
import { computed, defineAsyncComponent, onBeforeUnmount, ref, watch } from 'vue'
import axios from 'axios'
import { index } from '@/actions/App/Http/Controllers/Admin/NumberSystemGameController'
import { addGame as assignGame, removeGame } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseDateController'
import { applicationDate } from '@/helpers/date'
import { courseDateGameTitles } from '@/helpers/courseDateGames'
import { numberSystemSessionDates } from '@/pages/components/numberSystems/sessionDates'
import CourseDateCellAction from './CourseDateCellAction.vue'

const NumberSystemsGame = defineAsyncComponent(() => import('@/pages/admin/teachingTools/NumberSystemsGame.vue'))
const TeachingGames = defineAsyncComponent(() => import('@/pages/admin/teachingTools/TeachingGames.vue'))
const NetworksGame = defineAsyncComponent(() => import('@/pages/admin/teachingTools/NetworksGame.vue'))
const props = defineProps({
    course: { type: Object, required: true },
    dates: { type: Array, required: true },
    dateCellClasses: Function,
    v4Layout: Boolean,
})
const emit = defineEmits(['games-updated'])
defineExpose({ openDateOverview, openGameSelection })
const selecting = ref(false), selectedDate = ref(null), selectedGame = ref(null), saving = ref(false), assignmentError = ref('')
const dateOverview = ref(false)
let dialogTrigger = null
const savedGames = ref({})
const confirmRemoval = ref(false)
const states = { waiting: 'Vorbereitet', running: 'Läuft', paused: 'Pausiert', ended: 'Beendet' }
const sessions = ref([]), loading = ref(false), error = ref(false), dialogOpen = ref(false), selectedSessionId = ref(null)
const sessionsLoaded = ref(false)
let request = null
const orderedSessions = computed(() => [...sessions.value].sort((left, right) =>
    Date.parse(right.started_at || right.created_at || 0) - Date.parse(left.started_at || left.created_at || 0)))
const dateEntries = computed(() => props.dates.map((courseDate, dateIndex) => {
    const rounds = sessionsForDate(courseDate, dateIndex)
    const games = gamesForDate(courseDate).filter(game => game !== 'number-systems' || rounds.length === 0)

    return { courseDate, games, rounds }
}))
const selectedDateEntries = computed(() => dateEntries.value.find(({ courseDate }) =>
    (courseDate.id || courseDate.date) === (selectedDate.value?.id || selectedDate.value?.date)))
const assignmentToRemove = computed(() => {
    const game = selectedGame.value || (selectedSessionId.value ? 'number-systems' : null)
    return game && gamesForDate(selectedDate.value).includes(game) ? game : null
})

async function load() {
    request?.abort()
    const controller = new AbortController()
    request = controller
    loading.value = true
    error.value = false
    try {
        const { data } = await axios.get(index.url({ query: { course_id: props.course.id } }), { signal: controller.signal })
        if (!controller.signal.aborted) {
            sessions.value = (data.sessions ?? []).filter(session => Number(session.teaching_course_id) === Number(props.course.id))
            sessionsLoaded.value = true
        }
    } catch {
        if (!controller.signal.aborted) { error.value = true }
    } finally {
        if (!controller.signal.aborted) { loading.value = false }
    }
}
function sessionsForDate(courseDate, dateIndex) {
    const date = courseDate.date?.slice(0, 10)
    if (!date) { return [] }
    return orderedSessions.value.filter(session => session.teaching_course_date_id
        ? Number(session.teaching_course_date_id) === Number(courseDate.id)
        : props.dates.findIndex(item => item.date?.slice(0, 10) === date) === dateIndex && session.started_at && Number.isFinite(Date.parse(session.started_at)) && applicationDate(new Date(session.started_at)) === date)
}
function gamesForDate(courseDate) { return (savedGames.value[courseDate?.id] ?? courseDate?.games ?? []).filter(game => courseDateGameTitles.has(game)) }
function dateLabel(courseDate) { return courseDate?.date?.slice(0, 10).split('-').reverse().join('.') ?? '' }
function resetSelection() {
    dateOverview.value = false
    selecting.value = false
    selectedDate.value = null
    selectedGame.value = null
    selectedSessionId.value = null
    confirmRemoval.value = false
    assignmentError.value = ''
}
function openDialog(trigger) {
    if (props.v4Layout && trigger) dialogTrigger = trigger
    dialogOpen.value = true
}
function restoreFocus() {
    if (dialogOpen.value) return
    dialogTrigger?.focus({ preventScroll: true })
    dialogTrigger = null
}
function showDateOverview(courseDate, event) {
    const trigger = event.currentTarget.querySelector('.course-date-cell-action')
    if (trigger) openDateOverview(courseDate, trigger)
}

function openDateOverview(courseDate, trigger = null) {
    resetSelection()
    selectedDate.value = courseDate
    dateOverview.value = true
    openDialog(trigger)
}
function showSession(session, courseDate = null) {
    resetSelection()
    selectedSessionId.value = session.id
    selectedDate.value = courseDate
        ?? dateEntries.value.find(entry => entry.rounds.some(round => round.id === session.id))?.courseDate ?? null
    openDialog()
}
function showSelection(courseDate) { openGameSelection(courseDate) }
function openGameSelection(courseDate, trigger = null) {
    if (!courseDate?.id) return

    resetSelection()
    selectedDate.value = courseDate
    selecting.value = true
    openDialog(trigger)
}
function showGame(game, courseDate) {
    resetSelection()
    selectedDate.value = courseDate
    selectedGame.value = game
    openDialog()
}
function selectGame(game) {
    if (game === 'number-systems' && gamesForDate(selectedDate.value).includes(game)) {
        showGame(game, selectedDate.value)
        return
    }

    void addGame(game)
}
async function addGame(game) {
    if (saving.value || !selectedDate.value || gamesForDate(selectedDate.value).includes(game)) { return }
    const courseId = props.course.id
    const dateId = selectedDate.value.id
    saving.value = true; assignmentError.value = ''
    try {
        const { data } = await axios.post(assignGame.url(dateId), { game })
        if (props.course.id !== courseId) { return }
        savedGames.value = { ...savedGames.value, [dateId]: data.games }
        emit('games-updated', { id: dateId, games: data.games })
        dialogOpen.value = false
    } catch (failure) {
        if (props.course.id === courseId) { assignmentError.value = failure.response?.data?.message || 'Das Spiel konnte nicht hinzugefügt werden. Bitte versuche es erneut.' }
    } finally { saving.value = false }
}
async function removeAssignment() {
    if (saving.value || !selectedDate.value || !assignmentToRemove.value) { return }
    const courseId = props.course.id, dateId = selectedDate.value.id, game = assignmentToRemove.value
    saving.value = true; assignmentError.value = ''
    try {
        const { data } = await axios.delete(removeGame.url(dateId), { data: { game } })
        if (props.course.id !== courseId) { return }
        savedGames.value = { ...savedGames.value, [dateId]: data.games }
        emit('games-updated', { id: dateId, games: data.games })
        confirmRemoval.value = false; dialogOpen.value = false
    } catch (failure) {
        if (props.course.id === courseId) { assignmentError.value = failure.response?.data?.message || 'Das Spiel konnte nicht entfernt werden. Bitte versuche es erneut.'; confirmRemoval.value = false }
    } finally { saving.value = false }
}
watch(() => props.course.id, () => {
    dialogOpen.value = false
    resetSelection()
    savedGames.value = {}
    sessions.value = []
    sessionsLoaded.value = false
    void load()
}, { immediate: true })
watch(dialogOpen, (open, wasOpen) => { if (!open && wasOpen) { selectedSessionId.value = null; void load() } })
onBeforeUnmount(() => request?.abort())
</script>

<style scoped>
.course-games-label, .course-games-cell { border: 1px solid #cbd5e1; padding: 8px; vertical-align: top; text-align: left; font-size: 0.78rem; background: #f0f9ff; color: #243447; }
.course-games-label { position: sticky; left: 0; z-index: 2; }
.course-games-row--v4 > :is(th, td) {
    height: 38px;
    padding-block: 4px;
    vertical-align: middle;
}

.course-games-row--v4 .course-games-cell {
    /* Keep game entries and the action below the sticky row label. */
    isolation: isolate;
    position: relative;
}
.course-game-link { display: block; color: #075985; text-align: left; text-decoration: underline; overflow-wrap: anywhere; cursor: pointer; }
.course-game-link:focus-visible { outline: 2px solid #075985; outline-offset: 2px; }
.course-game-card { display: flex; flex-direction: column; gap: 4px; width: max-content; min-width: 112px; box-sizing: border-box; padding: 5px 6px; border: 1px solid rgba(37, 99, 235, 0.3); border-radius: 7px; background: rgba(37, 99, 235, 0.12); box-shadow: 0 1px 3px rgba(15, 23, 42, 0.18); color: #1e3a8a; text-align: left; cursor: pointer; }
.course-game-card + .course-game-card { margin-top: 8px; }
.course-games-row--v4 .course-games-cell > .course-game-card {
    background: transparent;
    border: 0;
    border-radius: 0;
    box-shadow: none;
    gap: 2px;
    padding-block: 2px;
    position: relative;
    z-index: 2;
}
.course-games-row--v4 .course-game-card + .course-game-card { margin-top: 3px; }
.course-game-add { display: grid; place-items: center; width: 32px; height: 32px; margin-top: 6px; border: 1px dashed #7babc5; border-radius: 7px; color: #075985; font-size: 1.4rem; cursor: pointer; }
.course-game-add:hover, .course-game-add:focus-visible { background: #dbeefa; outline: 2px solid #2563eb; outline-offset: 1px; }
button.course-game-card:hover, button.course-game-card:focus-visible { background: rgba(37, 99, 235, 0.2); outline: 2px solid #2563eb; outline-offset: 1px; }
.course-game-type { font-size: 0.62rem; font-weight: 800; line-height: 1; }
.course-game-title { max-width: 100px; font-size: 0.7rem; font-weight: 400; line-height: 1.25; overflow-wrap: anywhere; }
.course-game-time { font-size: 0.55rem; font-weight: 400; line-height: 1.25; white-space: nowrap; font-variant-numeric: tabular-nums; }
.course-game-list { list-style: none; padding: 0; font-weight: 400; }
.course-game-list li + li { margin-top: 16px; }
</style>

<template>
    <v-dialog :model-value="true" :persistent="saving" max-width="1240" aria-labelledby="matura-seats-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined" @update:model-value="!$event && emit('close')">
        <v-card :data-admin-color-scheme="colorScheme || 'green'" class="admin-tile-panel admin-tile-panel--green">
            <form class="matura-seats-form" @submit.prevent="save">
                <h2 id="matura-seats-heading" class="admin-tile-panel__heading">Sitzplätze zuordnen · {{ session.name }}</h2>
                <div v-if="hasUsableSeats && room?.students.length" class="matura-seats-toolbar">
                    <div role="status" class="matura-seats-progress">
                        <strong>{{ assignments.size }} von {{ room.students.length }} platziert</strong>
                        <p v-if="selectedStudent" class="text-body-2">{{ selectedStudent.name }} ausgewählt.</p>
                        <p v-else class="text-body-2">Wähle einen Schüler und danach einen freien Platz.</p>
                    </div>
                    <v-btn type="button" variant="outlined" color="primary" height="44" class="matura-seat-release"
                        :disabled="saving || !assignments.has(selectedStudentId)" @click="releaseSeat">Sitzplatz freigeben</v-btn>
                </div>
                <v-card-text class="matura-seats-content">
                    <p v-if="loading" role="status">Sitzplatzzuordnung wird geladen …</p>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">
                        {{ error }}
                        <v-btn v-if="!rooms && !loading" type="button" variant="text" height="44" @click="load">Erneut laden</v-btn>
                    </v-alert>
                    <p v-if="rooms && !rooms.length">Ordne dieser Matura zuerst Räume zu.</p>
                    <template v-if="room">
                        <label for="matura-seats-room" class="d-block text-body-2">Raum</label>
                        <select id="matura-seats-room" v-model.number="roomId" class="matura-seats-room mb-3" :disabled="saving"
                            @change="clearSelection">
                            <option v-for="entry in rooms" :key="entry.id" :value="entry.id">{{ entry.name }}</option>
                        </select>
                        <p v-if="!room.layout?.desks.length" class="mb-3">Für diesen Raum ist keine Tischordnung gespeichert.</p>
                        <p v-else-if="!hasUsableSeats" class="mb-3">In dieser Tischordnung sind keine Sitzplätze als belegbar markiert.</p>
                        <p v-if="!room.students.length" class="mb-3">Diesem Raum sind keine Schüler zugeordnet.</p>
                        <template v-if="room.students.length || room.layout?.desks.length">
                            <div class="matura-seats-columns">
                                <section v-if="room.students.length" aria-labelledby="matura-seats-students-heading">
                                    <h3 id="matura-seats-students-heading" class="text-subtitle-1">Schüler</h3>
                                    <ul class="matura-seat-students" role="list" aria-label="Schüler im ausgewählten Raum">
                                        <li v-for="student in room.students" :key="student.id">
                                            <button type="button" class="matura-seat-student" :aria-pressed="selectedStudentId === student.id"
                                                :class="{ 'matura-seat-student--linked': linkedStudent?.id === student.id && linkedPosition }"
                                                @focus="focusedStudentId = student.id" @blur="focusedStudentId = null"
                                                :disabled="!hasUsableSeats || saving" @click="selectStudent(student.id)">
                                                <strong>{{ student.name }}</strong>
                                                <span v-if="student.class_name" class="matura-seat-class">{{ student.class_name }}</span>
                                                <span v-if="assignments.has(student.id)" class="matura-seat-badge matura-seat-badge--assigned">
                                                    Sitzplatz {{ seatLabels.get(assignments.get(student.id)) }}
                                                </span>
                                                <span v-else class="matura-seat-badge matura-seat-badge--open">Ohne Sitzplatz</span>
                                            </button>
                                        </li>
                                    </ul>
                                </section>
                                <section v-if="room.layout?.desks.length" class="matura-seats-plan" aria-labelledby="matura-seats-plan-heading">
                                    <h3 id="matura-seats-plan-heading" class="text-subtitle-1">Tischordnung</h3>
                                    <p class="matura-seats-legend text-body-2"><span>✓ Zugeordnet</span><span>○ Frei</span><span>× Nicht belegbar</span></p>
                                    <p class="matura-seat-detail text-body-2" aria-live="polite">
                                        <template v-if="linkedPosition"><strong>Sitzplatz {{ seatLabels.get(linkedPosition) }}</strong> · {{ linkedStudent.name }}</template>
                                    </p>
                                    <div class="matura-desk-viewport" tabindex="0" role="region" :aria-label="`Tischraster ${room.name}`">
                                        <div class="matura-desk-board" :style="drawing.style">
                                            <div v-for="desk in desks" :key="`${desk.row}:${desk.column}`" class="matura-desk-piece"
                                                :class="{ 'matura-desk-piece--vertical': desk.orientation === 'vertical' }" :style="deskPieceStyle(desk)">
                                                <MaturaDeskSeat v-for="seat in desk.places" :key="seat.position" :number="seat.number"
                                                    class="matura-assignment-seat" :class="{ 'matura-assignment-seat--linked': linkedPosition === seat.position }"
                                                    :usable="seat.usable" :selectable="seat.usable" :occupied="occupants.has(seat.position)"
                                                    :aria-pressed="undefined" :aria-label="seat.usable ? seatDescription(seat) : undefined"
                                                    :title="seatDescription(seat)"
                                                    :aria-disabled="occupants.has(seat.position) || undefined"
                                                    :disabled="seat.usable && !occupants.has(seat.position) ? !selectedStudent || saving : undefined"
                                                    @focus="focusedStudentId = occupants.get(seat.position)?.id ?? null" @blur="focusedStudentId = null"
                                                    @click="seat.usable && assignSeat(seat.position)">
                                                    <strong class="matura-seat-number"><span aria-hidden="true">{{ seatSymbol(seat) }}</span> {{ seat.number }}</strong>
                                                    <span v-if="occupants.has(seat.position)" class="matura-seat-name">{{ occupants.get(seat.position).name }}</span>
                                                    <span v-else class="matura-seat-state">{{ seat.usable ? 'Frei' : 'Gesperrt' }}</span>
                                                </MaturaDeskSeat>
                                            </div>
                                        </div>
                                    </div>
                                </section>
                            </div>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap">
                    <v-btn type="button" variant="text" height="44" :disabled="saving" @click="emit('close')">
                        {{ changes.length ? 'Abbrechen' : 'Schließen' }}
                    </v-btn>
                    <v-btn type="submit" variant="flat" color="primary" height="44" :disabled="!changes.length || saving" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { seatAssignments, updateSeatAssignments } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaDeskSeat from './MaturaDeskSeat.vue'
import { deskDrawing, deskPieceStyle, deskSeatPosition } from './maturaDeskGeometry'
import { errorMessage } from './maturaFormat'
import './maturaDeskBoard.css'

const props = defineProps({ session: { type: Object, required: true }, colorScheme: String })
const emit = defineEmits(['close', 'saved'])
const rooms = ref(null)
const roomId = ref(null)
const selectedStudentId = ref(null)
const focusedStudentId = ref(null)
const drafts = ref(new Map())
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const request = new AbortController()

const room = computed(() => rooms.value?.find((entry) => entry.id === roomId.value))
const selectedStudent = computed(() => room.value?.students.find((student) => student.id === selectedStudentId.value))
const assignments = computed(() => drafts.value.get(roomId.value) ?? new Map())
const occupants = computed(() => new Map(room.value?.students.filter((student) => assignments.value.has(student.id))
    .map((student) => [assignments.value.get(student.id), student])))
const linkedStudent = computed(() => room.value?.students.find((student) => student.id === (focusedStudentId.value ?? selectedStudentId.value)))
const linkedPosition = computed(() => assignments.value.get(linkedStudent.value?.id))
const drawing = computed(() => room.value?.layout ? deskDrawing(room.value.layout, room.value.preset_id) : null)
const desks = computed(() => room.value?.layout?.desks.map((desk) => ({
    ...desk,
    places: Array.from({ length: desk.seats }, (_, index) => {
        const seat = index + 1
        const { row, column } = deskSeatPosition(desk, seat)
        return { position: `${row}:${column}`, number: drawing.value.numberForSeat(desk, seat), usable: desk.usable_seats?.includes(seat) === true }
    }),
})) ?? [])
const hasUsableSeats = computed(() => desks.value.some((desk) => desk.places.some((seat) => seat.usable)))
const seatLabels = computed(() => new Map(desks.value.flatMap((desk) => desk.places.map((seat) => [seat.position, seat.number]))))
const changes = computed(() => (rooms.value ?? []).flatMap((entry) => {
    const seats = drafts.value.get(entry.id)
    if (seats.size === entry.seats.length && entry.seats.every(({ student_id, position }) => seats.get(student_id) === position)) return []

    return [{ room_id: entry.id, revision: entry.revision, seats: Array.from(seats, ([student_id, position]) => ({ student_id, position })) }]
}))

function selectStudent(studentId) {
    selectedStudentId.value = selectedStudentId.value === studentId ? null : studentId
}

function seatDescription(seat) {
    const occupant = occupants.value.get(seat.position)
    if (occupant) return `Sitzplatz ${seat.number} · Belegt: ${occupant.name}`
    return `Sitzplatz ${seat.number} · ${seat.usable ? 'Frei' : 'Nicht belegbar'}`
}

function seatSymbol(seat) {
    if (occupants.value.has(seat.position)) return '✓'
    return seat.usable ? '○' : '×'
}

function clearSelection() {
    selectedStudentId.value = null
    focusedStudentId.value = null
}

function assignSeat(position) {
    if (!selectedStudent.value || occupants.value.has(position) || saving.value) return
    assignments.value.set(selectedStudentId.value, position)
    selectedStudentId.value = null
}

function releaseSeat() {
    if (!saving.value) assignments.value.delete(selectedStudentId.value)
}

async function load() {
    loading.value = true
    error.value = ''
    try {
        const { data } = await axios.get(seatAssignments.url(props.session.id), { signal: request.signal, timeout: 12000 })
        if (request.signal.aborted) return
        drafts.value = new Map(data.rooms.map((entry) => [entry.id, new Map(entry.seats.map(({ student_id, position }) => [student_id, position]))]))
        rooms.value = data.rooms
        roomId.value = data.rooms[0]?.id ?? null
    } catch (failure) {
        if (!request.signal.aborted) error.value = errorMessage(failure)
    } finally {
        loading.value = false
    }
}

async function save() {
    if (saving.value || !changes.value.length) return
    saving.value = true
    error.value = ''
    try {
        await axios.patch(updateSeatAssignments.url(props.session.id), { changes: changes.value }, { signal: request.signal, timeout: 12000 })
        if (!request.signal.aborted) emit('saved')
    } catch (failure) {
        if (!request.signal.aborted) error.value = errorMessage(failure)
    } finally {
        saving.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => request.abort())
</script>

<style scoped>
.matura-seats-form { display: flex; flex-direction: column; max-height: 85dvh; }
.matura-seats-content { min-height: 0; overflow-y: auto; }
.matura-seats-room { appearance: auto; min-height: 44px; max-width: 100%; padding: 4px 8px; border: 1px solid var(--v4-line); border-radius: 6px; }
[data-admin-color-scheme='navy'] .matura-seats-room { color-scheme: dark; }
.matura-seats-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; padding: 10px 16px; border-bottom: 1px solid var(--v4-line); }
.matura-seats-progress, .matura-seat-detail { overflow-wrap: anywhere; }
.matura-seat-release { text-transform: none; letter-spacing: normal; }
.matura-seat-release:not(:disabled) { color: var(--v4-emphasis) !important; }
.matura-seats-columns { display: grid; grid-template-columns: minmax(13rem, 1fr) minmax(0, 2.8fr); gap: 16px; }
.matura-seats-plan { grid-column: 2; }
.matura-seats-legend { display: flex; flex-wrap: wrap; gap: 2px 14px; color: var(--v4-ink); }
.matura-seat-detail { min-height: 1.5rem; margin-block: 4px; color: var(--v4-emphasis); }
.matura-seat-students { display: grid; gap: 4px; max-height: 50dvh; overflow-y: auto; padding: 3px; list-style: none; }
.matura-seat-student { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; width: 100%; min-height: 44px; padding: 6px 8px; border: 1px solid var(--v4-line); border-radius: 6px; text-align: start; overflow-wrap: anywhere; }
.matura-seat-student strong { flex-basis: 100%; }
.matura-seat-class { color: var(--v4-muted); font-size: .8125rem; }
.matura-seat-badge { margin-inline-start: auto; border-radius: 4px; padding: 2px 6px; font-size: .8125rem; font-weight: 700; }
.matura-seat-badge--assigned { background: var(--v4-school-tint); color: var(--v4-school-ink); }
.matura-seat-badge--open { background: var(--v4-system-tint); color: var(--v4-system-ink); }
.matura-seat-student[aria-pressed='true'] { border-color: var(--v4-emphasis); background: var(--v4-school-tint); color: var(--v4-school-ink); }
.matura-seat-student--linked { box-shadow: inset 0 0 0 1px var(--v4-emphasis); }
.matura-seats-plan .matura-desk-viewport { container-type: inline-size; }
.matura-seats-plan .matura-desk-board {
    --cell: max(clamp(76px, calc(100cqi / var(--columns)), 122px), calc(22px + 8px * var(--seat-number-length)));
}
.matura-assignment-seat { gap: 5px; min-width: 0; min-height: 0; padding: 3px; font-size: .875rem; }
.matura-seat-number { font-size: .9375rem; }
.matura-seat-name {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    max-width: 100%;
    overflow: hidden;
    overflow-wrap: anywhere;
    white-space: normal;
    font-weight: 700;
    line-height: 1.15;
}
.matura-seat-state { font-size: .75rem; }
.matura-assignment-seat--linked { outline: 2px solid var(--v4-emphasis); outline-offset: 2px; }
.matura-seat-student:focus-visible, .matura-assignment-seat:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: 1px; }
.matura-assignment-seat:enabled:not([aria-disabled='true']) { cursor: pointer; }
@media (max-width: 620px) {
    .matura-seats-columns { grid-template-columns: minmax(0, 1fr); }
    .matura-seats-plan { grid-column: auto; }
    .matura-seat-students { max-height: 28dvh; }
}
</style>

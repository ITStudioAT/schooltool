<template>
    <v-dialog :model-value="true" :persistent="saving" max-width="900" aria-labelledby="matura-assignment-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined" @update:model-value="!$event && emit('close')">
        <v-card border rounded="lg" :data-admin-color-scheme="colorScheme"
            :class="{ 'admin-tile-panel admin-tile-panel--green': colorScheme }">
            <form class="matura-assignment-form" @submit.prevent="save">
                <h2 id="matura-assignment-heading" class="matura-assignment-heading text-h6 pa-4"
                    :class="colorScheme ? 'admin-tile-panel__heading' : 'pb-0'">Schüler zuordnen · {{ session.name }}</h2>
                <v-card-text class="matura-assignment-content">
                    <p v-if="loading" role="status">Raumzuordnung wird geladen …</p>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">
                        {{ error }}
                        <v-btn v-if="!data" type="button" variant="text" @click="load">Erneut laden</v-btn>
                    </v-alert>
                    <template v-if="data">
                        <p v-if="!data.editable" class="mb-3 text-medium-emphasis">Die Raumzuordnung ist schreibgeschützt.</p>
                        <p v-if="!rooms.length">Wähle zuerst im Dialog „Räume“ die Räume für diesen Termin aus.</p>
                        <p v-else-if="!data.students.length">Wähle zuerst im Dialog „Schüler“ die Schüler für diesen Termin aus.</p>
                        <template v-else>
                            <div class="matura-assignment-toolbar mb-2">
                                <p class="matura-assignment-progress" role="status">
                                    <strong>{{ unassignedCount }} ohne Raum</strong>
                                    <span>{{ assignedCount }} von {{ students.length }} zugeordnet</span>
                                </p>
                                <v-text-field v-model="search" label="Name oder Klasse" type="search"
                                    variant="outlined" density="compact" hide-details clearable persistent-clear
                                    class="matura-assignment-search">
                                    <template #clear="{ props: clearProps }">
                                        <button v-bind="clearProps" type="button" tabindex="0" aria-label="Suche leeren"
                                            class="matura-assignment-clear">
                                            <v-icon icon="mdi-close" size="18" aria-hidden="true" />
                                        </button>
                                    </template>
                                </v-text-field>
                            </div>
                            <p v-if="data.editable" class="mb-1 text-body-2" aria-live="polite">
                                <template v-if="assigning">{{ marked.size }} markiert. Zielraum wählen oder mit „Ohne Raum“ die Zuordnung aufheben.</template>
                                <template v-else>Schüler markieren und einen Zielraum wählen.</template>
                            </p>
                            <div class="matura-assignment-filters mb-3" role="group"
                                :aria-label="assigning ? 'Zielraum für markierte Schüler wählen' : 'Nach Raum filtern'">
                                <button type="button" class="matura-assignment-filter" :aria-pressed="roomFilter === 'all'"
                                    @click="roomFilter = 'all'">Alle</button>
                                <button type="button" class="matura-assignment-filter" :class="{ 'matura-assignment-target': assigning }"
                                    :disabled="saving && assigning" :aria-pressed="assigning ? undefined : roomFilter === null"
                                    :aria-label="assigning ? `Zuordnung der markierten Schüler aufheben · ${unassignedCount} ohne Raum` : undefined"
                                    @click="chooseRoom(null)">
                                    <span>Ohne Raum</span>
                                    <span class="matura-assignment-occupancy">{{ unassignedCount }}</span>
                                </button>
                                <button v-for="room in rooms" :key="room.id" type="button" class="matura-assignment-filter"
                                    :class="{ 'matura-assignment-target': assigning }" :disabled="saving && assigning"
                                    :aria-pressed="assigning ? undefined : roomFilter === room.id" :title="room.name" @click="chooseRoom(room)">
                                    <span v-if="assigning" class="d-sr-only">Zuordnen zu </span>
                                    <span class="matura-assignment-filter-name">{{ room.name }}</span>
                                    <span class="matura-assignment-occupancy">
                                        {{ occupancy.get(room.id) ?? 0 }}<template v-if="room.capacity != null">/{{ room.capacity }}</template>
                                    </span>
                                </button>
                            </div>
                            <p v-if="!visibleStudents.length" class="matura-assignment-empty">Keine Schüler in dieser Auswahl.</p>
                            <div v-else class="matura-assignment-directory">
                                <div class="matura-assignment-row matura-assignment-list-heading">
                                    <label class="matura-assignment-check">
                                        <input v-if="data.editable" type="checkbox" aria-label="Alle sichtbaren markieren"
                                            title="Alle sichtbaren markieren" :checked="allVisibleMarked"
                                            :indeterminate.prop="marked.size > 0 && !allVisibleMarked"
                                            :disabled="saving || !markableStudents.length" @change="markVisible($event.target.checked)">
                                        <span>Schüler</span>
                                    </label>
                                    <span>Raum</span>
                                </div>
                                <ul ref="studentList" class="matura-assignment-list" aria-label="Raumzuordnung der Schüler">
                                    <li v-for="student in visibleStudents" :key="student.key" class="matura-assignment-row"
                                        :class="{ 'matura-assignment-row--marked': marked.has(student.key) }">
                                        <label class="matura-assignment-check">
                                            <input v-if="data.editable" type="checkbox" :checked="marked.has(student.key)"
                                                :aria-label="`${student.name} markieren`" :disabled="saving || !student.assignable"
                                                @change="markStudent(student.key, $event.target.checked)">
                                            <span class="matura-assignment-person">
                                                <strong>{{ student.name }}</strong>
                                                <small v-if="student.class_name" class="matura-assignment-class">{{ student.class_name }}</small>
                                            </span>
                                        </label>
                                        <span :class="{ 'text-medium-emphasis': roomFor(student) === null }">
                                            {{ roomNames.get(roomFor(student)) ?? 'Ohne Raum' }}
                                        </span>
                                    </li>
                                </ul>
                            </div>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="matura-assignment-footer">
                    <div class="matura-assignment-actions">
                        <v-btn type="button" variant="text" height="44" :disabled="saving" @click="emit('close')">
                            {{ changes.size ? 'Abbrechen' : 'Schließen' }}
                        </v-btn>
                        <v-btn v-if="data?.editable" type="submit" color="primary" variant="flat" height="44"
                            :disabled="saving || !changes.size" :loading="saving">Speichern</v-btn>
                    </div>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import { roomAssignments, updateRoomAssignments } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { compareRoomNames, errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true }, colorScheme: String })
const emit = defineEmits(['close', 'saved'])
const data = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const search = ref('')
const roomFilter = ref('all')
const studentList = ref(null)
const marked = ref(new Set())
const changes = ref(new Map())
let destroyed = false

const rooms = computed(() => [...(data.value?.rooms ?? [])].sort((first, second) => compareRoomNames(first.name, second.name)))
const roomNames = computed(() => new Map(rooms.value.map((room) => [room.id, room.name])))
const assigning = computed(() => data.value?.editable && marked.value.size > 0)
const students = computed(() => [...(data.value?.students ?? [])].sort((first, second) => compareRoomNames(first.name, second.name)))
const visibleStudents = computed(() => {
    const query = (search.value ?? '').trim().toLocaleLowerCase('de-AT')
    return students.value.filter((student) => (roomFilter.value === 'all' || roomFor(student) === roomFilter.value)
        && `${student.name} ${student.class_name ?? ''}`.toLocaleLowerCase('de-AT').includes(query))
})
const markableStudents = computed(() => visibleStudents.value.filter((student) => student.assignable))
const allVisibleMarked = computed(() => markableStudents.value.length > 0
    && markableStudents.value.every((student) => marked.value.has(student.key)))
const occupancy = computed(() => countByRoom(roomFor))
const savedOccupancy = computed(() => countByRoom((student) => student.room_id))
const assignedCount = computed(() => students.value.filter((student) => roomFor(student) !== null).length)
const unassignedCount = computed(() => students.value.length - assignedCount.value)

function countByRoom(getRoom) {
    const counts = new Map()
    for (const student of students.value) {
        const room = getRoom(student)
        if (room !== null) counts.set(room, (counts.get(room) ?? 0) + 1)
    }
    return counts
}

watch([search, roomFilter], () => {
    marked.value.clear()
    if (studentList.value) studentList.value.scrollTop = 0
})

function roomFor(student) {
    return changes.value.has(student.key) ? changes.value.get(student.key).room_id : student.room_id
}

function setRoom(student, roomId) {
    if (roomId === student.room_id) {
        changes.value.delete(student.key)
        return
    }
    changes.value.set(student.key, { key: student.key, previous_room_id: student.room_id, room_id: roomId })
}

function markStudent(key, checked) {
    if (checked) marked.value.add(key)
    else marked.value.delete(key)
}

function markVisible(checked) {
    for (const student of markableStudents.value) markStudent(student.key, checked)
}

function chooseRoom(room) {
    const roomId = room?.id ?? null
    if (!assigning.value) {
        roomFilter.value = roomId
        return
    }
    if (saving.value) return

    const selection = markableStudents.value.filter((student) => marked.value.has(student.key))
    const incomingCount = selection.filter((student) => roomFor(student) !== roomId).length
    const count = (occupancy.value.get(roomId) ?? 0) + incomingCount
    if (room?.capacity != null && incomingCount > 0 && count > Math.max(room.capacity, savedOccupancy.value.get(roomId) ?? 0)) {
        error.value = `In „${room.name}“ sind für die markierten Schüler nicht genug Plätze frei.`
        return
    }

    error.value = ''
    for (const student of selection) setRoom(student, roomId)
    marked.value.clear()
}

async function load() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const response = await axios.get(roomAssignments.url(props.session.id), { timeout: 12000 })
        if (!destroyed) data.value = response.data
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) loading.value = false
    }
}

async function save() {
    if (!data.value?.editable || saving.value || !changes.value.size) return
    saving.value = true
    error.value = ''
    try {
        await axios.patch(updateRoomAssignments.url(props.session.id), { changes: [...changes.value.values()] })
        if (!destroyed) emit('saved')
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => { destroyed = true })
</script>

<style scoped>
.matura-assignment-form {
    display: flex;
    flex-direction: column;
    max-height: min(86dvh, 880px);
}
.matura-assignment-heading { flex: 0 0 auto; overflow-wrap: anywhere; }
.matura-assignment-content {
    display: flex;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
}
.matura-assignment-toolbar, .matura-assignment-check, .matura-assignment-actions {
    display: flex;
    align-items: center;
    gap: 6px 12px;
}
.matura-assignment-toolbar { flex: 0 0 auto; flex-wrap: wrap; justify-content: space-between; }
.matura-assignment-progress { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; }
.matura-assignment-progress strong { font-size: 1rem; }
.matura-assignment-progress span { color: var(--v4-muted, inherit); font-size: 0.875rem; }
.matura-assignment-search { flex: 1 1 200px; max-width: 330px; }
.matura-assignment-search :deep(input::-webkit-search-cancel-button) { display: none; }
.matura-assignment-clear { display: grid; place-items: center; min-width: 28px; min-height: 28px; }
.matura-assignment-filters {
    display: flex;
    flex: 0 0 auto;
    gap: 6px;
    overflow-x: auto;
    max-width: 100%;
    padding: 2px 2px 6px;
}
.matura-assignment-filter {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 6px;
    max-width: min(100%, 230px);
    min-height: 36px;
    padding: 4px 10px;
    border: 1px solid var(--v4-line, #e7e9ef);
    border-radius: 6px;
    background: var(--v4-card, rgb(var(--v-theme-surface)));
    color: var(--v4-ink, inherit);
    font-weight: 600;
}
.matura-assignment-filter[aria-pressed='true'] {
    border-color: var(--v4-teaching-ink, currentColor);
    background: var(--v4-teaching-tint, rgba(var(--v-theme-primary), 0.12));
    color: var(--v4-teaching-ink, inherit);
}
.matura-assignment-target {
    border-color: var(--v4-school-ink, currentColor);
    background: var(--v4-school-tint, rgba(var(--v-theme-primary), 0.12));
    color: var(--v4-school-ink, inherit);
}
.matura-assignment-filter-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.matura-assignment-occupancy { font-size: 0.8125rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
.matura-assignment-directory {
    display: flex;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
    border: 1px solid var(--v4-line, #e7e9ef);
    border-radius: 8px;
}
.matura-assignment-list { min-height: 0; overflow-y: auto; padding: 0; list-style: none; }
.matura-assignment-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) clamp(118px, 28vw, 205px);
    align-items: center;
    gap: 4px 10px;
    padding: 3px 10px;
    border-bottom: 1px solid var(--v4-line, #e7e9ef);
    overflow-wrap: anywhere;
}
.matura-assignment-list-heading {
    flex: 0 0 auto;
    padding-block: 0;
    background: var(--v4-teaching-tint, rgba(var(--v-theme-primary), 0.08));
    color: var(--v4-teaching-ink, inherit);
    font-weight: 700;
}
.matura-assignment-list > .matura-assignment-row:last-child { border-bottom: 0; }
.matura-assignment-row--marked { background: var(--v4-school-tint, rgba(var(--v-theme-primary), 0.08)); }
.matura-assignment-check { min-width: 0; min-height: 44px; }
.matura-assignment-check input { flex: 0 0 18px; width: 18px; height: 18px; accent-color: rgb(var(--v-theme-primary)); }
.matura-assignment-person { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 8px; min-width: 0; }
.matura-assignment-class {
    padding: 0 5px;
    border-radius: 4px;
    background: var(--v4-canvas, rgba(var(--v-theme-on-surface), 0.06));
    color: var(--v4-muted, inherit);
    white-space: nowrap;
}
.matura-assignment-filter:focus-visible, .matura-assignment-clear:focus-visible {
    outline: 2px solid var(--v4-emphasis, currentColor);
    outline-offset: 1px;
}
.matura-assignment-empty { padding: 12px 0; }
.matura-assignment-footer {
    display: flex;
    flex: 0 0 auto;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 6px 12px;
    padding: 10px 24px 12px;
    border-top: 1px solid var(--v4-line, #e7e9ef);
}
.matura-assignment-actions { margin-inline-start: auto; }
@media (max-width: 520px) {
    .matura-assignment-content { padding-inline: 12px; }
    .matura-assignment-search { max-width: none; }
    .matura-assignment-footer { padding-inline: 12px; }
    .matura-assignment-row { padding-inline: 7px; gap: 4px 6px; }
    .matura-assignment-check { gap: 6px; }
}
</style>

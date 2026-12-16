<template>
    <v-dialog :model-value="true" :persistent="saving" max-width="800" aria-labelledby="matura-rooms-heading"
        @update:model-value="!$event && $emit('close')">
        <v-card border rounded="lg">
            <form @submit.prevent="saveRoom">
                <div class="pa-4 pb-0 d-flex flex-wrap align-center justify-space-between ga-3">
                    <h2 id="matura-rooms-heading" class="text-h6">Räume · {{ session.name }}</h2>
                    <v-btn v-if="data?.editable" type="button" color="primary" variant="flat" prepend-icon="mdi-plus"
                        :disabled="Boolean(draft) || data.rooms.length >= 40" @click="editRoom()">Raum anlegen</v-btn>
                </div>
                <v-card-text class="matura-rooms-content">
                    <p v-if="loading" role="status">Räume werden geladen …</p>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">
                        {{ error }}
                        <v-btn v-if="!data" type="button" variant="text" @click="loadRooms">Erneut laden</v-btn>
                    </v-alert>
                    <template v-if="data">
                        <p v-if="!data.editable" class="mb-3 text-medium-emphasis">Nach dem Start oder nach Vergabe eines Zugangs sind die Räume schreibgeschützt.</p>
                        <p v-if="!data.rooms.length" class="text-medium-emphasis">Für diese Matura sind noch keine Räume angelegt.</p>
                        <ul v-else class="matura-room-list" role="list" aria-label="Räume">
                            <li v-for="room in data.rooms" :key="room.id" class="d-flex flex-wrap align-center justify-space-between ga-2 py-2">
                                <span>
                                    <strong>{{ room.name }}</strong> · {{ room.students_count }} Schüler
                                    <template v-if="maxRoomCapacity"> · Maximale Belegung: {{ room.capacity ?? 'nicht erfasst' }}</template>
                                </span>
                                <v-btn v-if="data.editable" type="button" variant="text" color="primary"
                                    :disabled="Boolean(draft)"
                                    :aria-label="`${room.name} ${maxRoomCapacity ? 'bearbeiten' : 'umbenennen'}`"
                                    @click="editRoom(room)">{{ maxRoomCapacity ? 'Bearbeiten' : 'Umbenennen' }}</v-btn>
                            </li>
                        </ul>
                        <section v-if="data.unassigned_manual_students?.length" class="mt-4"
                            aria-labelledby="matura-unassigned-students-heading">
                            <h3 id="matura-unassigned-students-heading" class="text-subtitle-2">Manuell erfasste Schüler ohne Raum</h3>
                            <ul class="matura-room-list" role="list" aria-label="Schüler ohne Raum">
                                <li v-for="student in data.unassigned_manual_students" :key="student.id"
                                    class="d-flex flex-wrap align-center justify-space-between ga-2 py-2">
                                    <span>{{ student.name }}<template v-if="student.class_name"> · {{ student.class_name }}</template></span>
                                    <div v-if="data.editable && data.rooms.length" class="d-flex flex-wrap align-center ga-2">
                                        <select v-model="manualTargets[student.id]" class="matura-room-select"
                                            :aria-label="`Raum für ${student.name}`" :disabled="saving || Boolean(draft)">
                                            <option :value="undefined" disabled>Raum wählen</option>
                                            <option v-for="room in data.rooms" :key="room.id" :value="room.id">{{ room.name }}</option>
                                        </select>
                                        <v-btn type="button" variant="text" color="primary"
                                            :disabled="saving || Boolean(draft) || !manualTargets[student.id]"
                                            @click="assignManualStudent(student.id)">Zuordnen</v-btn>
                                    </div>
                                </li>
                            </ul>
                        </section>
                        <div v-if="draft" class="matura-room-fields mt-4" :class="{ 'matura-room-fields--capacity': maxRoomCapacity }">
                            <v-text-field v-model="draft.name" label="Raumname" variant="outlined" density="compact"
                                required maxlength="80" autofocus hide-details :disabled="saving" />
                            <v-text-field v-if="maxRoomCapacity" v-model="draft.capacity" label="Maximale Belegung"
                                type="number" inputmode="numeric" min="1" :max="maxRoomCapacity" step="1"
                                suffix="Schüler:innen" variant="outlined" density="compact" hide-details :disabled="saving" />
                        </div>
                    </template>
                </v-card-text>
                <v-card-actions class="pa-4 pt-0 justify-end flex-wrap ga-2">
                    <template v-if="draft">
                        <v-btn type="button" variant="text" :disabled="saving" @click="cancelEdit">Abbrechen</v-btn>
                        <v-btn type="submit" color="primary" variant="flat" prepend-icon="mdi-content-save-outline"
                            :disabled="!canSaveRoom" :loading="saving">Speichern</v-btn>
                    </template>
                    <v-btn v-else type="button" variant="text" @click="$emit('close')">Schließen</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { rooms, storeRoom, updateRoom } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true } })
defineEmits(['close'])
const data = ref(null)
const draft = ref(null)
const loading = ref(false)
const saving = ref(false)
const manualTargets = ref({})
const error = ref('')
let destroyed = false

const maxRoomCapacity = computed(() => data.value?.max_room_capacity ?? null)
const roomCapacity = computed(() => {
    const value = draft.value?.capacity

    return value == null || value === '' ? null : Number(value)
})
const canSaveRoom = computed(() => {
    if (saving.value || !draft.value || !draft.value.name.trim()) return false

    const nameChanged = draft.value.name.trim() !== draft.value.originalName
    if (!maxRoomCapacity.value) return nameChanged

    const capacity = roomCapacity.value
    const valid = capacity === null || (Number.isInteger(capacity) && capacity >= 1 && capacity <= maxRoomCapacity.value)

    return valid && (nameChanged || capacity !== draft.value.originalCapacity)
})

async function loadRooms() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const response = await axios.get(rooms.url(props.session.id), { timeout: 12000 })
        if (!destroyed) data.value = response.data
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) loading.value = false
    }
}

function editRoom(room = null) {
    const name = room?.name ?? ''
    const capacity = room?.capacity ?? null
    draft.value = { id: room?.id ?? null, name, originalName: name, capacity, originalCapacity: capacity }
    error.value = ''
}

function cancelEdit() {
    draft.value = null
    error.value = ''
}

async function saveRoom() {
    if (!data.value?.editable || !canSaveRoom.value) return
    const { id, originalCapacity } = draft.value
    const name = draft.value.name.trim()
    const payload = { name }
    if (maxRoomCapacity.value && roomCapacity.value !== originalCapacity) payload.capacity = roomCapacity.value

    saving.value = true
    error.value = ''
    try {
        const { data: result } = id === null
            ? await axios.post(storeRoom.url(props.session.id), payload)
            : await axios.patch(updateRoom.url({ matura: props.session.id, room: id }), payload)
        if (destroyed) return
        data.value.rooms = id === null ? [...data.value.rooms, result.room]
            : data.value.rooms.map((room) => room.id === id ? result.room : room)
        draft.value = null
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

async function assignManualStudent(studentId) {
    const roomId = manualTargets.value[studentId]
    if (saving.value || draft.value || !data.value?.editable || !roomId) return

    saving.value = true
    error.value = ''
    try {
        const { data: result } = await axios.patch(updateRoom.url({ matura: props.session.id, room: roomId }), {
            manual_student_id: studentId,
        })
        if (destroyed) return
        data.value.rooms = data.value.rooms.map((room) => room.id === roomId ? result.room : room)
        data.value.unassigned_manual_students = data.value.unassigned_manual_students.filter((student) => student.id !== studentId)
        delete manualTargets.value[studentId]
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

onMounted(loadRooms)
onBeforeUnmount(() => { destroyed = true })
</script>

<style scoped>
.matura-rooms-content { max-height: min(60vh, 640px); overflow: auto; }
.matura-room-list { padding: 0; list-style: none; overflow-wrap: anywhere; }
.matura-room-list li + li { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-room-select { max-width: 100%; min-height: 44px; padding: 4px 8px; border: 1px solid currentColor; border-radius: 4px; appearance: auto; }
.matura-room-fields--capacity {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
    gap: 12px;
}
</style>

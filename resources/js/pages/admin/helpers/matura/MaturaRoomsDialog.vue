<template>
    <v-dialog :model-value="true" :persistent="saving || Boolean(pendingDelete)" max-width="800" aria-labelledby="matura-rooms-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined"
        @update:model-value="!$event && $emit('close')">
        <v-card border rounded="lg" :data-admin-color-scheme="colorScheme"
            :class="{ 'admin-tile-panel admin-tile-panel--green matura-rooms--tiles': colorScheme }">
            <form @submit.prevent="saveRoom">
                <div class="pa-4 d-flex flex-wrap align-center justify-space-between ga-3"
                    :class="colorScheme ? 'admin-tile-panel__heading' : 'pb-0'">
                    <h2 id="matura-rooms-heading" class="text-h6">{{ colorScheme ? 'Räume auswählen' : 'Räume' }} · {{ session.name }}</h2>
                    <v-btn v-if="data?.editable && !colorScheme" type="button" color="primary" variant="flat" prepend-icon="mdi-plus"
                        :disabled="saving || Boolean(draft) || selectionChanged || data.rooms.length >= 40"
                        @click="editRoom()">Raum anlegen</v-btn>
                </div>
                <v-card-text class="matura-rooms-content">
                    <p v-if="loading" role="status">Räume werden geladen …</p>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">
                        {{ error }}
                        <v-btn v-if="!data" type="button" variant="text" @click="loadRooms">Erneut laden</v-btn>
                    </v-alert>
                    <template v-if="data">
                        <p v-if="!data.editable" class="mb-3 text-medium-emphasis">Nach dem Start oder nach Vergabe eines Zugangs sind die Räume schreibgeschützt.</p>
                        <p v-if="!roomChoices.length" class="text-medium-emphasis">
                            {{ data.editable && colorScheme ? 'Lege zuerst im Menüpunkt „Räume“ einen Raum an.' : 'Für diese Matura sind noch keine Räume ausgewählt.' }}
                        </p>
                        <ul v-else class="matura-room-list" role="list" aria-label="Räume">
                            <li v-for="choice in roomChoices" :key="choice.key" class="d-flex flex-wrap align-center justify-space-between ga-2 py-2">
                                <label class="matura-room-choice">
                                    <input v-if="data.editable" type="checkbox" :aria-label="choice.name"
                                        :checked="isSelected(choice)"
                                        :disabled="saving || Boolean(draft) || Boolean(choice.room?.students_count) || (!isSelected(choice) && selectedCount >= 40)"
                                        @change="toggleSelection(choice, $event.target.checked)">
                                    <span>
                                        <strong>{{ choice.name }}</strong><template v-if="choice.room"> · {{ choice.room.students_count }} Schüler</template>
                                        <template v-if="maxRoomCapacity"> · {{ choice.capacity == null ? 'Maximale Belegung: nicht erfasst' : `Max: ${choice.capacity}` }}</template>
                                    </span>
                                </label>
                                <div v-if="data.editable && !colorScheme" class="d-flex flex-wrap align-center ga-1">
                                    <v-btn v-if="choice.room" type="button" variant="text" color="primary"
                                        :disabled="saving || Boolean(draft) || selectionChanged"
                                        :aria-label="`${choice.name} ${maxRoomCapacity ? 'bearbeiten' : 'umbenennen'}`"
                                        @click="editRoom(choice.room)">{{ maxRoomCapacity ? 'Bearbeiten' : 'Umbenennen' }}</v-btn>
                                    <v-btn v-if="data.can_delete_room_presets && choice.preset" type="button" variant="text" color="error"
                                        :disabled="saving || Boolean(draft) || selectionChanged || Boolean(choice.room?.students_count)"
                                        :aria-label="`${choice.name} löschen`" @click="requestDelete(choice.preset)">Löschen</v-btn>
                                </div>
                            </li>
                        </ul>
                        <section v-if="!colorScheme && data.unassigned_manual_students?.length" class="mt-4"
                            aria-labelledby="matura-unassigned-students-heading">
                            <h3 id="matura-unassigned-students-heading" class="text-subtitle-2">Manuell erfasste Schüler ohne Raum</h3>
                            <ul class="matura-room-list" role="list" aria-label="Schüler ohne Raum">
                                <li v-for="student in data.unassigned_manual_students" :key="student.id"
                                    class="d-flex flex-wrap align-center justify-space-between ga-2 py-2">
                                    <span>{{ student.name }}<template v-if="student.class_name"> · {{ student.class_name }}</template></span>
                                    <div v-if="data.editable && data.rooms.length" class="d-flex flex-wrap align-center ga-2">
                                        <select v-model="manualTargets[student.id]" class="matura-room-select"
                                            :aria-label="`Raum für ${student.name}`" :disabled="saving || Boolean(draft) || selectionChanged">
                                            <option :value="undefined" disabled>Raum wählen</option>
                                            <option v-for="room in data.rooms" :key="room.id" :value="room.id">{{ room.name }}</option>
                                        </select>
                                        <v-btn type="button" variant="text" color="primary"
                                            :disabled="saving || Boolean(draft) || selectionChanged || !manualTargets[student.id]"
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
                    <template v-else>
                        <v-btn type="button" variant="text" :disabled="saving" @click="$emit('close')">
                            {{ selectionChanged ? 'Abbrechen' : 'Schließen' }}
                        </v-btn>
                        <v-btn v-if="data?.editable" type="submit" color="primary" variant="flat"
                            :disabled="!selectionChanged || saving" :loading="saving">Speichern</v-btn>
                    </template>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
    <v-dialog v-if="pendingDelete" :model-value="true" persistent max-width="480" aria-labelledby="matura-room-delete-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined">
        <v-card :data-admin-color-scheme="colorScheme" :class="{ 'admin-tile-panel': colorScheme }">
            <v-card-title id="matura-room-delete-heading" tag="h2">Raum ganz löschen?</v-card-title>
            <v-card-text>
                „{{ pendingDelete.name }}“ aus dem Raumkatalog und den Maturaterminen dieser Schule löschen?
                <v-alert v-if="deleteError" type="error" variant="tonal" class="mt-3" role="alert">{{ deleteError }}</v-alert>
            </v-card-text>
            <v-card-actions class="justify-end flex-wrap">
                <v-btn type="button" variant="text" :disabled="saving" @click="pendingDelete = null">Abbrechen</v-btn>
                <v-btn type="button" color="error" variant="flat" :disabled="saving" :loading="saving" @click="deletePreset">Raum ganz löschen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { deleteRoomPreset, rooms, storeRoom, updateRoom, updateRoomSelection } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { compareRoomNames, errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true }, colorScheme: String })
const emit = defineEmits(['close', 'rooms-changed'])
const data = ref(null)
const draft = ref(null)
const loading = ref(false)
const saving = ref(false)
const manualTargets = ref({})
const addedPresets = ref(new Set())
const removedRooms = ref(new Set())
const pendingDelete = ref(null)
const deleteError = ref('')
const error = ref('')
let destroyed = false

const maxRoomCapacity = computed(() => data.value?.max_room_capacity ?? null)
const roomChoices = computed(() => {
    const presets = new Map((data.value?.room_catalog ?? []).map((preset) => [preset.name.toLowerCase(), preset]))
    const assigned = (data.value?.rooms ?? []).map((room) => {
        const key = room.name.trim().toLowerCase()
        const preset = presets.get(key)
        presets.delete(key)
        return { key: `room-${room.id}`, name: room.name, capacity: room.capacity, room, preset }
    })
    const available = [...presets.values()].map((preset) => ({
        key: `preset-${preset.id}`, name: preset.name, capacity: preset.capacity, preset,
    }))
    return [...assigned, ...available].sort((first, second) => compareRoomNames(first.name, second.name))
})
const selectedCount = computed(() => (data.value?.rooms.length ?? 0) + addedPresets.value.size - removedRooms.value.size)
const selectionChanged = computed(() => addedPresets.value.size > 0 || removedRooms.value.size > 0)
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

function isSelected({ room, preset }) {
    return room ? !removedRooms.value.has(room.id) : addedPresets.value.has(preset.id)
}

function toggleSelection({ room, preset }, selected) {
    if (room) {
        if (selected) removedRooms.value.delete(room.id)
        else removedRooms.value.add(room.id)
    } else if (selected) {
        addedPresets.value.add(preset.id)
    } else {
        addedPresets.value.delete(preset.id)
    }
}

async function saveRoom() {
    if (!draft.value) {
        if (!data.value?.editable || !selectionChanged.value) return
        await changeRoom(async () => {
            const { data: result } = await axios.patch(updateRoomSelection.url(props.session.id), {
                added_preset_ids: [...addedPresets.value],
                removed_room_ids: [...removedRooms.value],
            })
            if (destroyed) return
            data.value = result
            addedPresets.value.clear()
            removedRooms.value.clear()
            manualTargets.value = {}
            emit('rooms-changed')
        })
        return
    }

    if (!data.value?.editable || !canSaveRoom.value) return
    const { id, originalCapacity } = draft.value
    const name = draft.value.name.trim()
    const payload = { name }
    if (maxRoomCapacity.value && roomCapacity.value !== originalCapacity) payload.capacity = roomCapacity.value

    await changeRoom(async () => {
        const { data: result } = id === null
            ? await axios.post(storeRoom.url(props.session.id), payload)
            : await axios.patch(updateRoom.url({ matura: props.session.id, room: id }), payload)
        if (destroyed) return
        data.value.rooms = id === null ? [...data.value.rooms, result.room]
            : data.value.rooms.map((room) => room.id === id ? result.room : room)
        if (result.room_catalog) data.value.room_catalog = result.room_catalog
        draft.value = null
        emit('rooms-changed')
    })
}

function requestDelete(preset) {
    pendingDelete.value = preset
    deleteError.value = ''
}

async function deletePreset() {
    if (!pendingDelete.value || saving.value) return
    saving.value = true
    deleteError.value = ''
    try {
        const { data: result } = await axios.delete(deleteRoomPreset.url({
            matura: props.session.id, preset: pendingDelete.value.id,
        }))
        if (destroyed) return
        data.value = result
        manualTargets.value = {}
        pendingDelete.value = null
        emit('rooms-changed')
    } catch (failure) {
        if (!destroyed) deleteError.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

async function changeRoom(action) {
    if (saving.value) return
    saving.value = true
    error.value = ''
    try {
        await action()
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

async function assignManualStudent(studentId) {
    const roomId = manualTargets.value[studentId]
    if (saving.value || draft.value || selectionChanged.value || !data.value?.editable || !roomId) return

    await changeRoom(async () => {
        const { data: result } = await axios.patch(updateRoom.url({ matura: props.session.id, room: roomId }), {
            manual_student_id: studentId,
        })
        if (destroyed) return
        data.value.rooms = data.value.rooms.map((room) => room.id === roomId ? result.room : room)
        data.value.unassigned_manual_students = data.value.unassigned_manual_students.filter((student) => student.id !== studentId)
        delete manualTargets.value[studentId]
    })
}

onMounted(loadRooms)
onBeforeUnmount(() => { destroyed = true })
</script>

<style scoped>
.matura-rooms-content { max-height: min(60vh, 640px); overflow: auto; }
.matura-rooms--tiles { --admin-page-border: var(--v4-line); }
.matura-room-list { padding: 0; list-style: none; overflow-wrap: anywhere; }
.matura-room-list li + li { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-room-choice { display: flex; align-items: center; gap: 10px; min-height: 44px; max-width: 100%; min-width: 0; }
.matura-room-choice input { flex: 0 0 18px; width: 18px; height: 18px; accent-color: rgb(var(--v-theme-primary)); }
.matura-room-select { max-width: 100%; min-height: 44px; padding: 4px 8px; border: 1px solid currentColor; border-radius: 4px; appearance: auto; }
.matura-rooms--tiles[data-admin-color-scheme='navy'] .matura-room-select { color-scheme: dark; }
.matura-room-fields--capacity {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
    gap: 12px;
}
</style>

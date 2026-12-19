<template>
    <section aria-labelledby="matura-room-catalog-heading">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <h2 id="matura-room-catalog-heading" class="text-h6">Räume</h2>
            <v-btn v-if="canManage" id="matura-catalog-add" type="button" color="primary" variant="flat"
                height="44" prepend-icon="mdi-plus" @click="editRoom()">Raum anlegen</v-btn>
        </div>
        <p v-if="loading" role="status">Räume werden geladen …</p>
        <v-alert v-else-if="error" type="error" variant="tonal" role="alert">
            {{ error }}
            <v-btn type="button" variant="text" @click="loadRooms">Erneut laden</v-btn>
        </v-alert>
        <p v-else-if="!rooms.length">Für diese Schule sind noch keine Räume gespeichert.</p>
        <div v-else class="matura-room-catalog-scroll">
            <p v-if="rooms.some((room) => room.desk_layout_preview)" class="text-caption mb-2">
                Gefüllte Punkte markieren belegbare Sitzplätze, hohle Rahmen die übrigen.
            </p>
            <table class="matura-room-catalog" :class="{ 'matura-room-catalog--managed': canManage }" :style="previewGridSize">
                <thead>
                    <tr>
                        <th scope="col">Raum</th>
                        <th scope="col">Maximale Belegung</th>
                        <th v-if="canManage" scope="col">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="room in sortedRooms" :key="room.id">
                        <th scope="row">{{ room.name }}</th>
                        <td>
                            <span class="matura-catalog-capacity-preview">
                                <span class="matura-catalog-capacity">{{ room.capacity ?? '–' }}</span>
                                <MaturaDeskPlanPopover v-if="room.desk_layout_preview" :room="room" :color-scheme="colorScheme" />
                            </span>
                        </td>
                        <td v-if="canManage">
                            <div class="d-flex flex-wrap ga-1">
                                <v-btn :id="`matura-catalog-edit-${room.id}`" type="button" variant="text" color="primary"
                                    height="44" class="text-none matura-catalog-edit" :aria-label="`${room.name} bearbeiten`"
                                    @click="editRoom(room)">Bearbeiten</v-btn>
                                <v-btn :id="`matura-catalog-delete-${room.id}`" type="button" variant="text" color="error"
                                    height="44" class="text-none" :aria-label="`${room.name} löschen`"
                                    @click="confirmDelete(room)">Löschen</v-btn>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <v-dialog v-if="draft" :model-value="true" :persistent="saving || Boolean(layoutRoom)" max-width="480" aria-labelledby="matura-catalog-edit-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined" @update:model-value="!$event && closeEdit(draft.id)">
        <v-card :data-admin-color-scheme="colorScheme" class="admin-tile-panel">
            <form @submit.prevent="saveRoom">
                <v-card-title id="matura-catalog-edit-heading" tag="h2">{{ draft.id === null ? 'Raum anlegen' : 'Raum bearbeiten' }}</v-card-title>
                <v-card-text class="d-flex flex-column ga-3">
                    <v-alert v-if="formError" type="error" variant="tonal" role="alert">{{ formError }}</v-alert>
                    <v-text-field v-model="draft.name" label="Raumname" variant="outlined" density="compact"
                        required maxlength="80" autofocus hide-details :disabled="saving" />
                    <v-text-field v-if="capacityLimit" v-model="draft.capacity" label="Maximale Belegung" variant="outlined"
                        type="number" inputmode="numeric" min="1" :max="capacityLimit" step="1" density="compact"
                        hide-details :disabled="saving" />
                    <v-btn v-if="draft.id !== null" id="matura-catalog-desk-layout" type="button" variant="outlined"
                        height="44" prepend-icon="mdi-grid" class="text-none align-self-start" :disabled="saving"
                        @click="layoutRoom = { id: draft.id, name: draft.originalName }">Tischordnung</v-btn>
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap">
                    <v-btn type="button" variant="text" height="44" :disabled="saving" @click="closeEdit(draft.id)">
                        {{ draft.id === null ? 'Abbrechen' : 'Schließen' }}
                    </v-btn>
                    <v-btn type="submit" color="primary" variant="flat" height="44"
                        :disabled="!canSave" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>

    <MaturaDeskLayoutDialog v-if="layoutRoom" :key="layoutRoom.id" :room="layoutRoom"
        :color-scheme="colorScheme" @close="closeDeskLayout" @saved="updateDeskLayoutPreview" />

    <v-dialog v-if="pendingDelete" :model-value="true" persistent max-width="480" aria-labelledby="matura-catalog-delete-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined">
        <v-card :data-admin-color-scheme="colorScheme" class="admin-tile-panel">
            <v-card-title id="matura-catalog-delete-heading" tag="h2">Raum ganz löschen?</v-card-title>
            <v-card-text>
                „{{ pendingDelete.name }}“ aus dem Raumkatalog und den Maturaterminen dieser Schule löschen?
                <v-alert v-if="formError" type="error" variant="tonal" class="mt-3" role="alert">{{ formError }}</v-alert>
            </v-card-text>
            <v-card-actions class="justify-end flex-wrap">
                <v-btn type="button" variant="text" height="44" :disabled="saving" @click="cancelDelete">Abbrechen</v-btn>
                <v-btn type="button" color="error" variant="flat" height="44" :disabled="saving"
                    :loading="saving" @click="deleteRoom">Raum ganz löschen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { deleteCatalogRoom, roomCatalog, storeCatalogRoom, updateCatalogRoom } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaDeskLayoutDialog from './MaturaDeskLayoutDialog.vue'
import MaturaDeskPlanPopover from './MaturaDeskPlanPopover.vue'
import { compareRoomNames, errorMessage } from './maturaFormat'

defineProps({ colorScheme: { type: String, required: true } })

const rooms = ref([])
const canManage = ref(false)
const capacityLimit = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const formError = ref('')
const draft = ref(null)
const layoutRoom = ref(null)
const pendingDelete = ref(null)
const sortedRooms = computed(() => [...rooms.value].sort((first, second) => compareRoomNames(first.name, second.name)))
const previewGridSize = computed(() => ({
    '--matura-preview-columns': Math.max(0, ...rooms.value.map((room) => room.desk_layout_preview?.columns ?? 0)),
    '--matura-preview-rows': Math.max(0, ...rooms.value.map((room) => room.desk_layout_preview?.rows ?? 0)),
}))
const capacity = computed(() => {
    const value = draft.value?.capacity
    return value == null || value === '' ? null : Number(value)
})
const canSave = computed(() => {
    if (!draft.value?.name.trim() || saving.value) return false
    if (capacity.value !== null && (!Number.isInteger(capacity.value) || capacity.value < 1 || capacity.value > capacityLimit.value)) return false
    return draft.value.name.trim() !== draft.value.originalName || capacity.value !== draft.value.originalCapacity
})
let request
let destroyed = false

async function loadRooms() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    request = new AbortController()
    try {
        const { data } = await axios.get(roomCatalog.url(), { signal: request.signal, timeout: 12000 })
        rooms.value = data.rooms
        canManage.value = data.can_manage === true
        capacityLimit.value = data.max_room_capacity ?? null
    } catch (failure) {
        if (!request.signal.aborted) error.value = errorMessage(failure)
    } finally {
        loading.value = false
    }
}

function editRoom(room = null) {
    const name = room?.name ?? ''
    const roomCapacity = room?.capacity ?? null
    draft.value = { id: room?.id ?? null, name, originalName: name, capacity: roomCapacity, originalCapacity: roomCapacity }
    formError.value = ''
}

async function closeEdit(id) {
    if (saving.value || layoutRoom.value) return
    draft.value = null
    await nextTick()
    document.getElementById(id === null ? 'matura-catalog-add' : `matura-catalog-edit-${id}`)?.focus()
}

async function closeDeskLayout() {
    layoutRoom.value = null
    await nextTick()
    document.getElementById('matura-catalog-desk-layout')?.focus()
}

function updateDeskLayoutPreview({ id, capacity, desk_layout_preview }) {
    rooms.value = rooms.value.map((room) => room.id === id && Object.hasOwn(room, 'desk_layout_preview')
        ? { ...room, capacity, desk_layout_preview }
        : room)
}

async function saveRoom() {
    if (!canManage.value || !canSave.value) return
    const { id, name, originalCapacity } = draft.value
    const payload = { name: name.trim() }
    if (capacityLimit.value && capacity.value !== originalCapacity) payload.capacity = capacity.value
    saving.value = true
    formError.value = ''
    try {
        const { data: { room } } = id === null
            ? await axios.post(storeCatalogRoom.url(), payload)
            : await axios.patch(updateCatalogRoom.url(id), payload)
        if (destroyed) return
        rooms.value = id === null ? [...rooms.value, room] : rooms.value.map((item) => item.id === id ? room : item)
        saving.value = false
        void closeEdit(room.id)
    } catch (failure) {
        if (!destroyed) formError.value = errorMessage(failure)
    } finally {
        saving.value = false
    }
}

function confirmDelete(room) {
    pendingDelete.value = room
    formError.value = ''
}

async function cancelDelete() {
    const id = pendingDelete.value.id
    pendingDelete.value = null
    await nextTick()
    document.getElementById(`matura-catalog-delete-${id}`)?.focus()
}

async function deleteRoom() {
    if (!canManage.value || !pendingDelete.value || saving.value) return
    const { id } = pendingDelete.value
    saving.value = true
    formError.value = ''
    try {
        await axios.delete(deleteCatalogRoom.url(id))
        if (destroyed) return
        rooms.value = rooms.value.filter((room) => room.id !== id)
        pendingDelete.value = null
        await nextTick()
        document.getElementById('matura-catalog-add')?.focus()
    } catch (failure) {
        if (!destroyed) formError.value = errorMessage(failure)
    } finally {
        saving.value = false
    }
}

onMounted(loadRooms)
onBeforeUnmount(() => {
    destroyed = true
    request?.abort()
})
</script>

<style scoped>
.matura-room-catalog-scroll { overflow-x: auto; }
.matura-room-catalog {
    --matura-preview-cell: 7px;
    --matura-preview-width: max(52px, calc(var(--matura-preview-columns) * var(--matura-preview-cell) + 2px));
    --matura-preview-height: max(52px, calc(var(--matura-preview-rows) * var(--matura-preview-cell) + 2px));
    width: 100%;
    min-width: calc(var(--matura-preview-width) + 165px);
    border-collapse: collapse;
    text-align: left;
}
.matura-room-catalog th,
.matura-room-catalog td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--v4-line);
    overflow-wrap: anywhere;
}
.matura-room-catalog thead {
    background: var(--v4-teaching-tint);
    color: var(--v4-teaching-ink);
}
.matura-room-catalog tbody th { width: 46%; }
.matura-catalog-capacity-preview { display: inline-grid; grid-template-columns: 3ch auto; align-items: center; gap: 8px; }
.matura-catalog-capacity { font-variant-numeric: tabular-nums; }
.matura-catalog-edit { color: var(--v4-emphasis) !important; }
@media (max-width: 560px) {
    .matura-room-catalog th,
    .matura-room-catalog td { padding-inline: 5px; }
    .matura-room-catalog tbody th { width: auto; }
    .matura-room-catalog--managed { table-layout: fixed; }
    .matura-room-catalog--managed thead th:first-child { width: 29%; }
    .matura-room-catalog--managed thead th:nth-child(2) { width: max(31%, calc(var(--matura-preview-width) + 3ch + 18px)); }
    .matura-room-catalog--managed .v-btn { max-width: 100%; padding-inline: 6px; }
}
</style>

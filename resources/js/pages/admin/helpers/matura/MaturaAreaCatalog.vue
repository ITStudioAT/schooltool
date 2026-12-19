<template>
    <section aria-labelledby="matura-areas-heading">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <h2 id="matura-areas-heading" class="text-h6">Bereiche</h2>
            <v-btn v-if="data?.can_manage" id="matura-area-add" color="primary" variant="flat" height="44" prepend-icon="mdi-plus"
                type="button" @click="editArea()">Bereich anlegen</v-btn>
        </div>
        <p v-if="loading" role="status">Bereiche werden geladen …</p>
        <v-alert v-else-if="error" type="error" variant="tonal" role="alert">
            {{ error }} <v-btn variant="text" type="button" @click="load">Erneut laden</v-btn>
        </v-alert>
        <p v-else-if="!data?.areas.length">Für diese Schule sind noch keine Bereiche gespeichert.</p>
        <ul v-else class="matura-area-list" aria-label="Gespeicherte Bereiche">
            <li v-for="area in data.areas" :key="area.id" class="admin-tile-panel matura-area-card">
                <div class="matura-area-card__details">
                    <h3 class="text-subtitle-1 font-weight-bold">{{ area.name }}</h3>
                    <p class="text-body-2">{{ area.room_ids.map((id) => roomsById.get(id)?.name).filter(Boolean).join(', ') || 'Keine Räume' }}</p>
                    <p class="text-body-2">
                        {{ area.toilet_ids.length }} {{ area.toilet_ids.length === 1 ? 'Toilette' : 'Toiletten' }}
                        <template v-if="area.toilet_ids.length"> · {{ area.toilet_ids.map((id) => toiletsById.get(id)?.name).filter(Boolean).join(', ') }}</template>
                    </p>
                </div>
                <v-btn v-if="data.can_manage" :id="`matura-area-edit-${area.id}`" :aria-label="`${area.name} bearbeiten`" class="ms-auto"
                    variant="text" color="primary" height="44" type="button" @click="editArea(area)">Bearbeiten</v-btn>
            </li>
        </ul>
    </section>

    <v-dialog v-if="draft" :model-value="true" :persistent="saving" max-width="640" aria-labelledby="matura-area-editor-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined" @update:model-value="!$event && closeEditor()">
        <v-card :data-admin-color-scheme="colorScheme" class="admin-tile-panel">
            <form class="matura-area-form" @submit.prevent="saveArea">
                <v-card-title id="matura-area-editor-heading" tag="h2">{{ draft.id === null ? 'Bereich anlegen' : 'Bereich bearbeiten' }}</v-card-title>
                <v-card-text class="matura-area-editor">
                    <v-alert v-if="formError" type="error" variant="tonal" role="alert" class="mb-3">{{ formError }}</v-alert>
                    <v-text-field v-model="draft.name" label="Bereichsname" variant="outlined" density="compact" required maxlength="80"
                        autofocus :disabled="saving" />
                    <fieldset class="matura-area-rooms mb-4">
                        <legend class="text-subtitle-1">Räume</legend>
                        <p v-if="!data.rooms.length">Im Raumkatalog sind noch keine Räume gespeichert.</p>
                        <label v-for="room in data.rooms" :key="room.id" class="d-flex align-center ga-2">
                            <input v-model="draft.roomIds" type="checkbox" :value="room.id" :disabled="saving || Boolean(otherRoomOwner(room.id))">
                            <span>{{ room.name }}<small v-if="otherRoomOwner(room.id)"> · Bereich {{ otherRoomOwner(room.id) }}</small></span>
                        </label>
                    </fieldset>
                    <v-text-field v-model="draft.toiletCount" label="Anzahl der Toiletten" type="number" inputmode="numeric"
                        min="0" :max="data.max_toilets" step="1" variant="outlined" density="compact" :disabled="saving" required />
                    <fieldset v-for="(slot, index) in visibleToilets" :key="index" class="matura-area-toilet mb-3">
                        <legend class="text-subtitle-1">Toilette {{ index + 1 }}</legend>
                        <label :for="`matura-toilet-${index}`" class="text-body-2">Toilette auswählen</label>
                        <select :id="`matura-toilet-${index}`" :value="slot.id" :disabled="saving"
                            @change="selectToilet(index, Number($event.target.value))">
                            <option :value="0">Neue Toilette anlegen</option>
                            <option v-for="toilet in data.toilets" :key="toilet.id" :value="toilet.id"
                                :disabled="toilet.id !== slot.id && selectedToiletIds.has(toilet.id)">{{ toilet.name }}</option>
                        </select>
                        <v-text-field v-model="slot.name" :label="`Bezeichnung für Toilette ${index + 1}`" variant="outlined"
                            density="compact" required maxlength="80" hide-details :disabled="saving" />
                        <p v-if="slot.id" class="text-caption">Die Bezeichnung gilt in allen Bereichen, die diese Toilette verwenden.</p>
                    </fieldset>
                </v-card-text>
                <v-card-actions class="justify-end">
                    <v-btn variant="text" type="button" height="44" :disabled="saving" @click="closeEditor">Abbrechen</v-btn>
                    <v-btn color="primary" variant="flat" type="submit" height="44" :disabled="!canSave" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { index, store, update } from '@/actions/App/Http/Controllers/Admin/MaturaAreaController'
import { useMaturaCatalog } from './useMaturaCatalog'

defineProps({ colorScheme: { type: String, required: true } })

const { data, loading, saving, error, formError, load, save } = useMaturaCatalog({ index, store, update })
const draft = ref(null)
const roomsById = computed(() => new Map(data.value?.rooms.map((room) => [room.id, room])))
const toiletsById = computed(() => new Map(data.value?.toilets.map((toilet) => [toilet.id, toilet])))
const areaByRoomId = computed(() => new Map(data.value?.areas.flatMap((area) => area.room_ids.map((id) => [id, area]))))
const toiletCount = computed(() => {
    const raw = draft.value?.toiletCount
    const count = Number(raw)
    return raw != null && raw !== '' && Number.isInteger(count) && count >= 0 && count <= data.value.max_toilets ? count : null
})
const visibleToilets = computed(() => draft.value?.toilets.slice(0, toiletCount.value ?? 0) ?? [])
const selectedToiletIds = computed(() => new Set(visibleToilets.value.map((slot) => slot.id)))
const canSave = computed(() => Boolean(data.value?.can_manage && !saving.value && draft.value?.name.trim()
    && visibleToilets.value.length === toiletCount.value && visibleToilets.value.every((slot) => slot.name.trim())))

watch(toiletCount, (count) => {
    if (count === null) return
    while (draft.value.toilets.length < count) draft.value.toilets.push({ id: 0, name: '', originalName: '' })
})

function otherRoomOwner(roomId) {
    const owner = areaByRoomId.value.get(roomId)
    return owner && owner.id !== draft.value?.id ? owner.name : null
}

function makeSlot(id) {
    const name = toiletsById.value.get(id)?.name ?? ''
    return { id, name, originalName: name }
}

function selectToilet(position, id) {
    draft.value.toilets[position] = makeSlot(id)
}

function editArea(area = null) {
    const toilets = area?.toilet_ids.map(makeSlot) ?? [makeSlot(0)]
    draft.value = { id: area?.id ?? null, name: area?.name ?? '', roomIds: [...(area?.room_ids ?? [])], toiletCount: toilets.length, toilets }
    formError.value = ''
}

async function closeEditor() {
    if (saving.value || !draft.value) return
    const { id } = draft.value
    draft.value = null
    await nextTick()
    document.getElementById(id === null ? 'matura-area-add' : `matura-area-edit-${id}`)?.focus()
}

async function saveArea() {
    if (!canSave.value) return
    const { id, name, roomIds } = draft.value
    const toilets = visibleToilets.value.map((slot) => {
        const label = slot.name.trim()
        if (!slot.id) return { name: label }
        return label === slot.originalName ? { id: slot.id } : { id: slot.id, name: label }
    })
    if (await save(id, { name: name.trim(), room_ids: roomIds, toilets })) await closeEditor()
}
</script>

<style scoped>
.matura-area-list {
    display: grid;
    gap: 12px;
    padding: 0;
    list-style: none;
}
.matura-area-card {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 16px;
    padding: 12px 16px;
    background: var(--v4-hover);
}
.matura-area-card__details {
    flex: 1 1 11rem;
    min-width: 0;
    overflow-wrap: anywhere;
}
.matura-area-form { display: flex; flex-direction: column; max-height: 85dvh; }
.matura-area-editor { min-height: 0; overflow-y: auto; }
.matura-area-rooms, .matura-area-toilet { min-width: 0; border: 1px solid var(--v4-line); border-radius: 6px; padding: 4px 12px 10px; }
.matura-area-rooms legend, .matura-area-toilet legend { padding-inline: 5px; }
.matura-area-rooms label { min-height: 36px; }
.matura-area-toilet select { width: 100%; min-height: 36px; appearance: auto; margin: 3px 0 8px; padding: 3px 8px; border: 1px solid var(--v4-line); border-radius: 4px; background: var(--v4-card); }
[data-admin-color-scheme='navy'] .matura-area-toilet select { color-scheme: dark; }
</style>

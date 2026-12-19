<template>
    <v-overlay ref="overlay" v-model="open" :open-on-hover="supportsHover && !pinned" :open-on-focus="false" :open-on-click="false"
        :scrim="false" :transition="false" open-delay="180" close-delay="220" location-strategy="connected" location="bottom center"
        scroll-strategy="reposition" :offset="6">
        <template #activator="{ props: activatorProps }">
            <button v-bind="activatorProps" type="button" class="matura-catalog-preview" aria-haspopup="dialog"
                :aria-label="`${statusLabel} · Vorschau öffnen`" :aria-expanded="open" :aria-controls="open ? panelId : undefined"
                :data-status="room.desk_layout_preview.status" :data-color-scheme="colorScheme"
                @click="openFromClick" @focus="openFromFocus" @blur="closeWhenFocusLeaves"
                @keydown.esc.stop.prevent="closePreview(false)">
                <span class="matura-catalog-preview-grid" aria-hidden="true"
                    :style="{ '--columns': room.desk_layout_preview.columns, '--rows': room.desk_layout_preview.rows }">
                    <span v-for="table in room.desk_layout_preview.tables" :key="`${table.row}:${table.column}`"
                        class="matura-catalog-table" :style="{
                            gridColumn: `${table.column + 1} / span ${table.width}`,
                            gridRow: `${table.row + 1} / span ${table.height}`,
                            '--table-columns': table.width, '--table-rows': table.height,
                        }">
                        <span v-for="seat in table.width * table.height" :key="seat" class="matura-catalog-seat"
                            :class="{ 'matura-catalog-seat--usable': table.usable_seats?.includes(seat) }"></span>
                    </span>
                </span>
            </button>
        </template>

        <section :id="panelId" ref="panel" class="admin-tile-panel matura-desk-popover" role="dialog"
            :aria-labelledby="`${panelId}-heading`" :data-admin-color-scheme="colorScheme"
            @focusout="closeWhenFocusLeaves" @keydown.esc.stop.prevent="closePreview(true)">
            <header class="matura-desk-popover-header">
                <div>
                    <h3 :id="`${panelId}-heading`" class="text-subtitle-1">Tischordnung · {{ room.name }}</h3>
                    <p class="text-body-2">{{ statusLabel }}</p>
                </div>
                <button ref="closeButton" type="button" class="matura-desk-popover-close" aria-label="Vorschau schließen"
                    @click="closePreview(true)"><v-icon icon="mdi-close" aria-hidden="true" /></button>
            </header>
            <p v-if="error" role="alert">{{ error }}</p>
            <p v-else-if="!layout" role="status">Tischordnung wird geladen …</p>
            <div v-else class="matura-desk-viewport" tabindex="0" role="region" aria-label="Gespeichertes Tischraster">
                <div class="matura-desk-board" :style="drawing.style">
                    <div v-for="desk in layout.desks" :key="`${desk.row}:${desk.column}`" class="matura-desk-piece"
                        :class="{ 'matura-desk-piece--vertical': desk.orientation === 'vertical' }" :style="deskPieceStyle(desk)">
                        <MaturaDeskSeat v-for="seat in desk.seats" :key="seat"
                            :number="drawing.numberForSeat(desk, seat)" :usable="desk.usable_seats?.includes(seat)" />
                    </div>
                </div>
            </div>
        </section>
    </v-overlay>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import axios from 'axios'
import { catalogDeskLayout } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaDeskSeat from './MaturaDeskSeat.vue'
import { deskDrawing, deskPieceStyle } from './maturaDeskGeometry'
import { errorMessage } from './maturaFormat'

const props = defineProps({ room: { type: Object, required: true }, colorScheme: { type: String, required: true } })
const supportsHover = globalThis.matchMedia?.('(hover: hover)').matches ?? false
const open = ref(false)
const pinned = ref(false)
const overlay = ref(null)
const panel = ref(null)
const closeButton = ref(null)
const layout = ref(null)
const error = ref('')
const panelId = computed(() => `matura-room-preview-${props.room.id}`)
const statusLabel = computed(() => props.room.desk_layout_preview.status === 'complete' ? 'Tischordnung fertig' : 'Tischordnung begonnen')
const drawing = computed(() => layout.value ? deskDrawing(layout.value, props.room.id) : null)
let returningFocus = false

watch(open, async (visible, _previous, onCleanup) => {
    if (!visible) {
        pinned.value = false
        return
    }

    layout.value = null
    error.value = ''
    const request = new AbortController()
    onCleanup(() => request.abort())
    try {
        const { data } = await axios.get(catalogDeskLayout.url(props.room.id), { signal: request.signal, timeout: 12000 })
        if (!request.signal.aborted) layout.value = data.layout
    } catch (failure) {
        if (!request.signal.aborted) error.value = errorMessage(failure)
    }
})

async function openFromClick(event) {
    pinned.value = true
    open.value = true
    if (event.detail === 0) {
        await nextTick()
        closeButton.value?.focus()
    }
}

function openFromFocus(event) {
    if (returningFocus || !event.currentTarget.matches(':focus-visible')) return
    pinned.value = true
    open.value = true
}

function closeWhenFocusLeaves(event) {
    if (!pinned.value || !event.relatedTarget || panel.value?.contains(event.relatedTarget)
        || event.relatedTarget === overlay.value?.activatorEl) return
    closePreview(false)
}

function closePreview(restoreFocus) {
    open.value = false
    if (restoreFocus) {
        returningFocus = true
        overlay.value?.activatorEl?.focus({ preventScroll: true })
        returningFocus = false
    }
}
</script>

<style scoped src="./maturaDeskBoard.css"></style>

<style scoped>
.matura-catalog-preview {
    display: inline-grid;
    flex: none;
    width: var(--matura-preview-width);
    height: var(--matura-preview-height);
    place-items: center start;
    color: #a64b00;
}
.matura-catalog-preview[data-status='complete'] { color: #287044; }
.matura-catalog-preview[data-color-scheme='navy'] { color: #ffb774; }
.matura-catalog-preview[data-color-scheme='navy'][data-status='complete'] { color: #8edcac; }
.matura-catalog-preview-grid {
    display: grid;
    grid-template: repeat(var(--rows), var(--matura-preview-cell)) / repeat(var(--columns), var(--matura-preview-cell));
    border: 1px solid currentColor;
    border-radius: 2px;
}
.matura-catalog-table {
    position: relative;
    display: grid;
    width: 100%;
    height: 100%;
    grid-template: repeat(var(--table-rows), minmax(0, 1fr)) / repeat(var(--table-columns), minmax(0, 1fr));
    place-items: center;
}
.matura-catalog-table::before {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: 1px;
    box-shadow: inset 0 0 0 1px color-mix(in srgb, currentColor 35%, transparent);
}
.matura-catalog-seat { box-sizing: border-box; width: 3px; height: 3px; border: 1px solid currentColor; opacity: 0.6; }
.matura-catalog-seat--usable { border: 0; border-radius: 50%; background: currentColor; opacity: 1; }
.matura-desk-popover {
    width: max-content;
    max-width: min(680px, calc(100vw - 32px));
    padding: 10px 12px 12px;
}
.matura-desk-popover-header { display: flex; align-items: start; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
.matura-desk-popover-header h3 { overflow-wrap: anywhere; }
.matura-desk-popover-close { display: grid; flex: none; place-items: center; width: 44px; height: 44px; border-radius: 6px; }
.matura-catalog-preview:focus-visible, .matura-desk-popover-close:focus-visible, .matura-desk-viewport:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
</style>

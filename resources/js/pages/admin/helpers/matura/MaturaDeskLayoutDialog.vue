<template>
    <v-dialog :model-value="true" :persistent="saving || changed || Boolean(drag)" max-width="940"
        aria-labelledby="matura-desk-layout-heading" :theme="colorScheme === 'navy' ? 'dark' : undefined"
        @update:model-value="!$event && emit('close')">
        <v-card :data-admin-color-scheme="colorScheme" class="admin-tile-panel" @keydown.esc.capture="finishMode">
            <v-card-title id="matura-desk-layout-heading" tag="h2" class="text-wrap">Tischordnung · {{ room.name }}</v-card-title>
            <v-card-text class="matura-desk-content">
                <v-alert v-if="error" type="error" variant="tonal" role="alert" class="mb-3">
                    {{ error }}
                    <v-btn v-if="!layout" type="button" variant="text" @click="load">Erneut laden</v-btn>
                </v-alert>
                <p v-if="loading" role="status">Tischordnung wird geladen …</p>
                <template v-if="layout">
                    <p id="matura-desk-grid-help" class="mb-3">
                        <template v-if="selectingSeats">Klicke auf die Sitzplätze, die für die Matura genutzt werden können.</template>
                        <template v-else-if="removingDesks">Klicke auf die Tische, die du entfernen möchtest.</template>
                        <template v-else>
                            Wähle einen Tischtyp und klicke auf freie Felder. Du kannst Tische auch ziehen oder mit den Pfeiltasten und Enter setzen.
                        </template>
                        Erneutes Anklicken des Schalters oder Esc beendet den Modus.
                    </p>
                    <div class="matura-desk-toolbar mb-3">
                        <div class="matura-desk-toolbar-group" role="group" aria-label="Werkzeuge für die Tischordnung">
                            <v-btn v-for="seats in [1, 2]" :key="seats" type="button" variant="outlined" height="44"
                                class="text-none matura-desk-tool" :disabled="saving"
                                :aria-pressed="pick?.index === null && pick.seats === seats"
                                @pointerdown="startDrag($event, paletteDesk(seats))" @click="togglePlacement(seats)">
                                {{ seatLabel(seats) }}
                            </v-btn>
                            <v-btn type="button" :variant="selectingSeats ? 'tonal' : 'outlined'" height="44" class="text-none"
                                :aria-pressed="selectingSeats" :disabled="saving || Boolean(drag)" @click="toggleMode('seats')">
                                Belegbare Sitzplätze
                            </v-btn>
                            <v-btn type="button" :variant="removingDesks ? 'tonal' : 'outlined'" height="44"
                                class="text-none" color="error" :aria-pressed="removingDesks" :disabled="saving || Boolean(drag)"
                                @click="toggleMode('remove')">Tische entfernen</v-btn>
                        </div>
                        <div class="matura-desk-toolbar-group" role="group" aria-label="Rastergröße">
                            <label>Spalten <input type="number" step="1" :min="minimum" :max="maximum"
                                :value="layout.columns" :disabled="saving" @change="resizeGrid('columns', $event)"></label>
                            <label>Zeilen <input type="number" step="1" :min="minimum" :max="maximum"
                                :value="layout.rows" :disabled="saving" @change="resizeGrid('rows', $event)"></label>
                        </div>
                    </div>
                    <div class="matura-desk-toolbar mb-2">
                        <span class="text-body-2">
                            {{ seatCount }} {{ seatCount === 1 ? 'Sitzplatz' : 'Sitzplätze' }} ·
                            {{ layout.desks.length }} {{ layout.desks.length === 1 ? 'Tisch' : 'Tische' }}
                            <span class="ms-2"
                                :class="capacityShortfall && (colorScheme === 'navy' ? 'text-red-lighten-3' : 'text-red-darken-3')">
                                <template v-if="capacity !== null">{{ usableSeatCount }} / {{ capacity }} belegbar</template>
                                <template v-else>{{ usableSeatCount }} belegbar · keine Maximalbelegung festgelegt</template>
                            </span>
                        </span>
                        <div class="matura-desk-toolbar-group" role="group" aria-label="Ausgewählten Tisch bearbeiten">
                            <v-btn type="button" variant="text" height="44" class="text-none"
                                :disabled="saving || pick?.seats !== 2" @click="rotateDesk">Drehen</v-btn>
                        </div>
                    </div>
                    <div ref="viewport" class="matura-desk-viewport">
                        <div ref="board" class="matura-desk-board" role="group" aria-label="Tischraster"
                            aria-describedby="matura-desk-grid-help" :tabindex="selectingSeats ? -1 : 0"
                            :style="{ '--columns': layout.columns, '--rows': layout.rows }"
                            @pointermove="moveCursor" @click.self="placeAtClick" @keydown.self="gridKey">
                            <component v-for="(desk, index) in layout.desks" :key="`${desk.row}:${desk.column}`" :is="selectingSeats ? 'div' : 'button'"
                                :type="selectingSeats ? undefined : 'button'"
                                class="matura-desk-piece"
                                :class="{ 'matura-desk-piece--vertical': desk.orientation === 'vertical', 'matura-desk-piece--seat-mode': selectingSeats, 'matura-desk-piece--remove-mode': removingDesks }"
                                :style="pieceStyle(desk)" :aria-pressed="mode ? undefined : pick?.index === index"
                                :aria-label="selectingSeats ? undefined : `${describeDesk(desk)}${removingDesks ? ' entfernen' : ''}`"
                                :disabled="!selectingSeats && saving" @pointerdown.stop="!mode && !placingDesks && startDrag($event, { ...desk, index })"
                                @click.stop="activateDesk(desk, index)">
                                <component v-for="seat in desk.seats" :key="seat" :is="selectingSeats ? 'button' : 'span'"
                                    :type="selectingSeats ? 'button' : undefined" class="matura-desk-seat"
                                    :class="{ 'matura-desk-seat--usable': desk.usable_seats?.includes(seat) }"
                                    :aria-label="selectingSeats ? describeSeat(desk, seat) : undefined"
                                    :aria-hidden="selectingSeats ? undefined : 'true'"
                                    :aria-pressed="selectingSeats ? (desk.usable_seats?.includes(seat) ?? false) : undefined"
                                    :disabled="selectingSeats && saving" @click="selectingSeats && toggleSeat(desk, seat)">
                                    <v-icon v-if="desk.usable_seats?.includes(seat)" icon="mdi-check" size="16" aria-hidden="true" />
                                </component>
                            </component>
                            <span v-if="preview" class="matura-desk-preview" :class="{ 'matura-desk-preview--blocked': !preview.valid }"
                                :style="pieceStyle(preview)" aria-hidden="true"></span>
                        </div>
                    </div>
                    <p class="matura-desk-status mt-2 text-body-2" role="status">{{ message }}</p>
                </template>
            </v-card-text>
            <v-card-actions class="justify-end flex-wrap">
                <v-btn type="button" variant="text" height="44" :disabled="saving" @click="emit('close')">
                    {{ changed ? 'Abbrechen' : 'Schließen' }}
                </v-btn>
                <v-btn type="button" color="primary" variant="flat" height="44" :disabled="saving || !changed"
                    :loading="saving" @click="save">Tischordnung speichern</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { catalogDeskLayout, updateCatalogDeskLayout } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { errorMessage } from './maturaFormat'

const props = defineProps({ room: { type: Object, required: true }, colorScheme: { type: String, required: true } })
const emit = defineEmits(['close'])
const layout = ref(null)
const minimum = ref(null)
const maximum = ref(null)
const capacity = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const message = ref('')
const board = ref(null)
const viewport = ref(null)
const pick = ref(null)
const drag = ref(null)
const mode = ref(null)
const placingDesks = computed(() => pick.value?.index === null)
const selectingSeats = computed(() => mode.value === 'seats')
const removingDesks = computed(() => mode.value === 'remove')
const cursor = ref({ column: 0, row: 0 })
const saved = ref('')
const changed = computed(() => Boolean(layout.value && snapshot(layout.value) !== saved.value))
const seatCount = computed(() => layout.value?.desks.reduce((count, desk) => count + desk.seats, 0) ?? 0)
const usableSeatCount = computed(() => layout.value?.desks.reduce((count, desk) => count + (desk.usable_seats?.length ?? 0), 0) ?? 0)
const capacityShortfall = computed(() => capacity.value !== null && usableSeatCount.value < capacity.value)
const preview = computed(() => {
    const source = drag.value?.moved ? drag.value.source : pick.value
    const position = drag.value?.moved ? drag.value.position : cursor.value
    if (!source || !position) return null
    const desk = { ...position, seats: source.seats, orientation: source.orientation }
    return { ...desk, valid: canPlace(desk, source.index) }
})
let revision
let request
let destroyed = false
let suppressClick = false
let captureTarget

function snapshot(value) {
    const desks = value.desks.map(({ column, row, seats, orientation, usable_seats }) => [column, row, seats, orientation, usable_seats ?? []])
    return JSON.stringify([value.columns, value.rows, desks])
}

function seatLabel(seats) {
    return seats === 1 ? 'Einertisch' : 'Zweiertisch'
}

function describeDesk(desk) {
    return `${seatLabel(desk.seats)}, Zeile ${desk.row + 1}, Spalte ${desk.column + 1}`
}

function describeSeat(desk, seat) {
    const horizontal = desk.orientation === 'horizontal'
    const row = desk.row + (horizontal ? 1 : seat)
    const column = desk.column + (horizontal ? seat : 1)
    return `Sitzplatz ${seat}, Zeile ${row}, Spalte ${column}`
}

function toggleMode(nextMode) {
    mode.value = mode.value === nextMode ? null : nextMode
    pick.value = null
    message.value = ''
}

function toggleSeat(desk, seat) {
    const usable = desk.usable_seats ?? []
    const wasUsable = usable.includes(seat)
    if (!wasUsable && capacity.value !== null && usableSeatCount.value >= capacity.value) {
        message.value = `Die maximale Belegung von ${capacity.value} ist erreicht.`
        return
    }
    const next = wasUsable ? usable.filter((number) => number !== seat) : [...usable, seat].sort((a, b) => a - b)
    if (next.length) desk.usable_seats = next
    else delete desk.usable_seats
    message.value = `${describeSeat(desk, seat)}: ${wasUsable ? 'nicht vorgesehen' : 'belegbar'}.`
}

function newDesk(seats) {
    return { index: null, seats, orientation: 'horizontal' }
}

function paletteDesk(seats) {
    return pick.value?.index === null && pick.value.seats === seats ? pick.value : newDesk(seats)
}

function size(desk) {
    return desk.orientation === 'vertical' ? { width: 1, height: desk.seats } : { width: desk.seats, height: 1 }
}

function fits(desk, grid) {
    const { width, height } = size(desk)
    return desk.column >= 0 && desk.row >= 0 && desk.column + width <= grid.columns && desk.row + height <= grid.rows
}

function canPlace(desk, ignoreIndex) {
    if (!fits(desk, layout.value)) return false
    const { width, height } = size(desk)
    return layout.value.desks.every((other, index) => {
        if (index === ignoreIndex) return true
        const otherSize = size(other)
        return desk.column + width <= other.column || desk.row + height <= other.row
            || other.column + otherSize.width <= desk.column || other.row + otherSize.height <= desk.row
    })
}

function pieceStyle(desk) {
    const { width, height } = size(desk)
    return {
        left: `calc(var(--cell) * ${desk.column} + 3px)`,
        top: `calc(var(--cell) * ${desk.row} + 3px)`,
        width: `calc(var(--cell) * ${width} - 6px)`,
        height: `calc(var(--cell) * ${height} - 6px)`,
    }
}

function positionAt(event) {
    const rect = board.value?.getBoundingClientRect()
    const visible = viewport.value?.getBoundingClientRect()
    const { clientX, clientY } = event
    if (!rect || !visible || clientX < Math.max(rect.left, visible.left) || clientX >= Math.min(rect.right, visible.right)
        || clientY < Math.max(rect.top, visible.top) || clientY >= Math.min(rect.bottom, visible.bottom)) return null
    return {
        column: Math.floor((clientX - rect.left) * layout.value.columns / rect.width),
        row: Math.floor((clientY - rect.top) * layout.value.rows / rect.height),
    }
}

function togglePlacement(seats) {
    if (suppressClick || saving.value) return
    if (pick.value?.index === null && pick.value.seats === seats) {
        finishMode()
        return
    }
    mode.value = null
    pick.value = newDesk(seats)
    message.value = `${seatLabel(seats)} ausgewählt. Wähle ein freies Rasterfeld.`
    board.value?.focus({ preventScroll: true })
}

function activateDesk(desk, index) {
    if (suppressClick || saving.value || selectingSeats.value) return
    if (removingDesks.value) {
        void removeDesk(index)
        return
    }
    if (placingDesks.value) {
        message.value = 'An dieser Stelle steht bereits ein Tisch.'
        return
    }
    pick.value = { ...desk, index }
    cursor.value = { column: desk.column, row: desk.row }
    message.value = `${seatLabel(desk.seats)} ausgewählt. Wähle ein freies Rasterfeld.`
    board.value?.focus({ preventScroll: true })
}

function place(source, position) {
    const desk = { ...position, seats: source.seats, orientation: source.orientation }
    if (source.usable_seats?.length) desk.usable_seats = source.usable_seats
    if (!canPlace(desk, source.index)) {
        message.value = 'An dieser Stelle passt der Tisch nicht ins Raster.'
        return
    }
    if (source.index === null) {
        layout.value.desks.push(desk)
    } else {
        layout.value.desks.splice(source.index, 1, desk)
    }
    mode.value = null
    pick.value = source.index === null ? source : null
    cursor.value = position
    const positionLabel = `${seatLabel(desk.seats)} in Zeile ${desk.row + 1}, Spalte ${desk.column + 1} platziert.`
    message.value = source.index === null ? `${positionLabel} Wähle das nächste freie Feld.` : positionLabel
}

function finishMode(event) {
    if (!mode.value && !pick.value) return
    event?.stopPropagation()
    mode.value = null
    pick.value = null
    message.value = ''
}

function moveCursor(event) {
    if (drag.value || !pick.value) return
    const position = positionAt(event)
    if (position) cursor.value = position
}

function placeAtClick(event) {
    if (!pick.value || suppressClick || saving.value) return
    const position = positionAt(event)
    if (position) place(pick.value, position)
}

function startDrag(event, source) {
    if (event.button !== 0 || !event.isPrimary || saving.value || drag.value) return
    const grabbedCell = source.index === null ? null : positionAt(event)
    drag.value = {
        source, pointerId: event.pointerId, x: event.clientX, y: event.clientY,
        columnOffset: grabbedCell ? grabbedCell.column - source.column : 0,
        rowOffset: grabbedCell ? grabbedCell.row - source.row : 0,
        moved: false, position: null,
    }
    captureTarget = event.currentTarget
    captureTarget.setPointerCapture?.(event.pointerId)
    captureTarget.addEventListener('lostpointercapture', cancelDrag)
    window.addEventListener('pointermove', dragOver)
    window.addEventListener('pointerup', releaseDrag)
    window.addEventListener('pointercancel', cancelDrag)
    window.addEventListener('blur', cancelDrag)
    window.addEventListener('keydown', cancelDragWithEscape, true)
}

function dragOver(event) {
    const active = drag.value
    if (!active || active.pointerId !== event.pointerId) return
    if (!active.moved && Math.hypot(event.clientX - active.x, event.clientY - active.y) < 5) return
    active.moved = true
    const position = positionAt(event)
    active.position = position ? { column: position.column - active.columnOffset, row: position.row - active.rowOffset } : null
}

function releaseDrag(event) {
    const active = drag.value
    if (!active || active.pointerId !== event.pointerId) return
    if (active.moved) dragOver(event)
    cancelDrag()
    if (!active.moved) return
    suppressClick = true
    window.setTimeout(() => { suppressClick = false }, 0)
    if (active.position) place(active.source, active.position)
}

function cancelDrag() {
    const pointerId = drag.value?.pointerId
    drag.value = null
    captureTarget?.removeEventListener('lostpointercapture', cancelDrag)
    if (pointerId !== undefined && captureTarget?.hasPointerCapture?.(pointerId)) captureTarget.releasePointerCapture(pointerId)
    captureTarget = null
    window.removeEventListener('pointermove', dragOver)
    window.removeEventListener('pointerup', releaseDrag)
    window.removeEventListener('pointercancel', cancelDrag)
    window.removeEventListener('blur', cancelDrag)
    window.removeEventListener('keydown', cancelDragWithEscape, true)
}

function cancelDragWithEscape(event) {
    if (event.key !== 'Escape') return
    event.preventDefault()
    event.stopPropagation()
    cancelDrag()
}

function gridKey(event) {
    if (saving.value || !pick.value) return
    const steps = { ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] }
    if (Object.hasOwn(steps, event.key)) {
        event.preventDefault()
        const [column, row] = steps[event.key]
        cursor.value = {
            column: Math.max(0, Math.min(layout.value.columns - 1, cursor.value.column + column)),
            row: Math.max(0, Math.min(layout.value.rows - 1, cursor.value.row + row)),
        }
        message.value = `Zeile ${cursor.value.row + 1}, Spalte ${cursor.value.column + 1}.`
    } else if (['Enter', ' '].includes(event.key)) {
        event.preventDefault()
        place(pick.value, cursor.value)
    } else if (event.key === 'Delete') {
        event.preventDefault()
        removeDesk()
    }
}

function rotateDesk() {
    if (pick.value?.seats !== 2) return
    const rotated = { ...pick.value, orientation: pick.value.orientation === 'horizontal' ? 'vertical' : 'horizontal' }
    if (rotated.index !== null) {
        if (!canPlace(rotated, rotated.index)) {
            message.value = 'Zum Drehen ist an dieser Stelle zu wenig Platz.'
            return
        }
        layout.value.desks[rotated.index].orientation = rotated.orientation
    }
    pick.value = rotated
    message.value = rotated.orientation === 'horizontal' ? 'Zweiertisch waagrecht.' : 'Zweiertisch senkrecht.'
}

async function removeDesk(index = pick.value?.index) {
    if (index == null) return
    layout.value.desks.splice(index, 1)
    pick.value = null
    message.value = 'Tisch entfernt.'
    await nextTick()
    const nextDesk = removingDesks.value ? board.value?.querySelectorAll('.matura-desk-piece')[index] : null
    const focusTarget = nextDesk ?? board.value
    focusTarget?.focus({ preventScroll: true })
}

function resizeGrid(dimension, event) {
    const value = Number(event.target.value)
    const next = { ...layout.value, [dimension]: value }
    if (!Number.isInteger(value) || value < minimum.value || value > maximum.value) {
        event.target.value = layout.value[dimension]
        message.value = `Erlaubt sind ${minimum.value} bis ${maximum.value} Felder.`
    } else if (next.desks.some((desk) => !fits(desk, next))) {
        event.target.value = layout.value[dimension]
        message.value = 'Verschiebe zuerst die Tische, die außerhalb des kleineren Rasters liegen würden.'
    } else {
        layout.value = next
        cursor.value = {
            column: Math.min(cursor.value.column, next.columns - 1),
            row: Math.min(cursor.value.row, next.rows - 1),
        }
        message.value = `${next.columns} Spalten, ${next.rows} Zeilen.`
    }
}

function applySaved(data) {
    layout.value = data.layout
    capacity.value = data.capacity ?? null
    revision = data.revision
    minimum.value = data.min_dimension
    maximum.value = data.max_dimension
    saved.value = snapshot(layout.value)
}

async function load() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    request = new AbortController()
    try {
        const { data } = await axios.get(catalogDeskLayout.url(props.room.id), { signal: request.signal, timeout: 12000 })
        if (!destroyed) applySaved(data)
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        loading.value = false
    }
}

async function save() {
    if (!changed.value || saving.value || drag.value) return
    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.put(updateCatalogDeskLayout.url(props.room.id), { revision, layout: layout.value })
        if (destroyed) return
        applySaved(data)
        if (pick.value?.index != null) pick.value = null
        message.value = 'Tischordnung gespeichert.'
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        saving.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => {
    destroyed = true
    request?.abort()
    cancelDrag()
})
</script>

<style scoped>
.matura-desk-content { max-height: 72vh; overflow-y: auto; }
.matura-desk-toolbar, .matura-desk-toolbar-group { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
.matura-desk-toolbar { justify-content: space-between; }
.matura-desk-toolbar-group label { display: flex; align-items: center; gap: 6px; }
.matura-desk-toolbar-group input { width: 4rem; min-height: 36px; border: 1px solid var(--v4-line); border-radius: 6px; padding: 4px; }
.matura-desk-tool, .matura-desk-piece { touch-action: none; user-select: none; cursor: grab; }
.matura-desk-tool[aria-pressed='true'] { background: var(--v4-teaching-tint); color: var(--v4-teaching-ink); }
.matura-desk-viewport { max-width: 100%; max-height: 50vh; overflow: auto; padding: 3px; }
.matura-desk-board {
    --cell: clamp(26px, 7vw, 44px);
    position: relative;
    overflow: hidden;
    width: calc(var(--cell) * var(--columns));
    height: calc(var(--cell) * var(--rows));
    outline: 1px solid var(--v4-line);
    background:
        repeating-linear-gradient(to right, transparent 0 calc(var(--cell) - 1px), var(--v4-line) calc(var(--cell) - 1px) var(--cell)),
        repeating-linear-gradient(to bottom, transparent 0 calc(var(--cell) - 1px), var(--v4-line) calc(var(--cell) - 1px) var(--cell)),
        var(--v4-canvas);
}
.matura-desk-board:focus-visible, .matura-desk-piece:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: 1px; }
.matura-desk-piece, .matura-desk-preview {
    position: absolute;
    display: flex;
    gap: 2px;
    padding: 3px;
    border: 1px solid var(--v4-teaching-ink);
    border-radius: 5px;
    background: var(--v4-teaching-tint);
}
.matura-desk-piece--vertical { flex-direction: column; }
.matura-desk-piece[aria-pressed='true'] { border: 2px solid var(--v4-emphasis); }
.matura-desk-seat { flex: 1; display: grid; place-items: center; border-radius: 3px; background: var(--v4-teaching-ink); opacity: 0.19; }
.matura-desk-seat--usable { color: var(--v4-card); opacity: 1; }
.matura-desk-piece--seat-mode { cursor: default; touch-action: auto; }
.matura-desk-piece--remove-mode { cursor: pointer; touch-action: auto; }
.matura-desk-piece--remove-mode:hover { border-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.18); }
.matura-desk-piece--seat-mode .matura-desk-seat { cursor: pointer; }
.matura-desk-piece--seat-mode .matura-desk-seat:hover { opacity: 0.55; }
.matura-desk-piece--seat-mode .matura-desk-seat--usable:hover { opacity: 0.85; }
.matura-desk-seat:focus-visible { opacity: 1; outline: 2px solid var(--v4-emphasis); outline-offset: 1px; }
.matura-desk-preview { pointer-events: none; border: 2px dashed var(--v4-emphasis); opacity: 0.72; }
.matura-desk-preview--blocked { border-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.25); }
.matura-desk-status { min-height: 1.5em; }
</style>

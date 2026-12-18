<template>
    <v-dialog :model-value="true" :persistent="saving || changed || Boolean(drag) || Boolean(resizeDrag)" max-width="940"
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
                    <p id="matura-desk-resize-help" class="mb-1 text-body-2">Raster an den Griffen ziehen oder mit den Pfeiltasten ändern.</p>
                    <div ref="viewport" class="matura-desk-viewport">
                        <div class="matura-desk-frame" :style="drawing.style">
                            <div id="matura-desk-board" ref="board" class="matura-desk-board" role="group" aria-label="Tischraster"
                                aria-describedby="matura-desk-grid-help" :tabindex="selectingSeats ? -1 : 0"
                                :inert="Boolean(resizeDrag)"
                                @pointermove="moveCursor" @click.self="placeAtClick" @keydown.self="gridKey">
                                <component v-for="(desk, index) in displayedLayout.desks" :key="`${desk.row}:${desk.column}`" :is="selectingSeats ? 'div' : 'button'"
                                    :type="selectingSeats ? undefined : 'button'"
                                    class="matura-desk-piece"
                                    :class="{ 'matura-desk-piece--vertical': desk.orientation === 'vertical', 'matura-desk-piece--seat-mode': selectingSeats, 'matura-desk-piece--remove-mode': removingDesks }"
                                    :style="pieceStyle(desk)" :aria-pressed="mode ? undefined : pick?.index === index"
                                    :aria-label="selectingSeats ? undefined : `${describeDesk(desk)}${removingDesks ? ' entfernen' : ''}`"
                                    :disabled="!selectingSeats && saving" @pointerdown.stop="!mode && !placingDesks && startDrag($event, { ...desk, index })"
                                    @click.stop="activateDesk(desk, index)">
                                    <MaturaDeskSeat v-for="seat in desk.seats" :key="seat" :selectable="selectingSeats"
                                        :number="drawing.numberForSeat(desk, seat)" :usable="desk.usable_seats?.includes(seat)"
                                        :aria-label="selectingSeats ? describeSeat(desk, seat) : undefined"
                                        :aria-hidden="selectingSeats ? undefined : 'true'"
                                        :disabled="selectingSeats && saving" @click="selectingSeats && toggleSeat(desk, seat)" />
                                </component>
                                <span v-if="preview && !resizeDrag" class="matura-desk-preview" :class="{ 'matura-desk-preview--blocked': !preview.valid }"
                                    :style="pieceStyle(preview)" aria-hidden="true"></span>
                            </div>
                            <button v-for="(label, edge) in resizeLabels" :key="edge" type="button" role="separator"
                                class="matura-desk-grip" :class="`matura-desk-grip--${edge}`" :aria-label="label"
                                aria-controls="matura-desk-board" aria-describedby="matura-desk-resize-help"
                                :aria-orientation="edge === 'right' ? 'vertical' : 'horizontal'"
                                :aria-valuemin="resizeMinimum(edge, displayedLayout)" :aria-valuemax="maximum"
                                :aria-valuenow="displayedLayout[resizeDimension(edge)]" :disabled="saving || Boolean(drag)"
                                @pointerdown.stop="startResize(edge, $event)" @pointermove="moveResize"
                                @pointerup="endResize" @pointercancel="cancelResizePointer" @lostpointercapture="cancelResizePointer"
                                @keydown="resizeKey(edge, $event)"></button>
                        </div>
                    </div>
                    <p class="matura-desk-status mt-2 text-body-2" role="status">{{ message }}</p>
                </template>
            </v-card-text>
            <v-card-actions class="justify-end flex-wrap">
                <v-btn type="button" variant="text" height="44" :disabled="saving" @click="emit('close')">
                    {{ changed ? 'Abbrechen' : 'Schließen' }}
                </v-btn>
                <v-btn type="button" color="primary" variant="flat" height="44" :disabled="saving || !changed || Boolean(resizeDrag)"
                    :loading="saving" @click="save">Tischordnung speichern</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { catalogDeskLayout, updateCatalogDeskLayout } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaDeskSeat from './MaturaDeskSeat.vue'
import { deskDrawing, deskPieceStyle as pieceStyle, deskSeatPosition, deskSize as size } from './maturaDeskGeometry'
import { errorMessage } from './maturaFormat'

const props = defineProps({ room: { type: Object, required: true }, colorScheme: { type: String, required: true } })
const emit = defineEmits(['close', 'saved'])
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
const resizeDrag = ref(null)
const resizeLabels = { top: 'Zeilen am oberen Rand', right: 'Spalten am rechten Rand', bottom: 'Zeilen am unteren Rand' }
const displayedLayout = computed(() => resizeDrag.value?.next ?? layout.value)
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
const drawing = computed(() => displayedLayout.value ? deskDrawing(displayedLayout.value, props.room.id) : null)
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
    const { row, column } = deskSeatPosition(desk, seat)
    return `Sitzplatz ${seat}, Zeile ${row + 1}, Spalte ${column + 1}`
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
    if (resizeDrag.value) {
        event?.stopPropagation()
        cancelResize()
        return
    }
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
    if (event.button !== 0 || !event.isPrimary || saving.value || drag.value || resizeDrag.value) return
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

function resizeDimension(edge) {
    return edge === 'right' ? 'columns' : 'rows'
}

function resizeMinimum(edge, grid) {
    if (edge === 'top') return Math.max(minimum.value, ...grid.desks.map((desk) => grid.rows - desk.row))
    return Math.max(minimum.value, ...grid.desks.map((desk) => edge === 'right'
        ? desk.column + size(desk).width
        : desk.row + size(desk).height))
}

function resizedGrid(edge, grid, length) {
    const dimension = resizeDimension(edge)
    const value = Math.max(resizeMinimum(edge, grid), Math.min(maximum.value, length))
    if (value === grid[dimension]) return grid

    const next = { ...grid, [dimension]: value }
    if (edge === 'top') {
        next.desks = grid.desks.map((desk) => ({ ...desk, row: desk.row + value - grid.rows }))
    }
    return next
}

function applyResize(edge, grid) {
    if (grid === layout.value) return

    const rowOffset = edge === 'top' ? grid.rows - layout.value.rows : 0
    layout.value = grid
    cursor.value = {
        column: Math.min(cursor.value.column, grid.columns - 1),
        row: Math.max(0, Math.min(cursor.value.row + rowOffset, grid.rows - 1)),
    }
    message.value = `${grid.columns} Spalten, ${grid.rows} Zeilen.`
}

function startResize(edge, event) {
    if (event.button !== 0 || !event.isPrimary || saving.value || drag.value || resizeDrag.value) return

    const dimension = resizeDimension(edge)
    const { width, height } = board.value.getBoundingClientRect()
    const horizontal = edge === 'right'
    resizeDrag.value = {
        edge, pointerId: event.pointerId, target: event.currentTarget, initial: layout.value, next: layout.value,
        origin: horizontal ? event.clientX : event.clientY,
        cellSize: (horizontal ? width : height) / layout.value[dimension],
    }
    event.currentTarget.setPointerCapture?.(event.pointerId)
}

function moveResize(event) {
    const active = resizeDrag.value
    if (!active || active.pointerId !== event.pointerId) return

    const coordinate = active.edge === 'right' ? event.clientX : event.clientY
    const delta = Math.round((coordinate - active.origin) / active.cellSize * (active.edge === 'top' ? -1 : 1))
    active.next = resizedGrid(active.edge, active.initial, active.initial[resizeDimension(active.edge)] + delta)
}

function endResize(event) {
    const active = resizeDrag.value
    if (!active || active.pointerId !== event.pointerId) return

    moveResize(event)
    applyResize(active.edge, active.next)
    cancelResize()
}

function cancelResizePointer(event) {
    if (resizeDrag.value?.pointerId === event.pointerId) cancelResize()
}

function cancelResize() {
    const active = resizeDrag.value
    resizeDrag.value = null
    if (active?.target.hasPointerCapture?.(active.pointerId)) active.target.releasePointerCapture(active.pointerId)
}

function resizeKey(edge, event) {
    if (saving.value || drag.value || resizeDrag.value) return

    const increaseKey = { right: 'ArrowRight', top: 'ArrowUp', bottom: 'ArrowDown' }[edge]
    const decreaseKey = { right: 'ArrowLeft', top: 'ArrowDown', bottom: 'ArrowUp' }[edge]
    const current = layout.value[resizeDimension(edge)]
    const lengths = { [increaseKey]: current + 1, [decreaseKey]: current - 1, Home: minimum.value, End: maximum.value }
    if (!Object.hasOwn(lengths, event.key)) return

    event.preventDefault()
    applyResize(edge, resizedGrid(edge, layout.value, lengths[event.key]))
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
    if (!changed.value || saving.value || drag.value || resizeDrag.value) return
    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.put(updateCatalogDeskLayout.url(props.room.id), { revision, layout: layout.value })
        if (destroyed) return
        applySaved(data)
        if (pick.value?.index != null) pick.value = null
        message.value = 'Tischordnung gespeichert.'
        emit('saved', { id: props.room.id, capacity: data.capacity, desk_layout_preview: data.desk_layout_preview })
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
    cancelResize()
})
</script>

<style scoped src="./maturaDeskBoard.css"></style>

<style scoped>
.matura-desk-content { max-height: 72vh; overflow-y: auto; }
.matura-desk-toolbar, .matura-desk-toolbar-group { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
.matura-desk-toolbar { justify-content: space-between; }
.matura-desk-tool, .matura-desk-piece { touch-action: none; user-select: none; cursor: grab; }
.matura-desk-tool[aria-pressed='true'] { background: var(--v4-teaching-tint); color: var(--v4-teaching-ink); }
.matura-desk-frame {
    display: grid;
    grid-template: 24px auto 24px / auto 24px;
    width: max-content;
}
.matura-desk-board { grid-area: 2 / 1; }
.matura-desk-grip {
    display: grid;
    place-items: center;
    color: var(--v4-muted);
    cursor: ns-resize;
    touch-action: none;
    user-select: none;
}
.matura-desk-grip::before {
    content: '';
    inline-size: 32px;
    block-size: 5px;
    border-block: 1px solid currentColor;
}
.matura-desk-grip--top { grid-area: 1 / 1; }
.matura-desk-grip--bottom { grid-area: 3 / 1; }
.matura-desk-grip--right { grid-area: 2 / 2; cursor: ew-resize; }
.matura-desk-grip--right::before { transform: rotate(90deg); }
.matura-desk-grip:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: -2px; }
.matura-desk-grip:disabled { opacity: 0.45; cursor: default; }
.matura-desk-board:focus-visible, .matura-desk-piece:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: 1px; }
.matura-desk-piece[aria-pressed='true'] { border: 2px solid var(--v4-emphasis); }
.matura-desk-piece--seat-mode { cursor: default; touch-action: auto; }
.matura-desk-piece--remove-mode { cursor: pointer; touch-action: auto; }
.matura-desk-piece--remove-mode:hover { border-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.18); }
.matura-desk-piece--seat-mode .matura-desk-seat { cursor: pointer; }
.matura-desk-piece--seat-mode .matura-desk-seat:hover { box-shadow: inset 0 0 0 2px currentColor; }
.matura-desk-seat:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: 1px; }
.matura-desk-preview { pointer-events: none; border: 2px dashed var(--v4-emphasis); opacity: 0.72; }
.matura-desk-preview--blocked { border-color: rgb(var(--v-theme-error)); background: rgba(var(--v-theme-error), 0.25); }
.matura-desk-status { min-height: 1.5em; }
</style>

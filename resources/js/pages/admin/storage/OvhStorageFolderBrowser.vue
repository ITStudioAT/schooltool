<template>
    <div class="ovh-explorer__layout">
        <nav aria-label="Ordner" class="ovh-explorer__sidebar" :class="{ 'ovh-explorer__sidebar--inserting': insertingBefore !== null }">
            <strong class="px-2">Ordner</strong>
            <button type="button" class="ovh-explorer__folder" :disabled="disabled" :aria-current="selected === '' ? 'true' : undefined"
                :class="{ 'ovh-explorer__drop-target': droppingOn === '' }" @click="selectFolder('')"
                @dragover="hoverTarget($event, '')" @dragleave="leaveTarget" @drop="dropOnFolder($event, '')">
                <v-icon icon="mdi-database-outline" size="small" aria-hidden="true" />
                Hauptordner
            </button>
            <ul class="pa-0">
                <li v-for="{ path, depth } in visibleFolders" :key="path" class="ovh-explorer__tree-row"
                    :style="{ '--ovh-tree-indent': Math.min(depth, 12) * 0.75 + 'rem' }"
                    :class="{ 'ovh-explorer__tree-row--inserting': insertingBefore === path }"
                    @dragover="hoverTreeTarget($event, path)" @dragleave="leaveTarget" @drop="dropOnTreeRow($event, path)">
                    <span v-if="insertingBefore === path" role="status" class="ovh-explorer__insert-gap">
                        In {{ parentOf(path) ? nameOf(parentOf(path)) : 'Hauptordner' }} ablegen
                    </span>
                    <v-btn v-if="children.folders.has(path)" density="compact" variant="text"
                        :icon="expanded.has(path) ? 'mdi-chevron-down' : 'mdi-chevron-right'"
                        :aria-expanded="expanded.has(path)"
                        :aria-label="(expanded.has(path) ? 'Einklappen ' : 'Aufklappen ') + nameOf(path)"
                            :disabled="disabled" @click="toggleFolder(path)" />
                    <span v-else class="ovh-explorer__tree-spacer"></span>
                    <button type="button" class="ovh-explorer__folder" :disabled="disabled" :aria-current="selected === path ? 'true' : undefined"
                        :class="{ 'ovh-explorer__drop-target': droppingOn === path }" :draggable="movable"
                        @click="selectFolder(path)" @dragstart="startDrag($event, path, false)" @dragend="clearDrag">
                        <v-icon icon="mdi-folder-outline" size="small" aria-hidden="true" />
                        <span>{{ nameOf(path) }}</span>
                    </button>
                </li>
            </ul>
        </nav>

        <div class="ovh-explorer__listing" :class="{ 'ovh-explorer__listing--actions': $slots['row-actions'] }">
            <div class="d-flex flex-wrap align-center ga-2 mb-3">
                <nav aria-label="Ordnerpfad" class="d-flex align-center flex-wrap ga-1">
                    <button type="button" class="ovh-explorer__link" :disabled="disabled"
                        :aria-current="selected === '' ? 'location' : undefined" @click="selectFolder('')">Hauptordner</button>
                    <template v-for="path in breadcrumbs" :key="path">
                        <v-icon icon="mdi-chevron-right" size="small" aria-hidden="true" />
                        <button type="button" class="ovh-explorer__link" :disabled="disabled"
                            :aria-current="selected === path ? 'location' : undefined" @click="selectFolder(path)">{{ nameOf(path) }}</button>
                    </template>
                    <span v-if="selected && $slots['row-actions']" class="d-inline-flex">
                        <slot name="row-actions" :path="selected" :file="false" />
                    </span>
                </nav>
            </div>
            <slot name="pending-action" />
            <v-table v-if="$slots['name-column-actions'] || currentFolders.length || currentFiles.length" density="compact">
                <thead>
                    <tr>
                        <th scope="col">
                            <div class="d-flex align-center ga-1">
                                <span>Name</span>
                                <slot name="name-column-actions" :path="selected" />
                            </div>
                        </th>
                        <th scope="col" class="text-end">Größe</th>
                        <th scope="col">Geändert</th>
                        <th v-if="$slots['row-actions']" scope="col" class="ovh-explorer__row-actions" aria-label="Aktionen"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="{ path, bytes } in currentFolders" :key="'folder:' + path"
                        :class="{ 'ovh-explorer__drop-target': droppingOn === path }"
                        @dragover="hoverTarget($event, path)" @dragleave="leaveTarget" @drop="dropOnFolder($event, path)">
                        <td>
                            <button type="button" class="ovh-explorer__link" :disabled="disabled" :draggable="movable" @click="selectFolder(path)"
                                @dragstart="startDrag($event, path, false)" @dragend="clearDrag">
                                <v-icon icon="mdi-folder-outline" size="small" aria-hidden="true" /> {{ nameOf(path) }}
                            </button>
                        </td>
                        <td class="text-end text-no-wrap" :title="bytes == null ? undefined : formatNumber(bytes) + ' Byte'">
                            {{ bytes == null ? '–' : formatBytes(bytes) }}
                        </td>
                        <td>–</td>
                        <td v-if="$slots['row-actions']" class="ovh-explorer__row-actions">
                            <div class="d-flex justify-end">
                                <slot name="row-actions" :path="path" :file="false" />
                            </div>
                        </td>
                    </tr>
                    <tr v-for="file in currentFiles" :key="'file:' + file.path">
                        <td>
                            <span :draggable="movable" @dragstart="startDrag($event, file.path, true)" @dragend="clearDrag">
                                <v-icon icon="mdi-file-outline" size="small" aria-hidden="true" /> {{ nameOf(file.path) }}
                            </span>
                        </td>
                        <td class="text-end text-no-wrap" :title="formatNumber(file.bytes) + ' Byte'">{{ formatBytes(file.bytes) }}</td>
                        <td class="ovh-explorer__modified">
                            <time v-if="file.modified_at != null" :datetime="isoDate(file.modified_at)">{{ formatDate(file.modified_at) }}</time>
                            <span v-else>–</span>
                        </td>
                        <td v-if="$slots['row-actions']" class="ovh-explorer__row-actions">
                            <div class="d-flex justify-end">
                                <slot name="row-actions" :path="file.path" :file="true" />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!currentFolders.length && !currentFiles.length">
                        <td :colspan="$slots['row-actions'] ? 4 : 3" class="text-body-2 text-medium-emphasis">
                            Dieser Ordner ist leer.
                        </td>
                    </tr>
                </tbody>
            </v-table>
            <p v-else class="text-body-2 text-medium-emphasis py-4">Dieser Ordner ist leer.</p>
            <slot name="after-entries" :path="selected" />
            <slot name="entry-feedback" />
        </div>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { internalExplorerDragType } from './ovhExplorerDropEntries'
import { formatBytes, formatNumber, isoDate } from './ovhInventoryFormat'

const props = defineProps({
    snapshot: { type: Object, required: true },
    folderSizes: { type: Map, default: null },
    folderSizesReady: { type: Boolean, default: false },
    movable: Boolean,
    disabled: Boolean,
})
const emit = defineEmits(['transfer', 'transfer-hint'])

const selected = defineModel('selected', { type: String, default: '' })
const expanded = ref(new Set())
const dragSource = ref(null)
const droppingOn = ref(null)
const insertingBefore = ref(null)
const collator = new Intl.Collator('de-AT', { numeric: true })
const date = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short' })

const parentOf = path => path.slice(0, Math.max(0, path.lastIndexOf('/')))
const nameOf = path => path.slice(path.lastIndexOf('/') + 1) || '(leerer Pfadabschnitt)'
const formatDate = timestamp => date.format(timestamp * 1000)
const compareNames = (first, second) => collator.compare(nameOf(first), nameOf(second))

const children = computed(() => {
    const folders = new Map()
    const files = new Map()
    for (const path of [...(props.snapshot.folders ?? [])].sort(compareNames)) {
        const parent = parentOf(path)
        if (!folders.has(parent)) folders.set(parent, [])
        folders.get(parent).push(path)
    }
    for (const file of [...(props.snapshot.files ?? [])].sort((a, b) => compareNames(a.path, b.path))) {
        const parent = parentOf(file.path)
        if (!files.has(parent)) files.set(parent, [])
        files.get(parent).push(file)
    }
    return { folders, files }
})

const currentFolders = computed(() => {
    const folderSizes = props.folderSizes
    return (children.value.folders.get(selected.value) ?? []).map(path => ({
        path,
        bytes: folderSizes?.get(path) ?? (props.folderSizesReady ? 0 : null),
    }))
})
const currentFiles = computed(() => children.value.files.get(selected.value) ?? [])
const breadcrumbs = computed(() => {
    const paths = []
    for (let path = selected.value; path !== ''; path = parentOf(path)) paths.unshift(path)
    return paths
})
const visibleFolders = computed(() => {
    const result = []
    function append(parent, depth) {
        for (const path of children.value.folders.get(parent) ?? []) {
            result.push({ path, depth })
            if (expanded.value.has(path)) append(path, depth + 1)
        }
    }
    append('', 0)
    return result
})

function selectFolder(path) {
    if (props.disabled) return
    selected.value = path
}

function toggleFolder(path) {
    if (props.disabled) return
    if (expanded.value.has(path)) expanded.value.delete(path)
    else expanded.value.add(path)
}

function startDrag(event, path, file) {
    if (!props.movable || !event.dataTransfer || !path) return
    dragSource.value = { source: path, file }
    event.dataTransfer.setData(internalExplorerDragType, 'explorer-entry')
    event.dataTransfer.effectAllowed = 'copyMove'
}

function clearDrag() {
    dragSource.value = null
    droppingOn.value = null
    insertingBefore.value = null
}

function validTarget(target) {
    const { source, file } = dragSource.value
    return props.movable && parentOf(source) !== target && (file || (target !== source && !target.startsWith(`${source}/`)))
}

function invalidTargetMessage(target) {
    return parentOf(dragSource.value.source) === target
        ? 'Der Eintrag liegt bereits in diesem Ordner.'
        : 'Ein Ordner kann weder in sich selbst noch in einen eigenen Unterordner übertragen werden.'
}

function hoverTarget(event, path, insertionRow = null) {
    if (!dragSource.value || !Array.from(event.dataTransfer?.types ?? []).includes(internalExplorerDragType)) return
    event.preventDefault()
    const valid = validTarget(path)
    droppingOn.value = valid && !insertionRow ? path : null
    insertingBefore.value = valid ? insertionRow : null
    event.dataTransfer.dropEffect = valid ? 'move' : 'none'
    emit('transfer-hint', valid ? '' : invalidTargetMessage(path))
}

function leaveTarget(event) {
    if (event.relatedTarget instanceof Node && event.currentTarget.contains(event.relatedTarget)) return
    const { top, bottom, left, right } = event.currentTarget.getBoundingClientRect()
    if (event.clientY >= top && event.clientY < bottom && event.clientX >= left && event.clientX < right) return
    droppingOn.value = null
    insertingBefore.value = null
}

function isAboveTreeRow(event) {
    const row = event.currentTarget
    const { top, height } = row.getBoundingClientRect()
    // The top edge stays put when the gap opens. Include that new space in the same drop zone.
    const gap = row.querySelector('.ovh-explorer__insert-gap')?.getBoundingClientRect().height ?? 0
    const offset = event.clientY - top
    return height > 0 && offset >= 0 && offset < gap + Math.min(10, (height - gap) / 3)
}

function hoverTreeTarget(event, path) {
    if (isAboveTreeRow(event)) hoverTarget(event, parentOf(path), path)
    else hoverTarget(event, path)
}

function dropOnTreeRow(event, path) {
    dropOnFolder(event, isAboveTreeRow(event) ? parentOf(path) : path)
}

function dropOnFolder(event, path) {
    if (!dragSource.value || event.dataTransfer?.getData(internalExplorerDragType) !== 'explorer-entry') return
    event.preventDefault()
    event.stopPropagation()
    if (validTarget(path)) emit('transfer', { ...dragSource.value, parent: path })
    else emit('transfer-hint', invalidTargetMessage(path))
    clearDrag()
}

watch(selected, () => {
    for (const open of breadcrumbs.value) expanded.value.add(open)
})

watch(() => props.movable, movable => {
    if (!movable) clearDrag()
})

watch(() => props.snapshot, ({ folders }) => {
    const existing = new Set(folders)
    let path = selected.value
    while (path !== '' && !existing.has(path)) path = parentOf(path)
    selected.value = path
    for (const path of expanded.value) if (!existing.has(path)) expanded.value.delete(path)
})
</script>

<style scoped>
.ovh-explorer__layout {
    display: grid;
    grid-template-columns: minmax(12rem, 19rem) minmax(0, 1fr);
    gap: 1.25rem;
}

.ovh-explorer__sidebar {
    max-height: 34rem;
    overflow-y: auto;
    padding: 0.5rem;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.18);
    border-radius: 8px;
}

.ovh-explorer__sidebar--inserting {
    overflow-anchor: none;
}

.ovh-explorer__listing {
    min-width: 0;
    overflow-wrap: anywhere;
}

.ovh-explorer__modified {
    white-space: nowrap;
}

.ovh-explorer__listing :deep(.v-table__wrapper) .ovh-explorer__row-actions {
    width: 5rem;
    padding-inline: 0.25rem;
}

.ovh-explorer__tree-row {
    position: relative;
    display: flex;
    align-items: center;
    padding-inline-start: var(--ovh-tree-indent);
}

.ovh-explorer__tree-row--inserting {
    --ovh-explorer-insert-extra: 0.5625rem;
    --ovh-explorer-insert-gap: calc(1.375rem + var(--ovh-explorer-insert-extra));
    padding-block-start: var(--ovh-explorer-insert-gap);
}

.ovh-explorer__insert-gap {
    position: absolute;
    inset-block-start: 0;
    inset-inline: var(--ovh-tree-indent) 0;
    display: flex;
    align-items: center;
    gap: 0.375rem;
    box-sizing: border-box;
    block-size: var(--ovh-explorer-insert-gap);
    padding-block-end: var(--ovh-explorer-insert-extra);
    color: rgb(var(--v-theme-primary));
    font-size: 0.75rem;
    font-weight: 700;
    pointer-events: none;
}

.ovh-explorer__insert-gap::before {
    content: '';
    inline-size: 0.7rem;
    block-size: 0.55rem;
    border-inline-start: 2px solid currentColor;
    border-block-end: 2px solid currentColor;
    border-end-start-radius: 0.2rem;
}

.ovh-explorer__tree-spacer {
    flex: 0 0 2rem;
}

.ovh-explorer__folder,
.ovh-explorer__link {
    display: inline-flex;
    align-items: center;
    text-align: start;
    gap: 0.375rem;
    border-radius: 4px;
    padding: 0.375rem 0.5rem;
    min-height: 2.25rem;
    overflow-wrap: anywhere;
}

.ovh-explorer__folder {
    width: 100%;
}

[draggable='true'] {
    cursor: grab;
}

.ovh-explorer__drop-target {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
    background: rgba(var(--v-theme-primary), 0.12);
}

.ovh-explorer__folder:hover,
.ovh-explorer__folder[aria-current],
.ovh-explorer__link:hover {
    background: rgba(var(--v-theme-primary), 0.12);
}

.ovh-explorer__folder[aria-current],
.ovh-explorer__link[aria-current] {
    color: rgb(var(--v-theme-primary));
    font-weight: 700;
}

@media (max-width: 720px) {
    .ovh-explorer__layout {
        grid-template-columns: minmax(0, 1fr);
    }

    .ovh-explorer__sidebar {
        max-height: 14rem;
    }

    .ovh-explorer__listing :deep(.v-table__wrapper > table) {
        table-layout: fixed;
    }

    .ovh-explorer__listing :deep(.v-table__wrapper) th,
    .ovh-explorer__listing :deep(.v-table__wrapper) td {
        padding-inline: 0.5rem;
    }

    .ovh-explorer__listing th:first-child {
        width: 48%;
    }

    .ovh-explorer__listing th:nth-child(2) {
        width: 23%;
    }

    .ovh-explorer__listing--actions th:first-child {
        width: auto;
    }

    .ovh-explorer__listing--actions th:nth-child(2) {
        width: 4rem;
    }

    .ovh-explorer__listing--actions th:nth-child(3) {
        width: 5.5rem;
    }

    .ovh-explorer__listing--actions td {
        font-size: 0.8125rem;
    }

    .ovh-explorer__listing--actions :deep(.v-table__wrapper) .text-end,
    .ovh-explorer__listing--actions :deep(.v-table__wrapper) .ovh-explorer__modified {
        padding-inline: 0.25rem;
    }

    .ovh-explorer__listing--actions .ovh-explorer__link {
        padding-inline: 0;
    }

    .ovh-explorer__modified {
        white-space: normal;
    }
}
</style>

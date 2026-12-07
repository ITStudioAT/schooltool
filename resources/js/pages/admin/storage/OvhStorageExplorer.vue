<template>
    <v-card tag="section" variant="outlined" aria-labelledby="ovh-explorer-title">
        <v-card-text>
            <div class="d-flex flex-wrap justify-space-between align-center ga-2 mb-3">
                <h2 id="ovh-explorer-title" class="text-h6">OVH Explorer</h2>
                <v-btn variant="tonal" prepend-icon="mdi-refresh" :disabled="manualRefresh" @click="refreshInventory">
                    Aktualisieren
                </v-btn>
            </div>
            <section class="mb-4" aria-labelledby="ovh-explorer-inventory-title">
                <h3 id="ovh-explorer-inventory-title" class="text-subtitle-1 font-weight-bold mb-2">
                    Aktueller Bestand im OVH-Produktionsbucket
                </h3>
                <OvhInventoryTotals :totals="statistics?.totals" :aria-busy="statisticsBusy" />
                <p role="status" class="text-body-2 text-medium-emphasis mt-2">
                    <template v-if="snapshot">
                        Stand <time :datetime="isoDate(capturedAt)">{{ formatInventoryDate(capturedAt) }}</time>
                        <span v-if="unavailable && !manualRefresh"> · Aktualisierung fehlgeschlagen</span>
                    </template>
                    <template v-else-if="unavailable && !manualRefresh">{{ errorMessage }}</template>
                    <template v-else>OVH-Bestand wird geladen …</template>
                </p>
                <p role="status" class="ovh-explorer__statistics-status text-body-2 text-medium-emphasis">
                    {{ statisticsMessage }}
                </p>
            </section>

            <div v-if="snapshot" class="ovh-explorer__layout">
                <nav aria-label="Ordner" class="ovh-explorer__sidebar">
                    <strong class="px-2">Ordner</strong>
                    <button type="button" class="ovh-explorer__folder" :aria-current="selected === '' ? 'true' : undefined"
                        @click="selectFolder('')">
                        <v-icon icon="mdi-database-outline" size="small" aria-hidden="true" />
                        Hauptordner
                    </button>
                    <ul class="pa-0">
                        <li v-for="{ path, depth } in visibleFolders" :key="path" class="ovh-explorer__tree-row"
                            :style="{ paddingInlineStart: Math.min(depth, 12) * 0.75 + 'rem' }">
                            <v-btn v-if="children.folders.has(path)" density="compact" variant="text"
                                :icon="expanded.has(path) ? 'mdi-chevron-down' : 'mdi-chevron-right'"
                                :aria-expanded="expanded.has(path)"
                                :aria-label="(expanded.has(path) ? 'Einklappen ' : 'Aufklappen ') + nameOf(path)"
                                @click="toggleFolder(path)" />
                            <span v-else class="ovh-explorer__tree-spacer"></span>
                            <button type="button" class="ovh-explorer__folder" :aria-current="selected === path ? 'true' : undefined"
                                @click="selectFolder(path)">
                                <v-icon icon="mdi-folder-outline" size="small" aria-hidden="true" />
                                <span>{{ nameOf(path) }}</span>
                            </button>
                        </li>
                    </ul>
                </nav>

                <div class="ovh-explorer__listing">
                    <nav aria-label="Ordnerpfad" class="d-flex align-center flex-wrap ga-1 mb-3">
                        <button type="button" class="ovh-explorer__link"
                            :aria-current="selected === '' ? 'location' : undefined" @click="selectFolder('')">Hauptordner</button>
                        <template v-for="path in breadcrumbs" :key="path">
                            <v-icon icon="mdi-chevron-right" size="small" aria-hidden="true" />
                            <button type="button" class="ovh-explorer__link"
                                :aria-current="selected === path ? 'location' : undefined" @click="selectFolder(path)">{{ nameOf(path) }}</button>
                        </template>
                    </nav>
                    <v-table v-if="currentFolders.length || currentFiles.length" density="compact">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col" class="text-end">Größe</th>
                                <th scope="col">Geändert</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="{ path, bytes } in currentFolders" :key="'folder:' + path">
                                <td>
                                    <button type="button" class="ovh-explorer__link" @click="selectFolder(path)">
                                        <v-icon icon="mdi-folder-outline" size="small" aria-hidden="true" /> {{ nameOf(path) }}
                                    </button>
                                </td>
                                <td class="text-end text-no-wrap" :title="bytes == null ? undefined : formatNumber(bytes) + ' Byte'">
                                    {{ bytes == null ? '–' : formatBytes(bytes) }}
                                </td>
                                <td>–</td>
                            </tr>
                            <tr v-for="file in currentFiles" :key="'file:' + file.path">
                                <td><v-icon icon="mdi-file-outline" size="small" aria-hidden="true" /> {{ nameOf(file.path) }}</td>
                                <td class="text-end text-no-wrap" :title="formatNumber(file.bytes) + ' Byte'">{{ formatBytes(file.bytes) }}</td>
                                <td class="text-no-wrap">
                                    <time v-if="file.modified_at != null" :datetime="isoDate(file.modified_at)">{{ formatDate(file.modified_at) }}</time>
                                    <span v-else>–</span>
                                </td>
                            </tr>
                        </tbody>
                    </v-table>
                    <p v-else class="text-body-2 text-medium-emphasis py-4">Dieser Ordner ist leer.</p>
                </div>
            </div>
        </v-card-text>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { index } from '@/actions/App/Http/Controllers/Admin/OvhStorageExplorerController'
import OvhInventoryTotals from './OvhInventoryTotals.vue'
import { calculateInventoryStatistics } from './ovhExplorerStatistics'
import { formatBytes, formatInventoryDate, formatNumber, isoDate } from './ovhInventoryFormat'

const snapshot = shallowRef(null)
const capturedAt = ref(null)
const statistics = shallowRef(null)
const statisticsState = ref('idle')
const manualRefresh = ref(false)
const unavailable = ref(false)
const errorMessage = ref('')
const selected = ref('')
const expanded = ref(new Set())
const collator = new Intl.Collator('de-AT', { numeric: true })
const date = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short' })
let timer
let inventoryRequest
let statisticsRequest

const parentOf = path => path.slice(0, Math.max(0, path.lastIndexOf('/')))
const nameOf = path => path.slice(path.lastIndexOf('/') + 1) || '(leerer Pfadabschnitt)'
const formatDate = timestamp => date.format(timestamp * 1000)
const compareNames = (first, second) => collator.compare(nameOf(first), nameOf(second))

function hasSameContents(current, previous) {
    if (!previous) return false
    if (current.revision && current.revision === previous.revision) return true
    if (current.folders.length !== previous.folders.length || current.files.length !== previous.files.length) return false

    return current.folders.every((path, index) => path === previous.folders[index])
        && current.files.every((file, index) => {
            const previousFile = previous.files[index]
            return file.path === previousFile.path && file.bytes === previousFile.bytes && file.modified_at === previousFile.modified_at
        })
}

const statisticsBusy = computed(() => manualRefresh.value || statisticsState.value === 'loading')
const statisticsMessage = computed(() => {
    if (manualRefresh.value) return 'Kennzahlen werden nach der Inventur aktualisiert …'
    if (statisticsState.value === 'loading') return 'Kennzahlen werden berechnet …'
    if (statisticsState.value === 'error') return 'Kennzahlen konnten nicht berechnet werden.'
    return ''
})

const children = computed(() => {
    const folders = new Map()
    const files = new Map()
    for (const path of [...(snapshot.value?.folders ?? [])].sort(compareNames)) {
        const parent = parentOf(path)
        if (!folders.has(parent)) folders.set(parent, [])
        folders.get(parent).push(path)
    }
    for (const file of [...(snapshot.value?.files ?? [])].sort((a, b) => compareNames(a.path, b.path))) {
        const parent = parentOf(file.path)
        if (!files.has(parent)) files.set(parent, [])
        files.get(parent).push(file)
    }
    return { folders, files }
})

const currentFolders = computed(() => {
    const folderSizes = statistics.value?.folderSizes
    return (children.value.folders.get(selected.value) ?? []).map(path => ({
        path,
        bytes: folderSizes?.get(path) ?? (statisticsState.value === 'ready' ? 0 : null),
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
    selected.value = path
    for (const open of breadcrumbs.value) expanded.value.add(open)
}

function toggleFolder(path) {
    if (expanded.value.has(path)) expanded.value.delete(path)
    else expanded.value.add(path)
}

async function updateStatistics(inventory) {
    statisticsRequest?.abort()
    const currentRequest = new AbortController()
    statisticsRequest = currentRequest
    statisticsState.value = 'loading'

    try {
        const result = await calculateInventoryStatistics(inventory, currentRequest.signal)
        if (currentRequest.signal.aborted) return
        statistics.value = result
        statisticsState.value = 'ready'
    } catch {
        if (!currentRequest.signal.aborted) statisticsState.value = 'error'
    }
}

function refreshInventory() {
    if (manualRefresh.value) return
    manualRefresh.value = true
    void loadInventory(true)
}

async function loadInventory(force = false) {
    window.clearTimeout(timer)
    inventoryRequest?.abort()
    const request = new AbortController()
    inventoryRequest = request
    let retry = true
    let delay = 30000
    try {
        const url = force ? index.url({ query: { refresh: 1 } }) : index.url()
        const { data } = await axios.get(url, { signal: request.signal, timeout: 15000, headers: { Accept: 'application/json' } })
        if (request.signal.aborted) return
        if (data.refreshing) delay = 1800
        else manualRefresh.value = false
        unavailable.value = data.failed_at != null
        errorMessage.value = 'Der OVH-Bestand konnte nicht gelesen werden.'
        if (data.snapshot) capturedAt.value = data.snapshot.captured_at
        if (data.snapshot && !hasSameContents(data.snapshot, snapshot.value)) {
            snapshot.value = data.snapshot
            const existing = new Set(data.snapshot.folders)
            while (selected.value !== '' && !existing.has(selected.value)) selected.value = parentOf(selected.value)
            for (const path of expanded.value) if (!existing.has(path)) expanded.value.delete(path)
            void updateStatistics(data.snapshot)
        } else if (snapshot.value && statisticsState.value === 'error') {
            void updateStatistics(snapshot.value)
        }
    } catch (error) {
        if (request.signal.aborted) return
        manualRefresh.value = false
        unavailable.value = true
        retry = ![401, 403, 419].includes(error.response?.status)
        errorMessage.value = retry ? 'Der OVH-Bestand konnte nicht gelesen werden.' : 'Die Superadmin-Sitzung ist abgelaufen oder der Zugriff fehlt.'
        if (!retry) {
            snapshot.value = null
            statisticsRequest?.abort()
            statistics.value = null
            statisticsState.value = 'idle'
        }
    } finally {
        if (retry && !request.signal.aborted) timer = window.setTimeout(loadInventory, delay)
    }
}

onMounted(loadInventory)
onBeforeUnmount(() => {
    window.clearTimeout(timer)
    inventoryRequest?.abort()
    statisticsRequest?.abort()
})
</script>

<style scoped>
.ovh-explorer__statistics-status {
    min-block-size: 1lh;
}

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

.ovh-explorer__listing {
    min-width: 0;
    overflow-wrap: anywhere;
}

.ovh-explorer__tree-row {
    display: flex;
    align-items: center;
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
    .ovh-explorer__statistics-status {
        min-block-size: 2lh;
    }

    .ovh-explorer__layout {
        grid-template-columns: minmax(0, 1fr);
    }

    .ovh-explorer__sidebar {
        max-height: 14rem;
    }
}
</style>

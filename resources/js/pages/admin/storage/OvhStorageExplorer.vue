<template>
    <v-card tag="section" variant="outlined" aria-labelledby="ovh-explorer-title">
        <v-card-text>
            <div class="d-flex flex-wrap justify-space-between align-center ga-2 mb-3">
                <h2 id="ovh-explorer-title" class="text-h6">{{ personal ? 'Meine Daten' : 'OVH Explorer' }}</h2>
                <v-btn variant="tonal" prepend-icon="mdi-refresh" :disabled="manualRefresh || mutationLocked" @click="refreshInventory()">
                    Aktualisieren
                </v-btn>
            </div>
            <section class="mb-4" :aria-labelledby="personal ? 'ovh-explorer-title' : 'ovh-explorer-inventory-title'">
                <h3 v-if="!personal" id="ovh-explorer-inventory-title" class="text-subtitle-1 font-weight-bold mb-2">
                    Allgemeiner Bestand im OVH-Produktionsbucket
                </h3>
                <OvhInventoryTotals :totals="statistics?.totals" :aria-busy="statisticsBusy" />
                <p role="status" class="text-body-2 text-medium-emphasis mt-2">
                    <template v-if="snapshot">
                        Stand <time :datetime="isoDate(capturedAt)">{{ formatInventoryDate(capturedAt) }}</time>
                        <span v-if="unavailable && !manualRefresh"> · Aktualisierung fehlgeschlagen{{ personal ? `. ${errorMessage}` : '' }}</span>
                    </template>
                    <template v-else-if="unavailable && !manualRefresh">{{ errorMessage }}</template>
                    <template v-else-if="personal && capturedAt !== null && !manualRefresh">
                        Der persönliche Explorer-Ordner ist noch nicht vorhanden.
                    </template>
                    <template v-else>{{ personal ? 'Persönlicher Ordner wird geladen …' : 'OVH-Bestand wird geladen …' }}</template>
                </p>
                <p role="status" class="ovh-explorer__statistics-status text-body-2 text-medium-emphasis">
                    {{ displayedOperationStatus || statisticsMessage }}
                </p>
                <v-progress-linear v-if="displayedOperationStatus" absolute location="top"
                    indeterminate color="primary" aria-hidden="true" />
            </section>

            <p v-if="folderFeedback" role="status" class="mb-3 text-success">{{ folderFeedback }}</p>
            <input v-if="personal" ref="filePicker" type="file" multiple hidden :disabled="mutationLocked" @change="filesSelected" />

            <div :aria-busy="personal ? inventoryRefreshing : undefined">
                <OvhStorageFolderBrowser v-if="snapshot" v-model:selected="selectedFolder" :snapshot="snapshot" :disabled="inventoryRefreshing"
                    :inert="inventoryRefreshing || undefined" :class="{ 'ovh-explorer__refreshing': inventoryRefreshing }"
                    :folder-sizes="statistics?.folderSizes" :folder-sizes-ready="statisticsState === 'ready'"
                    :movable="personal && !pendingRename && !mutationLocked" @transfer="openTransfer" @transfer-hint="transferHint = $event">
                    <template v-if="personal && pendingRename" #pending-action>
                        <v-btn variant="tonal" prepend-icon="mdi-pencil-outline" min-height="44" class="mb-3" :disabled="mutationLocked"
                            @click="resumeRename">{{ pendingRename.action === 'rename' ? 'Umbenennung fortsetzen' : 'Übertragung fortsetzen' }}</v-btn>
                    </template>
                    <template #row-actions="{ path, file }">
                        <v-btn v-if="file" icon="mdi-download-outline" variant="text" size="36" :disabled="inventoryRefreshing"
                            :href="downloadFile.url({ query: { path, personal: personal ? 1 : 0 } })"
                            referrerpolicy="same-origin" :aria-label="rowLabel(path, file, 'herunterladen')"
                            :title="rowLabel(path, file, 'herunterladen')" @click.stop />
                        <v-btn v-if="personal" icon="mdi-pencil-outline" variant="text" size="36" :disabled="!!pendingRename || mutationLocked"
                            :aria-label="rowLabel(path, file, 'umbenennen')" :title="rowLabel(path, file, 'umbenennen')"
                            @click.stop="openFolderAction('rename', path, file)" />
                        <v-btn v-if="personal" icon="mdi-trash-can-outline" variant="text" color="error" size="36" :disabled="!!pendingRename || mutationLocked"
                            :aria-label="rowLabel(path, file, 'löschen')" :title="rowLabel(path, file, 'löschen')"
                            @click.stop="openFolderAction('delete', path, file)" />
                    </template>
                    <template v-if="personal" #name-column-actions="{ path }">
                        <v-btn icon="mdi-folder-plus-outline" variant="text" size="36" aria-label="Ordner anlegen"
                            :title="`Ordner anlegen in ${folderLabel(path)}`" :disabled="!!pendingRename || mutationLocked"
                            @click="openFolderAction('create', path)" />
                    </template>
                    <template v-if="personal" #after-entries="{ path }">
                        <button type="button" class="ovh-explorer__drop-area mt-3" aria-label="Dateien hinzufügen"
                            :class="{ 'ovh-explorer__drop-area--active': dragging }" :disabled="!!pendingRename || mutationLocked"
                            :title="`Dateien und Ordner ablegen in ${folderLabel(path)}`"
                            @click="chooseFiles(path)" @dragover.prevent="markDropArea" @dragleave="leaveDropArea"
                            @drop.prevent.stop="dropEntries($event, path)">
                            <v-icon icon="mdi-cloud-upload-outline" aria-hidden="true" />
                            <span class="text-start">
                                <strong class="d-block">Dateien oder Ordner ablegen</strong>
                                <span class="text-body-2">Oder klicken, um Dateien auszuwählen</span>
                            </span>
                        </button>
                    </template>
                    <template v-if="personal" #entry-feedback>
                        <div v-if="uploading || uploadResults.length" role="status" class="text-body-2 mt-3">
                            <p class="font-weight-medium">Upload nach {{ folderLabel(uploadTarget) }}</p>
                            <ul v-if="uploadResults.length" class="ps-4">
                                <li v-for="(result, index) in uploadResults" :key="index" :class="result.ok ? 'text-success' : 'text-error'">
                                    {{ result.name }} · {{ result.message }}
                                </li>
                            </ul>
                        </div>
                        <p v-if="dropError" role="alert" class="text-body-2 text-error mt-3">{{ dropError }}</p>
                    </template>
                </OvhStorageFolderBrowser>
            </div>
            <p v-if="transferHint" role="status" class="mt-3">{{ transferHint }}</p>
        </v-card-text>
    </v-card>

    <v-dialog v-if="personal && folderAction" :model-value="true" :persistent="folderAction.kind === 'delete' || savingFolder" max-width="460"
        aria-labelledby="ovh-folder-action-title"
        @update:model-value="updateFolderDialog">
        <v-card>
            <form @submit.prevent="saveFolder">
                <v-card-title id="ovh-folder-action-title" class="ovh-folder-action__title">
                    <template v-if="folderAction.kind === 'create'">Ordner anlegen in <strong>{{ folderLabel(folderAction.path) }}</strong></template>
                    <template v-else-if="folderAction.kind === 'delete'">{{ folderAction.file ? 'Datei löschen?' : 'Ordner löschen?' }}</template>
                    <template v-else>{{ folderAction.file ? 'Datei umbenennen' : 'Ordner umbenennen' }}</template>
                </v-card-title>
                <v-card-text>
                    <template v-if="folderAction.kind === 'delete'">
                        <p class="font-weight-bold mb-2 ovh-folder-action__title">{{ folderLabel(folderAction.path) }}</p>
                        <p v-if="loadingDeletion" role="status">{{ folderAction.file ? 'Datei wird geprüft …' : 'Ordnerinhalt wird geprüft …' }}</p>
                        <p v-else-if="deletionPreview">{{ folderAction.file ? 'Diese Datei wird gelöscht.' : deletionScope }}</p>
                        <v-btn v-else variant="text" min-height="44" @click="loadDeletionPreview">Auswahl erneut prüfen</v-btn>
                    </template>
                    <template v-else>
                        <p v-if="folderAction.kind === 'rename'" class="mb-3">{{ folderAction.file ? 'Ausgewählte Datei' : 'Ausgewählter Ordner' }} {{ folderLabel(folderAction.path) }}</p>
                        <v-text-field v-model="folderName" :label="folderAction.file ? 'Dateiname ohne Endung' : 'Ordnername'" variant="outlined" maxlength="255"
                            autofocus :disabled="savingFolder || folderAction.resume" />
                        <template v-if="folderAction.file">
                            <v-text-field v-model="fileExtension" label="Dateiendung" placeholder="Keine Endung" persistent-placeholder
                                variant="outlined" :readonly="!extensionEditable || folderAction.resume" :disabled="savingFolder" />
                            <v-btn v-if="!extensionEditable && !folderAction.resume" variant="text" min-height="44" class="text-none"
                                @click="extensionEditable = true">Dateiendung ändern</v-btn>
                            <p v-if="extensionEditable && !folderAction.resume" class="text-body-2 mb-2">
                                Durch eine andere Endung bleibt das Dateiformat gleich.
                            </p>
                        </template>
                    </template>
                    <p v-if="folderError" role="alert" class="text-error">{{ folderError }}</p>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn min-height="44" :disabled="savingFolder" @click="closeFolderAction">Abbrechen</v-btn>
                    <v-btn v-if="folderAction.kind === 'delete'" type="submit" variant="tonal" color="error" min-height="44"
                        :loading="savingFolder" :disabled="mutationLocked || !deletionPreview">{{ folderAction.file ? 'Datei löschen' : 'Ordner löschen' }}</v-btn>
                    <v-btn v-else type="submit" variant="tonal" color="primary" min-height="44" :loading="savingFolder"
                        :disabled="mutationLocked || !folderName.trim()">{{ folderAction.resume ? 'Fortsetzen' : 'Speichern' }}</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>

    <v-dialog v-if="transferAction" :model-value="true" :persistent="savingTransfer" max-width="460"
        aria-labelledby="ovh-transfer-title" @update:model-value="closeTransfer">
        <v-card>
            <v-card-title id="ovh-transfer-title">{{ transferAction.file ? 'Datei übertragen' : 'Ordner übertragen' }}</v-card-title>
            <v-card-text class="ovh-folder-action__title">
                <p class="mb-1"><strong>Quelle</strong> {{ folderLabel(transferAction.source) }}</p>
                <p><strong>Zielordner</strong> {{ folderLabel(transferAction.parent) }}</p>
                <div v-if="savingTransfer" role="status" class="mt-3">
                    <p class="mb-2">{{ operationStatus }}</p>
                    <v-progress-linear indeterminate color="primary" aria-hidden="true" />
                </div>
                <p v-if="transferError" role="alert" class="mt-3 text-error">{{ transferError }}</p>
            </v-card-text>
            <v-card-actions class="flex-wrap ga-1">
                <v-btn min-height="44" :disabled="savingTransfer" @click="closeTransfer(false)">Abbrechen</v-btn>
                <v-spacer />
                <v-btn v-if="!transferAction.resume || transferAction.resume === 'copy'" variant="tonal" min-height="44" color="primary"
                    :disabled="mutationLocked" @click="sendTransfer('copy')">Kopieren</v-btn>
                <v-btn v-if="!transferAction.resume || transferAction.resume === 'move'" variant="tonal" min-height="44" color="primary"
                    :disabled="mutationLocked" @click="sendTransfer('move')">Verschieben</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import {
    createFolder, deleteFile, deleteFolder, downloadFile, index, previewFileDeletion, previewFolderDeletion, renameFile, renameFolder, transferEntry, uploadFile,
} from '@/actions/App/Http/Controllers/Admin/OvhStorageExplorerController'
import OvhInventoryTotals from './OvhInventoryTotals.vue'
import OvhStorageFolderBrowser from './OvhStorageFolderBrowser.vue'
import { internalExplorerDragType, readDropEntries } from './ovhExplorerDropEntries'
import { calculateInventoryStatistics } from './ovhExplorerStatistics'
import { formatInventoryDate, isoDate } from './ovhInventoryFormat'

const props = defineProps({ personal: Boolean })
const readErrorMessage = props.personal ? 'Der persönliche Ordner konnte nicht gelesen werden.' : 'Der OVH-Bestand konnte nicht gelesen werden.'

const snapshot = shallowRef(null)
const capturedAt = ref(null)
const statistics = shallowRef(null)
const statisticsState = ref('idle')
const manualRefresh = ref(false)
const inventoryRefreshing = ref(false)
const unavailable = ref(false)
const errorMessage = ref('')
const selectedFolder = ref('')
const folderAction = ref(null)
const folderName = ref('')
const fileExtension = ref('')
const extensionEditable = ref(false)
const folderError = ref('')
const folderFeedback = ref('')
const savingFolder = ref(false)
const pendingRename = ref(null)
const deletionPreview = ref(null)
const loadingDeletion = ref(false)
const filePicker = ref(null)
const uploading = ref(false)
const uploadTarget = ref('')
const uploadResults = ref([])
const dragging = ref(false)
const dropError = ref('')
const transferAction = ref(null)
const transferError = ref('')
const savingTransfer = ref(false)
const transferHint = ref('')
const awaitingInventory = ref(null)
const operationStatus = ref('')
const sharedOperation = ref(null)
const operationBusy = computed(() => savingFolder.value || savingTransfer.value || uploading.value || !!awaitingInventory.value)
const mutationLocked = computed(() => operationBusy.value || inventoryRefreshing.value || sharedOperation.value?.busy === true)
const visibleOperationStatus = computed(() => {
    if (operationStatus.value) return operationStatus.value
    if (sharedOperation.value?.busy) return 'Eine Speicheraktion läuft auf einem anderen Gerät …'
    if (sharedOperation.value?.phase === 'unavailable') return 'Der gemeinsame Speicherstatus ist gerade nicht verfügbar.'
    if (sharedOperation.value?.phase === 'conflict') return 'Die ältere Übertragung ist überholt. Du kannst im Ordner weiterarbeiten.'
    if (sharedOperation.value?.phase === 'interrupted') return 'Eine Speicheraktion wurde unterbrochen.'
    return ''
})
const displayedOperationStatus = computed(() => {
    if (savingTransfer.value) return ''
    if (inventoryRefreshing.value) return operationStatus.value || 'Wird aktualisiert …'
    return visibleOperationStatus.value
})
let timer
let inventoryRequest
let statisticsRequest
let folderRequest
let uploadRequest
let transferRequest
let pickerTarget = ''
let folderToOpen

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

function clearInventory() {
    snapshot.value = null
    selectedFolder.value = ''
    statisticsRequest?.abort()
    statistics.value = null
    statisticsState.value = 'idle'
}

const lastSegment = path => path.slice(path.lastIndexOf('/') + 1)
const parentPath = path => path.slice(0, Math.max(0, path.lastIndexOf('/')))
const folderLabel = path => path ? `Hauptordner / ${path.split('/').join(' / ')}` : 'Hauptordner'
const rowLabel = (path, file, action) => `${file ? 'Datei' : 'Ordner'} „${lastSegment(path)}“ ${action}`
const deletionScope = computed(() => {
    const { files, folders } = deletionPreview.value
    if (files === 0 && folders === 0) return 'Der ausgewählte Ordner ist leer.'
    return `Mit diesem Ordner werden ${files} ${files === 1 ? 'Datei' : 'Dateien'} und ${folders} Unterordner gelöscht.`
})

function assignName(name, file) {
    const dot = name.lastIndexOf('.')
    const hasExtension = file && dot > 0 && dot < name.length - 1
    folderName.value = hasExtension ? name.slice(0, dot) : name
    fileExtension.value = hasExtension ? name.slice(dot + 1) : ''
}

function openFolderAction(kind, path, file = false) {
    if (mutationLocked.value) return
    if (kind !== 'create' && !path) return
    folderAction.value = { kind, path, file }
    assignName(kind === 'rename' ? lastSegment(path) : '', file)
    extensionEditable.value = false
    folderError.value = ''
    folderFeedback.value = ''
    transferHint.value = ''
    if (kind === 'delete') void loadDeletionPreview()
}

function resumeRename() {
    if (mutationLocked.value) return
    const { source, target, file, action } = pendingRename.value
    if (action === 'copy' || action === 'move') {
        openTransfer({ source, parent: parentPath(target), file, resume: action })
        return
    }
    const name = lastSegment(target)
    folderAction.value = { kind: 'rename', path: source, file, resume: true, name }
    assignName(lastSegment(source), file)
    const originalExtension = fileExtension.value
    assignName(name, file)
    extensionEditable.value = fileExtension.value !== originalExtension
    folderError.value = ''
    folderFeedback.value = ''
}

function openTransfer(entry) {
    if (mutationLocked.value) return
    transferAction.value = entry
    transferError.value = ''
    folderFeedback.value = ''
    transferHint.value = ''
}

function closeTransfer(open) {
    if (!open && !savingTransfer.value) transferAction.value = null
}

async function sendTransfer(action) {
    if (!transferAction.value || mutationLocked.value) return
    const confirmed = transferAction.value
    const { source, parent, file } = confirmed
    const request = new AbortController()
    transferRequest = request
    savingTransfer.value = true
    transferError.value = ''
    operationStatus.value = `„${lastSegment(source)}“ wird ${action === 'copy' ? 'kopiert' : 'verschoben'} nach ${folderLabel(parent)} …`
    pauseInventory()
    try {
        const { data } = await axios.post(transferEntry.url(), { source, parent, file, action }, {
            signal: request.signal, timeout: 50000, headers: { Accept: 'application/json' },
        })
        if (request.signal.aborted) return
        const expected = parent ? `${parent}/${lastSegment(source)}` : lastSegment(source)
        if (data?.path !== expected) throw new Error('Das Speicherziel konnte nicht bestätigt werden.')
        transferAction.value = null
        waitForInventory({ file, present: expected, absent: action === 'move' ? source : undefined, open: parent,
            feedback: `${file ? 'Die Datei' : 'Der Ordner'} wurde ${action === 'copy' ? 'kopiert' : 'verschoben'}.` })
        refreshInventory(true)
    } catch (error) {
        if (request.signal.aborted) return
        transferError.value = requestError(error, 'Die Übertragung konnte nicht bestätigt werden. Versuche dieselbe Aktion erneut.')
        transferAction.value = !error.response || error.response.status === 503 ? { ...confirmed, resume: action } : confirmed
        operationStatus.value = ''
        refreshInventory(true)
    } finally {
        if (!request.signal.aborted) savingTransfer.value = false
    }
}

function waitForInventory(confirmation) {
    awaitingInventory.value = { ...confirmation, expiresAt: Date.now() + 75000 }
    operationStatus.value = 'Speicheraktion bestätigt. Ordnerinhalt wird aktualisiert …'
}

function checkInventoryConfirmation(inventory) {
    if (!awaitingInventory.value) return
    const { present, absent, open, file, feedback, expiresAt } = awaitingInventory.value
    const contains = key => file ? inventory.files.some(entry => entry.path === key) : inventory.folders.includes(key)
    if (inventory && (present === undefined || contains(present)) && (absent === undefined || !contains(absent))) {
        folderToOpen = open
        folderFeedback.value = feedback
    } else if (Date.now() < expiresAt) {
        return
    } else {
        failInventoryConfirmation()
        return
    }
    operationStatus.value = ''
    awaitingInventory.value = null
}

function failInventoryConfirmation() {
    if (!awaitingInventory.value) return
    transferHint.value = 'Der Speicher hat die Aktion bestätigt. Der aktualisierte Ordnerinhalt konnte noch nicht geladen werden.'
    operationStatus.value = ''
    awaitingInventory.value = null
}

function updateFolderDialog(open) {
    if (!open && folderAction.value?.kind !== 'delete') closeFolderAction()
}

function closeFolderAction() {
    if (savingFolder.value) return
    folderRequest?.abort()
    folderAction.value = null
    loadingDeletion.value = false
    deletionPreview.value = null
}

function requestError(error, fallback) {
    const details = error.response?.data
    return details?.errors?.name?.[0] ?? details?.errors?.source?.[0] ?? details?.errors?.parent?.[0]
        ?? details?.errors?.file?.[0] ?? details?.message ?? fallback
}

async function loadDeletionPreview() {
    const source = folderAction.value?.path
    if (!source || loadingDeletion.value) return
    const request = new AbortController()
    folderRequest = request
    deletionPreview.value = null
    folderError.value = ''
    loadingDeletion.value = true
    try {
        const preview = folderAction.value.file ? previewFileDeletion : previewFolderDeletion
        const { data } = await axios.post(preview.url(), { source }, {
            signal: request.signal, timeout: 50000, headers: { Accept: 'application/json' },
        })
        if (request.signal.aborted) return
        if (data.source === source && data.token) deletionPreview.value = data
        else folderError.value = 'Der bestätigte Ordnerpfad stimmt nicht mit der Löschvorschau überein.'
    } catch (error) {
        if (!request.signal.aborted) folderError.value = requestError(error, 'Die Auswahl konnte nicht geprüft werden.')
    } finally {
        if (!request.signal.aborted) loadingDeletion.value = false
    }
}

async function saveFolder() {
    if (mutationLocked.value || !folderAction.value) return
    const confirmed = folderAction.value
    const { kind, path, file, resume, name: resumedName } = confirmed
    const basename = folderName.value.trim()
    if (kind === 'delete' ? !deletionPreview.value : !basename) return
    const extension = extensionEditable.value && !resume ? fileExtension.value.trim().replace(/^\./, '') : fileExtension.value
    const name = resumedName ?? (file && extension ? `${basename}.${extension}` : basename)
    const request = new AbortController()
    const options = { signal: request.signal, timeout: 50000, headers: { Accept: 'application/json' } }
    folderRequest = request
    savingFolder.value = true
    folderError.value = ''
    folderAction.value = null
    operationStatus.value = {
        create: `„${name}“ wird in ${folderLabel(path)} angelegt …`,
        rename: `„${lastSegment(path)}“ wird umbenannt …`,
        delete: `„${lastSegment(path)}“ wird gelöscht …`,
    }[kind]
    pauseInventory()
    try {
        let destination
        if (kind === 'delete') {
            const remove = file ? deleteFile : deleteFolder
            const { data } = await axios.delete(remove.url(), { ...options, data: { source: path, token: deletionPreview.value.token } })
            if (data?.path !== path) throw new Error('Das Löschen konnte nicht bestätigt werden.')
        } else if (file) {
            await axios.patch(renameFile.url(), { source: path, name, change_extension: extensionEditable.value }, options)
        } else {
            const { data } = kind === 'create'
                ? await axios.post(createFolder.url(), { parent: path, name }, options)
                : await axios.patch(renameFolder.url(), { source: path, name }, options)
            const parent = kind === 'create' ? path : parentPath(path)
            if (data?.path !== (parent ? `${parent}/${name}` : name)) throw new Error('Das Speicherziel konnte nicht bestätigt werden.')
            destination = data.path
        }
        if (request.signal.aborted) return
        const subject = file ? 'Die Datei' : 'Der Ordner'
        const feedback = `${subject} wurde ${{ create: 'angelegt', rename: 'umbenannt', delete: 'gelöscht' }[kind]}.`
        if (!file && kind !== 'create') {
            waitForInventory({ file: false, present: destination, absent: path, open: destination ?? parentPath(path), feedback })
        } else {
            folderToOpen = destination
            folderFeedback.value = feedback
            operationStatus.value = ''
        }
        deletionPreview.value = null
        refreshInventory(true)
    } catch (error) {
        if (request.signal.aborted) return
        if (kind === 'delete' && [404, 409, 422].includes(error.response?.status)) deletionPreview.value = null
        folderAction.value = confirmed
        folderError.value = requestError(error, 'Die Aktion konnte nicht bestätigt werden. Versuche es erneut.')
        operationStatus.value = ''
        refreshInventory(true)
    } finally {
        if (!request.signal.aborted) savingFolder.value = false
    }
}

function chooseFiles(path) {
    if (!filePicker.value || mutationLocked.value) return
    pickerTarget = path
    filePicker.value.click()
}

function filesSelected(event) {
    const input = event.target
    const files = Array.from(input.files ?? [], file => ({ name: file.name, file }))
    input.value = ''
    if (!files.length) return
    if (mutationLocked.value || pendingRename.value) {
        dropError.value = 'Wähle die Dateien nach Abschluss der laufenden Aktion erneut aus.'
        return
    }
    void uploadEntries(pickerTarget, () => files)
}

function markDropArea(event) {
    if (mutationLocked.value || pendingRename.value || !Array.from(event.dataTransfer?.types ?? []).includes('Files')) return
    event.dataTransfer.dropEffect = 'copy'
    dragging.value = true
}

function leaveDropArea(event) {
    if (!event.relatedTarget || !event.currentTarget.contains(event.relatedTarget)) dragging.value = false
}

function dropEntries(event, path) {
    dragging.value = false
    if (mutationLocked.value) return
    if (Array.from(event.dataTransfer?.types ?? []).includes(internalExplorerDragType)) {
        dropError.value = 'Wähle im Ordnerbaum oder in der Liste einen Zielordner zum Kopieren oder Verschieben.'
        return
    }
    void uploadEntries(path, () => readDropEntries(event.dataTransfer))
}

async function uploadEntries(parent, getEntries) {
    if (mutationLocked.value || pendingRename.value) return
    const request = new AbortController()
    uploadRequest = request
    uploading.value = true
    uploadTarget.value = parent
    uploadResults.value = []
    dropError.value = ''
    operationStatus.value = `Upload nach ${folderLabel(parent)} läuft …`
    pauseInventory()
    const run = {
        options: { signal: request.signal, timeout: 90000, headers: { Accept: 'application/json' } },
        target: parent,
        denied: false,
        stored: false,
    }
    try {
        const entries = await getEntries()
        if (!entries.length || request.signal.aborted) return
        await storeEntries(entries, parent, run)
        if (request.signal.aborted) return
        if (run.stored) folderToOpen = parent
    } catch (error) {
        if (!request.signal.aborted) {
            dropError.value = error instanceof Error && error.name === 'Error'
                ? error.message : 'Die abgelegten Dateien oder Ordner konnten nicht gelesen werden.'
        }
    } finally {
        if (!request.signal.aborted) {
            operationStatus.value = ''
            uploading.value = false
            refreshInventory(true)
        }
    }
}

async function storeEntries(entries, parent, run) {
    for (const entry of entries) {
        if (run.options.signal.aborted || run.denied) return
        const path = parent ? `${parent}/${entry.name}` : entry.name
        if (await storeEntry(entry, parent, path, run) && !entry.file) {
            await storeEntries(entry.children, path, run)
        }
    }
}

async function storeEntry(entry, parent, path, run) {
    const name = run.target ? path.slice(run.target.length + 1) : path
    let stored = false
    try {
        let response
        if (entry.file) {
            const form = new FormData()
            form.append('target', JSON.stringify({ parent }))
            form.append('file', entry.file)
            response = await axios.post(uploadFile.url(), form, run.options)
        } else {
            response = await axios.post(createFolder.url(), { parent, name: entry.name }, run.options)
        }
        if (run.options.signal.aborted) return false
        if (response.data?.path !== path) throw new Error('Das Speicherziel konnte nicht bestätigt werden.')
        uploadResults.value.push({ name, ok: true, message: entry.file ? 'Hochgeladen' : 'Ordner angelegt' })
        run.stored = true
        stored = true
    } catch (error) {
        if (run.options.signal.aborted) return false
        const message = requestError(error, 'Der Speichervorgang konnte nicht bestätigt werden.')
        uploadResults.value.push({ name, ok: false, message: entry.file ? message : `${message} Inhalt übersprungen.` })
        run.denied = [401, 403, 419].includes(error.response?.status)
    }
    return stored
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

function refreshInventory(replace = false) {
    if (!replace && (manualRefresh.value || mutationLocked.value)) return
    manualRefresh.value = true
    void loadInventory(true)
}

function pauseInventory() {
    window.clearTimeout(timer)
    inventoryRequest?.abort()
    manualRefresh.value = false
    inventoryRefreshing.value = false
}

async function loadInventory(force = false) {
    window.clearTimeout(timer)
    inventoryRequest?.abort()
    const request = new AbortController()
    inventoryRequest = request
    let retry = true
    let delay = 30000
    let forceNext = false
    let keepRefreshing = false
    inventoryRefreshing.value = props.personal && (manualRefresh.value || !snapshot.value || !!awaitingInventory.value)
    try {
        const query = { ...(props.personal && { personal: 1 }), ...(force && { refresh: 1 }) }
        const url = index.url({ query })
        const { data } = await axios.get(url, { signal: request.signal, timeout: 15000, headers: { Accept: 'application/json' } })
        if (request.signal.aborted) return
        const previousRevision = sharedOperation.value?.revision
        sharedOperation.value = props.personal ? data.operation_status ?? null : null
        const completedOnAnotherDevice = !force && !data.refreshing && sharedOperation.value?.phase === 'done'
            && sharedOperation.value.revision && sharedOperation.value.revision !== previousRevision
        if (data.refreshing || sharedOperation.value?.busy) delay = 1800
        if (!data.refreshing) manualRefresh.value = false
        unavailable.value = data.failed_at != null
        errorMessage.value = readErrorMessage
        if (unavailable.value && !data.refreshing) failInventoryConfirmation()
        else checkInventoryConfirmation(data.personal)
        if ((awaitingInventory.value || completedOnAnotherDevice) && !data.refreshing) {
            forceNext = true
            delay = 1200
        }
        keepRefreshing = (inventoryRefreshing.value && !!data.refreshing) || (forceNext && !!awaitingInventory.value)
        const inventory = props.personal ? data.personal : data.snapshot
        if (data.snapshot || data.captured_at != null) {
            capturedAt.value = data.captured_at ?? data.snapshot?.captured_at
            pendingRename.value = props.personal ? data.pending_rename ?? null : null
            if (!inventory) {
                clearInventory()
            } else if (!hasSameContents(inventory, snapshot.value) || statisticsState.value === 'error') {
                snapshot.value = inventory
                void updateStatistics(inventory)
            }
            if (inventory && (folderToOpen === '' || inventory.folders.includes(folderToOpen))) {
                selectedFolder.value = folderToOpen
                folderToOpen = undefined
            }
        } else if (snapshot.value && statisticsState.value === 'error') {
            void updateStatistics(snapshot.value)
        }
    } catch (error) {
        if (request.signal.aborted) return
        manualRefresh.value = false
        unavailable.value = true
        retry = ![401, 403, 419].includes(error.response?.status)
        errorMessage.value = retry ? readErrorMessage : 'Die Superadmin-Sitzung ist abgelaufen oder der Zugriff fehlt.'
        if (props.personal && ['ECONNABORTED', 'ETIMEDOUT'].includes(error.code)) {
            errorMessage.value = 'Der persönliche Speicher antwortet zu langsam. Versuche es erneut.'
        }
        if (!retry) {
            sharedOperation.value = null
            capturedAt.value = null
            pendingRename.value = null
            folderToOpen = undefined
            folderAction.value = null
            transferAction.value = null
            awaitingInventory.value = null
            operationStatus.value = ''
            folderFeedback.value = ''
            transferHint.value = ''
            uploadResults.value = []
            dropError.value = ''
            clearInventory()
        } else {
            if (sharedOperation.value?.busy) sharedOperation.value = { phase: 'unavailable' }
            failInventoryConfirmation()
        }
    } finally {
        if (!request.signal.aborted) {
            inventoryRefreshing.value = props.personal && keepRefreshing
            if (retry) timer = window.setTimeout(() => loadInventory(forceNext), delay)
        }
    }
}

onMounted(loadInventory)
onBeforeUnmount(() => {
    window.clearTimeout(timer)
    inventoryRequest?.abort()
    statisticsRequest?.abort()
    folderRequest?.abort()
    uploadRequest?.abort()
    transferRequest?.abort()
})
</script>

<style scoped>
.ovh-explorer__statistics-status {
    block-size: 2lh;
}

.ovh-folder-action__title {
    white-space: normal;
    overflow-wrap: anywhere;
}

.ovh-explorer__refreshing {
    opacity: 0.6;
}

.ovh-explorer__drop-area {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    width: min(100%, 27rem);
    min-height: 7rem;
    padding: 0.875rem;
    border: 1px dashed rgba(var(--v-theme-on-surface), 0.42);
    border-radius: 8px;
    background: rgba(var(--v-theme-primary), 0.035);
}

.ovh-explorer__drop-area:not(:disabled):hover,
.ovh-explorer__drop-area--active {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.12);
}

.ovh-explorer__drop-area:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.ovh-explorer__drop-area:disabled {
    opacity: 0.55;
}

@media (max-width: 720px) {
    .ovh-explorer__statistics-status {
        block-size: 3lh;
    }
}
</style>

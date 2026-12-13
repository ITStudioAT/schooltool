<template>
    <v-dialog :model-value="true" persistent max-width="680" scrollable>
        <v-card>
            <v-card-title class="d-flex align-center ga-2">
                <span>Zugehörige Dateien</span>
                <v-spacer />
                <v-btn icon="mdi-close" aria-label="Schließen" variant="text" :disabled="uploading" @click="emit('close')" />
            </v-card-title>
            <v-card-subtitle>{{ student.last_name }}, {{ student.first_name }}</v-card-subtitle>
            <v-card-text>
                <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
                <v-alert v-if="previewError" type="error" variant="tonal" class="mb-3" role="alert">{{ previewError }}</v-alert>
                <v-progress-linear v-if="loading" indeterminate aria-label="Dateien werden geladen" />
                <template v-else-if="loaded">
                    <nav aria-label="Dateiordner" class="d-flex flex-wrap ga-2 mb-4">
                        <v-btn v-for="folder in folders" :key="folder.key" height="44" prepend-icon="mdi-folder-outline"
                            :variant="selectedFolder === folder.key ? 'flat' : 'tonal'" :aria-pressed="selectedFolder === folder.key"
                            color="primary" :disabled="uploading" @click="selectFolder(folder.key)">
                            {{ folder.label }}
                        </v-btn>
                    </nav>
                    <h3 class="text-subtitle-2 mb-2">{{ folderHeading }}</h3>
                    <v-progress-linear v-if="directLoading" indeterminate aria-label="OVH-Originale werden geladen" />
                    <v-alert v-if="directError" type="error" variant="tonal" density="compact" class="mb-3" role="alert">
                        {{ directError }}
                        <v-btn variant="text" @click="loadDirectWarnings">Erneut laden</v-btn>
                    </v-alert>
                    <form v-if="selectedFolder !== 'submissions'" class="d-flex flex-wrap align-start ga-2 mb-3" @submit.prevent="upload">
                        <v-select v-if="selectedFolder === 'warnings'" v-model="selectedWarningType" :items="warningTypes"
                            item-title="label" item-value="key" label="Art der Frühwarnung" density="compact"
                            class="flex-grow-1" hide-details :disabled="uploading" />
                        <v-file-input v-model="file" label="Datei auswählen" density="compact" class="flex-grow-1"
                            hide-details :disabled="uploading" />
                        <v-btn type="submit" color="primary" height="44" :loading="uploading" :disabled="!file || !uploadFolder">
                            Hochladen
                        </v-btn>
                    </form>
                    <v-list v-if="visibleFiles.length" density="compact">
                        <template v-for="entry in visibleFiles" :key="entry.url">
                            <v-list-item v-if="entry.originalPdf" tag="button" type="button" class="w-100 text-start"
                                :title="entry.name" :subtitle="entry.subtitle" prepend-icon="mdi-download"
                                :disabled="openingPdf" @click="openOriginalPdf(entry)" />
                            <v-list-item v-else :href="entry.url" :title="entry.name" :subtitle="entry.subtitle"
                                prepend-icon="mdi-download" />
                        </template>
                    </v-list>
                    <v-progress-linear v-if="openingPdf" indeterminate aria-label="Original-PDF wird geladen" />
                    <p v-else-if="!visibleFiles.length && !directLoading && !directError" class="text-body-2">Dieser Ordner ist leer.</p>
                </template>
                <v-btn v-else variant="tonal" height="44" @click="load">Erneut laden</v-btn>
            </v-card-text>
        </v-card>
    </v-dialog>
    <v-dialog :model-value="Boolean(pdfPreview)" @update:model-value="closePdfPreview" max-width="1000" aria-label="Original-PDF">
        <v-card v-if="pdfPreview" :title="pdfPreview.name">
            <template #append>
                <v-btn icon="mdi-close" aria-label="PDF-Vorschau schließen" variant="text" @click="closePdfPreview" />
            </template>
            <iframe :src="pdfPreview.url" :title="pdfPreview.name" class="w-100 border-0" style="height: 68vh" />
            <v-card-actions>
                <v-btn :href="pdfPreview.url" :download="pdfPreview.name" prepend-icon="mdi-download">Herunterladen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { directWarnings, index, store } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'

const props = defineProps({
    courseId: { type: Number, required: true },
    student: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const scope = { course: props.courseId, courseStudent: props.student.course_student_id }
const warningTypes = [
    { key: 'mahnungen', label: 'Mahnung' },
    { key: 'leistungsabfall', label: 'Leistungsabfall' },
    { key: 'nichtbeurteilung', label: 'Nichtbeurteilung' },
]
const warningLabels = new Map(warningTypes.map(({ key, label }) => [key, label]))
const folders = [
    { key: 'documents', label: 'Dokumente' },
    { key: 'warnings', label: 'Frühwarnungen' },
    { key: 'submissions', label: 'Abgaben' },
]
const selectedFolder = ref('documents')
const selectedWarningType = ref(null)
const documents = ref([])
const notices = ref([])
const submissions = ref([])
const directFiles = ref([])
const directError = ref('')
const directLoading = ref(false)
let directRequestVersion = 0
const openingPdf = ref(false)
const previewError = ref('')
const pdfPreview = ref(null)
let pdfRequest = null
const file = ref(null)
const loading = ref(false)
const loaded = ref(false)
const uploading = ref(false)
const error = ref('')
const folderHeading = computed(() => selectedFolder.value === 'submissions'
    ? 'Abgaben dieses Kurses'
    : folders.find((folder) => folder.key === selectedFolder.value)?.label)
const uploadFolder = computed(() => selectedFolder.value === 'warnings' ? selectedWarningType.value : selectedFolder.value)
const visibleFiles = computed(() => {
    if (selectedFolder.value === 'submissions') {
        return submissions.value.map((entry) => ({ ...entry, subtitle: entry.date || entry.title }))
    }

    return [...documents.value, ...notices.value, ...directFiles.value]
        .filter((entry) => selectedFolder.value === 'warnings'
            ? warningLabels.has(entry.folder)
            : (entry.folder ?? 'documents') === selectedFolder.value)
        .map((entry) => ({
            ...entry,
            subtitle: [warningLabels.get(entry.folder), entry.date || entry.title].filter(Boolean).join(' · '),
        }))
})

function selectFolder(folder) {
    if (folder === selectedFolder.value) return

    selectedFolder.value = folder
    selectedWarningType.value = null
    file.value = null
    error.value = ''
    previewError.value = ''
    pdfRequest?.abort()
    loadDirectWarnings()
}

async function loadDirectWarnings() {
    const version = ++directRequestVersion
    directError.value = ''
    directFiles.value = []
    directLoading.value = Boolean(props.student.user_id && selectedFolder.value === 'warnings')
    if (!directLoading.value) return

    const results = await Promise.allSettled(warningTypes.map(({ key }) => axios.get(directWarnings.url({ ...scope, folder: key }))))
    if (version !== directRequestVersion) return

    const unavailable = []
    directFiles.value = results.flatMap((result, index) => {
        const { key, label } = warningTypes[index]
        if (result.status === 'fulfilled') {
            return result.value.data.map((entry) => ({ ...entry, folder: key, originalPdf: true }))
        }
        unavailable.push(label)
        return []
    })
    if (unavailable.length) {
        directError.value = `OVH-Originale konnten nicht geladen werden (${unavailable.join(', ')}).`
    }
    directLoading.value = false
}

function closePdfPreview() {
    if (!pdfPreview.value) return

    URL.revokeObjectURL(pdfPreview.value.url)
    pdfPreview.value = null
}

async function openOriginalPdf(entry) {
    if (openingPdf.value) return

    previewError.value = ''
    openingPdf.value = true
    pdfRequest = new AbortController()
    const { signal } = pdfRequest

    try {
        const response = await fetch(entry.url, {
            mode: 'same-origin', credentials: 'same-origin', redirect: 'manual', cache: 'no-store', signal,
            headers: { Accept: 'application/json, application/pdf' },
        })
        if (response.status === 401 || response.status === 419 || response.type === 'opaqueredirect') {
            previewError.value = 'Die Sitzung muss erneut bestätigt werden. Melde dich an und öffne die Datei noch einmal.'
            return
        }
        if (response.status === 403) {
            previewError.value = 'Du hast keinen Zugriff auf diese Original-PDF.'
            return
        }
        if (!response.ok) throw new Error()

        const pdf = await response.blob()
        if (pdf.type !== 'application/pdf' || await pdf.slice(0, 5).text() !== '%PDF-') throw new Error()
        if (signal.aborted) return

        pdfPreview.value = { name: entry.name, url: URL.createObjectURL(pdf) }
    } catch {
        if (!signal.aborted) previewError.value = 'Die Original-PDF konnte nicht geöffnet werden.'
    } finally {
        pdfRequest = null
        openingPdf.value = false
    }
}

async function load() {
    loading.value = true
    error.value = ''
    try {
        const { data } = await axios.get(index.url(scope))
        documents.value = data.documents
        notices.value = data.notices
        submissions.value = data.submissions
        loaded.value = true
    } catch {
        error.value = 'Die Dateien konnten nicht geladen werden.'
    } finally {
        loading.value = false
    }
}

async function upload() {
    const selected = Array.isArray(file.value) ? file.value[0] : file.value
    const folder = uploadFolder.value
    if (!selected || !folder || uploading.value || folder === 'submissions') return

    uploading.value = true
    error.value = ''
    const form = new FormData()
    form.append('file', selected)
    form.append('folder', folder)
    try {
        const { data } = await axios.post(store.url(scope), form)
        documents.value = [data, ...documents.value.filter((document) => document.id !== data.id)]
        file.value = null
    } catch (failure) {
        error.value = failure.response?.data?.errors?.file?.[0] || failure.response?.data?.errors?.folder?.[0]
            || failure.response?.data?.message
            || 'Die Datei konnte nicht gespeichert werden.'
    } finally {
        uploading.value = false
    }
}

onMounted(load)
onBeforeUnmount(() => {
    pdfRequest?.abort()
    closePdfPreview()
})
</script>

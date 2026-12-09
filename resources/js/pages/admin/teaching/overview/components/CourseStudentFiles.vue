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
                        <v-file-input v-model="file" label="Datei auswählen" density="compact" class="flex-grow-1"
                            hide-details :disabled="uploading" />
                        <v-btn type="submit" color="primary" height="44" :loading="uploading" :disabled="!file">
                            Hochladen
                        </v-btn>
                    </form>
                <v-list v-if="visibleFiles.length" density="compact">
                    <v-list-item v-for="entry in visibleFiles" :key="entry.url" :href="entry.url"
                        :title="entry.name" :subtitle="entry.date || entry.title" prepend-icon="mdi-download" />
                    </v-list>
                <p v-else-if="!directLoading && !directError" class="text-body-2">Dieser Ordner ist leer.</p>
                </template>
                <v-btn v-else variant="tonal" height="44" @click="load">Erneut laden</v-btn>
            </v-card-text>
        </v-card>
    </v-dialog>
</template>

<script setup>
import axios from 'axios'
import { computed, onMounted, ref } from 'vue'
import { directWarnings, index, store } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'

const props = defineProps({
    courseId: { type: Number, required: true },
    student: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const scope = { course: props.courseId, courseStudent: props.student.course_student_id }
const folders = [
    { key: 'documents', label: 'Dokumente' },
    { key: 'mahnungen', label: 'Mahnungen', hasDirectWarnings: true },
    { key: 'leistungsabfall', label: 'Leistungsabfall', hasDirectWarnings: true },
    { key: 'nichtbeurteilung', label: 'Nichtbeurteilung', hasDirectWarnings: true },
    { key: 'submissions', label: 'Abgaben' },
]
const selectedFolder = ref('documents')
const documents = ref([])
const notices = ref([])
const submissions = ref([])
const directFiles = ref([])
const directError = ref('')
const directLoading = ref(false)
let directRequestVersion = 0
const file = ref(null)
const loading = ref(false)
const loaded = ref(false)
const uploading = ref(false)
const error = ref('')
const folderHeading = computed(() => selectedFolder.value === 'submissions'
    ? 'Abgaben dieses Kurses'
    : folders.find((folder) => folder.key === selectedFolder.value)?.label)
const visibleFiles = computed(() => selectedFolder.value === 'submissions'
    ? submissions.value
    : [...documents.value.filter((entry) => (entry.folder ?? 'documents') === selectedFolder.value),
        ...notices.value.filter((entry) => (entry.folder ?? 'documents') === selectedFolder.value), ...directFiles.value])

function selectFolder(folder) {
    if (folder === selectedFolder.value) return

    selectedFolder.value = folder
    file.value = null
    error.value = ''
    loadDirectWarnings()
}

async function loadDirectWarnings() {
    const version = ++directRequestVersion
    const folder = selectedFolder.value
    directError.value = ''
    directFiles.value = []
    directLoading.value = Boolean(props.student.user_id && folders.find((item) => item.key === folder)?.hasDirectWarnings)
    if (!directLoading.value) return

    try {
        const { data } = await axios.get(directWarnings.url({ ...scope, folder }))
        if (version === directRequestVersion) directFiles.value = data
    } catch {
        if (version === directRequestVersion) directError.value = 'Die direkt gespeicherten OVH-Originale konnten nicht geladen werden.'
    } finally {
        if (version === directRequestVersion) directLoading.value = false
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
    if (!selected || uploading.value || selectedFolder.value === 'submissions') return

    uploading.value = true
    error.value = ''
    const form = new FormData()
    form.append('file', selected)
    form.append('folder', selectedFolder.value)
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
</script>

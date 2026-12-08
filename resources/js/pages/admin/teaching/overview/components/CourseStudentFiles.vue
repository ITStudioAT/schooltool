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
                    <h3 class="text-subtitle-2 mb-2">Dokumente</h3>
                    <form class="d-flex flex-wrap align-start ga-2" @submit.prevent="upload">
                        <v-file-input v-model="file" label="Datei auswählen" density="compact" class="flex-grow-1"
                            hide-details :disabled="uploading" />
                        <v-btn type="submit" color="primary" height="44" :loading="uploading" :disabled="!file">
                            Hochladen
                        </v-btn>
                    </form>
                    <v-list v-if="documents.length || notices.length" density="compact">
                        <v-list-item v-for="document in documents" :key="document.id" :href="document.url"
                            :title="document.name" prepend-icon="mdi-download" />
                        <v-list-item v-for="notice in notices" :key="notice.url" :href="notice.url"
                            :title="notice.name" :subtitle="notice.date" prepend-icon="mdi-download" />
                    </v-list>
                    <p v-else class="text-body-2 mt-3">Noch keine Dokumente vorhanden.</p>
                    <h3 class="text-subtitle-2 mt-5 mb-2">Abgaben dieses Kurses</h3>
                    <v-list v-if="submissions.length" density="compact">
                        <v-list-item v-for="submission in submissions" :key="submission.url" :href="submission.url"
                            :title="submission.name" :subtitle="submission.title" prepend-icon="mdi-download" />
                    </v-list>
                    <p v-else class="text-body-2">Noch keine Abgaben vorhanden.</p>
                </template>
                <v-btn v-else variant="tonal" height="44" @click="load">Erneut laden</v-btn>
            </v-card-text>
        </v-card>
    </v-dialog>
</template>

<script setup>
import axios from 'axios'
import { onMounted, ref } from 'vue'
import { index, store } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentFileController'

const props = defineProps({
    courseId: { type: Number, required: true },
    student: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const scope = { course: props.courseId, courseStudent: props.student.course_student_id }
const documents = ref([])
const notices = ref([])
const submissions = ref([])
const file = ref(null)
const loading = ref(false)
const loaded = ref(false)
const uploading = ref(false)
const error = ref('')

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
    if (!selected || uploading.value) return

    uploading.value = true
    error.value = ''
    const form = new FormData()
    form.append('file', selected)
    try {
        const { data } = await axios.post(store.url(scope), form)
        documents.value = [data, ...documents.value.filter((document) => document.id !== data.id)]
        file.value = null
    } catch (failure) {
        error.value = failure.response?.data?.errors?.file?.[0]
            || failure.response?.data?.message
            || 'Die Datei konnte nicht gespeichert werden.'
    } finally {
        uploading.value = false
    }
}

onMounted(load)
</script>

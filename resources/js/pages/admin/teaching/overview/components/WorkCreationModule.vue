<template>
    <section class="mb-3">
        <div v-show="model === null">
            <h3 class="text-subtitle-1 font-weight-bold mb-2">1. Dropbox-Modul verbinden</h3>
            <WorkHandshakeDraft v-model="draft" :disabled="disabled || checking" @state="fileState = $event" />
            <v-alert v-if="error" class="my-2" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
            <p v-if="preview" class="text-body-2 my-3 text-break" role="status">{{ preview.path }}</p>
            <div class="d-flex flex-wrap justify-end ga-2 mt-2">
                <v-btn v-if="!preview" type="button" variant="text" min-height="44" :disabled="disabled || checking"
                    @click="model = false">Ohne Online-Test fortfahren</v-btn>
                <v-btn v-if="preview" type="button" color="primary" variant="flat" min-height="44" :disabled="disabled"
                    @click="confirmModule">Ordner bestätigen und weiter</v-btn>
                <v-btn v-else type="button" color="primary" variant="flat" min-height="44" :loading="checking"
                    :disabled="disabled || checking || fileState.busy || !draft" @click="checkModule">Dropbox prüfen</v-btn>
            </div>
        </div>
        <template v-if="model !== null">
            <div class="d-flex align-center flex-wrap justify-space-between ga-2">
                <h3 class="text-subtitle-1 font-weight-bold">2. Arbeit einrichten</h3>
                <v-btn type="button" variant="text" min-height="44" :disabled="disabled" @click="model = null">Zurück zu Dropbox</v-btn>
            </div>
            <p v-if="model" class="text-body-2 text-break">{{ model.path }}</p>
        </template>
    </section>
</template>

<script setup>
import { ref, watch } from 'vue'
import { previewCreationModule } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import WorkHandshakeDraft from './WorkHandshakeDraft.vue'

const model = defineModel({ type: [Object, Boolean], default: null })
const props = defineProps({ courseId: { type: [Number, String], required: true }, disabled: Boolean })
const draft = ref(null)
const fileState = ref({ busy: false })
const preview = ref(null)
const checking = ref(false)
const error = ref('')
let requestVersion = 0

watch(draft, () => {
    preview.value = null
    error.value = ''
})
watch(model, (value) => {
    if (value === null) {
        preview.value = null
        error.value = ''
    }
})
watch(() => props.courseId, () => {
    requestVersion++
    checking.value = false
    draft.value = null
    model.value = null
})

async function checkModule() {
    if (!draft.value || fileState.value.busy || checking.value || props.disabled) return
    const request = ++requestVersion
    const selected = draft.value
    checking.value = true
    error.value = ''
    try {
        const { data } = await window.axios.post(previewCreationModule.url(), {
            teaching_course_id: props.courseId, filename: selected.filename, handshake: selected.contents,
        })
        if (request !== requestVersion || draft.value !== selected) return
        if (!data.can_link || !data.proof || !data.candidate?.folder_path) {
            error.value = data.message || 'Das Dropbox-Modul konnte nicht eindeutig bestätigt werden.'
            return
        }
        preview.value = { proof: data.proof, path: data.candidate.folder_path }
    } catch (exception) {
        if (request === requestVersion) error.value = exception.response?.data?.message || 'Die Dropbox-Prüfung konnte nicht abgeschlossen werden.'
    } finally {
        if (request === requestVersion) checking.value = false
    }
}

function confirmModule() {
    if (draft.value && preview.value && !props.disabled) {
        model.value = { filename: draft.value.filename, handshake: draft.value.contents, ...preview.value }
    }
}
</script>

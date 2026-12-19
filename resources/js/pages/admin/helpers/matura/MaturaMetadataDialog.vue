<template>
    <v-dialog :model-value="true" :persistent="saving" max-width="620" aria-labelledby="matura-metadata-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined" @update:model-value="!$event && emit('close')">
        <v-card :data-admin-color-scheme="colorScheme || 'green'" class="admin-tile-panel admin-tile-panel--green">
            <form @submit.prevent="save">
                <h2 id="matura-metadata-heading" class="admin-tile-panel__heading">Matura bearbeiten</h2>
                <v-card-text>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
                    <div class="zero-form-grid">
                        <v-text-field v-model="form.name" label="Bezeichnung" variant="outlined" required maxlength="160"
                            autofocus :disabled="saving" hide-details />
                        <v-text-field v-model="form.exam_date" label="Prüfungsdatum" type="date" variant="outlined"
                            required :disabled="saving" hide-details />
                    </div>
                    <fieldset class="zero-setup-fields mt-4">
                        <legend class="text-body-2 mb-2">Uhrzeit (optional)</legend>
                        <div class="zero-form-grid">
                            <v-text-field v-model="form.exam_start_time" label="Von" type="time" variant="outlined" :disabled="saving" hide-details />
                            <v-text-field v-model="form.exam_end_time" label="Bis" type="time" variant="outlined" :disabled="saving" hide-details />
                        </div>
                    </fieldset>
                </v-card-text>
                <v-card-actions class="justify-end flex-wrap">
                    <v-btn type="button" variant="text" height="44" :disabled="saving" @click="emit('close')">Abbrechen</v-btn>
                    <v-btn type="submit" variant="flat" color="primary" height="44" :disabled="saving" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { onBeforeUnmount, reactive, ref } from 'vue'
import axios from 'axios'
import { updateMetadata } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true }, colorScheme: String })
const emit = defineEmits(['close', 'saved'])
const form = reactive({
    name: props.session.name,
    exam_date: props.session.examDay,
    exam_start_time: props.session.exam_start_time ?? '',
    exam_end_time: props.session.exam_end_time ?? '',
})
const saving = ref(false)
const error = ref('')
const request = new AbortController()

async function save() {
    if (saving.value) return
    error.value = ''
    const name = form.name.trim()
    if (!name) {
        error.value = 'Bitte gib der Matura eine Bezeichnung.'
        return
    }
    const { exam_start_time: from, exam_end_time: until } = form
    if ((from || until) && (!from || !until || from >= until)) {
        error.value = 'Bitte gib beide Uhrzeiten an. „Bis“ muss nach „Von“ liegen.'
        return
    }
    saving.value = true
    try {
        await axios.patch(updateMetadata.url(props.session.id), {
            name,
            exam_date: form.exam_date,
            exam_start_time: from || null,
            exam_end_time: until || null,
        }, { signal: request.signal, timeout: 12000 })
        if (!request.signal.aborted) emit('saved')
    } catch (failure) {
        if (!request.signal.aborted) error.value = errorMessage(failure)
    } finally {
        saving.value = false
    }
}

onBeforeUnmount(() => request.abort())
</script>

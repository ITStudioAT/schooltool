<template>
    <v-dialog v-model="open" max-width="640" scrollable :persistent="saving" :aria-labelledby="titleId">
        <template #activator="{ props: activator }">
            <v-btn v-bind="activator" icon width="40" height="40" variant="text"
                aria-label="Bereitstellung einstellen" aria-haspopup="dialog" :disabled="disabled">
                <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                <v-tooltip activator="parent" location="top" open-on-focus text="Bereitstellung einstellen" />
            </v-btn>
        </template>
        <v-card v-if="open">
            <v-card-title :id="titleId">Bereitstellung im Schülerbereich</v-card-title>
            <v-card-text>
                <p class="text-subtitle-2 mb-4">{{ test.title }}</p>
                <v-alert v-if="error" class="mb-3" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
                <p v-if="loading" role="status">Starteinstellungen werden geladen …</p>
                <template v-else-if="form">
                    <p v-if="started" class="text-body-2 mb-4">Start und Dauer des gemeinsamen Tests sind festgelegt.</p>
                    <form :id="formId" @submit.prevent.stop="save">
                        <NetworkTestTimingFields v-model="form" :timezone="timezone" :errors="fieldErrors"
                            :readonly="!editable || saving" />
                    </form>
                </template>
            </v-card-text>
            <v-card-actions class="justify-end">
                <v-btn type="button" min-height="44" class="text-none" :disabled="saving" @click="open = false">
                    {{ editable ? 'Abbrechen' : 'Schließen' }}
                </v-btn>
                <v-btn v-if="editable" type="submit" :form="formId" color="primary" variant="flat"
                    min-height="44" class="text-none" :loading="saving">Speichern</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { state, updateTiming } from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestTimingFields from './NetworkTestTimingFields.vue'

const props = defineProps({
    test: { type: Object, required: true },
    workId: { type: [Number, String], required: true },
    courseId: { type: [Number, String], required: true },
    disabled: Boolean,
})
const emit = defineEmits(['updated'])
const titleId = useId()
const formId = useId()
const open = ref(false)
const loading = ref(false)
const saving = ref(false)
const snapshot = ref(null)
const form = ref(null)
const error = ref('')
const fieldErrors = ref({})
const stale = ref(false)
const timezone = computed(() => snapshot.value?.timezone ?? '')
const hasStarted = test => ['running', 'paused', 'ended'].includes(test?.status)
const started = computed(() => hasStarted(snapshot.value) || hasStarted(props.test))
const editable = computed(() => Boolean(form.value) && !started.value && !props.disabled && !stale.value)

function matchesTest(data) {
    return String(data?.id) === String(props.test.id) && String(data?.work_id) === String(props.workId)
        && String(data?.course_id) === String(props.courseId)
}

function applySnapshot(data) {
    snapshot.value = data
    form.value = {
        start_mode: data.start_mode,
        duration_minutes: data.duration_minutes,
        scheduled_start: data.start_mode === 'scheduled' ? data.starts_at?.slice(0, 16) ?? '' : '',
    }
}

watch(() => props.test, updated => {
    if (open.value && form.value && hasStarted(updated)) applySnapshot({ ...snapshot.value, ...updated })
})

watch(open, async (show, _, onCleanup) => {
    snapshot.value = null
    form.value = null
    error.value = ''
    fieldErrors.value = {}
    stale.value = false
    if (!show) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    loading.value = true
    try {
        const { data } = await window.axios.get(state.url(props.test.id), { signal: controller.signal })
        if (controller.signal.aborted) return
        if (!matchesTest(data)) {
            error.value = 'Die Angaben passen nicht zum verknüpften Netzwerktest dieser Arbeit.'
            return
        }
        applySnapshot(data)
    } catch {
        if (!controller.signal.aborted) error.value = 'Die Starteinstellungen konnten nicht geladen werden.'
    } finally {
        if (!controller.signal.aborted) loading.value = false
    }
})

async function save() {
    if (!editable.value || saving.value) return
    error.value = ''
    fieldErrors.value = {}
    saving.value = true
    try {
        const { data } = await window.axios.patch(updateTiming.url(props.test.id), {
            ...form.value, clock_version: snapshot.value.clock_version,
        })
        if (!matchesTest(data)) {
            stale.value = true
            error.value = 'Die Antwort passt nicht zum verknüpften Netzwerktest dieser Arbeit.'
            return
        }
        emit('updated', data)
        open.value = false
    } catch (requestError) {
        const response = requestError.response
        if (response?.status === 422 && response.data?.errors) {
            fieldErrors.value = response.data.errors
            return
        }
        stale.value = response?.status === 409
        error.value = stale.value && response.data?.message
            ? response.data.message : 'Die Starteinstellungen konnten nicht gespeichert werden.'
        if (stale.value) {
            try {
                const { data } = await window.axios.get(state.url(props.test.id))
                if (matchesTest(data)) {
                    applySnapshot(data)
                    emit('updated', data)
                }
            } catch {
                // Keep the form locked after a conflicting save.
            }
        }
    } finally {
        saving.value = false
    }
}
</script>

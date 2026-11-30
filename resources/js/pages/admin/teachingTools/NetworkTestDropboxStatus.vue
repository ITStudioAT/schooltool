<template>
    <div v-if="folder" class="text-body-2">
        <p v-if="folder.status === 'pending' && !showSteps" role="status">Der Testordner wird in Dropbox angelegt …</p>
        <p v-if="folder.status === 'ready' && showName">Dropbox-Testordner · {{ folder.name }}</p>
        <ol v-if="showSteps" class="network-setup-steps" aria-label="Schritte der Vorbereitung" aria-live="polite">
            <li v-for="step in steps" :key="step.key" :data-state="step.state"
                :aria-current="['running', 'failed'].includes(step.state) ? 'step' : undefined">
                <v-icon :icon="stepIcons[step.state]" :color="stepColors[step.state]" size="19" aria-hidden="true" />
                <span>{{ stepLabels[step.key] }}</span>
                <span class="network-setup-steps__state" :class="stepColors[step.state] && 'text-' + stepColors[step.state]">
                    {{ stateLabels[step.state] }}
                </span>
            </li>
        </ol>
        <div v-if="folder.status === 'failed'" class="d-flex align-start flex-wrap ga-2">
            <p class="text-error" role="alert">{{ folder.message || 'Der Dropbox-Testordner konnte nicht angelegt werden.' }}</p>
            <v-dialog v-model="open" max-width="620" :persistent="saving" :aria-labelledby="titleId">
                <template #activator="{ props: activator }">
                    <v-btn v-bind="activator" variant="outlined" size="small" min-height="44" class="text-none"
                        :disabled="disabled">Ordneranlage erneut versuchen</v-btn>
                </template>
                <v-card v-if="open">
                    <v-card-title :id="titleId">Dropbox-Testordner anlegen</v-card-title>
                    <v-card-text>
                        <p class="font-weight-medium mb-2">{{ test.title }}</p>
                        <p v-if="loading" role="status">Dropbox-Ziele werden geprüft …</p>
                        <v-alert v-if="error" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
                        <v-select v-if="roots.length > 1" v-model="selection" :items="roots" item-title="label"
                            item-value="id" label="Leistungsfeststellungen" :disabled="saving" />
                        <p v-else-if="roots.length === 1" class="text-body-2">{{ roots[0].label }}</p>
                        <p v-else-if="!loading && !error" class="text-body-2">{{ folder.message }}</p>
                    </v-card-text>
                    <v-card-actions class="justify-end">
                        <v-btn type="button" min-height="44" class="text-none" :disabled="saving" @click="open = false">Abbrechen</v-btn>
                        <v-btn type="button" min-height="44" color="primary" variant="flat" class="text-none" :loading="saving"
                            :disabled="loading || disabled || (roots.length > 1 && !selection)" @click="retry">Erneut versuchen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { dropboxRoots, retryDropboxFolder } from '@/routes/admin/teaching-tools/network-tests'

const props = defineProps({ test: { type: Object, required: true }, disabled: Boolean, showName: Boolean, showSteps: Boolean })
const emit = defineEmits(['updated'])
const titleId = useId()
const folder = computed(() => props.test.dropbox_folder)
const stepLabels = {
    saved: 'Arbeit und Netzwerktest gespeichert', target: 'Dropbox-Ziel prüfen', folder: 'Prüfungsordner zuordnen oder anlegen',
    structure: 'Kandidaten- und Beurteilungsordner vorbereiten', documents: 'Beurteilungsgrundlage als PDF prüfen und ablegen',
    confirmation: 'Endgültigen Prüfungsordner bestätigen',
}
const stateLabels = { complete: 'Erledigt', waiting: 'Wartet', running: 'Läuft', failed: 'Fehler' }
const stepIcons = { complete: 'mdi-check-bold', waiting: 'mdi-clock-outline', running: 'mdi-progress-clock', failed: 'mdi-alert-circle-outline' }
const stepColors = { complete: 'success', running: 'primary', failed: 'error' }
const steps = computed(() => [{ key: 'saved', state: 'complete' }, ...(folder.value?.steps ?? [])])
const open = ref(false)
const loading = ref(false)
const saving = ref(false)
const selection = ref(null)
const roots = ref([])
const error = ref('')

watch(open, async (isOpen, _, onCleanup) => {
    if (!isOpen) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    roots.value = []
    selection.value = null
    error.value = ''
    loading.value = true
    try {
        const { data } = await window.axios.get(dropboxRoots.url(props.test.id), { signal: controller.signal })
        if (controller.signal.aborted) return
        roots.value = data.roots
        if (roots.value.length === 1) selection.value = roots.value[0].id
    } catch {
        if (!controller.signal.aborted) error.value = 'Die Dropbox-Ziele konnten nicht geprüft werden.'
    } finally {
        if (!controller.signal.aborted) loading.value = false
    }
})

async function retry() {
    if (saving.value || loading.value || props.disabled) return
    saving.value = true
    error.value = ''
    try {
        const { data } = await window.axios.post(retryDropboxFolder.url(props.test.id), { root_id: selection.value })
        if (String(data.id) !== String(props.test.id) || String(data.work_id) !== String(props.test.work_id)
            || (props.test.course_id != null && String(data.course_id) !== String(props.test.course_id))) {
            error.value = 'Die Antwort passt nicht zu diesem Netzwerktest.'
            return
        }
        emit('updated', data)
        open.value = false
    } catch (exception) {
        error.value = exception.response?.data?.message || 'Die Dropbox-Ordneranlage konnte nicht erneut gestartet werden.'
    } finally {
        saving.value = false
    }
}
</script>

<style scoped>
.network-setup-steps { display: grid; gap: .375rem; padding-inline-start: 0; margin-block: .375rem; list-style: none; }
.network-setup-steps li { display: grid; grid-template-columns: 1.25rem minmax(0, 1fr) auto; align-items: start; gap: .5rem; }
.network-setup-steps__state { font-size: .8rem; font-weight: 600; }
</style>

<template>
    <div class="mb-4">
        <v-btn v-if="!expanded" type="button" variant="tonal" height="44" class="text-none"
            prepend-icon="mdi-clipboard-plus-outline" :loading="loading" :disabled="disabled" @click="open">
            Test hinzufügen
        </v-btn>
        <v-alert v-if="error" type="error" variant="tonal" class="mt-2">{{ error }}</v-alert>
        <v-card v-if="expanded" variant="outlined" class="pa-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <h3 class="text-subtitle-1 font-weight-bold">Test zur Arbeit</h3>
                <v-btn type="button" variant="text" height="44" class="text-none"
                    :disabled="disabled" @click="clear">Testauswahl entfernen</v-btn>
            </div>
            <fieldset :disabled="disabled" class="border-0">
                <v-select :model-value="selection?.kind" :items="modes" label="Testauswahl"
                    @update:model-value="selectKind" />
                <template v-if="['network_existing', 'mc_existing', 'mc_new'].includes(selection?.kind)">
                    <v-select v-model="selection.id" :items="candidates" item-title="title" item-value="id"
                        :label="selection.kind === 'mc_new' ? 'Fragenkatalog' : 'Vorhandener Test'" />
                </template>
                <div v-if="selection?.kind === 'mc_new'" class="work-test-selection__options">
                    <v-text-field v-model.number="selection.question_count" label="Anzahl der Fragen" type="number" min="1" />
                    <v-text-field v-model.number="selection.total_points" label="Maximalpunkte" type="number" min="0.5" step="0.5" />
                    <v-text-field v-model.number="selection.duration_minutes" label="Dauer in Minuten" type="number" min="1" />
                </div>
                <NetworkTestFields v-if="selection?.kind === 'network_new'" v-model="selection.network"
                    :plans="options.room_plans" :pool-sizes="options.pool_sizes" :timezone="options.timezone" />
            </fieldset>
        </v-card>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { testOptions } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import NetworkTestFields from '@/pages/admin/teachingTools/NetworkTestFields.vue'
import { defaultNetworkTestSettings } from '@/pages/admin/teachingTools/networkTestDisplay'

const selection = defineModel({ type: Object, default: null })
const props = defineProps({
    courseId: { type: [Number, String], required: true },
    workTitle: { type: String, default: '' },
    disabled: Boolean,
})
const options = ref(null)
const expanded = ref(false)
const loading = ref(false)
const error = ref('')
let generation = 0
const modes = computed(() => [
    { title: 'Vorhandener Netzwerktest', value: 'network_existing', props: { disabled: !options.value?.network_tests.length } },
    { title: 'Neuer Netzwerktest', value: 'network_new', props: { disabled: !options.value?.pool_sizes } },
    { title: 'Vorhandener Multiple-Choice-Test', value: 'mc_existing', props: { disabled: !options.value?.mc_tests.length } },
    { title: 'Neuer Multiple-Choice-Test', value: 'mc_new', props: { disabled: !options.value?.mc_catalogs.length } },
])
const candidates = computed(() => {
    const choice = selection.value?.kind
    if (choice === 'network_existing') return options.value.network_tests
    return choice === 'mc_existing' ? options.value.mc_tests : options.value.mc_catalogs
})

watch(() => props.courseId, () => {
    generation++
    options.value = null
    loading.value = false
    clear()
})

function clear() {
    selection.value = null
    expanded.value = false
    error.value = ''
}

async function open() {
    const request = ++generation
    loading.value = true
    error.value = ''
    try {
        const { data } = await window.axios.get(testOptions.url({ query: { course_id: props.courseId } }))
        if (request !== generation) return
        options.value = data
        expanded.value = true
    } catch {
        if (request === generation) error.value = 'Die Testauswahl konnte nicht geladen werden.'
    } finally {
        if (request === generation) loading.value = false
    }
}

function selectKind(kind) {
    if (kind === 'network_new') {
        selection.value = { kind, network: defaultNetworkTestSettings(options.value.room_plans, props.workTitle?.trim() || undefined) }
    } else if (kind === 'mc_new') {
        selection.value = { kind, id: null, ...options.value.mc_defaults }
    } else {
        selection.value = { kind, id: null }
    }
}
</script>

<style scoped>
.work-test-selection__options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 170px), 1fr));
    gap: 0 12px;
}
</style>

<template>
    <v-card tag="section" variant="outlined" aria-labelledby="materials-cloud-copy-title" class="pa-4">
        <h2 id="materials-cloud-copy-title" class="text-h6 mb-2">Von Cloudways übernehmen</h2>
        <p class="mb-3">Lege eigene Materialien samt Anhängen als neue lokale Einträge an.</p>
        <v-btn color="primary" variant="tonal" :loading="phase === 'preview'" :disabled="busy" @click="loadPreview">
            Vorschau laden
        </v-btn>
        <v-alert v-if="errorMessage" type="error" variant="tonal" class="mt-3">{{ errorMessage }}</v-alert>
        <v-alert v-if="result" type="success" variant="tonal" class="mt-3">
            Lokal angelegt · Materialien {{ result.materials }} · Anhänge {{ result.attachments }}
        </v-alert>

        <template v-if="preview?.materials.length">
            <div class="d-flex flex-wrap ga-2 mt-3">
                <v-btn variant="tonal" :disabled="busy || selection.length === preview.materials.length"
                    @click="selection = preview.materials.map(item => item.id)">Alle auswählen</v-btn>
                <v-btn variant="tonal" :disabled="busy || !selection.length" @click="selection = []">Alle abwählen</v-btn>
            </div>
            <v-table density="compact" class="mt-3">
                <thead>
                    <tr><th scope="col">Auswahl</th><th scope="col">Material</th><th scope="col">Kategorie</th><th scope="col">Anhänge</th></tr>
                </thead>
                <tbody>
                    <tr v-for="item in preview.materials" :key="item.id">
                        <td><input v-model="selection" type="checkbox" :value="item.id" :aria-label="item.title" :disabled="busy"></td>
                        <td>{{ item.title }}<small v-if="item.same_title" class="d-block">Lokal bereits gleicher Titel</small></td>
                        <td>{{ item.category || '–' }}</td>
                        <td>{{ item.attachments }}<span v-if="item.attachments"> · {{ formatSize(item.bytes) }}</span></td>
                    </tr>
                </tbody>
            </v-table>
            <p v-if="selectionTooLarge" role="status" class="mt-3">
                Wähle bis zu 100 Materialien mit insgesamt höchstens {{ formatSize(preview.max_bytes) }} Anhängen.
            </p>
            <v-btn color="primary" class="mt-3" :loading="phase === 'apply'"
                :disabled="busy || !selection.length || selectionTooLarge" @click="copySelection">
                Lokal anlegen ({{ selection.length }})
            </v-btn>
        </template>
        <p v-else-if="preview" class="mt-3">Für dieses LIVE-Konto wurden keine Materialien gefunden.</p>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { apply, preview as previewRoute } from '@/actions/App/Http/Controllers/Admin/MaterialsV2/MaterialV2CloudCopyController'

const emit = defineEmits(['copied', 'busy-change'])
const preview = ref(null)
const selection = ref([])
const phase = ref('')
const errorMessage = ref('')
const result = ref(null)
const busy = computed(() => phase.value !== '')
const sizes = computed(() => new Map(preview.value?.materials.map(item => [item.id, item.bytes])))
const selectionTooLarge = computed(() => selection.value.length > 100
    || selection.value.reduce((sum, id) => sum + sizes.value.get(id), 0) > preview.value?.max_bytes)
const number = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 1 })

watch(busy, value => emit('busy-change', value))
onBeforeUnmount(() => emit('busy-change', false))

function formatSize(bytes) {
    return bytes < 1024 ? `${bytes} Byte` : bytes < 1024 ** 2
        ? `${number.format(bytes / 1024)} KiB` : `${number.format(bytes / 1024 ** 2)} MiB`
}

async function loadPreview() {
    if (busy.value) return
    phase.value = 'preview'
    preview.value = null
    selection.value = []
    errorMessage.value = ''
    result.value = null
    try {
        const { data } = await axios.post(previewRoute.url())
        preview.value = data.data
    } catch (error) {
        errorMessage.value = error.response?.data?.message || 'Die Vorschau konnte nicht geladen werden.'
    } finally {
        phase.value = ''
    }
}

async function copySelection() {
    if (busy.value || !selection.value.length || selectionTooLarge.value) return
    phase.value = 'apply'
    errorMessage.value = ''
    try {
        const { data } = await axios.post(apply.url(), { token: preview.value.token, item_ids: selection.value })
        result.value = data.data
        preview.value = null
        selection.value = []
        emit('copied')
    } catch (error) {
        errorMessage.value = error.response?.data?.message || 'Die Übernahme konnte nicht bestätigt werden.'
    } finally {
        phase.value = ''
    }
}
</script>

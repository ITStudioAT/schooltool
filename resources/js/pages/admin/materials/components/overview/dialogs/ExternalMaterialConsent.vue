<template>
    <v-btn class="mt-2" variant="text" size="small" :loading="loading" @click="issue">
        Eigenen Kontaktcode erstellen
    </v-btn>
    <v-text-field
        v-if="code"
        :model-value="code"
        class="mt-2"
        label="Kontaktcode für Materialfreigaben"
        hint="Gib den Code nur der Person, die deinen Namen und deine Schule sehen und dir Material freigeben darf. Der Code gilt 15 Minuten."
        persistent-hint
        variant="outlined"
        readonly
        @focus="$event.target.select()" />
    <v-alert v-if="error" class="mt-2" type="warning" variant="tonal" density="compact">{{ error }}</v-alert>
</template>

<script setup>
import axios from 'axios'
import { ref } from 'vue'

const code = ref('')
const error = ref('')
const loading = ref(false)

async function issue() {
    loading.value = true
    error.value = ''
    try {
        const response = await axios.post('/api/admin/materials/shares/external-consent')
        code.value = response.data.data.code
    } catch (failure) {
        error.value = failure?.response?.data?.message || 'Der Kontaktcode konnte nicht erstellt werden.'
    } finally {
        loading.value = false
    }
}
</script>

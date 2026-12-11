<template>
    <section v-if="available" class="mt-5">
        <h3 class="text-subtitle-1 font-weight-bold">Passkeys</h3>
        <p v-if="errorMessage" class="text-error" role="alert">{{ errorMessage }}</p>
        <v-list v-if="keys.length" density="compact">
            <v-list-item v-for="key in keys" :key="key.id" :title="key.name">
                <template #append>
                    <v-btn variant="text" color="error" :disabled="busy" @click="confirm(key.id)">Entfernen</v-btn>
                </template>
            </v-list-item>
        </v-list>
        <v-text-field v-model="name" label="Name des Passkeys" maxlength="80" variant="outlined" density="comfortable" class="mt-3" />
        <v-btn color="primary" variant="tonal" :disabled="!name.trim() || !supported" :loading="busy" @click="confirm(null)">Passkey hinzufügen</v-btn>
        <p v-if="!supported" class="text-body-2">Die Einrichtung erfordert einen aktuellen Browser mit Passkey-Unterstützung.</p>
        <ProfileSecurityConfirmation v-model="confirmationOpen" purpose="two-factor" @confirmed="save" />
    </section>
</template>

<script setup>
import axios from 'axios'
import { onMounted, ref } from 'vue'
import { createPasskey, supportsPasskeys } from '@/helpers/adminPasskeys'
import ProfileSecurityConfirmation from './ProfileSecurityConfirmation.vue'

const name = ref('')
const keys = ref([])
const available = ref(false)
const confirmationOpen = ref(false)
const busy = ref(false)
const errorMessage = ref('')
const supported = supportsPasskeys()
let removal = null

onMounted(async () => {
    try {
        const response = await axios.get('/api/admin/passkeys')
        keys.value = response.data.keys
        available.value = true
    } catch (error) {
        if (error.response?.status !== 403) {
            available.value = true
            errorMessage.value = 'Passkeys konnten nicht geladen werden.'
        }
    }
})

function confirm(id) {
    removal = id
    errorMessage.value = ''
    confirmationOpen.value = true
}

async function save() {
    busy.value = true
    try {
        if (removal !== null) {
            await axios.delete(`/api/admin/passkeys/${removal}`)
        } else {
            const response = await axios.post('/api/admin/passkeys/options')
            const credential = await createPasskey(response.data.options)
            await axios.post('/api/admin/passkeys', { name: name.value.trim(), credential })
        }
        window.location.assign('/admin/login?logout=1')
    } catch (error) {
        errorMessage.value = error.response?.data?.message || 'Der Passkey konnte nicht geändert werden.'
    } finally {
        busy.value = false
    }
}
</script>

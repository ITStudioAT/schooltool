<template>
    <div class="card-body">
        <h2 class="text-h6 mb-3">Fachadmin-Konto einrichten</h2>
        <v-alert v-if="error" type="error" class="mb-3">{{ error }}</v-alert>
        <template v-if="!codeSent">
            <p class="mb-3">Fordern Sie einen Code für die im Konto hinterlegte E-Mail-Adresse an.</p>
            <v-btn block color="success" :loading="busy" @click="requestCode">Code anfordern</v-btn>
        </template>
        <v-form v-else @submit.prevent="setPassword">
            <v-text-field v-model="code" label="Code aus der E-Mail" inputmode="numeric" autocomplete="one-time-code" maxlength="6" />
            <v-text-field v-model="password" label="Erstes Kennwort" type="password" autocomplete="new-password" />
            <v-text-field v-model="confirmation" label="Kennwort wiederholen" type="password" autocomplete="new-password" />
            <v-btn block color="success" type="submit" :loading="busy"
                :disabled="!/^\d{6}$/.test(code) || !password || password !== confirmation">
                Kennwort setzen
            </v-btn>
            <v-btn block variant="text" :disabled="busy" @click="requestCode">Neuen Code anfordern</v-btn>
        </v-form>
        <v-btn block variant="text" :disabled="busy" @click="emit('cancel')">Zur Anmeldung</v-btn>
    </div>
</template>

<script setup>
import { ref } from 'vue'
import { startSpecialistSetup, finishSpecialistSetup } from '@/actions/App/Http/Controllers/Admin/AdminController'

const props = defineProps({ invitation: { type: Object, required: true } })
const emit = defineEmits(['cancel', 'completed'])
const code = ref('')
const password = ref('')
const confirmation = ref('')
const codeSent = ref(false)
const busy = ref(false)
const error = ref('')

async function post(url, data) {
    if (busy.value) return false

    busy.value = true
    error.value = ''
    try {
        if (typeof window.ensureCsrfCookie === 'function') {
            await window.ensureCsrfCookie()
        } else {
            await axios.get('/sanctum/csrf-cookie')
        }
        const response = await axios.post(url, { ...props.invitation, ...data })
        return response.data
    } catch (requestError) {
        const response = requestError.response?.data
        error.value = response?.errors?.password?.[0] || response?.message || 'Die Einrichtung konnte nicht abgeschlossen werden.'
        return false
    } finally {
        busy.value = false
    }
}

async function requestCode() {
    code.value = ''
    if (await post(startSpecialistSetup.url())) codeSent.value = true
}

async function setPassword() {
    const result = await post(finishSpecialistSetup.url(), {
        code: code.value,
        password: password.value,
        password_confirmation: confirmation.value,
    })
    if (result) {
        password.value = ''
        confirmation.value = ''
        emit('completed', result)
    }
}
</script>

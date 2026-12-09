<template>
    <v-dialog :model-value="Boolean(impersonationMfa)" :persistent="submitting" max-width="460"
        aria-labelledby="impersonation-mfa-title" @update:model-value="close">
        <v-card v-if="impersonationMfa">
            <form @submit.prevent="confirm">
                <v-card-title id="impersonation-mfa-title">Zwei-Faktor-Bestätigung</v-card-title>
                <v-card-text>
                    <p class="mb-4">Gib den aktuellen Code aus deiner Authenticator-App ein.</p>
                    <v-text-field v-if="requiresPassword" v-model="password" label="Aktuelles Kennwort" type="password"
                        autocomplete="current-password" :disabled="submitting" autofocus />
                    <v-text-field v-model="code" label="Code aus der Authenticator-App" inputmode="numeric"
                        autocomplete="one-time-code" maxlength="6" :disabled="submitting" :autofocus="!requiresPassword" />
                    <p v-if="error" class="text-error" role="alert">{{ error }}</p>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn type="button" min-height="44" :disabled="submitting" @click="close(false)">Abbrechen</v-btn>
                    <v-btn type="submit" min-height="44" variant="tonal" color="primary" :loading="submitting"
                        :disabled="submitting || !canConfirm">Bestätigen</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref } from 'vue'
import { impersonationMfa, isImpersonationMfaRequired } from '@/helpers/impersonationMfa'

const password = ref('')
const code = ref('')
const error = ref('')
const submitting = ref(false)
const passwordNeeded = ref(false)
const requiresPassword = computed(() => impersonationMfa.value?.requiresPassword || passwordNeeded.value)
const canConfirm = computed(() => /^[0-9]{6}$/.test(code.value) && (!requiresPassword.value || Boolean(password.value)))

function finish(response) {
    password.value = ''
    code.value = ''
    error.value = ''
    passwordNeeded.value = false
    impersonationMfa.value?.finish(response)
}

function close(open) {
    if (!open && !submitting.value) finish(null)
}

async function confirm() {
    if (submitting.value || !canConfirm.value || !impersonationMfa.value) return

    submitting.value = true
    error.value = ''
    try {
        const credentials = { code: code.value, ...(requiresPassword.value ? { password: password.value } : {}) }
        const response = await impersonationMfa.value.verify(credentials)
        finish(response)
    } catch (failure) {
        if (isImpersonationMfaRequired(failure) && failure.response.data.requires_password) {
            passwordNeeded.value = true
            error.value = 'Bestätige zusätzlich dein aktuelles Kennwort.'
        } else {
            error.value = failure.response?.data?.errors?.code?.[0]
                || failure.response?.data?.errors?.password?.[0]
                || failure.response?.data?.message || 'Bestätigung fehlgeschlagen. Bitte versuche es erneut.'
        }
        password.value = ''
        code.value = ''
    } finally {
        submitting.value = false
    }
}
</script>

<template>
    <v-dialog :model-value="Boolean(impersonationMfa)" :persistent="submitting" max-width="460"
        aria-labelledby="impersonation-mfa-title" @update:model-value="close">
        <v-card v-if="impersonationMfa">
            <v-card-title id="impersonation-mfa-title">{{ requiresLogin ? 'Anmeldung bestätigen' : 'Zwei-Faktor-Bestätigung' }}</v-card-title>
            <v-card-text>
                <p v-if="requiresLogin">Melde dich für die Benutzer-Übernahme erneut mit deinem eigenen Konto an.</p>
                <template v-else>
                    <p>Gib den sechsstelligen Code aus deiner Authenticator-App ein.</p>
                    <v-otp-input :key="attempt" autofocus :length="6" variant="outlined" color="primary"
                        aria-label="Code aus der Authenticator-App"
                        :disabled="submitting" :loading="submitting" :error="Boolean(error)" @finish="confirm" />
                    <p v-if="submitting" class="text-body-2" role="status">Code wird geprüft …</p>
                    <p v-if="error" class="text-error" role="alert">{{ error }}</p>
                </template>
            </v-card-text>
            <v-card-actions>
                <v-spacer />
                <v-btn type="button" min-height="44" :disabled="submitting" @click="close(false)">Abbrechen</v-btn>
                <v-btn v-if="requiresLogin" :href="login.url({ query: { logout: 1 } })" min-height="44" variant="tonal" color="primary">
                    Zur Anmeldung
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref } from 'vue'
import { impersonationMfa, isImpersonationMfaRequired } from '@/helpers/impersonationMfa'
import { login } from '@/routes'

const error = ref('')
const submitting = ref(false)
const attempt = ref(0)
const loginRequired = ref(false)
const requiresLogin = computed(() => impersonationMfa.value?.requiresPassword || loginRequired.value)

function finish(response) {
    error.value = ''
    loginRequired.value = false
    impersonationMfa.value?.finish(response)
}

function close(open) {
    if (!open && !submitting.value) finish(null)
}

async function confirm(code) {
    if (submitting.value || requiresLogin.value || !impersonationMfa.value || !/^[0-9]{6}$/.test(code)) return

    submitting.value = true
    error.value = ''
    try {
        const response = await impersonationMfa.value.verify({ code })
        finish(response)
    } catch (failure) {
        if (isImpersonationMfaRequired(failure) && failure.response.data.requires_password) {
            loginRequired.value = true
        } else {
            error.value = failure.response?.data?.errors?.code?.[0]
                || failure.response?.data?.message || 'Bestätigung fehlgeschlagen. Bitte versuche es erneut.'
            attempt.value++
        }
    } finally {
        submitting.value = false
    }
}
</script>

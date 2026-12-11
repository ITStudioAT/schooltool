<template>
    <section v-if="options?.available" class="mt-5 pt-4 border-t" aria-label="Persönlicher Authenticator">
        <h3 class="text-subtitle-1 font-weight-bold mb-1">Persönlicher Authenticator</h3>
        <p v-if="options.shared" class="text-body-2 mb-3">
            Dieser App-Eintrag gilt für dieses Konto
            <template v-if="options.linked_count === 1">und ein weiteres Schulkonto</template>
            <template v-else-if="options.linked_count > 1">und {{ options.linked_count }} weitere Schulkonten</template>.
            Die Wiederherstellungscodes gelten gemeinsam.
        </p>
        <p v-else class="text-body-2 mb-3">
            Verwenden Sie den bestehenden App-Eintrag dieses Kontos auch für Ihre bestätigten Hopp-Konten an anderen Schulen.
        </p>
        <p v-if="!options.shared && !candidates.length" class="text-body-2 text-medium-emphasis">
            Sobald ein weiteres Schulkonto mit eigener Authenticator-App über Hopp bestätigt ist, können Sie es hier verbinden.
        </p>
        <div class="d-flex flex-wrap ga-2">
            <v-btn v-if="candidates.length" color="primary" variant="tonal" min-height="44" @click="open('connect')">
                Schulkonto verbinden
            </v-btn>
            <v-btn v-if="options.shared" variant="text" min-height="44" @click="open('separate')">
                Dieses Konto trennen
            </v-btn>
            <v-btn v-if="options.shared" variant="text" min-height="44" @click="open('replace')">
                Gemeinsamen Eintrag ersetzen
            </v-btn>
        </div>
    </section>

    <v-dialog :model-value="Boolean(operation)" max-width="550" persistent @keydown.esc="close">
        <v-card>
            <v-card-title class="text-wrap">{{ title }}</v-card-title>
            <v-form @submit.prevent="submit">
                <v-card-text>
                    <v-alert v-if="error" class="mb-4" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
                    <template v-if="setup">
                        <p class="mb-4">Fügen Sie den neuen Eintrag in Ihrer Authenticator-App hinzu und geben Sie seinen aktuellen Code ein.</p>
                        <div class="authenticator-qr pa-3 mb-3" role="img" aria-label="QR-Code für den neuen App-Eintrag" v-html="setup.qr_code_svg" />
                        <p class="text-body-2 mb-4">Manueller Einrichtungsschlüssel <code class="text-break">{{ setup.manual_key }}</code></p>
                        <v-text-field v-model="proof.code" label="Code des neuen App-Eintrags" inputmode="numeric" autocomplete="off" maxlength="6" autofocus />
                    </template>
                    <template v-else>
                        <p v-if="operation === 'connect'" class="mb-4">
                            Der App-Eintrag des aktuell angemeldeten Kontos bleibt erhalten. Bestätigen Sie beide Konten mit ihrem jeweiligen Kennwort und aktuellen App-Code.
                            Danach gilt der beibehaltene Eintrag für beide Anmeldungen. Die Kennwörter bleiben getrennt.
                        </p>
                        <p v-else-if="operation === 'separate'" class="mb-4">
                            Dieses Konto erhält einen eigenen App-Eintrag und eigene Wiederherstellungscodes. Die übrigen verbundenen Konten verwenden den bisherigen Eintrag weiter.
                        </p>
                        <p v-else class="mb-4">
                            Der neue App-Eintrag gilt für alle verbundenen Konten dieser Installation. Der bisherige Eintrag und die bisherigen Wiederherstellungscodes werden ungültig.
                        </p>

                        <v-text-field v-model="proof.password" label="Kennwort dieses Kontos" type="password" autocomplete="current-password" maxlength="255" />
                        <v-text-field
                            v-if="!useRecoveryCode"
                            v-model="proof.code"
                            :label="operation === 'connect' ? 'App-Code dieses Kontos' : 'Aktueller gemeinsamer App-Code'"
                            inputmode="numeric"
                            autocomplete="off"
                            maxlength="6" />
                        <v-text-field v-else v-model="proof.recovery_code" label="Unbenutzter Wiederherstellungscode" type="password" autocomplete="off" maxlength="100" />
                        <v-checkbox
                            v-if="operation !== 'connect'"
                            v-model="useRecoveryCode"
                            label="Wiederherstellungscode verwenden"
                            density="compact"
                            hide-details
                            class="mt-n2" />

                        <template v-if="operation === 'connect'">
                            <v-select v-model="proof.target_id" :items="candidates" label="Schulkonto zum Verbinden" />
                            <v-text-field v-model="proof.target_password" label="Kennwort des ausgewählten Kontos" type="password" autocomplete="off" maxlength="255" />
                            <v-text-field v-model="proof.target_code" label="App-Code des ausgewählten Kontos" inputmode="numeric" autocomplete="off" maxlength="6" />
                            <p class="text-body-2">
                                Nach dem Verbinden melden Sie sich erneut an. Sobald die Anmeldung mit beiden Konten funktioniert, können Sie den bisherigen App-Eintrag des ausgewählten Kontos entfernen. Dessen alte Wiederherstellungscodes werden ungültig.
                            </p>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="justify-end px-6 pb-4">
                    <v-btn min-height="44" :disabled="busy" @click="close">Abbrechen</v-btn>
                    <v-btn type="submit" color="primary" variant="flat" min-height="44" :loading="busy" :disabled="busy">
                        {{ setup ? 'Neuen Eintrag bestätigen' : operation === 'connect' ? 'Konten verbinden' : 'Einrichtung starten' }}
                    </v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { login } from '@/routes'
import { useUserStore } from '@/stores/admin/UserStore'

const userStore = useUserStore()
const options = ref(null)
const operation = ref(null)
const setup = ref(null)
const busy = ref(false)
const error = ref('')
const useRecoveryCode = ref(false)
const emptyProof = { password: '', code: '', target_id: null, target_password: '', target_code: '', recovery_code: '' }
const proof = reactive({ ...emptyProof })

const candidates = computed(() => (options.value?.candidates ?? []).map(account => ({
    title: `${account.school} · ${account.email}`,
    value: account.id,
})))

const title = computed(() => ({
    connect: 'Schulkonto verbinden',
    separate: 'Eigenen App-Eintrag einrichten',
    replace: 'Gemeinsamen App-Eintrag ersetzen',
})[operation.value])

onMounted(async () => {
    try {
        options.value = await userStore.personalAuthenticatorOptions()
    } catch {
        options.value = null
    }
})

function open(action) {
    error.value = ''
    operation.value = action
}

async function close() {
    if (busy.value) return

    if (setup.value) {
        busy.value = true
        try {
            await userStore.cancelPersonalAuthenticatorSetup()
        } catch (requestError) {
            error.value = requestError.response?.data?.message || 'Die Einrichtung konnte nicht abgebrochen werden.'
            return
        } finally {
            busy.value = false
        }
    }

    reset()
}

function reset() {
    operation.value = null
    setup.value = null
    useRecoveryCode.value = false
    Object.assign(proof, emptyProof)
}

async function submit() {
    if (busy.value) return

    busy.value = true
    error.value = ''
    try {
        if (setup.value) {
            await userStore.finishPersonalAuthenticatorSetup(proof.code)
        } else if (operation.value === 'connect') {
            const { recovery_code, ...connectionProof } = proof
            await userStore.connectPersonalAuthenticator(connectionProof)
        } else {
            setup.value = await userStore.beginPersonalAuthenticatorSetup({
                operation: operation.value,
                password: proof.password,
                ...(useRecoveryCode.value ? { recovery_code: proof.recovery_code.trim() } : { code: proof.code }),
            })
            Object.assign(proof, emptyProof)
            return
        }
        reset()
        window.location.assign(login.url())
    } catch (requestError) {
        const response = requestError.response
        error.value = response?.status === 429
            ? 'Zu viele Versuche. Warten Sie kurz und verwenden Sie einen neuen App-Code.'
            : Object.values(response?.data?.errors || {})[0]?.[0]
                || response?.data?.message
                || 'Die Änderung konnte nicht gespeichert werden.'
        proof.code = ''
        proof.target_code = ''
        proof.recovery_code = ''
    } finally {
        busy.value = false
    }
}
</script>

<style scoped>
.authenticator-qr {
    width: fit-content;
    background: white;
}

.authenticator-qr :deep(svg) {
    display: block;
    height: auto;
    max-width: 100%;
}
</style>

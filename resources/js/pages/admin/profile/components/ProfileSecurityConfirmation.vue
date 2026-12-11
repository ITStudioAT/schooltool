<template>
    <v-dialog :model-value="modelValue" persistent max-width="460">
        <v-card rounded="xl">
            <v-card-title class="pt-5 px-5">{{ title }}</v-card-title>
            <v-form @submit.prevent="submit">
                <v-card-text class="px-5">
                    <slot />
                    <v-text-field
                        v-if="!factor"
                        v-model="password"
                        label="Aktuelles Kennwort"
                        type="password"
                        autocomplete="current-password"
                        autofocus />
                    <p v-else-if="factor === 'passkey'">Bestätigen Sie mit Ihrem Passkey.</p>
                    <v-text-field
                        v-else
                        v-model="code"
                        :label="factor === 'email' ? 'Code von Ihrer bisherigen 2FA-E-Mail-Adresse' : 'Code aus der Authenticator-App'"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="6"
                        autofocus />
                    <p v-if="errorMessage" class="text-error" role="alert">{{ errorMessage }}</p>
                </v-card-text>
                <v-card-actions class="px-5 pb-5">
                    <v-spacer />
                    <v-btn variant="text" :disabled="submitting" @click="close">Abbrechen</v-btn>
                    <v-btn type="submit" color="primary" variant="flat" :loading="submitting" :disabled="!canSubmit">
                        Bestätigen
                    </v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useUserStore } from '@/stores/admin/UserStore'
import { assertPasskey } from '@/helpers/adminPasskeys'

const props = defineProps({
    modelValue: Boolean,
    purpose: { type: String, required: true },
    targetId: { type: Number, default: null },
    context: { type: Object, default: null },
    title: { type: String, default: 'Sicherheitsänderung bestätigen' },
})
const emit = defineEmits(['update:modelValue', 'confirmed'])
const userStore = useUserStore()
const password = ref('')
const code = ref('')
const factor = ref('')
const errorMessage = ref('')
const submitting = ref(false)
const options = ref(null)
const canSubmit = computed(() => factor.value === 'passkey' || (factor.value ? /^\d{6}$/.test(code.value) : Boolean(password.value)))

watch(() => props.modelValue, (open) => {
    if (!open) clearFields()
})

function clearFields() {
    password.value = ''
    code.value = ''
    factor.value = ''
    options.value = null
    errorMessage.value = ''
}

function close() {
    clearFields()
    emit('update:modelValue', false)
}

async function submit() {
    if (!canSubmit.value || submitting.value) return

    submitting.value = true
    errorMessage.value = ''
    try {
        const args = [props.purpose, password.value, code.value || null, props.targetId, props.context]
        if (factor.value === 'passkey') args.push(await assertPasskey(options.value))
        const result = await userStore.confirmProfileSecurity(...args)
        if (result.confirmed) {
            close()
            emit('confirmed')
        } else {
            factor.value = result.factor
            options.value = result.options || null
        }
    } catch (error) {
        const response = error.response?.data
        if (factor.value === 'passkey') {
            factor.value = ''
            options.value = null
        }
        errorMessage.value = response?.errors?.passkey?.[0] || response?.errors?.code?.[0] || response?.errors?.password?.[0]
            || response?.message || 'Die Änderung konnte nicht bestätigt werden.'
    } finally {
        submitting.value = false
    }
}
</script>

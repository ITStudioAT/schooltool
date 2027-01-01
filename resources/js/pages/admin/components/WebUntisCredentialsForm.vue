<template>
    <form class="webuntis-credentials" autocomplete="off" @submit.prevent="submit">
        <label :for="`${fieldId}-username`">WebUntis-Benutzername</label>
        <input :id="`${fieldId}-username`" v-model="username" name="webuntis-username" maxlength="512" required
            :disabled="pending" autocapitalize="none" spellcheck="false" />
        <label :for="`${fieldId}-password`">WebUntis-Passwort</label>
        <input :id="`${fieldId}-password`" ref="passwordInput" name="webuntis-password" type="password" maxlength="512"
            required :disabled="pending" />
        <p v-if="error" class="text-body-2 text-error" role="alert">{{ error }}</p>
        <v-btn type="submit" color="primary" :disabled="pending" :loading="pending">
            Bei WebUntis anmelden
        </v-btn>
    </form>
</template>

<script setup>
import { ref, useId } from 'vue'

const props = defineProps({
    pending: Boolean,
    error: { type: String, default: '' },
})
const emit = defineEmits(['submit'])
const fieldId = useId()
const username = ref('')
const passwordInput = ref(null)

function submit() {
    const password = passwordInput.value?.value
    if (props.pending || !username.value.trim() || !password) return
    passwordInput.value.value = ''
    emit('submit', { username: username.value, password })
}
</script>

<style scoped>
.webuntis-credentials {
    display: grid;
    gap: 0.6rem;
    width: min(100%, 32rem);
}

.webuntis-credentials input {
    min-height: 48px;
    border: 1px solid rgb(var(--v-border-color), var(--v-border-opacity));
    border-radius: 4px;
    padding: 0.5rem 0.75rem;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    caret-color: currentColor;
}

.webuntis-credentials input:focus {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 1px;
}

.webuntis-credentials .v-btn {
    justify-self: start;
    margin-top: 0.4rem;
}
</style>

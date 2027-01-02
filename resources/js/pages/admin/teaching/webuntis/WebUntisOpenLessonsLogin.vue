<template>
    <section class="pa-6">
        <h1 class="text-h5 mb-4">Bei WebUntis anmelden</h1>
        <p v-if="pending" role="status">WebUntis wird abgefragt …</p>
        <WebUntisCredentialsForm
            v-if="challenge"
            :pending="pending"
            :error="error"
            @submit="submit" />
        <template v-else-if="error">
            <v-alert type="error" variant="tonal" role="alert">{{ error }}</v-alert>
            <v-btn class="mt-4" color="primary" @click="load()">Erneut abfragen</v-btn>
        </template>
    </section>
</template>

<script setup>
import axios from 'axios'
import { nextTick, onMounted, ref } from 'vue'
import { createWebUntisLoginEncryptor } from '@/helpers/webUntisLoginEncryption'
import WebUntisCredentialsForm from '@/pages/admin/components/WebUntisCredentialsForm.vue'
import { webuntisOpenLessons } from '@/routes/admin/teaching'

const props = defineProps({ courseId: Number })
const challenge = ref(null)
const pending = ref(false)
const error = ref('')
const encryptText = createWebUntisLoginEncryptor()

onMounted(() => {
    window.focus()
    if (window.opener && !window.opener.closed) {
        void load()
    } else {
        error.value = 'Öffne die Anmeldung über „Abfragen“ in Schooltool.'
    }
})

async function load() {
    if (pending.value || !window.opener || window.opener.closed) return

    pending.value = true
    error.value = ''
    try {
        const request = props.courseId ? { course_id: props.courseId } : {}
        const { data } = await axios.post(webuntisOpenLessons.url(), request, { timeout: 175_000 })
        if (data.login) {
            challenge.value = data.login
        } else {
            window.opener.postMessage({ type: 'webuntis-open-lessons', result: data }, window.location.origin)
        }
    } catch (failure) {
        challenge.value = null
        error.value = failure?.response?.data?.message || 'Die WebUntis-Einträge konnten nicht abgefragt werden.'
    } finally {
        pending.value = false
    }

    if (challenge.value) {
        await nextTick()
        document.querySelector('input[name="webuntis-username"]')?.focus()
    }
}

async function submit({ username, password }) {
    if (!challenge.value || pending.value || !window.opener || window.opener.closed) return

    pending.value = true
    error.value = ''
    try {
        const { id, key } = challenge.value
        const [encryptedUsername, encryptedPassword] = await Promise.all([
            encryptText(username, key), encryptText(password, key),
        ])
        window.opener.postMessage({
            type: 'webuntis-open-lessons-login',
            login: { id, encryptedUsername, encryptedPassword },
        }, window.location.origin)
    } catch {
        pending.value = false
        error.value = 'Die WebUntis-Eingaben konnten nicht sicher übergeben werden.'
    }
}
</script>

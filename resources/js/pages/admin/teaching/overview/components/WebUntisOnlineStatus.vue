<template>
    <v-alert v-if="status.state !== 'idle'" :type="alertType" variant="tonal" role="status">
        {{ status.message }}
    </v-alert>
    <div v-if="status.login" class="webuntis-login">
        <p class="text-body-2 mb-2">Klicke in die Anmeldeansicht und melde dich bei WebUntis an.</p>
        <p v-if="inputError" class="text-body-2 text-error mb-2" role="alert">{{ inputError }}</p>
        <img
            :src="`data:image/jpeg;base64,${status.login.image}`"
            class="webuntis-login-screen"
            alt="WebUntis-Anmeldeansicht"
            tabindex="0"
            @click="clickScreen"
            @focus="keyboard?.focus({ preventScroll: true })" />
        <textarea
            ref="keyboard"
            class="d-sr-only"
            aria-label="Tastatur für die WebUntis-Anmeldung"
            autocomplete="off"
            spellcheck="false"
            @beforeinput="typeText"
            @keydown="sendKey"
            @paste="pasteText"></textarea>
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { webuntisStoffInput, webuntisStoffStatus } from '@/routes/admin/teaching'

const props = defineProps({
    courseDateId: { type: Number, required: true },
    started: { type: Object, default: null },
})

const status = ref({ state: 'idle' })
const keyboard = ref(null)
const inputError = ref('')
const alertType = computed(() => {
    if (status.value.state === 'saved') return 'success'
    if (['failed', 'login_required'].includes(status.value.state)) return 'warning'
    return 'info'
})
const controlKeys = new Set([
    'Tab', 'Shift+Tab', 'Enter', 'Escape', 'Backspace', 'Delete', 'Home', 'End',
    'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Space', 'ControlOrMeta+a',
])
let timer
let generation = 0
let operations = Promise.resolve()
let publicKey
let importedKey

function sequential(action) {
    const pending = operations.then(action)
    operations = pending.catch(() => {})
    return pending
}

function startPolling(value) {
    clearTimeout(timer)
    const revision = ++generation
    status.value = value || { state: 'idle' }
    inputError.value = ''
    void refresh(revision)
}

async function refresh(revision) {
    try {
        const { data } = await sequential(() => axios.get(webuntisStoffStatus.url(props.courseDateId), {
            params: { frame: 1 },
        }))
        if (generation !== revision) return
        status.value = data
    } catch {
        if (generation !== revision) return
    }

    if (['checking', 'queued', 'running'].includes(status.value.state)) {
        timer = setTimeout(() => refresh(revision), status.value.login ? 750 : 1500)
    }
}

function send(action) {
    const id = status.value.id
    void sequential(() => postInput(id, action)).catch(() => showInputError(id))
}

async function postInput(id, action) {
    if (!id || status.value.id !== id || !status.value.login) return
    await axios.post(webuntisStoffInput.url(props.courseDateId), { id, ...action })
    inputError.value = ''
}

function showInputError(id) {
    if (status.value.id === id && status.value.login) {
        inputError.value = 'Die Eingabe konnte nicht bestätigt werden. Bitte prüfe die Anmeldeansicht.'
    }
}

function clickScreen(event) {
    const bounds = event.currentTarget.getBoundingClientRect()
    const { width, height } = status.value.login
    send({
        type: 'click',
        x: Math.min(width - 1, Math.max(0, Math.floor((event.clientX - bounds.left) * width / bounds.width))),
        y: Math.min(height - 1, Math.max(0, Math.floor((event.clientY - bounds.top) * height / bounds.height))),
    })
    keyboard.value?.focus({ preventScroll: true })
}

function sendKey(event) {
    let key = event.key
    if (key === ' ' || event.isComposing) return
    if ((event.ctrlKey || event.metaKey) && key.toLowerCase() === 'a') key = 'ControlOrMeta+a'
    else if (event.ctrlKey || event.metaKey || event.altKey) return
    else if (key === 'Tab' && event.shiftKey) key = 'Shift+Tab'
    if (!controlKeys.has(key)) return
    event.preventDefault()
    send({ type: 'key', key })
}

function sendText(text) {
    const { id, login } = status.value
    if (!id || !login || !text || text.length > 1500) return

    void sequential(async () => {
        if (status.value.id !== id) return

        const encoder = new TextEncoder()
        if (publicKey !== login.key) {
            publicKey = login.key
            const keyData = Uint8Array.from(atob(publicKey), character => character.charCodeAt(0))
            importedKey = crypto.subtle.importKey('spki', keyData, { name: 'RSA-OAEP', hash: 'SHA-256' }, false, ['encrypt'])
        }
        const key = await importedKey
        const characters = Array.from(text)
        for (let offset = 0; offset < characters.length && status.value.id === id; offset += 40) {
            const chunk = encoder.encode(characters.slice(offset, offset + 40).join(''))
            const encrypted = await crypto.subtle.encrypt('RSA-OAEP', key, chunk)
            await postInput(id, { type: 'text', encrypted: btoa(String.fromCharCode(...new Uint8Array(encrypted))) })
        }
    }).catch(() => showInputError(id))
}

function typeText(event) {
    event.preventDefault()
    if (event.data) sendText(event.data)
}

function pasteText(event) {
    event.preventDefault()
    sendText(event.clipboardData?.getData('text') || '')
}

onMounted(() => startPolling(props.started))
watch(() => props.started, startPolling)
onUnmounted(() => {
    generation++
    clearTimeout(timer)
})
</script>

<style scoped>
.webuntis-login-screen {
    display: block;
    width: 100%;
    height: auto;
    max-height: 60vh;
    object-fit: fill;
    cursor: pointer;
    border: 1px solid rgb(var(--v-border-color), var(--v-border-opacity));
}
</style>

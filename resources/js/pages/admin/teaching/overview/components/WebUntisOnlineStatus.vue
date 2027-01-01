<template>
    <section v-if="status.state !== 'idle'" :class="{ 'webuntis-window': loginWindow }">
        <h1 v-if="loginWindow" class="text-h6 mb-3">Bei WebUntis anmelden</h1>
        <v-alert v-if="!loginWindow || !status.login" :type="alertType" variant="tonal" role="status">
            {{ statusMessage }}
        </v-alert>
        <v-btn
            v-if="loginUrl"
            :href="loginUrl"
            target="_blank"
            rel="noopener"
            class="mt-3"
            color="primary"
            @click="openLoginWindow">
            WebUntis-Anmeldung öffnen
        </v-btn>
        <div v-if="loginWindow && status.login" class="mt-3">
            <p class="text-body-2 mb-2">Klicke in ein Anmeldefeld und gib deine WebUntis-Zugangsdaten ein.</p>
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
        <v-btn v-if="loginWindow && status.state !== 'checking'" class="mt-3" @click="closeLoginWindow">
            Fenster schließen
        </v-btn>
    </section>
</template>

<script setup>
import axios from 'axios'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { webuntisStoffInput, webuntisStoffLogin, webuntisStoffStatus } from '@/routes/admin/teaching'

const props = defineProps({
    courseDateId: { type: Number, required: true },
    started: { type: Object, default: null },
    operation: { type: String, default: '' },
})
const emit = defineEmits(['checking'])

const loginWindow = computed(() => Boolean(props.operation))
const status = ref(initialStatus())
const keyboard = ref(null)
const inputError = ref('')
const checking = computed(() => status.value.state === 'checking' && !status.value.loginReady)
const loginUrl = computed(() => {
    if (loginWindow.value || status.value.state !== 'checking' || !status.value.loginReady || !status.value.id) return ''
    return webuntisStoffLogin.url(props.courseDateId, { query: { operation: status.value.id } })
})
const statusMessage = computed(() => {
    if (status.value.state === 'checking' && status.value.loginReady) {
        if (!loginWindow.value) return 'Bitte melde dich im WebUntis-Fenster an.'
        return 'Die WebUntis-Anmeldeansicht wird geladen.'
    }
    return status.value.message
})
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

function initialStatus() {
    return props.operation ? { state: 'checking', message: 'Die WebUntis-Anmeldeansicht wird geladen.' } : { state: 'idle' }
}

function openLoginWindow(event) {
    const popup = window.open('', '_blank', 'popup,width=1160,height=940')
    if (!popup) return

    event.preventDefault()
    popup.opener = null
    popup.location.replace(new URL(loginUrl.value, window.location.origin).href)
}

function closeLoginWindow() {
    window.close()
}

function sequential(action) {
    const pending = operations.then(action)
    operations = pending.catch(() => {})
    return pending
}

function startPolling(value) {
    clearTimeout(timer)
    const revision = ++generation
    status.value = value || initialStatus()
    inputError.value = ''
    void refresh(revision)
}

async function refresh(revision) {
    try {
        const { data } = await sequential(() => axios.get(webuntisStoffStatus.url(props.courseDateId), {
            params: { frame: loginWindow.value ? 1 : 0 },
        }))
        if (generation !== revision) return
        status.value = loginWindow.value && data.id !== props.operation
            ? { state: 'failed', message: 'Diese WebUntis-Anmeldung ist nicht mehr aktiv.' }
            : data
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
watch(checking, active => emit('checking', active), { immediate: true })
onUnmounted(() => {
    generation++
    clearTimeout(timer)
})
</script>

<style scoped>
.webuntis-window {
    width: min(100%, 1120px);
    margin-inline: auto;
    padding: 1rem;
}

.webuntis-login-screen {
    display: block;
    width: min(100%, 1024px, max(320px, calc((100vh - 10rem) * 4 / 3)));
    height: auto;
    margin-inline: auto;
    cursor: pointer;
    border: 1px solid rgb(var(--v-border-color), var(--v-border-opacity));
}
</style>

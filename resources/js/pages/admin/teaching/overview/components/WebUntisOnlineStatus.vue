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
        <form v-if="loginWindow && status.login?.form" class="webuntis-credentials mt-4" autocomplete="off" @submit.prevent="submitCredentials">
            <label for="webuntis-username">WebUntis-Benutzername</label>
            <input id="webuntis-username" v-model="username" name="webuntis-username" maxlength="512" required
                :disabled="credentialPending" autocapitalize="none" spellcheck="false" />
            <label for="webuntis-password">WebUntis-Passwort</label>
            <input id="webuntis-password" name="webuntis-password" type="password" maxlength="512" required :disabled="credentialPending" />
            <p v-if="inputError || (status.login.retry && !credentialPending)" class="text-body-2 text-error" role="alert">
                {{ inputError || 'WebUntis hat die Anmeldung noch nicht bestätigt. Bitte prüfe deine Eingaben und versuche es erneut.' }}
            </p>
            <v-btn type="submit" color="primary" :disabled="credentialPending" :loading="credentialPending">
                Bei WebUntis anmelden
            </v-btn>
        </form>
        <div v-else-if="loginWindow && status.login?.image" class="mt-3">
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
const emit = defineEmits(['busy', 'queued', 'saved'])

const loginWindow = computed(() => Boolean(props.operation))
const status = ref(initialStatus())
const keyboard = ref(null)
const inputError = ref('')
const username = ref('')
const sendingCredentials = ref(false)
const credentialPending = computed(() => sendingCredentials.value || Boolean(status.value.login?.pending))
const busy = computed(() => ['queued', 'running'].includes(status.value.state)
    || (status.value.state === 'checking' && !status.value.loginReady))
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
            params: loginWindow.value ? { frame: 1, preferForm: 1 } : { frame: 0 },
        }))
        if (generation !== revision) return
        status.value = loginWindow.value && data.id !== props.operation
            ? { state: 'failed', message: 'Diese WebUntis-Anmeldung ist nicht mehr aktiv.' }
            : data
        if (!loginWindow.value && data.id && data.id === props.started?.id) {
            if (['queued', 'running'].includes(data.state)) emit('queued', data.id)
            if (data.state === 'saved') emit('saved', data.id)
        }
    } catch {
        if (generation !== revision) return
    }

    if (['checking', 'queued', 'running'].includes(status.value.state)) {
        const delay = status.value.login?.image ? 1000 : !loginWindow.value && status.value.loginReady ? 2500 : 1500
        timer = setTimeout(() => refresh(revision), delay)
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

async function encryptText(text, loginKey) {
    if (publicKey !== loginKey) {
        publicKey = loginKey
        const keyData = Uint8Array.from(atob(publicKey), character => character.charCodeAt(0))
        importedKey = crypto.subtle.importKey('spki', keyData, { name: 'RSA-OAEP', hash: 'SHA-256' }, false, ['encrypt'])
    }
    const key = await importedKey
    const bytes = new TextEncoder().encode(text)
    const ciphertexts = []
    try {
        for (let offset = 0; offset < bytes.length; offset += 160) {
            const encrypted = await crypto.subtle.encrypt('RSA-OAEP', key, bytes.subarray(offset, offset + 160))
            ciphertexts.push(btoa(String.fromCharCode(...new Uint8Array(encrypted))))
        }
    } finally {
        bytes.fill(0)
    }
    return ciphertexts
}

function submitCredentials(event) {
    const { id, login } = status.value
    if (!id || !login?.form || credentialPending.value) return

    const passwordInput = event.currentTarget.querySelector('input[type="password"]')
    const password = passwordInput.value
    if (!username.value.trim() || !password) return
    passwordInput.value = ''
    sendingCredentials.value = true
    inputError.value = ''

    const enteredUsername = username.value
    void sequential(async () => {
        const [encryptedUsername, encryptedPassword] = await Promise.all([
            encryptText(enteredUsername, login.key), encryptText(password, login.key),
        ])
        await postInput(id, { type: 'credentials', encryptedUsername, encryptedPassword })
        if (status.value.id === id && status.value.login?.form) {
            status.value.login.pending = true
        }
    }).catch(() => showInputError(id)).finally(() => { sendingCredentials.value = false })
}

function sendText(text) {
    const { id, login } = status.value
    if (!id || !login?.image || !text || text.length > 1500) return

    void sequential(async () => {
        if (status.value.id !== id) return
        const characters = Array.from(text)
        for (let offset = 0; offset < characters.length && status.value.id === id; offset += 40) {
            const part = characters.slice(offset, offset + 40).join('')
            const [encrypted] = await encryptText(part, login.key)
            await postInput(id, { type: 'text', encrypted })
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
watch(busy, active => emit('busy', active), { immediate: true })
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

.webuntis-login-screen {
    display: block;
    width: min(100%, 1024px, max(320px, calc((100vh - 10rem) * 4 / 3)));
    height: auto;
    margin-inline: auto;
    cursor: pointer;
    border: 1px solid rgb(var(--v-border-color), var(--v-border-opacity));
}
</style>

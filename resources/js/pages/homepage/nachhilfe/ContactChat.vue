<template>
    <div class="nh-stack">
        <div v-if="contact.peer" class="nh-peer">
            <div>
                <h3>{{ contact.peer.name }}</h3>
                <p>{{ contact.peer.email }}</p>
            </div>
            <a v-if="contact.peer.email" class="nh-btn nh-plain"
                :href="'mailto:' + encodeURIComponent(contact.peer.email).replace('%40', '@')">
                <v-icon icon="mdi-email-outline" aria-hidden="true" />
                E-Mail
            </a>
        </div>

        <div ref="thread" class="nh-thread" role="log" aria-label="Nachrichten" tabindex="0">
            <button v-if="hasMore" type="button" class="nh-btn nh-plain" :disabled="loading"
                @click="load(true)">Ältere Nachrichten</button>
            <div v-if="!messages.length && !loadError" class="nh-chat-start">
                <p v-if="loading && !loaded">Lade Nachrichten …</p>
                <template v-else>
                    <p>Wer schreibt zuerst?</p>
                    <button v-if="!draft && !sending" type="button" class="nh-btn nh-plain" @click="startConversation">
                        {{ contact.role === 'provider' ? 'Nach dem Thema fragen' : 'Termin anfragen' }}
                    </button>
                </template>
            </div>
            <div v-for="message in messages" :key="message.id" class="nh-message" :class="{ 'is-mine': message.mine }">
                <span class="nh-sr">{{ message.mine ? 'Du' : contact.peer?.name }}</span>
                <p>{{ message.body }}</p>
                <time :datetime="message.created_at">{{ dateLabel(message.created_at, true) }}</time>
            </div>
        </div>
        <p v-if="loadError || sendError" class="nh-notice nh-error" role="alert">{{ sendError || loadError }}</p>
        <form class="nh-composer" @submit.prevent="send">
            <textarea ref="composer" v-model="draft" required maxlength="1500" rows="2" placeholder="Deine Nachricht …"
                aria-label="Deine Nachricht" :readonly="sending" @keydown.enter.exact="handleEnter" />
            <button type="submit" class="nh-btn nh-primary nh-icon" :disabled="sending || !draft.trim()"
                aria-label="Nachricht senden">
                <v-icon icon="mdi-send" aria-hidden="true" />
            </button>
        </form>
    </div>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import api from '@/actions/App/Http/Controllers/Homepage/PeerTutoringController'
import { actionError, dateLabel } from './presentation'

const props = defineProps({
    school: { type: String, required: true },
    contact: { type: Object, required: true },
})
const emit = defineEmits(['stale'])

const params = { school: encodeURIComponent(props.school), contact: props.contact.id }
const thread = ref(null)
const composer = ref(null)
const loaded = ref(false)
const messages = ref([])
const hasMore = ref(false)
const draft = ref('')
const loading = ref(false)
const sending = ref(false)
const loadError = ref('')
const sendError = ref('')
let lastAttempt
let timer
let revision = 0
let disposed = false

function startConversation() {
    draft.value = props.contact.role === 'provider'
        ? 'Hi! Bei welchem Thema brauchst du gerade Hilfe?'
        : 'Hi! Wann hättest du Zeit für unsere erste Stunde?'
    nextTick(() => composer.value?.focus())
}

function failure(error, field) {
    if ([401, 403, 404, 409, 410, 419].includes(error.response?.status)) {
        emit('stale', error)
        return
    }
    field.value = actionError(error)
}

async function load(older = false) {
    const current = ++revision
    loading.value = true
    try {
        const options = older ? { query: { before: messages.value[0].id } } : {}
        const { data } = await axios.get(api.messages.url(params, options))
        if (current !== revision) return

        const box = thread.value
        const height = box.scrollHeight
        const nearEnd = height - box.scrollTop - box.clientHeight < 70
        const incoming = data.messages
        loaded.value = true
        // Keep pages the reader already opened when the latest page still overlaps them.
        const first = messages.value.findIndex(message => message.id === incoming[0]?.id)
        if (older) {
            messages.value = [...incoming, ...messages.value]
        } else {
            messages.value = [...messages.value.slice(0, Math.max(first, 0)), ...incoming]
        }
        if (older || first <= 0) hasMore.value = Boolean(data.has_more && messages.value.length)
        loadError.value = ''
        await nextTick()
        if (current !== revision) return
        if (older) box.scrollTop += box.scrollHeight - height
        else if (nearEnd) box.scrollTop = box.scrollHeight
    } catch (error) {
        if (current === revision) failure(error, loadError)
    } finally {
        if (current === revision) loading.value = false
    }
}

function handleEnter(event) {
    if (event.isComposing) return
    event.preventDefault()
    send()
}

async function send() {
    const body = draft.value.trim()
    if (sending.value || !body) return
    sending.value = true
    sendError.value = ''
    try {
        if (body !== lastAttempt?.body) lastAttempt = { body, client_id: crypto.randomUUID?.() }
        await axios.post(api.send.url(params), lastAttempt)
        if (disposed) return
        draft.value = ''
        lastAttempt = null
        thread.value.scrollTop = thread.value.scrollHeight
        await load()
    } catch (error) {
        if (!disposed) failure(error, sendError)
    } finally {
        if (!disposed) sending.value = false
    }
}

function poll() {
    if (!document.hidden && !loading.value && !sending.value) load()
}

onMounted(() => {
    load()
    timer = setInterval(poll, 8000)
    document.addEventListener('visibilitychange', poll)
})

onBeforeUnmount(() => {
    disposed = true
    revision++
    clearInterval(timer)
    document.removeEventListener('visibilitychange', poll)
})
</script>

<style scoped>
.nh-peer, .nh-composer { display: flex; align-items: center; gap: 12px; }
.nh-peer { justify-content: space-between; }
.nh-peer p { font-size: .9rem; color: var(--nh-muted); }
.nh-peer .nh-btn { flex-shrink: 0; }
@media (max-width: 420px) {
    .nh-peer { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px; }
    .nh-peer > div { display: contents; }
    .nh-peer p { grid-column: 1 / -1; }
    .nh-peer .nh-btn { grid-column: 2; grid-row: 1; padding-inline: 10px; }
}
.nh-thread {
    display: flex;
    flex-direction: column;
    gap: 9px;
    height: clamp(160px, 36dvh, 380px);
    padding: 14px;
    border-radius: 18px;
    background: #f3f1fa;
    overflow-y: auto;
    overscroll-behavior: contain;
    overflow-anchor: none;
}
.nh-thread > * { flex-shrink: 0; }
.nh-message {
    align-self: flex-start;
    max-width: 88%;
    background: white;
    padding: 10px 14px 7px;
    border-radius: 16px 16px 16px 3px;
}
.nh-message p { white-space: pre-wrap; }
.nh-message time { display: block; text-align: right; font-size: .72rem; color: var(--nh-muted); }
.nh-message.is-mine {
    align-self: flex-end;
    border-radius: 16px 16px 3px 16px;
    background: var(--nh-violet);
    color: #fff;
}
.nh-message.is-mine time { color: #eee8ff; }
.nh-chat-start { display: grid; gap: 10px; margin: auto; text-align: center; color: var(--nh-muted); }
</style>

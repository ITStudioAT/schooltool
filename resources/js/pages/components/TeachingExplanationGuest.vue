<template>
    <v-app>
        <main class="guest-explanations">
            <header v-if="items.length">
                <h1>Freigegebene Erklärungen</h1>
                <label v-if="items.length > 1">
                    Erklärung auswählen
                    <select :value="selected" @change="selectExplanation($event.target.value)">
                        <optgroup v-for="(entries, category) in groupedItems" :key="category" :label="category">
                            <option v-for="item in entries" :key="item.key" :value="item.key">{{ item.title }}</option>
                        </optgroup>
                    </select>
                </label>
            </header>
            <p v-if="unavailable" role="alert">Dieser Gastlink ist ungültig, abgelaufen oder wurde widerrufen.</p>
            <p v-else-if="!component" role="status">Erklärung wird geladen …</p>
            <component :is="component" v-else :key="selected" v-bind="componentProps" />
        </main>
    </v-app>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { show } from '@/actions/App/Http/Controllers/TeachingExplanationGuestController'
import { teachingExplanationComponent } from '@/helpers/teachingExplanations'

const items = ref([])
const selected = ref('')
const unavailable = ref(false)
const token = window.location.hash.slice(1)
const groupedItems = computed(() => Object.groupBy(items.value, item => item.category))
const component = computed(() => teachingExplanationComponent(selected.value))
const componentProps = computed(() => {
    if (selected.value === 'database-fundamentals') return { standalone: true }
    if (selected.value === 'book-queries') return { guest: true }
    return {}
})
let timer
let request
let pendingSelection = ''

function clearAccess() {
    items.value = []
    selected.value = ''
    unavailable.value = true
}

async function load() {
    clearTimeout(timer)
    request?.abort()
    if (!/^[A-Za-z0-9]{48}$/.test(token)) {
        clearAccess()
        return
    }

    const activeRequest = new AbortController()
    request = activeRequest
    try {
        const response = await fetch(show.url(), {
            headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
            credentials: 'omit',
            cache: 'no-store',
            referrerPolicy: 'no-referrer',
            signal: activeRequest.signal,
        })
        if (!response.ok) throw new Error('Gastlink nicht verfügbar')
        const data = await response.json()
        if (activeRequest.signal.aborted) return
        const remaining = data.expires_in * 1000
        const allowed = data.explanations.filter(item => teachingExplanationComponent(item.key))
        if (!(remaining > 0) || !allowed.length) {
            clearAccess()
            return
        }
        items.value = allowed
        const preferred = pendingSelection || selected.value
        selected.value = allowed.some(item => item.key === preferred) ? preferred : allowed[0].key
        pendingSelection = ''
        unavailable.value = false
        timer = setTimeout(remaining <= 30_000 ? clearAccess : load, Math.min(remaining, 30_000))
    } catch (error) {
        if (!activeRequest.signal.aborted) clearAccess()
    }
}

function selectExplanation(key) {
    pendingSelection = key
    selected.value = ''
    void load()
}

function checkWhenVisible() {
    if (document.visibilityState === 'visible') void load()
}

onMounted(() => {
    void load()
    document.addEventListener('visibilitychange', checkWhenVisible)
})
onUnmounted(() => {
    clearTimeout(timer)
    request?.abort()
    document.removeEventListener('visibilitychange', checkWhenVisible)
})
</script>

<style scoped>
.guest-explanations { width: min(100%, 1280px); margin-inline: auto; padding: clamp(16px, 3vw, 36px); }
.guest-explanations header { margin-block-end: 20px; }
.guest-explanations h1 { font-size: clamp(1.35rem, 3vw, 1.8rem); margin-block-end: 10px; }
.guest-explanations label { display: grid; gap: 4px; max-width: 36rem; }
.guest-explanations select { min-height: 44px; padding: 6px 12px; border: 1px solid #879bb0; border-radius: 6px; background: white; }
</style>

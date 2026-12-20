<template>
    <div class="explanation-access">
        <v-btn variant="outlined" prepend-icon="mdi-share-variant-outline" @click="open">Freigaben</v-btn>
        <v-dialog v-model="opened" max-width="720" aria-labelledby="explanation-access-title">
            <v-card>
                <v-card-title id="explanation-access-title">Interaktive Erklärungen freigeben</v-card-title>
                <v-card-text class="access-form">
                    <p v-if="loading" role="status">Freigaben werden geladen …</p>
                    <template v-else-if="visibleCatalog.length">
                        <div class="access-actions" role="group" aria-label="Art der Freigabe">
                            <v-btn :variant="mode === 'course' ? 'flat' : 'outlined'" :aria-pressed="mode === 'course'"
                                @click="mode = 'course'">Für Unterricht bereitstellen</v-btn>
                            <v-btn :variant="mode === 'guest' ? 'flat' : 'outlined'" :aria-pressed="mode === 'guest'"
                                @click="mode = 'guest'">Gastlink erstellen</v-btn>
                        </div>
                        <div class="access-catalog">
                            <fieldset v-for="(items, category) in grouped" :key="category">
                                <legend>{{ category }}</legend>
                                <label v-if="items.length > 1">
                                    <input type="checkbox" :checked="items.every(item => selection.includes(item.key))"
                                        :indeterminate="items.some(item => selection.includes(item.key)) && !items.every(item => selection.includes(item.key))"
                                        @change="toggleCategory(items, $event.target.checked)">
                                    Ganze Kategorie
                                </label>
                                <label v-for="item in items" :key="item.key">
                                    <input v-model="selection" type="checkbox" :value="item.key">
                                    {{ item.title }}
                                </label>
                            </fieldset>
                        </div>
                        <form v-if="mode === 'course'" class="access-fields" @submit.prevent="assign">
                            <label>Kurs
                                <select v-model="courseId">
                                    <option value="">Kurs auswählen</option>
                                    <option v-for="course in courses" :key="course.id" :value="course.id">{{ course.title }}</option>
                                </select>
                            </label>
                            <label>Kurstermin
                                <select v-model="dateId" :disabled="!dates.length">
                                    <option value="">{{ loadingDates ? 'Termine werden geladen …' : 'Termin auswählen' }}</option>
                                    <option v-for="entry in dates" :key="entry.id" :value="entry.id">
                                        {{ formatDate(entry.date) }}{{ entry.hours?.length ? ` · ${entry.hours.join(', ')}. Std.` : '' }}
                                    </option>
                                </select>
                            </label>
                            <v-btn type="submit" color="primary" :disabled="saving || !selection.length || !dateId">Am Termin bereitstellen</v-btn>
                        </form>
                        <template v-else-if="guestAvailable">
                            <form class="access-fields" @submit.prevent="createGuestLink">
                                <label>Gültig für (Stunden)
                                    <input v-model.number="validHours" type="number" min="1" max="720" required>
                                </label>
                                <v-btn type="submit" color="primary" :disabled="saving || !selection.length">Link erstellen</v-btn>
                            </form>
                            <div v-if="generatedUrl" class="access-fields">
                                <label>Gastlink
                                    <input ref="linkField" :value="generatedUrl" type="url" readonly @focus="$event.target.select()">
                                </label>
                                <v-btn variant="outlined" prepend-icon="mdi-content-copy" @click="copyLink">Link kopieren</v-btn>
                            </div>
                            <p v-if="generatedUrl">Kopiere den Link jetzt. Danach kannst du die Freigabe hier widerrufen.</p>
                            <section v-if="visibleLinks.length">
                                <h2>Aktive Gastlinks</h2>
                                <ul class="access-links">
                                    <li v-for="link in visibleLinks" :key="link.id">
                                        <span>{{ link.visibleKeys.map(titleFor).join(', ') }}<br>Gültig bis {{ formatDateTime(link.expires_at) }}
                                            <template v-if="link.visibleKeys.length < link.keys.length"><br>Der Widerruf gilt auch für weitere Inhalte dieses Links.</template>
                                        </span>
                                        <v-btn variant="text" color="error" :disabled="saving" @click="revoke(link.id)">Widerrufen</v-btn>
                                    </li>
                                </ul>
                            </section>
                        </template>
                        <p v-else>Gastlinks sind nach der Datenbankmigration verfügbar.</p>
                    </template>
                    <p v-if="feedback" role="status">{{ feedback }}</p>
                    <p v-if="error" role="alert">{{ error }}</p>
                </v-card-text>
                <v-card-actions class="access-actions"><v-spacer /><v-btn :disabled="saving" @click="opened = false">Schließen</v-btn></v-card-actions>
            </v-card>
        </v-dialog>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { dates as courseDates, index as catalogIndex, store as assignToCourse } from '@/actions/App/Http/Controllers/Admin/TeachingExplanationAssignmentController'
import { destroy, index as guestLinks, store as storeGuestLink } from '@/actions/App/Http/Controllers/Admin/TeachingExplanationGuestLinkController'

const props = defineProps({ explanation: String, category: String })
const opened = ref(false)
const loading = ref(false)
const saving = ref(false)
const loadingDates = ref(false)
const catalog = ref([])
const courses = ref([])
const dates = ref([])
const courseId = ref('')
const dateId = ref('')
const mode = ref('course')
const selection = ref([])
const guestAvailable = ref(false)
const links = ref([])
const validHours = ref(72)
const generatedUrl = ref('')
const generatedId = ref(null)
const linkField = ref(null)
const feedback = ref('')
const error = ref('')
const visibleCatalog = computed(() => catalog.value.filter(item => props.explanation
    ? item.key === props.explanation
    : item.category === props.category))
const grouped = computed(() => Object.groupBy(visibleCatalog.value, item => item.category))
const visibleLinks = computed(() => {
    const keys = new Set(visibleCatalog.value.map(item => item.key))
    return links.value.map(link => ({ ...link, visibleKeys: link.keys.filter(key => keys.has(key)) }))
        .filter(link => link.visibleKeys.length)
})
const dateFormat = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium' })
const dateTimeFormat = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short' })
const formatDate = value => dateFormat.format(new Date(value))
const formatDateTime = value => dateTimeFormat.format(new Date(value))
const titleFor = key => catalog.value.find(item => item.key === key)?.title ?? key

async function open() {
    opened.value = true
    loading.value = true
    catalog.value = []
    links.value = []
    selection.value = []
    courseId.value = ''
    feedback.value = ''
    error.value = ''
    generatedUrl.value = ''
    try {
        const { data } = await window.axios.get(catalogIndex.url())
        catalog.value = data.catalog
        courses.value = data.courses
        guestAvailable.value = data.guest_links_available
        selection.value = visibleCatalog.value.map(item => item.key)
        if (guestAvailable.value) links.value = (await window.axios.get(guestLinks.url())).data.links
    } catch (failure) {
        error.value = failure.response?.status === 403 ? 'Dein Konto hat keinen Zugriff auf die Freigaben.' : 'Die Freigaben konnten nicht geladen werden.'
    } finally { loading.value = false }
}

watch(courseId, async (id, _, onCleanup) => {
    const request = new AbortController()
    onCleanup(() => request.abort())
    dates.value = []
    dateId.value = ''
    loadingDates.value = Boolean(id)
    if (!id) return
    try {
        const { data } = await window.axios.get(courseDates.url(id), { signal: request.signal })
        if (!request.signal.aborted) dates.value = data.dates
    } catch {
        if (!request.signal.aborted) error.value = 'Die Kurstermine konnten nicht geladen werden.'
    } finally {
        if (!request.signal.aborted) loadingDates.value = false
    }
})

function toggleCategory(items, checked) {
    const keys = items.map(item => item.key)
    selection.value = checked ? [...new Set([...selection.value, ...keys])] : selection.value.filter(key => !keys.includes(key))
}

async function save(operation, message) {
    if (saving.value) return
    saving.value = true
    feedback.value = ''
    error.value = ''
    try {
        await operation()
        feedback.value = message
    } catch {
        error.value = 'Die Freigabe konnte nicht gespeichert werden. Prüfe die Auswahl und versuche es erneut.'
    } finally { saving.value = false }
}

function assign() {
    return save(() => window.axios.post(assignToCourse.url(courseId.value), { date_id: dateId.value, keys: selection.value }),
        'Für Schüler:innen am gewählten Kurstermin verfügbar.')
}

function createGuestLink() {
    return save(async () => {
        const { data } = await window.axios.post(storeGuestLink.url(), { keys: selection.value, valid_hours: validHours.value })
        const { url, ...link } = data
        generatedUrl.value = url
        generatedId.value = link.id
        links.value = [link, ...links.value]
    }, 'Der Gastlink ist bereit.')
}

function revoke(id) {
    return save(async () => {
        await window.axios.delete(destroy.url(id))
        links.value = links.value.filter(link => link.id !== id)
        if (id === generatedId.value) generatedUrl.value = ''
    }, 'Der Gastlink wurde widerrufen.')
}

async function copyLink() {
    try {
        await navigator.clipboard.writeText(generatedUrl.value)
        feedback.value = 'Link kopiert.'
    } catch {
        linkField.value?.focus()
        feedback.value = 'Der Link ist markiert und kann kopiert werden.'
    }
}
</script>

<style scoped>
.explanation-access { display: flex; justify-content: flex-end; }
.explanation-access :deep(.v-btn), .access-form :deep(.v-btn), .access-actions :deep(.v-btn) { min-height: 44px; }
.access-form { display: grid; gap: 16px; }
.access-actions, .access-fields { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px; }
.access-fields > label { flex: 1 1 175px; min-width: 0; display: grid; gap: 3px; }
.access-fields :is(input, select) { min-height: 44px; padding: 6px 10px; border: 1px solid #879bb0; border-radius: 6px; width: 100%; }
.access-catalog { display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(min(250px, 100%), 1fr)); max-height: 290px; overflow: auto; }
.access-catalog fieldset { display: grid; align-content: start; gap: 5px; padding: 6px 10px 10px; border: 1px solid #c8d5e5; border-radius: 6px; min-width: 0; }
.access-catalog legend { font-weight: 650; }
.access-catalog label { display: flex; align-items: baseline; gap: 8px; }
.access-links { list-style: none; }
.access-links > li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; padding-block: 4px; }
</style>

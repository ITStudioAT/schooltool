<template>
    <section class="sheet offers" aria-labelledby="offers-heading">
        <div class="top">
            <h2 id="offers-heading">Angebote</h2>
            <label class="search">
                <v-icon icon="mdi-magnify" size="21" aria-hidden="true" />
                <input v-model.trim="query" type="search" aria-label="Angebote durchsuchen" placeholder="Fach oder Thema" />
            </label>
        </div>
        <div class="filters" role="group" aria-label="Angebote filtern">
            <button v-for="tab in filters" :key="tab.key" type="button" :aria-pressed="filter === tab.key"
                @click="filter = tab.key">
                {{ tab.title }} <span :class="{ alert: tab.key === 'reported' && tab.count }">{{ tab.count }}</span>
            </button>
        </div>

        <div v-if="!results.length" class="empty">
            <v-icon :icon="empty.icon" size="34" aria-hidden="true" />
            <h3>{{ empty.title }}</h3>
            <p>{{ empty.body }}</p>
        </div>
        <article v-for="offer in results.slice(0, limit)" :key="offer.id">
            <div class="heading">
                <h3>{{ offer.subject }}</h3>
                <span v-if="offer.closed">Beendet</span>
                <span v-else-if="offer.expired">Abgelaufen</span>
                <span v-if="offer.hidden" class="locked">Gesperrt</span>
                <strong>{{ offer.price ? euro.format(offer.price) + ' / h' : 'Kostenlos' }}</strong>
            </div>
            <p class="meta">{{ offer.grades.join('., ') }}. Klasse · bis {{ date.format(new Date(offer.expires_at)) }}</p>
            <p class="description">{{ offer.description }}</p>
            <p class="meta"><v-icon icon="mdi-clock-outline" size="17" /> {{ offer.availability }}</p>

            <div v-for="report in offer.reports" :key="report.id" class="report">
                <strong><v-icon icon="mdi-flag-outline" size="18" /> Meldung vom {{ date.format(new Date(report.created_at)) }}</strong>
                <p>{{ report.reason }}</p>
                <button type="button" :disabled="busy" @click="emit('resolve', report)">
                    <v-icon icon="mdi-check" size="17" /> Als geprüft markieren
                </button>
            </div>

            <div v-if="confirm === offer.id" class="confirmation">
                <p>{{ offer.hidden
                    ? 'Bestehende Chats werden wieder zugänglich. Ein abgelaufenes oder beendetes Angebot bleibt inaktiv.'
                    : 'Das Angebot wird ausgeblendet. Auch bestehende Kontakte und Chats sind bis zur Freigabe gesperrt.' }}</p>
                <div class="buttons">
                    <button type="button" :disabled="busy" @click="confirm = null">Abbrechen</button>
                    <button type="button" class="commit" :disabled="busy" @click="emit('moderate', offer)">
                        {{ offer.hidden ? 'Jetzt freigeben' : 'Jetzt sperren' }}
                    </button>
                </div>
            </div>
            <button v-else type="button" :disabled="busy" class="moderate" @click="confirm = offer.id">
                <v-icon :icon="offer.hidden ? 'mdi-lock-open-outline' : 'mdi-lock-outline'" size="17" />
                {{ offer.hidden ? 'Sperre aufheben' : 'Angebot sperren' }}
            </button>
        </article>
        <button v-if="results.length > limit" class="more" type="button" @click="limit += 10">
            Weitere Angebote anzeigen
        </button>
    </section>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
    offers: { type: Array, required: true },
    busy: Boolean,
    enabled: Boolean,
})
const emit = defineEmits(['moderate', 'resolve'])
const query = ref('')
const filter = ref('all')
const confirm = ref(null)
const limit = ref(10)
const date = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium' })
const euro = new Intl.NumberFormat('de-AT', { style: 'currency', currency: 'EUR' })
const filters = computed(() => [
    { key: 'all', title: 'Alle', count: props.offers.length },
    { key: 'reported', title: 'Gemeldet', count: props.offers.filter(offer => offer.reports.length).length },
    { key: 'hidden', title: 'Gesperrt', count: props.offers.filter(offer => offer.hidden).length },
])
const results = computed(() => props.offers
    .filter(offer => {
        if (filter.value === 'reported' && !offer.reports.length) return false
        if (filter.value === 'hidden' && !offer.hidden) return false
        return [offer.subject, offer.description].some(text => text.toLowerCase().includes(query.value.toLowerCase()))
    })
    .sort((a, b) => b.reports.length - a.reports.length))
const empty = computed(() => {
    if (query.value) return { icon: 'mdi-magnify', title: 'Kein Treffer', body: 'Bitte Suchbegriff oder Filter ändern.' }
    if (filter.value === 'reported') return { icon: 'mdi-check-circle-outline', title: 'Alles geprüft', body: 'Es gibt keine offenen Meldungen.' }
    if (filter.value === 'hidden') return { icon: 'mdi-lock-open-outline', title: 'Keine Sperren', body: 'Derzeit ist kein Angebot gesperrt.' }
    return {
        icon: 'mdi-book-open-page-variant-outline',
        title: 'Platz fürs erste Duo',
        body: props.enabled ? 'Sobald jemand Nachhilfe anbietet, erscheint das Angebot hier.'
            : 'Nach der Aktivierung können Schülerinnen und Schüler selbst Nachhilfe anbieten.',
    }
})

watch([filter, query], () => {
    limit.value = 10
    confirm.value = null
})
watch(() => props.offers, () => { confirm.value = null })
</script>

<style scoped>
h2, h3, p { margin: 0; }
.top, .filters, .heading, .buttons, .search { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.top { justify-content: space-between; gap: 12px; }
h2 { font-size: 24px; letter-spacing: -.03em; }
h3 { font-size: 19px; line-height: 1.3; letter-spacing: -.02em; }
.search { flex-wrap: nowrap; padding: 8px 12px; border: 1px solid #c8c3d6; border-radius: 12px; color: var(--muted); }
.search:focus-within { outline: 2px solid var(--violet); }
.search input { appearance: none; border: 0; background: transparent; font: inherit; padding: 0; width: 180px; min-width: 0; color: var(--ink); outline: none; }
.filters { margin: 18px 0 4px; gap: 4px; }
button { appearance: none; border: 0; background: transparent; color: inherit; font: inherit; padding: 8px 12px; border-radius: 10px; min-height: 40px; font-size: 14px; cursor: pointer; }
button:hover { background: var(--soft); }
.filters button[aria-pressed="true"], .commit { color: white; background: var(--violet); }
.filters span { display: inline-block; padding: 0 6px; border-radius: 6px; background: #8d77d726; }
.filters [aria-pressed="true"] span { background: #ffffff2b; }
.filters .alert { color: var(--ink); background: #ffc9bd; }
.empty { padding: clamp(32px, 6vw, 72px) 0; text-align: center; }
.empty .v-icon { color: var(--violet); margin-bottom: 12px; }
.empty p { margin: 5px auto; max-width: 36ch; color: var(--muted); }
article { border-top: 1px solid var(--line); padding: 20px 0 10px; }
article:last-child { padding-bottom: 0; }
.heading strong { margin-left: auto; font-size: 14px; color: #4a2bb5; }
.heading span { font-size: 13px; font-weight: 650; color: var(--muted); }
.heading .locked { background: #f0eef5; padding: 2px 6px; border-radius: 5px; }
.meta { color: var(--muted); font-size: 14px; margin-top: 3px; }
.description, .report p { margin: 8px 0; white-space: pre-line; }
.report, .confirmation { border-radius: 12px; padding: 12px 14px; margin-top: 12px; font-size: 14px; }
.report { background: #fff0ec; color: #742d1e; }
.report button { margin-left: -6px; padding: 4px 6px; }
.report button:hover { background: #ffddd6; }
.moderate { margin-left: -12px; margin-top: 6px; color: var(--muted); }
.confirmation { background: var(--soft); }
.buttons { margin-top: 8px; justify-content: flex-end; }
.more { width: 100%; color: var(--violet); }
@media (max-width: 550px) {
    .filters button { padding: 6px; font-size: 13px; }
    .search, .search input { width: 100%; }
}
</style>

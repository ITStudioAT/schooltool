<template>
    <div v-if="review" class="absence-evidence py-2">
        <div class="d-flex align-center flex-wrap ga-2">
            <strong v-if="review.coverage === 'partial'" class="absence-evidence__status absence-evidence__status--partial">
                Teilweise abgedeckt
            </strong>
            <span class="text-caption">Belege abgeglichen {{ formatDate(review.checked_at) }}</span>
        </div>
        <p class="text-body-2 mt-1">
            {{ review.webuntis_status === 'open' ? 'WebUntis führt die Fehlzeit als offen.' : 'Die Fehlzeit ist in Schooltool offen.' }}
            {{ review.reason }}
        </p>
        <p v-if="review.uncovered_intervals?.length" class="text-body-2">
            Offen bleibt {{ review.uncovered_intervals.map(formatInterval).join(', ') }}.
        </p>

        <div v-for="group in messageGroups" :key="group.label" class="mt-2">
            <h4 class="text-body-2 font-weight-bold">{{ group.label }}</h4>
            <article v-for="message in group.messages" :key="message.id" class="absence-evidence__message">
                <p class="font-weight-medium">{{ message.subject || '(Ohne Betreff)' }}</p>
                <p class="text-caption">{{ message.source === 'webuntis' ? 'WebUntis' : 'E-Mail' }} · {{ message.sender || 'Absender unbekannt' }} · {{ formatDate(message.date) }}</p>
                <p v-if="message.covered_intervals?.length" class="text-body-2">
                    Belegt {{ message.covered_intervals.map(formatInterval).join(', ') }}
                </p>
                <p v-else class="text-body-2">{{ message.reason }}</p>
                <details v-if="message.text" class="my-1">
                    <summary>Nachrichtentext</summary>
                    <p class="absence-evidence__body mt-1">{{ message.text }}</p>
                </details>
                <ul v-if="message.attachments.length" class="ps-5">
                    <li v-for="attachment in message.attachments" :key="attachment.id">
                        <a v-if="attachment.url" :href="attachment.url" target="_blank" rel="noopener noreferrer">{{ attachment.name }}</a>
                        <span v-else>{{ attachment.name }} · im Original prüfen</span>
                    </li>
                </ul>
                <p v-else-if="!message.attachments_checked" class="text-caption">Anhänge wurden bei diesem Abruf nicht erfasst.</p>
                <a v-if="message.original_url && (!message.attachments_checked || message.attachments.some((item) => !item.url))"
                    :href="message.original_url" target="_blank" rel="noopener noreferrer">
                    Posteingang öffnen
                </a>
            </article>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({ review: { type: Object, default: null } })
const dateFormat = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Vienna' })
const timeFormat = new Intl.DateTimeFormat('de-AT', { timeStyle: 'short', timeZone: 'Europe/Vienna' })
const dayFormat = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeZone: 'Europe/Vienna' })
const messageGroups = computed(() => [
    { label: 'Passende Belege', messages: props.review?.evidence ?? [] },
    { label: 'Mögliche Belege zur Klärung', messages: props.review?.candidates ?? [] },
].filter((group) => group.messages.length))

function formatDate(value) {
    return dateFormat.format(new Date(value))
}

function formatInterval({ from, until }) {
    const start = new Date(from)
    const end = new Date(until)
    const formatter = dayFormat.format(start) === dayFormat.format(end) ? timeFormat : dateFormat
    return `${formatter.format(start)}–${formatter.format(end)}`
}
</script>

<style scoped>
.absence-evidence__status {
    border-radius: 0.35rem;
    background: var(--v4-teaching-tint, #edf2f7);
    padding: 2px 8px;
}

.absence-evidence__status--partial { background: #fff1d9; color: #664413; }

.absence-evidence__message {
    border-top: 1px solid var(--v4-line, var(--admin-page-border));
    margin-top: 6px;
    padding-top: 6px;
}

.absence-evidence__body {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    max-height: 18rem;
    overflow: auto;
}
</style>

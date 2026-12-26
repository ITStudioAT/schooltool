<template>
    <div>
        <div v-if="!mine && offers.length" class="nh-search">
            <label>
                <v-icon icon="mdi-magnify" aria-hidden="true" />
                <input v-model="search" type="search" aria-label="Fach oder Thema"
                    placeholder="Was möchtest du lernen?" />
            </label>
            <select v-model="grade" aria-label="Klasse">
                <option :value="null">Alle Klassen</option>
                <option v-for="number in 13" :key="number" :value="number">{{ number }}. Klasse</option>
            </select>
            <button type="button" class="nh-btn nh-plain" :aria-pressed="free" @click="free = !free">
                <v-icon :icon="free ? 'mdi-check-circle' : 'mdi-circle-outline'" aria-hidden="true" />
                Nur gratis
            </button>
        </div>

        <div v-if="results.length" class="nh-offers">
            <button v-for="item in results" :key="item.id" class="nh-offer" type="button"
                @click="$emit('open', item.id)">
                <span class="nh-between">
                    <span class="nh-glyph" :data-tone="item.id % 4">
                        <v-icon :icon="iconFor(item.subject)" size="27" aria-hidden="true" />
                    </span>
                    <span v-if="mine" class="nh-tag" :class="{ 'is-live': item.status === 'active' }">
                        {{ offerStatus[item.status] }}
                    </span>
                    <span v-else-if="item.own" class="nh-tag">Dein Angebot</span>
                    <strong class="nh-amount">{{ priceLabel(item.price) }}</strong>
                </span>
                <strong class="nh-subject">{{ item.subject }}</strong>
                <span class="nh-meta">{{ gradeLabel(item.grades) }}</span>
                <span class="nh-blurb">{{ item.description }}</span>
                <span class="nh-meta">
                    <v-icon icon="mdi-clock-outline" size="18" aria-hidden="true" />
                    <span class="nh-availability">{{ item.availability }}</span>
                </span>
                <span class="nh-between nh-card-foot">
                    <span v-if="item.rating_count" class="nh-score">
                        <v-icon icon="mdi-star" size="18" aria-hidden="true" />
                        {{ ratingLabel(item.rating) }} ({{ item.rating_count }})
                    </span>
                    <span v-if="item.status === 'active'">Bis {{ dateLabel(item.expires_at) }}</span>
                    <span v-else>{{ offerStatus[item.status] }}</span>
                    <v-icon icon="mdi-arrow-top-right" size="22" aria-hidden="true" />
                </span>
            </button>
        </div>
        <div v-else-if="offers.length" class="nh-empty">
            <v-icon icon="mdi-magnify" size="34" aria-hidden="true" />
            <h2>Kein Treffer</h2>
            <p>Probier ein anderes Thema oder suche in allen Klassen.</p>
            <button class="nh-btn nh-plain" type="button" @click="clear">Filter zurücksetzen</button>
        </div>
        <div v-else class="nh-empty">
            <v-icon icon="mdi-lightbulb-on-outline" size="36" aria-hidden="true" />
            <h2>{{ mine ? 'Was kannst du gut erklären?' : 'Wer macht den Anfang?' }}</h2>
            <p>{{ mine
                ? 'Hier kannst du deine Angebote bearbeiten, verlängern oder beenden.'
                : 'Noch gibt es keine Angebote. Hilf jemandem aus deiner Schule bei deinem Lieblingsfach.' }}</p>
            <slot />
        </div>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { dateLabel, gradeLabel, offerStatus, priceLabel, ratingLabel } from './presentation'

const props = defineProps({ offers: { type: Array, required: true }, mine: Boolean })
defineEmits(['open'])
const search = ref('')
const grade = ref(null)
const free = ref(false)

const results = computed(() => {
    if (props.mine) return props.offers
    const terms = search.value.toLowerCase().trim().split(/\s+/)
    return props.offers.filter(item => {
        if (free.value && Number(item.price) > 0) return false
        if (grade.value && !item.grades.includes(grade.value)) return false
        const text = [item.subject, item.description, item.availability].join(' ').toLowerCase()
        return terms.every(term => text.includes(term))
    })
})

function clear() {
    search.value = ''
    grade.value = null
    free.value = false
}

function iconFor(subject) {
    if (/mathe|rechnen|geometr/i.test(subject)) return 'mdi-calculator-variant-outline'
    if (/physik|chemie|biologie/i.test(subject)) return 'mdi-atom'
    if (/englisch|französ|spanisch|italien|latein/i.test(subject)) return 'mdi-translate'
    if (/informatik|programm/i.test(subject)) return 'mdi-code-tags'
    if (/musik/i.test(subject)) return 'mdi-music-note-outline'
    return 'mdi-book-open-page-variant-outline'
}
</script>

<style scoped>
.nh-search {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 165px auto;
    gap: 12px;
    margin-bottom: 24px;
}
.nh-search label { position: relative; }
.nh-search label i { position: absolute; top: 50%; left: 16px; transform: translateY(-50%); }
.nh-search label input { padding-left: 46px; }
.nh-search .nh-btn[aria-pressed="true"] { border-color: var(--nh-ink); background: var(--nh-lime); }
.nh-offers {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
}
.nh-offer {
    display: flex;
    flex-direction: column;
    text-align: left;
    min-width: 0;
    background: white;
    padding: 22px 24px 12px;
    border: 1px solid var(--nh-line);
    border-radius: 22px;
    transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
}
.nh-offer:hover {
    transform: translateY(-3px);
    border-color: var(--nh-violet);
    box-shadow: 0 7px 0 #e4defa;
}
.nh-glyph {
    display: grid;
    place-items: center;
    width: 48px;
    height: 48px;
    border-radius: 15px;
    background: var(--nh-lime);
}
.nh-glyph[data-tone="1"] { background: #e4defa; }
.nh-glyph[data-tone="2"] { background: #ffcbbe; }
.nh-glyph[data-tone="3"] { background: #b6eedd; }
.nh-amount { margin-left: auto; font-size: 1.05rem; }
.nh-subject { margin: 18px 0 3px; font-size: 1.4rem; letter-spacing: -.035em; line-height: 1.15; }
.nh-blurb, .nh-availability {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    overflow: hidden;
}
.nh-blurb { margin: 16px 0 auto; }
.nh-meta { display: flex; align-items: center; gap: 7px; color: var(--nh-muted); font-size: .9rem; }
.nh-blurb + .nh-meta { margin-top: 20px; }
.nh-card-foot {
    padding: 12px 0 0;
    border-top: 1px solid var(--nh-line);
    margin-top: 14px;
    color: var(--nh-muted);
    font-size: .85rem;
}
.nh-card-foot > i { margin-left: auto; color: var(--nh-violet); }
.nh-score { display: inline-flex; gap: 3px; align-items: center; font-weight: bold; color: var(--nh-ink); }
.nh-score i { color: #b86000; }
@media (max-width: 960px) {
    .nh-offers { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 640px) {
    .nh-offers { grid-template-columns: 1fr; gap: 12px; }
    .nh-search { grid-template-columns: 1fr auto; gap: 8px; margin-bottom: 16px; }
    .nh-search label { grid-column: 1 / -1; }
    .nh-offer { padding: 18px 18px 12px; }
}
@media (prefers-reduced-motion: reduce) {
    .nh-offer { transition: none; }
    .nh-offer:hover { transform: none; }
}
</style>

<template>
    <section class="school-picker" aria-labelledby="homepage-school-picker-title" :aria-busy="busy">
        <h2 id="homepage-school-picker-title">Wählen Sie Ihre Schule</h2>

        <template v-if="failed">
            <p class="school-picker-message" role="alert">Die Schulauswahl konnte nicht geladen werden.</p>
            <button type="button" class="school-picker-retry" :disabled="busy" @click="$emit('retry')">
                Erneut laden
            </button>
        </template>
        <p v-else-if="!schools.length" class="school-picker-message">Derzeit steht keine Schule zur Auswahl.</p>
        <template v-else>
            <form class="school-picker-search" role="search" aria-label="Schulen"
                @submit.prevent="selectOnlyMatch">
                <v-icon icon="mdi-magnify" size="20" aria-hidden="true" />
                <input v-model="query" type="search" aria-label="Schule suchen" placeholder="Name oder Kürzel"
                    autocomplete="off" :disabled="busy" />
            </form>
            <p class="school-picker-count" role="status">{{ schoolCountLabel }}</p>
            <p v-if="!matchingSchools.length" class="school-picker-message">Keine passende Schule gefunden.</p>
            <ul v-else ref="schoolList" class="school-picker-list"
                :tabindex="matchingSchools.length > 4 ? 0 : undefined" aria-label="Verfügbare Schulen">
                <li v-for="school in matchingSchools" :key="school.id">
                    <button type="button" class="school-picker-option" :aria-label="`${school.long_name} auswählen`"
                        :aria-describedby="school.short_name ? `homepage-school-code-${school.id}` : undefined"
                        :disabled="busy" @click="$emit('select', school)">
                        <span class="school-picker-logo" :class="{ 'school-picker-logo--dark': logoStyles[school.id]?.dark }">
                            <img v-if="school.logo" :src="logoSrc(school)" alt="" crossorigin="anonymous" loading="lazy"
                                @load="$emit('logo-load', $event, school.id)" />
                            <v-icon v-else icon="mdi-school-outline" size="22" aria-hidden="true" />
                        </span>
                        <span class="school-picker-name">
                            <strong>{{ school.long_name }}</strong>
                            <span v-if="school.short_name" :id="`homepage-school-code-${school.id}`">{{ school.short_name }}</span>
                        </span>
                        <v-icon icon="mdi-arrow-right" class="school-picker-arrow" size="18" aria-hidden="true" />
                    </button>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
    schools: { type: Array, required: true },
    logoSrc: { type: Function, required: true },
    logoStyles: { type: Object, required: true },
    busy: Boolean,
    failed: Boolean,
})
const emit = defineEmits(['select', 'retry', 'logo-load'])

const query = ref('')
const schoolList = ref(null)
const matchingSchools = computed(() => {
    const terms = normalizeSearch(query.value).split(/\s+/).filter(Boolean)
    if (!terms.length) return props.schools

    return props.schools.filter(school => {
        const label = normalizeSearch(`${school.long_name} ${school.short_name ?? ''}`)
        return terms.every(term => label.includes(term))
    })
})

const schoolCountLabel = computed(() => {
    const count = props.schools.length
    const total = `${count} ${count === 1 ? 'Schule' : 'Schulen'}`
    return query.value.trim() ? `${matchingSchools.value.length} von ${total}` : total
})

watch(query, () => {
    if (schoolList.value) schoolList.value.scrollTop = 0
})

function normalizeSearch(value) {
    return value.normalize('NFKD').replace(/\p{M}/gu, '').toLocaleLowerCase('de-AT').replaceAll('ß', 'ss')
}

function selectOnlyMatch() {
    if (!props.busy && matchingSchools.value.length === 1) emit('select', matchingSchools.value[0])
}
</script>

<style scoped>
.school-picker {
    --picker-ink: #1c2a23;
    --picker-muted: #526058;
    --picker-line: #d6ddd4;
    --picker-focus: #236043;
    min-width: 0;
    padding: clamp(14px, 2vw, 23px);
    border: 1px solid #fff;
    border-radius: 12px;
    background: #fcfaf4;
    color: var(--picker-ink);
    text-align: start;
    box-shadow: 0 15px 44px #101c1930;
}

.school-picker h2 {
    margin: 0 0 13px;
    color: var(--picker-ink);
    font-size: clamp(1.15rem, 2vw, 1.45rem);
    line-height: 1.2;
    letter-spacing: -.025em;
    text-align: start;
}

.school-picker-search {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 0 10px 0 12px;
    border: 1px solid #aeb9af;
    border-radius: 7px;
    background: #fff;
    color: var(--picker-muted);
}

.school-picker-search:focus-within { outline: 2px solid var(--picker-focus); outline-offset: 2px; }

.school-picker-search input {
    min-width: 0;
    width: 100%;
    min-height: 42px;
    padding: 0;
    border: 0;
    appearance: none;
    background: transparent;
    outline: none;
    color: var(--picker-ink);
    font-size: 1rem;
}

.school-picker-count,
.school-picker-message {
    margin: 9px 0;
    color: var(--picker-muted);
    font-size: .88rem;
    line-height: 1.4;
    text-align: start;
}

.school-picker-list {
    display: grid;
    max-height: min(20rem, 45svh);
    gap: 5px;
    margin: 0;
    padding: 3px;
    overflow-y: auto;
    scrollbar-gutter: stable;
    list-style: none;
}

.school-picker-option {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: clamp(7px, 1vw, 12px);
    width: 100%;
    min-height: 52px;
    padding: 6px 9px;
    border: 1px solid var(--picker-line);
    border-radius: 7px;
    background: #fff;
    color: inherit;
    text-align: start;
}

.school-picker-option:hover:not(:disabled) { border-color: #609477; background: #f0f7ee; }
.school-picker-option:disabled { opacity: .63; }

.school-picker :is(button, ul):focus-visible {
    outline: 2px solid var(--picker-focus);
    outline-offset: 1px;
}

.school-picker-logo {
    display: grid;
    width: 42px;
    height: 34px;
    place-items: center;
    padding: 2px;
    border-radius: 4px;
    color: var(--picker-focus);
}

.school-picker-logo--dark { background: #203142; }
.school-picker-logo img { width: 100%; height: 100%; object-fit: contain; }

.school-picker-name { display: grid; gap: 2px; overflow-wrap: anywhere; line-height: 1.25; }
.school-picker-name strong { font-size: .92rem; font-weight: 700; }
.school-picker-name span { color: var(--picker-muted); font-size: .8rem; }
.school-picker-arrow { color: var(--picker-focus); }

.school-picker-retry {
    min-height: 42px;
    padding-inline: 10px;
    border: 1px solid var(--picker-line);
    border-radius: 7px;
    background: #fff;
    font-weight: 650;
}
</style>

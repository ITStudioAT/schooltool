<template>
    <form class="nh-stack" @submit.prevent="submit">
        <p>Wie lief die Nachhilfe? Vergib jeweils einen bis fünf Sterne.</p>
        <fieldset v-for="(label, name) in labels" :key="name">
            <legend>{{ label }}</legend>
            <div class="nh-stars">
                <label v-for="number in 5" :key="number">
                    <input v-model="scores[name]" type="radio" :name="name" :value="number" required
                        :aria-label="number + (number === 1 ? ' Stern' : ' Sterne')" />
                    <v-icon :icon="number <= scores[name] ? 'mdi-star' : 'mdi-star-outline'"
                        aria-hidden="true" size="32" />
                </label>
            </div>
        </fieldset>
        <fieldset :disabled="busy">
            <legend>Wofür möchtest du Danke sagen?</legend>
            <small>Optional · bis zu drei auswählen</small>
            <div class="nh-thanks">
                <label v-for="(label, value) in feedbackLabels" :key="value">
                    <input v-model="selected" type="checkbox" name="feedback_tags" :value="value"
                        :disabled="selected.length >= 3 && !selected.includes(value)" />
                    <span>
                        <v-icon :icon="selected.includes(value) ? 'mdi-check' : 'mdi-plus'" size="17"
                            aria-hidden="true" />
                        {{ label }}
                    </span>
                </label>
            </div>
        </fieldset>
        <div class="nh-actions">
            <button class="nh-btn nh-plain" type="button" :disabled="busy" @click="$emit('cancel')">Zurück</button>
            <button class="nh-btn nh-primary" type="submit" :disabled="busy">Bewertung abgeben</button>
        </div>
    </form>
</template>

<script setup>
import { reactive, ref } from 'vue'
import { feedbackLabels } from './presentation'

defineProps({ busy: Boolean })
const emit = defineEmits(['save', 'cancel'])
const scores = reactive({ offer_rating: 0, provider_rating: 0 })
const labels = { offer_rating: 'Das Angebot', provider_rating: 'Die Person, die dir geholfen hat' }
const selected = ref([])

function submit() {
    const feedback = selected.value.length ? { feedback_tags: [...selected.value] } : {}
    emit('save', { ...scores, ...feedback })
}
</script>

<style scoped>
.nh-stars { display: flex; color: var(--nh-violet); }
.nh-stars label { position: relative; display: grid; width: 44px; height: 46px; place-items: center; }
.nh-stars input { position: absolute; inset: 0; opacity: 0; cursor: pointer; z-index: 1; }
.nh-stars input:focus-visible + i { outline: 3px solid var(--nh-violet); border-radius: 6px; }
.nh-stars label:hover { color: var(--nh-ink); }
small { color: var(--nh-muted); }
.nh-thanks { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
.nh-thanks label { position: relative; }
.nh-thanks input { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
.nh-thanks span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    min-height: 44px;
    padding: 6px 12px;
    border: 1px solid var(--nh-line);
    border-radius: 24px;
    font-size: .9rem;
    font-weight: 600;
    pointer-events: none;
}
.nh-thanks input:checked + span { background: var(--nh-lime); border-color: var(--nh-ink); }
.nh-thanks input:focus-visible + span { outline: 3px solid var(--nh-violet); outline-offset: 2px; }
.nh-thanks input:disabled { cursor: not-allowed; }
.nh-thanks input:disabled + span { opacity: .55; }
</style>

<template>
    <form class="nh-stack" @submit.prevent="submit">
        <p class="nh-notice">
            <v-icon icon="mdi-incognito" size="21" aria-hidden="true" />
            <span>Dein Angebot ist anonym. Lass Namen, Kontaktdaten und Links weg.</span>
        </p>

        <label class="nh-field">Fach
            <input v-model.trim="draft.subject" required minlength="2" maxlength="64" placeholder="z. B. Mathematik" />
        </label>
        <label class="nh-field">Was kannst du gut erklären?
            <textarea v-model="draft.description" required minlength="5" maxlength="700" rows="3"
                placeholder="z. B. Ich erkläre dir Brüche mit einfachen Zeichnungen." />
        </label>
        <fieldset>
            <legend>Für welche Klassen?</legend>
            <div class="nh-grades">
                <label v-for="grade in 13" :key="grade">
                    <input v-model="draft.grades" type="checkbox" :value="grade" :aria-label="grade + '. Klasse'" />
                    <span>{{ grade }}.</span>
                </label>
            </div>
        </fieldset>
        <label class="nh-field">Wann hast du Zeit?
            <input v-model.trim="draft.availability" required minlength="2" maxlength="180"
                placeholder="z. B. Dienstag und Donnerstag ab 15 Uhr" />
        </label>
        <div class="nh-fields">
            <label class="nh-field">Preis pro Stunde
                <span class="nh-price">
                    <input v-model.trim="price" type="text" inputmode="decimal" required maxlength="6"
                        aria-label="Preis pro Stunde in Euro" aria-describedby="price-help" />
                    <span>€</span>
                </span>
                <small id="price-help">0 € für kostenlose Hilfe</small>
            </label>
            <label class="nh-field">Ab heute sichtbar
                <select v-model="draft.duration_days">
                    <option v-for="days in [7, 14, 30]" :key="days" :value="days">{{ days }} Tage</option>
                </select>
            </label>
        </div>
        <p v-if="validation" class="nh-notice nh-error" role="alert">{{ validation }}</p>
        <div class="nh-actions">
            <button type="button" class="nh-btn nh-plain" :disabled="busy" @click="$emit('cancel')">Abbrechen</button>
            <button type="submit" class="nh-btn nh-primary" :disabled="busy">
                {{ offer?.status === 'active' ? 'Änderungen speichern' : 'Angebot veröffentlichen' }}
            </button>
        </div>
    </form>
</template>

<script setup>
import { reactive, ref } from 'vue'

const props = defineProps({ offer: { type: Object, default: null }, busy: Boolean })
const emit = defineEmits(['save', 'cancel'])
const validation = ref('')
const draft = reactive({
    subject: props.offer?.subject ?? '',
    description: props.offer?.description ?? '',
    grades: [...(props.offer?.grades ?? [])],
    availability: props.offer?.availability ?? '',
    duration_days: 14,
})
const price = ref(String(props.offer?.price ?? 0).replace('.', ','))

function submit() {
    if (!draft.grades.length) {
        validation.value = 'Wähle mindestens eine Klasse.'
        return
    }
    const amount = Number(price.value.replace(',', '.'))
    if (!/^\d{1,3}([.,]\d{1,2})?$/.test(price.value) || amount > 150) {
        validation.value = 'Gib einen Stundenpreis von 0 bis 150 Euro ein, zum Beispiel 12,50.'
        return
    }
    validation.value = ''
    emit('save', { ...draft, price: amount, description: draft.description.trim() })
}
</script>

<style scoped>
.nh-grades {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 6px;
    margin-top: 7px;
}
.nh-grades label { position: relative; cursor: pointer; }
.nh-grades input { position: absolute; inset: 0; opacity: 0; width: 100%; cursor: pointer; }
.nh-grades span {
    display: grid;
    place-items: center;
    min-height: 42px;
    border: 1px solid var(--nh-line);
    border-radius: 10px;
    font-weight: 650;
}
.nh-grades input:checked + span { background: var(--nh-ink); color: var(--nh-lime); }
.nh-grades input:focus-visible + span { outline: 3px solid var(--nh-violet); outline-offset: 2px; }
.nh-price { position: relative; }
.nh-price > span { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); }
.nh-fields { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; align-items: start; }

@media (max-width: 470px) {
    .nh-grades { grid-template-columns: repeat(5, minmax(0, 1fr)); }
    .nh-fields { grid-template-columns: 1fr; }
}
</style>

<template>
    <div class="nh-stack">
        <div class="nh-between">
            <span class="nh-tag">{{ gradeLabel(offer.grades) }}</span>
            <strong>{{ priceLabel(offer.price) }}</strong>
        </div>
        <p class="nh-description">{{ offer.description }}</p>
        <div class="nh-when">
            <v-icon icon="mdi-clock-outline" size="21" aria-hidden="true" />
            <span>{{ offer.availability }}</span>
        </div>
        <div class="nh-feedback">
            <div v-for="rating in ratings" :key="rating.label" class="nh-between">
                <span>{{ rating.label }}</span>
                <strong v-if="rating.count">
                    <v-icon icon="mdi-star" size="17" aria-hidden="true" />
                        {{ ratingLabel(rating.value) }} · {{ rating.count }} {{ rating.count === 1 ? 'Person' : 'Personen' }}
                </strong>
                <span v-else>Noch keine Bewertung</span>
            </div>
        </div>
        <p v-if="offer.status === 'active'">Sichtbar bis {{ dateLabel(offer.expires_at, true) }}</p>
        <p v-else class="nh-notice">{{ offerStatus[offer.status] }} · Das Angebot ist zurzeit nicht sichtbar.</p>

        <p v-if="isImpersonating" class="nh-notice">
            Das übernommene Konto ist für Nachhilfe an dieser Schule nicht berechtigt.
            Beende die Übernahme oben mit „Zurück“.
        </p>
        <div v-else-if="offer.own && offer.status !== 'hidden'" class="nh-actions">
            <button v-if="offer.status === 'active'" type="button" class="nh-btn nh-plain"
                @click="$emit('open', 'end', offer.id)">Beenden</button>
            <button type="button" class="nh-btn nh-primary" @click="$emit('open', 'edit', offer.id)">
                {{ offer.status === 'active' ? 'Bearbeiten & verlängern' : 'Neu anbieten' }}
            </button>
        </div>
        <template v-else-if="!offer.own">
            <template v-if="existing">
                <button type="button" class="nh-btn nh-primary" @click="$emit('open', 'contact', null, existing.id)">
                    {{ existing.status === 'accepted' ? 'Chat öffnen' : 'Meine Anfrage ansehen' }}
                </button>
            </template>
            <template v-else>
                <p class="nh-notice">
                    <v-icon icon="mdi-incognito" aria-hidden="true" size="22" />
                    <span>Deine Anfrage ist anonym. Erst nach der Zusage seht ihr beide eure Namen und
                        E-Mail-Adressen und könnt chatten.</span>
                </p>
                <button v-if="authenticated" class="nh-btn nh-primary" type="button" :disabled="busy"
                    @click="$emit('connect')">Anonym anfragen</button>
                <template v-else-if="switchAccount">
                    <p>Melde dich ab und dann mit deinem Schülerkonto dieser Schule an.</p>
                    <button type="button" class="nh-btn nh-primary" @click="$emit('logout')">Abmelden</button>
                </template>
                <router-link v-else class="nh-btn nh-primary" :to="login">Zum Anfragen anmelden</router-link>
            </template>
            <button v-if="authenticated" class="nh-btn nh-link" type="button" :disabled="busy"
                @click="$emit('open', 'report', offer.id)">
                <v-icon icon="mdi-flag-outline" size="18" aria-hidden="true" /> Angebot melden
            </button>
        </template>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { dateLabel, gradeLabel, offerStatus, priceLabel, ratingLabel } from './presentation'

const props = defineProps({
    offer: { type: Object, required: true },
    existing: { type: Object, default: null },
    login: { type: Object, required: true },
    authenticated: Boolean,
    switchAccount: Boolean,
    isImpersonating: { type: Boolean, default: false },
    busy: Boolean,
})
defineEmits(['open', 'connect', 'logout'])
const ratings = computed(() => [
    { label: 'Angebot', value: props.offer.rating, count: props.offer.rating_count },
    { label: 'Anbieter:in', value: props.offer.provider_rating, count: props.offer.provider_rating_count },
])
</script>

<style scoped>
.nh-description { white-space: pre-wrap; }
.nh-when { display: flex; align-items: center; gap: 8px; }
.nh-feedback {
    display: grid;
    gap: 6px;
    padding: 14px;
    font-size: .9rem;
    background: var(--nh-paper);
    border-radius: 12px;
}
.nh-feedback i { color: #b86000; }
</style>

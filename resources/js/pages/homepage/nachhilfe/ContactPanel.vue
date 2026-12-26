<template>
    <div class="nh-stack">
        <template v-if="contact.status === 'pending'">
            <p v-if="!provider">Deine Anfrage ist unterwegs. Bei einer Zusage kannst du hier chatten.</p>
            <p v-else-if="contact.can_accept === false">
                Das Angebot ist abgelaufen. Diese Anfrage kannst du nicht mehr annehmen.
            </p>
            <p v-else>Jemand aus deiner Schule möchte bei dir Nachhilfe nehmen.</p>
            <p class="nh-notice">
                <v-icon icon="mdi-incognito" aria-hidden="true" size="22" />
                <span>Erst nach der Zusage seht ihr beide eure Namen und E-Mail-Adressen.</span>
            </p>
            <div class="nh-actions">
                <button type="button" class="nh-btn nh-plain" :disabled="busy"
                    @click="$emit('open', 'decline', null, contact.id)">
                    {{ provider ? 'Ablehnen' : 'Anfrage zurückziehen' }}
                </button>
                <button v-if="provider && contact.can_accept !== false" type="button" class="nh-btn nh-primary"
                    :disabled="busy" @click="$emit('accept')">Annehmen</button>
            </div>
        </template>
        <p v-else-if="contact.status === 'declined'">Diese Anfrage wurde abgelehnt oder zurückgezogen.</p>
        <template v-else>
            <ContactChat v-if="contact.status === 'accepted'" :school="school" :contact="contact"
                @stale="$emit('stale', $event)" />
            <p v-else>Dieser Kontakt ist beendet. Die Nachrichten sind nicht mehr sichtbar.</p>
            <div v-if="contact.can_confirm || contact.confirmed_by_me || contact.can_review || contact.reviewed"
                class="nh-lesson" :class="{ 'is-complete': bothConfirmed }">
                <div role="status">
                    <strong v-if="bothConfirmed">
                        <v-icon icon="mdi-check-all" size="21" aria-hidden="true" />
                        Ihr habt beide die Stunde bestätigt!
                    </strong>
                    <strong v-else-if="contact.confirmed_by_me">Du hast die Stunde bestätigt.</strong>
                    <span v-else-if="contact.confirmed_by_peer">Dein Gegenüber hat eure Stunde schon bestätigt.</span>
                    <span v-else-if="contact.can_confirm">Hat eure Nachhilfestunde stattgefunden?</span>
                    <button v-if="bothConfirmed" class="nh-progress-link" type="button" :disabled="busy"
                        @click="$emit('progress')">Meine Erfolge ansehen</button>
                    <small v-else-if="contact.can_confirm">Beim ersten bestätigten Treffen als Duo bekommt ihr je 10 Punkte.</small>
                    <small v-if="!provider && contact.reviewed">Danke für deine Bewertung!</small>
                </div>
                <button v-if="contact.can_confirm" type="button" class="nh-btn nh-plain"
                    :disabled="busy" @click="$emit('confirm')">
                    <v-icon icon="mdi-check" size="18" aria-hidden="true" />
                    {{ contact.confirmed_by_peer ? 'Auch bestätigen' : 'Stunde bestätigen' }}
                </button>
                <button v-else-if="!provider && contact.can_review" type="button" class="nh-btn nh-plain"
                    :disabled="busy" @click="$emit('open', 'review', null, contact.id)">
                    <v-icon icon="mdi-star-outline" size="20" aria-hidden="true" />
                    Bewerten
                </button>
            </div>
            <div v-if="contact.status === 'accepted' || !provider" class="nh-actions nh-contact-actions">
                <button v-if="contact.status === 'accepted'" type="button" class="nh-btn nh-link"
                    :disabled="busy" @click="$emit('open', 'close', null, contact.id)">Kontakt beenden</button>
                <button v-if="!provider" type="button" class="nh-btn nh-link" :disabled="busy"
                    @click="$emit('open', 'report', null, contact.id)">Melden</button>
            </div>
        </template>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import ContactChat from './ContactChat.vue'

const props = defineProps({
    contact: { type: Object, required: true },
    school: { type: String, required: true },
    busy: Boolean,
})
defineEmits(['open', 'accept', 'confirm', 'progress', 'stale'])
const provider = computed(() => props.contact.role === 'provider')
const bothConfirmed = computed(() => props.contact.confirmed_by_me && props.contact.confirmed_by_peer)
</script>

<style scoped>
.nh-lesson {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    border-radius: 16px;
    padding: 12px 14px;
    background: var(--nh-paper);
    font-size: .94rem;
}
.nh-lesson.is-complete { background: #e7fbb3; }
.nh-progress-link { padding: 6px 0; font-weight: 650; text-decoration: underline; text-underline-offset: 3px; }
.nh-lesson strong { display: flex; align-items: center; gap: 8px; }
.nh-lesson small { display: block; margin-top: 3px; }
.nh-lesson .nh-btn { flex-shrink: 0; padding-inline: 12px; }
.nh-contact-actions { margin-top: -10px; }
.nh-contact-actions .nh-btn { flex: 0 1 auto; font-size: .9rem; }
@media (max-width: 470px) {
    .nh-lesson { flex-direction: column; align-items: stretch; }
}
</style>

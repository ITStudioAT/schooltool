<template>
    <div class="nh" lang="de" :data-design="market?.authenticated ? market.theme : undefined">
        <div class="nh-shell">
            <header class="nh-top">
                <router-link :to="back" class="nh-back">
                    <v-icon icon="mdi-arrow-left" aria-hidden="true" size="21" />
                    <span>{{ market?.school.long_name || school || 'Zur Schulauswahl' }}</span>
                </router-link>
                <button v-if="market?.authenticated && !impersonating" type="button"
                    class="nh-btn nh-plain nh-achievements" aria-label="Meine Erfolge" :disabled="busy" @click="showProgress">
                    <v-icon icon="mdi-trophy-outline" size="21" aria-hidden="true" />
                    <span>Erfolge</span>
                </button>
                <button v-if="(market?.authenticated || switchAccount) && !market?.is_impersonating" type="button"
                    class="nh-btn nh-link" aria-label="Abmelden" :disabled="busy" @click="logout">
                    <v-icon icon="mdi-logout" size="20" aria-hidden="true" />
                    <span>Abmelden</span>
                </button>
                <router-link v-else-if="school && market && !locked && !market?.is_impersonating" :to="login()"
                    class="nh-btn nh-plain">
                    <v-icon icon="mdi-account-outline" size="20" aria-hidden="true" />
                    Anmelden
                </router-link>
            </header>

            <section class="nh-hero">
                <div class="nh-copy">
                    <h1>Nachhilfe</h1>
                    <p class="nh-slogan">Lernen im Duo.</p>
                    <p>Finde Hilfe an deiner Schule oder gib selbst Nachhilfe.</p>
                    <template v-if="market && !switchAccount && !impersonating">
                        <router-link v-if="locked" class="nh-btn nh-bright" :to="login()">
                            Anmelden und entdecken <v-icon icon="mdi-arrow-right" aria-hidden="true" />
                        </router-link>
                        <button v-else-if="market.authenticated" class="nh-btn nh-bright" type="button"
                            @click="open('edit')">
                            <v-icon icon="mdi-plus" aria-hidden="true" /> Nachhilfe anbieten
                        </button>
                        <router-link v-else class="nh-btn nh-bright" :to="login('new')">
                            <v-icon icon="mdi-plus" aria-hidden="true" /> Nachhilfe anbieten
                        </router-link>
                    </template>
                </div>
                <DuoGraphic />
            </section>

            <div v-if="notice" class="nh-notice nh-between" role="status">
                <span>{{ notice }}</span>
                <button type="button" class="nh-btn nh-icon nh-link" aria-label="Hinweis schließen" @click="notice = ''">
                    <v-icon icon="mdi-close" aria-hidden="true" />
                </button>
            </div>
            <div v-if="problem" class="nh-notice nh-error nh-between" role="alert">
                <span>{{ problem }}</span>
                <button type="button" class="nh-btn nh-plain" :disabled="loading || busy" @click="refresh">
                    Erneut versuchen
                </button>
            </div>
            <p v-if="impersonating" class="nh-notice" role="status">
                Das übernommene Konto ist für Nachhilfe an dieser Schule nicht berechtigt.
                Beende die Übernahme oben mit „Zurück“.
            </p>
            <p v-else-if="switchAccount" class="nh-notice">
                Du bist mit einem anderen Konto angemeldet. Melde dich ab und dann mit deinem Schülerkonto
                dieser Schule an, um mitzumachen.
            </p>
            <div v-if="!school" class="nh-empty">
                <h2>Welche Schule besuchst du?</h2>
                <router-link :to="back" class="nh-btn nh-primary">Schule auswählen</router-link>
            </div>
            <div v-else-if="locked && !switchAccount && !impersonating" class="nh-empty">
                <v-icon icon="mdi-lock-outline" size="34" aria-hidden="true" />
                <h2>Nur für deine Schule</h2>
                <p>Melde dich mit deinem Schulkonto an, um die Angebote zu sehen.</p>
            </div>

            <template v-else-if="market && !locked">
                <nav v-if="market.authenticated && !impersonating" aria-label="Nachhilfe" class="nh-tabs">
                    <button v-for="item in tabs" :key="item.id" type="button" :aria-pressed="tab === item.id"
                        @click="selectTab(item.id)">
                        <v-icon :icon="item.icon" aria-hidden="true" size="20" />
                        {{ item.label }}
                        <span v-if="item.id === 'inbox' && pending" class="nh-count">{{ pending }}</span>
                    </button>
                </nav>
                <h2 v-else class="nh-heading">Angebote entdecken</h2>

                <OfferList v-if="impersonating || tab !== 'inbox'" :key="tab" :mine="!impersonating && tab === 'mine'"
                    :offers="!impersonating && tab === 'mine' ? market.mine : market.offers"
                    @open="open('offer', $event)">
                    <router-link v-if="!market.authenticated && !switchAccount && !impersonating"
                        class="nh-btn nh-primary" :to="login('new')">
                        Zum Anbieten anmelden
                    </router-link>
                    <button v-if="market.authenticated && !impersonating" class="nh-btn nh-primary" type="button"
                        @click="open('edit')">
                        Angebot erstellen
                    </button>
                </OfferList>
                <div v-else-if="!market.contacts.length" class="nh-empty">
                    <v-icon icon="mdi-forum-outline" size="35" aria-hidden="true" />
                    <h2>Hier ist es noch ruhig.</h2>
                    <p>Deine Anfragen und Chats findest du hier.</p>
                    <button type="button" class="nh-btn nh-primary" @click="selectTab('discover')">Angebote ansehen</button>
                </div>
                <div v-else class="nh-inbox">
                    <button v-for="item in market.contacts" :key="item.id" type="button" class="nh-between"
                        @click="open('contact', null, item.id)">
                        <span>
                            <strong>{{ item.subject }}</strong>
                            <small>
                                {{ item.status === 'accepted' && item.peer ? item.peer.name
                                    : item.role === 'provider' ? 'Dein Angebot' : 'Deine Anfrage' }}
                                · {{ dateLabel(item.last_message_at || item.created_at, true) }}
                            </small>
                        </span>
                        <span class="nh-tag" :class="{ 'is-live': item.status === 'accepted' || (item.can_confirm && item.confirmed_by_peer) }">
                            {{ statusLabel(item) }}
                        </span>
                        <v-icon icon="mdi-chevron-right" aria-hidden="true" />
                    </button>
                </div>
            </template>
            <p v-else-if="loading || busy" class="nh-empty" role="status">Einen Moment …</p>
        </div>

        <TutoringDialog v-if="panel && (!impersonating || panel.mode === 'offer')" :key="panel.mode" :title="title"
            :busy="busy" :error="actionProblem" @close="open(null)">
            <OfferDetails v-if="panel.mode === 'offer' && offer" :offer="offer" :login="login(offer.id)"
                :authenticated="market.authenticated && !impersonating" :switch-account="switchAccount"
                :is-impersonating="impersonating" :existing="existing" :busy="busy" @open="open" @connect="connect"
                @logout="logout" />
            <OfferEditor v-else-if="panel.mode === 'edit'" :offer="offer" :busy="busy" @save="saveOffer" @cancel="goBack" />
            <ContactPanel v-else-if="panel.mode === 'contact' && contact" :school="school" :contact="contact"
                :busy="busy" @open="open" @accept="decide('accepted')" @stale="stale"
                @confirm="confirmLesson" @progress="showProgress" />
            <template v-else-if="panel.mode === 'progress'">
                <DuoProgress v-if="market.progress" :progress="market.progress" :theme="market.theme"
                    :busy="busy" :has-contacts="hasDuos" @choose="chooseDesign" @explore="explore" />
                <p v-else-if="loading" role="status">Deine Erfolge werden geladen …</p>
                <div v-else class="nh-stack">
                    <p role="alert">{{ problem || 'Die Erfolge sind gerade nicht verfügbar.' }}</p>
                    <button class="nh-btn nh-primary" type="button" @click="refresh">Erneut versuchen</button>
                </div>
            </template>
            <ContactReview v-else-if="panel.mode === 'review'" :busy="busy" @save="review" @cancel="goBack" />
            <form v-else-if="panel.mode === 'report'" class="nh-stack" @submit.prevent="report(reason)">
                <label class="nh-field">Was ist passiert?
                    <textarea v-model.trim="reason" required minlength="3" maxlength="500" rows="4" />
                    <small>Deine Meldung geht an die zuständige Person an deiner Schule.</small>
                </label>
                <div class="nh-actions">
                    <button class="nh-btn nh-plain" type="button" :disabled="busy" @click="goBack">Zurück</button>
                    <button class="nh-btn nh-primary" type="submit" :disabled="busy">Meldung senden</button>
                </div>
            </form>
            <div v-else-if="!impersonating" class="nh-stack">
                <p v-if="panel.mode === 'end'">
                    Dein Angebot verschwindet. Offene Anfragen werden abgelehnt, laufende Chats bleiben erhalten.
                </p>
                <p v-else-if="panel.mode === 'decline'">
                    Für dieses Angebot ist danach keine erneute Anfrage zwischen euch möglich.
                </p>
                <p v-else>Nach dem Beenden könnt ihr den Chat und eure Kontaktdaten hier nicht mehr sehen.</p>
                <div class="nh-actions">
                    <button class="nh-btn nh-plain" type="button" :disabled="busy" @click="goBack">Zurück</button>
                    <button class="nh-btn nh-danger" type="button" :disabled="busy" @click="confirmEnd">
                        {{ panel.mode === 'decline' ? 'Anfrage beenden' : 'Jetzt beenden' }}
                    </button>
                </div>
            </div>
        </TutoringDialog>
    </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ContactPanel from './ContactPanel.vue'
import ContactReview from './ContactReview.vue'
import DuoGraphic from '@/components/nachhilfe/DuoGraphic.vue'
import DuoProgress from './DuoProgress.vue'
import OfferDetails from './OfferDetails.vue'
import OfferEditor from './OfferEditor.vue'
import OfferList from './OfferList.vue'
import TutoringDialog from './TutoringDialog.vue'
import { contactStatus, dateLabel } from './presentation'
import { useMarketplace } from './useMarketplace'
import './nachhilfe.css'

const route = useRoute()
const router = useRouter()
const school = computed(() => typeof route.query.school === 'string' ? route.query.school.trim() : '')
const query = computed(() => ({
    ...(school.value ? { school: school.value } : {}),
    ...(typeof route.query.layout === 'string' ? { layout: route.query.layout } : {}),
}))
const back = computed(() => ({ path: '/', query: query.value }))
function login(target = null) {
    return {
        path: '/homepage/student',
        query: { ...query.value, next: 'nachhilfe', ...(target ? { offer: String(target) } : {}) },
    }
}
const {
    market, loading, busy, notice, problem, tab, panel, actionProblem, offer, contact,
    open, refresh, stale, logout, saveOffer, endOffer, connect, decide, review, report,
    showProgress, confirmLesson, chooseDesign,
} = useMarketplace(school)
const locked = computed(() => market.value?.requires_login && !market.value.authenticated)
const impersonating = computed(() => Boolean(market.value?.is_impersonating && !market.value?.authenticated))
const switchAccount = computed(() => Boolean(market.value?.requires_account_switch))
const hasDuos = computed(() => market.value?.contacts.some(item => item.can_confirm || item.confirmed_by_me || item.status === 'accepted'))
const tabs = [
    { id: 'discover', label: 'Entdecken', icon: 'mdi-compass-outline' },
    { id: 'mine', label: 'Meine Angebote', icon: 'mdi-book-open-outline' },
    { id: 'inbox', label: 'Anfragen & Chats', icon: 'mdi-forum-outline' },
]
const pending = computed(() => market.value.contacts.filter(item =>
    (item.role === 'provider' && item.status === 'pending' && item.can_accept !== false)
    || (item.can_confirm && item.confirmed_by_peer)
).length)
const existing = computed(() => market.value?.contacts.find(item =>
    item.role === 'requester' && item.offer_id === offer.value?.id
))
const title = computed(() => ({
    progress: 'Meine Erfolge',
    offer: offer.value?.subject,
    edit: offer.value ? 'Angebot bearbeiten' : 'Nachhilfe anbieten',
    contact: contact.value?.subject,
    end: 'Angebot beenden?',
    close: 'Kontakt beenden?',
    decline: contact.value?.role === 'provider' ? 'Anfrage ablehnen?' : 'Anfrage zurückziehen?',
    review: 'Nachhilfe bewerten',
    report: 'Angebot melden',
})[panel.value?.mode])
const reason = ref('')
watch(panel, () => { reason.value = '' })

watch([market, () => route.query.offer], ([board, target]) => {
    if (!board?.authenticated || typeof target !== 'string') return
    const remaining = { ...route.query }
    delete remaining.offer
    router.replace({ query: remaining })
    if (target === 'new') {
        open('edit')
        return
    }
    const selected = board.offers.find(item => String(item.id) === target)
    if (!selected) {
        notice.value = 'Dieses Angebot ist nicht mehr verfügbar.'
        return
    }
    tab.value = 'discover'
    open('offer', selected.id)
})

function selectTab(id) {
    tab.value = id
    notice.value = ''
    refresh()
}

function explore() {
    open(null)
    selectTab(hasDuos.value ? 'inbox' : 'discover')
}

function statusLabel(item) {
    if (item.can_confirm && item.confirmed_by_peer) return 'Stunde bestätigen'
    if (item.can_review && item.status === 'closed') return 'Bewerten'
    if (item.status === 'pending' && item.role === 'provider') {
        return item.can_accept === false ? 'Abgelaufen' : 'Neue Anfrage'
    }
    return item.status === 'declined' ? 'Erledigt' : contactStatus[item.status]
}

function goBack() {
    if (offer.value) open('offer', offer.value.id)
    else if (contact.value) open('contact', null, contact.value.id)
    else open(null)
}

function confirmEnd() {
    if (panel.value.mode === 'end') endOffer()
    else decide(panel.value.mode === 'decline' ? 'declined' : 'closed')
}
</script>

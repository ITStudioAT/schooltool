<template>
    <section class="hub" :class="{ 'hub--classic': !v4 }" aria-label="Nachhilfe verwalten">
        <AdminPageHeader v-if="!v4" location="Nachhilfe" class="mb-3" />
        <div v-if="!board" class="sheet">
            <p v-if="busy" role="status">Nachhilfe wird geladen …</p>
            <template v-else>
                <p role="alert">{{ error }}</p>
                <button class="action mt-3" type="button" @click="load()">Erneut versuchen</button>
            </template>
        </div>

        <template v-else>
            <header class="intro">
                <DuoGraphic class="duo" />
                <div>
                    <p class="eyebrow">Nachhilfe · {{ board.settings.enabled ? 'Aktiv' : 'Pausiert' }}</p>
                    <component :is="v4 ? 'h1' : 'h2'">Lernen im Duo<span>.</span></component>
                    <p>{{ summary }}</p>
                </div>
                <div class="intro-actions">
                    <button v-if="boardLink && board.settings.login_required" type="button" class="student-link"
                        title="Link für Schülerinnen und Schüler kopieren" @click="copyLink">
                        Schülerlink kopieren <v-icon icon="mdi-content-copy" size="17" aria-hidden="true" />
                    </button>
                    <a v-else-if="boardLink" class="student-link" :href="boardLink" target="_blank" rel="noopener noreferrer">
                        Schüleransicht <v-icon icon="mdi-open-in-new" size="17" aria-hidden="true" />
                    </a>
                    <button type="button" class="refresh" :disabled="busy" aria-label="Nachhilfe aktualisieren"
                        title="Nachhilfe aktualisieren" @click="load(true)">
                        <v-icon icon="mdi-refresh" />
                    </button>
                </div>
            </header>

            <p v-if="error" class="notice notice--error" role="alert">{{ error }}</p>
            <p v-else-if="message" class="notice" role="status">{{ message }}</p>
            <label v-if="manualLink" class="notice copy-link">
                Schülerlink zum Kopieren
                <input ref="copyInput" :value="manualLink" readonly @click="$event.target.select()" />
            </label>
            <p v-if="!board.student_login_ready" class="notice notice--warning">
                Für den Schülerlogin müssen die Schule auswählbar und der Unterricht freigeschaltet sein.
                Prüfen Sie auch das aktive Schuljahr und die Lehrertool-Lizenz.
            </p>

            <div class="workspace">
                <button class="settings-toggle" type="button" aria-controls="tutoring-settings" :aria-expanded="expanded"
                    @click="expanded = !expanded">
                    <v-icon icon="mdi-tune-variant" size="20" />
                    {{ board.can_assign ? 'Betreuung & Zugang' : 'Zugang' }}
                    <v-icon :icon="expanded ? 'mdi-chevron-up' : 'mdi-chevron-down'" size="21" />
                </button>
                <aside id="tutoring-settings" :class="{ collapsed: !expanded }">
                    <section v-if="board.can_assign" class="sheet" aria-labelledby="team-heading">
                        <h2 id="team-heading"><v-icon icon="mdi-account-check-outline" /> Betreuung</h2>
                        <p v-if="!board.has_guardian" class="hint">Wer betreut die Nachhilfe an Ihrer Schule?</p>
                        <div v-for="person in board.guardians" :key="person.id" class="person">
                            <span class="person-details">
                                {{ person.name }}<small v-if="!person.active"> · Inaktiv</small>
                                <small v-if="person.email" class="person-email">{{ person.email }}</small>
                            </span>
                            <button v-if="person.can_remove" type="button" :disabled="busy" class="remove"
                                :aria-label="person.name + ' aus der Betreuung entfernen'" title="Betreuung entfernen"
                                @click="chooseGuardian(person, false)">
                                <v-icon icon="mdi-close" size="18" />
                            </button>
                        </div>
                        <template v-if="board.candidates.length">
                            <v-autocomplete v-model="candidate" :items="board.candidates" item-title="name" item-value="id"
                                :item-props="person => ({ subtitle: person.email })" :filter-keys="['title', 'props.subtitle']"
                                class="mt-4" label="Lehrkraft oder Admin suchen" no-data-text="Keine Person gefunden"
                                density="comfortable" variant="outlined" hide-details clearable :disabled="busy" />
                            <small v-if="selectedPerson?.email" class="person-email mt-1">{{ selectedPerson.email }}</small>
                            <button v-if="candidate" type="button" class="action"
                                :disabled="busy" @click="chooseGuardian(selectedPerson, true)">Betreuung zuweisen</button>
                        </template>
                        <p v-else-if="!board.has_guardian" class="hint">Es gibt keine aktiven Lehrkräfte oder Admins zur Auswahl.</p>
                        <ProfileSecurityConfirmation v-if="pending" v-model="confirming" :context="pending.context"
                            purpose="user-administration" title="Betreuung entfernen"
                            @confirmed="removeGuardian">
                            <p class="mb-3">{{ pending.person.name }}<template v-if="pending.person.email">
                                ({{ pending.person.email }})</template> verliert die Rolle für die Nachhilfe.</p>
                            <p v-if="pending.last" class="mb-3">Die Nachhilfe pausiert, bis sie mit einer neuen Betreuung wieder aktiviert wird.</p>
                            <p class="mb-3">Die Person muss sich danach neu anmelden.</p>
                        </ProfileSecurityConfirmation>
                    </section>

                    <form class="sheet" @submit.prevent="saveSettings">
                        <h2><v-icon icon="mdi-tune-variant" /> Zugang</h2>
                        <label class="activation">
                            Nachhilfe aktiv
                            <input v-model="draft.enabled" type="checkbox" role="switch" :disabled="busy || !board.has_guardian" />
                        </label>
                        <p v-if="!board.has_guardian" class="hint">Zum Aktivieren zuerst die Betreuung festlegen.</p>
                        <fieldset :disabled="busy">
                            <legend>Wer sieht die Angebote?</legend>
                            <label v-for="choice in audience" :key="choice.title" class="choice"
                                :class="{ chosen: draft.login_required === choice.value }">
                                <input v-model="draft.login_required" type="radio" name="audience" :value="choice.value" />
                                <span><strong>{{ choice.title }}</strong><small>{{ choice.subtitle }}</small></span>
                            </label>
                        </fieldset>
                        <p class="hint">Kontakt ist immer nur mit Schülerkonto möglich. Chats bleiben privat.</p>
                        <button v-if="changed" class="action" type="submit" :disabled="busy">Zugang speichern</button>
                    </form>
                </aside>
                <TutoringOffers :offers="board.offers" :busy="busy" :enabled="board.settings.enabled"
                    @moderate="moderate" @resolve="resolve" />
            </div>
        </template>
    </section>
</template>

<script setup>
import axios from 'axios'
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import api from '@/actions/App/Http/Controllers/Admin/PeerTutoringAdminController'
import DuoGraphic from '@/components/nachhilfe/DuoGraphic.vue'
import AdminPageHeader from '@/pages/admin/components/AdminPageHeader.vue'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import TutoringOffers from './TutoringOffers.vue'

const admin = useAdminStore()
const v4 = computed(() => admin.config?.admin_tile_navigation_enabled === true)
const board = ref(null)
const draft = reactive({ enabled: false, login_required: true })
const busy = ref(false)
const error = ref('')
const message = ref('')
const candidate = ref(null)
const expanded = ref(false)
const manualLink = ref('')
const copyInput = ref(null)
const pending = ref(null)
const confirming = ref(false)
const boardLink = computed(() => {
    const school = admin.config?.selected_school?.short_name
    return school && board.value.settings.enabled ? '/homepage/nachhilfe?school=' + encodeURIComponent(school) : ''
})
const selectedPerson = computed(() => board.value.candidates.find(person => person.id === candidate.value))
const changed = computed(() => draft.enabled !== board.value.settings.enabled
    || draft.login_required !== board.value.settings.login_required)
const audience = [
    { title: 'Nur mit Login', subtitle: 'Für angemeldete Schüler*innen', value: true },
    { title: 'Auch ohne Login', subtitle: 'Öffentlich und anonym einsehbar', value: false },
]
const summary = computed(() => {
    if (!board.value.has_guardian) return 'Betreuung wählen und die Nachhilfe für Ihre Schule aktivieren.'
    if (!board.value.settings.enabled) return 'Die Nachhilfe ist für Schülerinnen und Schüler pausiert.'
    return board.value.settings.login_required
        ? 'Angebote sind nur nach der Anmeldung sichtbar.'
        : 'Angebote sind öffentlich und anonym sichtbar.'
})

async function copyLink() {
    const url = new URL(boardLink.value, window.location.origin).href
    manualLink.value = ''
    message.value = ''
    try {
        await navigator.clipboard.writeText(url)
        message.value = 'Schülerlink kopiert.'
    } catch {
        manualLink.value = url
        await nextTick()
        copyInput.value?.select()
    }
}

function chooseGuardian(person, assigned) {
    if (!person) return
    if (assigned) {
        save(api.guardian(person.id), { assigned: true }, 'Betreuung zugewiesen. Die Person muss sich danach neu anmelden.')
        return
    }
    pending.value = {
        person,
        last: board.value.settings.enabled && !board.value.guardians.some(other => other.active && other.id !== person.id),
        context: {
            action: 'bulk-roles',
            ids: [person.id],
            role_ids: [{ id: board.value.guardian_role_id, role_check: 2 }],
        },
    }
    confirming.value = true
}

function removeGuardian() {
    const { person } = pending.value
    pending.value = null
    save(api.guardian(person.id), { assigned: false }, 'Betreuung entfernt.')
}

function saveSettings() {
    save(api.settings(), { ...draft }, 'Zugang gespeichert.', false)
}

function moderate(offer) {
    save(api.moderate(offer.id), { hidden: !offer.hidden }, offer.hidden ? 'Sperre aufgehoben.' : 'Angebot gesperrt.')
}

function resolve(report) {
    save(api.resolve(report.id), {}, 'Meldung als geprüft markiert.')
}

function showError(failure) {
    const response = failure.response
    if ([401, 403, 503].includes(response?.status)) board.value = null
    if (response?.status === 503) {
        error.value = 'Das Datenbank-Update für die Nachhilfe steht noch aus. Bitte die Migration ausführen und erneut versuchen.'
    } else if ([401, 403].includes(response?.status)) {
        error.value = 'Kein Zugriff auf die Nachhilfe. Bitte Anmeldung und Berechtigung prüfen.'
    } else if (response?.status === 428) {
        error.value = 'Die Bestätigung ist abgelaufen. Bitte die Rollenänderung erneut bestätigen.'
    } else {
        error.value = Object.values(response?.data?.errors ?? {}).flat()[0] || 'Das hat nicht geklappt. Bitte erneut versuchen.'
    }
}

async function load(keepDraft = false, success = '') {
    busy.value = true
    manualLink.value = ''
    message.value = ''
    error.value = ''
    try {
        const { data } = await axios.get(api.index.url())
        if (!keepDraft || !board.value || !changed.value) Object.assign(draft, data.settings)
        if (!data.has_guardian) draft.enabled = false
        if (!board.value && !data.settings.enabled) expanded.value = true
        board.value = data
        candidate.value = null
        message.value = success
    } catch (failure) {
        board.value = null
        showError(failure)
    } finally {
        busy.value = false
    }
}

async function save(route, data, success, keepDraft = true) {
    if (busy.value) return
    busy.value = true
    message.value = ''
    error.value = ''
    try {
        await axios.request({ ...route, data })
        await load(keepDraft, success)
    } catch (failure) {
        showError(failure)
    } finally {
        busy.value = false
    }
}

onMounted(() => load())
</script>

<style scoped>
.hub {
    --ink: #211941;
    --violet: #6544d9;
    --soft: #f3efff;
    --line: #e4e1ed;
    --muted: #605c73;
    --gap: clamp(14px, 1.6vw, 22px);
    color: var(--ink);
    font-size: 15px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}
.hub--classic { max-width: 1330px; margin: auto; padding: 14px; }
.hub :deep(button) { font-weight: 650; }
button { appearance: none; background: transparent; border: 0; color: inherit; font: inherit; padding: 0; cursor: pointer; }
p, h2, fieldset, legend { margin: 0; padding: 0; }
.settings-toggle { display: none; }
.hub :deep(button:disabled) { cursor: default; opacity: .48; }
.hub :deep(button:focus-visible), .hub input:focus-visible, .student-link:focus-visible { outline: 3px solid #987dff; outline-offset: 3px; }
.intro, .person, .activation, .choice, h2, .refresh, .intro-actions, .student-link { display: flex; align-items: center; gap: 10px; }
.intro {
    position: relative;
    padding: 18px clamp(18px, 3vw, 38px);
    gap: clamp(12px, 3vw, 36px);
    background: var(--ink);
    color: #f5f2ff;
    border-radius: 22px;
}
.intro :is(h1, h2) { display: block; font-size: clamp(28px, 3.2vw, 44px); font-weight: 850; letter-spacing: -.05em; line-height: 1.15; margin: 3px 0; }
.eyebrow, .intro span { color: #d9ff67; }
.eyebrow { font-weight: 750; text-transform: uppercase; letter-spacing: .11em; font-size: 12px; }
.intro .duo { width: clamp(120px, 14vw, 180px); flex-shrink: 0; position: static; transform: none; }
.intro-actions { margin-left: auto; }
.student-link { background: #d9ff67; color: var(--ink); font-weight: 700; border-radius: 12px; padding: 11px 16px; text-decoration: none; white-space: nowrap; }
.student-link:hover { background: #e6ff99; }
.refresh { justify-content: center; margin-left: auto; width: 44px; height: 44px; flex-shrink: 0; border-radius: 50%; background: #ffffff19; }
.refresh:hover { background: #ffffff30; }
.notice { margin-top: 14px; padding: 10px 16px; border-radius: 12px; color: #244926; background: #e7fbd3; }
.notice--error { color: #831e21; background: #ffeded; }
.notice--warning { color: #673607; background: #fff1d2; }
.copy-link { display: block; font-weight: 650; }
.copy-link input { display: block; width: 100%; padding: 6px; margin-top: 6px; border: 1px solid #83a57c; border-radius: 6px; color: var(--ink); background: white; }
.workspace, aside { display: grid; align-items: start; gap: var(--gap); }
.workspace { grid-template-columns: minmax(0, 1fr) clamp(315px, 30%, 380px); margin-top: var(--gap); }
aside { grid-column: 2; grid-row: 1; min-width: 0; }
.hub :deep(.sheet) { min-width: 0; padding: var(--gap); border: 1px solid var(--line); background: white; border-radius: 19px; }
h2 { font-size: 21px; line-height: 1.25; letter-spacing: -.025em; }
h2 .v-icon { color: var(--violet); font-size: 23px; }
.hint, small { color: var(--muted); font-size: 14px; }
.hint { margin-top: 10px; }
.person, .activation { justify-content: space-between; margin-top: 10px; min-height: 40px; }
.person { padding-left: 12px; background: var(--soft); border-radius: 10px; }
.person-details { min-width: 0; padding-block: 6px; }
.person-email { display: block; overflow-wrap: anywhere; }
.remove { height: 40px; width: 40px; flex-shrink: 0; border-radius: 10px; }
.remove:hover { color: #912525; background: #ffeded; }
.action { color: white; background: var(--violet); width: 100%; padding: 11px; border-radius: 11px; margin-top: 12px; }
.action:hover { background: #4a2bb5; }
.activation, legend { font-weight: 700; }
.activation input {
    appearance: none;
    border: 0;
    margin: 0;
    width: 48px;
    padding: 4px;
    border-radius: 20px;
    background: #888499;
    cursor: pointer;
}
.activation input::before { display: block; content: ''; width: 20px; height: 20px; background: white; border-radius: 50%; }
.activation input:checked { background: var(--violet); }
.activation input:checked::before { transform: translateX(20px); }
.activation input:disabled { opacity: .5; cursor: default; }
fieldset { margin-top: 12px; border: 0; min-width: 0; }
.choice { padding: 10px; border: 1px solid var(--line); border-radius: 12px; margin-top: 8px; cursor: pointer; }
.choice.chosen { background: var(--soft); border-color: var(--violet); }
.choice input { margin: 0; width: 17px; height: 17px; flex: none; accent-color: var(--violet); appearance: auto; }
.choice small { display: block; }
@media (max-width: 930px) {
    .workspace { grid-template-columns: minmax(0, 1fr); }
    aside { grid-column: auto; grid-row: auto; grid-template-columns: repeat(auto-fit, minmax(min(290px, 100%), 1fr)); }
    aside.collapsed { display: none; }
    .settings-toggle { display: flex; align-items: center; gap: 10px; background: white; border: 1px solid var(--line); padding: 12px 16px; border-radius: 14px; }
    .settings-toggle .v-icon:last-child { margin-left: auto; }
}
@media (max-width: 710px) {
    .intro { display: grid; grid-template-columns: minmax(0, 1fr) min(23vw, 124px); font-size: 14px; gap: 12px 4px; }
    .intro .duo { width: 100%; grid-column: 2; grid-row: 1; }
    .intro-actions { grid-column: 1 / -1; margin: 0; }
    .student-link { padding: 10px 14px; }
}
</style>

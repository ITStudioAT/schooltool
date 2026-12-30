<template>
    <div
        v-if="config && config.is_auth"
        class="settings-page feature-rollouts-page"
        :class="{ 'settings-page--tiles': config?.admin_tile_navigation_enabled }">
        <v-container fluid class="ma-0 w-100 pa-2 settings-page-inner">
            <AdminTilePageHeader
                v-if="config.admin_tile_navigation_enabled"
                class="mb-3"
                title="Funktionsfreigaben"
                subtitle="Rollen, Lizenzen und Freigabestand"
                compact />
            <AdminSectionHero
                v-else
                class="mb-3"
                eyebrow="Verwaltung"
                title="Funktionsfreigaben"
                :active-section="activeSection"
                :chips="headerChips"
                :show-current-user-chip="true" />

            <div class="feature-rollouts-content">
                <p class="feature-rollouts-lead">
                    Diese Freigabe ergänzt Rollen und Lizenzen. Sie ersetzt sie nicht.
                </p>
                <h2 class="feature-rollouts-section-title">Funktionen</h2>
                <p class="feature-rollouts-section-note">
                    Wähle die Funktion, die du freigeben oder zurückhalten möchtest.
                </p>

                <div v-if="loading && !features.length" class="feature-rollouts-card pa-5" role="status">
                    Funktionsfreigaben werden geladen …
                </div>

                <template v-else-if="loadError">
                    <v-alert type="error" variant="tonal" class="mb-3" role="alert">
                        {{ loadError }}
                    </v-alert>
                    <v-btn color="primary" variant="flat" min-height="44" :loading="loading" @click="loadFeatures">
                        Erneut laden
                    </v-btn>
                </template>

                <template v-else>
                    <div class="feature-list mb-4" role="group" aria-label="Funktionsliste">
                        <button
                            v-for="feature in features"
                            :key="feature.key"
                            type="button"
                            class="feature-list-item"
                            :class="{ 'feature-list-item--active': feature.key === selectedFeatureKey }"
                            :aria-pressed="feature.key === selectedFeatureKey ? 'true' : 'false'"
                            @click="selectFeature(feature.key)">
                            <span class="feature-list-item__label">{{ feature.label }}</span>
                            <span class="feature-list-item__status">
                                Gespeichert: {{ modeLabel(feature.mode) }}
                            </span>
                        </button>
                    </div>

                    <div v-if="selectedFeature" class="feature-rollouts-card pa-4 pa-md-5" data-testid="feature-work-card">
                        <div class="feature-work-card__header">
                            <div>
                                <h3 class="feature-work-card__title">{{ selectedFeature.label }}</h3>
                                <p class="feature-work-card__saved">
                                    <span>Gespeicherter Status:</span>
                                    <v-chip size="small" variant="tonal" :color="savedStatusColor" class="ms-2" data-testid="saved-status-chip">
                                        {{ modeLabel(selectedFeature.mode) }}
                                    </v-chip>
                                </p>
                            </div>
                        </div>

                        <p v-if="selectedFeature.mode === 'legacy'" class="feature-work-card__hint">
                            Für diese bestehende Funktion bleibt die bisherige Einstellung bis zum ersten Speichern wirksam.
                        </p>

                        <v-alert
                            v-if="conflictMessage"
                            type="warning"
                            variant="tonal"
                            class="mb-4"
                            role="alert">
                            <div>{{ conflictMessage }}</div>
                            <v-btn
                                class="mt-3"
                                size="small"
                                color="warning"
                                variant="flat"
                                min-height="44"
                                :loading="loading"
                                @click="reloadAfterConflict">
                                Gespeicherten Stand neu laden
                            </v-btn>
                        </v-alert>

                        <v-alert v-if="saveError" type="error" variant="tonal" class="mb-4" role="alert">
                            {{ saveError }}
                        </v-alert>

                        <p v-if="statusMessage" class="feature-rollouts-status mb-3" role="status" aria-live="polite">
                            {{ statusMessage }}
                        </p>

                        <form @submit.prevent="saveDraft">
                            <fieldset class="feature-mode-fieldset mb-4" :disabled="isSaving">
                                <legend class="feature-mode-legend">Neue Freigabe</legend>
                                <v-radio-group v-model="draftMode" hide-details @update:model-value="handleDraftEdited">
                                    <v-radio
                                        v-for="option in selectableModes"
                                        :key="option.value"
                                        :value="option.value"
                                        :label="option.label" />
                                </v-radio-group>
                                <p v-if="selectedFeature.mode === 'legacy' && draftMode === null" class="feature-mode-legacy-note">
                                    Die bisherige Einstellung kann nicht erneut gewählt werden; lege fest, wie es weitergehen soll.
                                </p>
                            </fieldset>

                            <v-alert
                                v-if="draftMode === 'all'"
                                type="info"
                                variant="tonal"
                                class="mb-4"
                                data-testid="all-mode-explanation">
                                <strong>Für alle Berechtigten:</strong> Die Funktion wird für Konten mit passender Rolle
                                und, falls erforderlich, gültiger Lizenz freigeschaltet. Vorhandene Wahldaten bleiben erhalten.
                            </v-alert>

                            <section v-if="draftMode === 'pilot'" class="pilot-panel mb-4" aria-label="Pilotkonten">
                                <h4 class="pilot-panel__title">Pilotkonten</h4>

                                <div class="pilot-selected mb-4">
                                    <p class="pilot-subtitle">
                                        Vorgemerkte Konten ({{ draftPilots.length }})
                                    </p>
                                    <p v-if="!draftPilots.length" class="pilot-empty-note">
                                        Noch keine Pilotkonten vorgemerkt. Zum Speichern ist mindestens ein Konto nötig.
                                    </p>
                                    <ul v-else class="pilot-selected-list" aria-label="Vorgemerkte Pilotkonten">
                                        <li v-for="pilot in draftPilots" :key="pilot.id" class="pilot-selected-item">
                                            <span class="pilot-selected-item__copy">
                                                <strong>{{ pilot.label }}</strong>
                                                <span class="pilot-school-label">{{ pilot.school_label }}</span>
                                            </span>
                                            <v-btn
                                                size="small"
                                                variant="text"
                                                color="primary"
                                                min-height="44"
                                                :aria-label="`${pilot.label} entfernen`"
                                                @click="removePilot(pilot.id)">
                                                Entfernen
                                            </v-btn>
                                        </li>
                                    </ul>
                                </div>

                                <v-select
                                    v-model="selectedSchoolId"
                                    :items="schoolOptions"
                                    label="Schule für die Suche"
                                    variant="outlined"
                                    density="comfortable"
                                    hide-details
                                    class="mb-3"
                                    data-testid="pilot-school-select" />

                                <v-text-field
                                    v-model="searchTerm"
                                    label="Konten suchen"
                                    placeholder="Mindestens 2 Zeichen eingeben"
                                    variant="outlined"
                                    density="comfortable"
                                    clearable
                                    hide-details
                                    data-testid="pilot-search-input" />

                                <p class="pilot-search-hint mt-2 mb-3">
                                    Konten werden erst ab 2 Zeichen gesucht. Die Vormerkung bleibt beim Wechsel von Suche oder Schule erhalten.
                                </p>

                                <p v-if="searchError" class="pilot-search-error mb-3" role="alert">
                                    {{ searchError }}
                                </p>
                                <p v-else-if="isSearching" class="pilot-search-note mb-3" role="status">
                                    Konten werden gesucht …
                                </p>
                                <p v-else-if="!canSearch" class="pilot-search-note mb-3">
                                    Keine Kontenliste ohne Suche: Bitte Schule wählen und mindestens 2 Zeichen eingeben.
                                </p>
                                <p v-else-if="!searchResults.length" class="pilot-search-note mb-3">
                                    Keine Konten für diese Suche gefunden.
                                </p>

                                <ul v-if="canSearch && searchResults.length" class="pilot-results-list mb-2" aria-label="Kontosuchergebnisse">
                                    <li v-for="user in searchResults" :key="user.id" class="pilot-result-item">
                                        <span class="pilot-selected-item__copy">
                                            <strong>{{ user.label }}</strong>
                                            <span class="pilot-school-label">{{ user.school_label }}</span>
                                        </span>
                                        <v-btn
                                            size="small"
                                            :variant="isPilotSelected(user.id) ? 'tonal' : 'outlined'"
                                            color="primary"
                                            min-height="44"
                                            :disabled="isPilotSelected(user.id)"
                                            :aria-label="`${user.label} vormerken`"
                                            @click="addPilot(user)">
                                            {{ isPilotSelected(user.id) ? 'Vorgemerkt' : 'Vormerken' }}
                                        </v-btn>
                                    </li>
                                </ul>
                            </section>

                            <div class="feature-save-bar">
                                <p v-if="saveBlockReason" class="feature-save-blocker mb-0">
                                    {{ saveBlockReason }}
                                </p>
                                <v-btn
                                    type="submit"
                                    color="primary"
                                    variant="flat"
                                    min-height="44"
                                    :loading="isSaving"
                                    :disabled="!canSave">
                                    Freigabe speichern
                                </v-btn>
                            </div>
                        </form>
                    </div>
                </template>
            </div>
        </v-container>
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminSectionHero from '@/pages/admin/components/AdminSectionHero.vue'
import AdminTilePageHeader from '@/pages/admin/components/AdminTilePageHeader.vue'
import { index, pilotUsers, update } from '@/actions/App/Http/Controllers/Admin/FeatureRolloutController'

const MODE_LABELS = {
    legacy: 'Bisherige Freigabe',
    off: 'Aus',
    pilot: 'Pilot für ausgewählte Konten',
    all: 'Für alle Berechtigten',
}

const selectableModes = [
    { value: 'off', label: 'Aus' },
    { value: 'pilot', label: 'Pilot für ausgewählte Konten' },
    { value: 'all', label: 'Für alle Berechtigten' },
]

const adminStore = useAdminStore()
const { config } = storeToRefs(adminStore)

const features = ref([])
const schools = ref([])
const selectedFeatureKey = ref('')
const loading = ref(false)
const loadError = ref('')

const draftMode = ref(null)
const draftPilots = ref([])
const selectedSchoolId = ref(null)
const searchTerm = ref('')
const searchResults = ref([])
const isSearching = ref(false)
const searchError = ref('')

const isSaving = ref(false)
const saveError = ref('')
const conflictMessage = ref('')
const statusMessage = ref('')

let searchSequence = 0
let searchAbortController = null

const activeSection = {
    icon: 'mdi-toggle-switch-check-outline',
    label: 'Funktionsfreigaben',
    note: 'Rollen und Lizenzen bleiben Voraussetzung.',
}

const headerChips = computed(() => {
    const school = config.value?.selected_school
    const schoolName = school?.long_name || school?.name

    return schoolName ? [{ text: schoolName, icon: 'mdi-school' }] : []
})

const selectedFeature = computed(() =>
    features.value.find((feature) => feature.key === selectedFeatureKey.value) || null)

const schoolOptions = computed(() =>
    schools.value.map((school) => ({ title: school.label, value: school.id })))

const savedStatusColor = computed(() => {
    switch (selectedFeature.value?.mode) {
        case 'all':
            return 'success'
        case 'pilot':
            return 'primary'
        case 'off':
            return 'error'
        default:
            return 'secondary'
    }
})

const canSearch = computed(() =>
    selectedSchoolId.value !== null
    && selectedSchoolId.value !== undefined
    && String(searchTerm.value || '').trim().length >= 2)

const isDirty = computed(() => {
    const feature = selectedFeature.value

    if (!feature || !draftMode.value || draftMode.value === 'legacy') {
        return false
    }

    if (draftMode.value !== feature.mode) {
        return true
    }

    if (draftMode.value === 'pilot') {
        const savedIds = (Array.isArray(feature.pilots) ? feature.pilots : []).map((pilot) => pilot.id).sort((a, b) => a - b)
        const draftIds = draftPilots.value.map((pilot) => pilot.id).sort((a, b) => a - b)

        return JSON.stringify(savedIds) !== JSON.stringify(draftIds)
    }

    return false
})

const saveBlockReason = computed(() => {
    if (!selectedFeature.value) {
        return ''
    }

    if (!draftMode.value) {
        return 'Bitte wähle eine neue Freigabe aus.'
    }

    if (conflictMessage.value) {
        return 'Bitte lade zuerst den aktuellen gespeicherten Stand neu.'
    }

    if (isSearching.value) {
        return 'Die Kontosuche läuft noch – Speichern ist kurzzeitig gesperrt.'
    }

    if (draftMode.value === 'pilot' && draftPilots.value.length === 0) {
        return 'Mindestens ein Pilotkonto ist erforderlich.'
    }

    if (!isDirty.value) {
        return 'Keine ungespeicherten Änderungen vorhanden.'
    }

    return ''
})

const canSave = computed(() => !isSaving.value && !loading.value && saveBlockReason.value === '')

watch([selectedSchoolId, searchTerm], () => {
    runSearch()
})

onMounted(() => {
    loadFeatures()
})

onBeforeUnmount(() => {
    cancelPendingSearch()
})

function modeLabel(mode) {
    return MODE_LABELS[mode] || mode
}

function resetDraftForSelectedFeature() {
    const feature = selectedFeature.value
    draftMode.value = feature && feature.mode !== 'legacy' ? feature.mode : null
    draftPilots.value = feature && Array.isArray(feature.pilots)
        ? feature.pilots.map((pilot) => ({ ...pilot }))
        : []
    saveError.value = ''
    conflictMessage.value = ''
}

function cancelPendingSearch() {
    searchSequence += 1
    if (searchAbortController) {
        searchAbortController.abort()
        searchAbortController = null
    }
    isSearching.value = false
}

function resetPilotSearch() {
    cancelPendingSearch()
    searchTerm.value = ''
    selectedSchoolId.value = schools.value.length ? schools.value[0].id : null
    searchResults.value = []
    searchError.value = ''
}

function selectFeature(key) {
    if (key === selectedFeatureKey.value) {
        return
    }

    selectedFeatureKey.value = key
    statusMessage.value = ''
    resetDraftForSelectedFeature()
    resetPilotSearch()
}

function handleDraftEdited() {
    saveError.value = ''
    statusMessage.value = ''
}

async function loadFeatures() {
    loading.value = true
    loadError.value = ''

    try {
        const { data } = await axios.get(index.url(), { headers: { Accept: 'application/json' } })
        features.value = Array.isArray(data?.features) ? data.features : []
        schools.value = Array.isArray(data?.schools) ? data.schools : []

        const nextFeature = features.value.find((feature) => feature.key === selectedFeatureKey.value)
            || features.value.find((feature) => feature.key === 'elections')
            || features.value[0]
            || null

        selectedFeatureKey.value = nextFeature ? nextFeature.key : ''
        resetDraftForSelectedFeature()
        resetPilotSearch()
        statusMessage.value = ''
    } catch (error) {
        loadError.value = 'Funktionsfreigaben konnten nicht geladen werden. Bitte prüfe deine Verbindung und versuche es erneut.'
    } finally {
        loading.value = false
    }
}

async function reloadAfterConflict() {
    await loadFeatures()
    if (!loadError.value) {
        statusMessage.value = 'Aktueller gespeicherter Stand wurde geladen. Bitte prüfe den Entwurf vor dem Speichern.'
    }
}

async function runSearch() {
    if (!canSearch.value) {
        cancelPendingSearch()
        searchResults.value = []
        searchError.value = ''
        return
    }

    const currentSequence = ++searchSequence
    if (searchAbortController) {
        searchAbortController.abort()
    }
    const controller = new AbortController()
    searchAbortController = controller

    isSearching.value = true
    searchError.value = ''

    try {
        const { data } = await axios.get(
            pilotUsers.url({ query: { school_id: selectedSchoolId.value, search: String(searchTerm.value).trim() } }),
            { signal: controller.signal, headers: { Accept: 'application/json' } },
        )

        if (currentSequence !== searchSequence) {
            return
        }

        searchResults.value = Array.isArray(data?.users) ? data.users : []
        isSearching.value = false
    } catch (error) {
        if (currentSequence !== searchSequence || axios.isCancel?.(error) || error?.name === 'CanceledError') {
            return
        }

        searchResults.value = []
        isSearching.value = false
        searchError.value = 'Kontosuche fehlgeschlagen. Bitte prüfe deine Verbindung und versuche es erneut.'
    }
}

function isPilotSelected(userId) {
    return draftPilots.value.some((pilot) => pilot.id === userId)
}

function addPilot(user) {
    if (isPilotSelected(user.id)) {
        return
    }

    draftPilots.value = [
        ...draftPilots.value,
        {
            id: user.id,
            label: user.label,
            school_id: user.school_id,
            school_label: user.school_label,
        },
    ]
    handleDraftEdited()
}

function removePilot(userId) {
    draftPilots.value = draftPilots.value.filter((pilot) => pilot.id !== userId)
    handleDraftEdited()
}

function validationMessage(error) {
    const errors = error?.response?.data?.errors
    if (errors && typeof errors === 'object') {
        const first = Object.values(errors).flat()[0]
        if (typeof first === 'string' && first.trim()) {
            return `Speichern fehlgeschlagen: ${first}`
        }
    }

    const message = error?.response?.data?.message
    if (typeof message === 'string' && message.trim()) {
        return `Speichern fehlgeschlagen: ${message}`
    }

    return 'Die Freigabe konnte nicht gespeichert werden (ungültige Eingaben). Bitte prüfe Modus und Pilotkonten.'
}

async function saveDraft() {
    if (!canSave.value || !selectedFeature.value) {
        return
    }

    const featureKey = selectedFeature.value.key
    const payload = {
        mode: draftMode.value,
        revision: selectedFeature.value.revision,
        pilot_user_ids: draftMode.value === 'pilot' ? draftPilots.value.map((pilot) => pilot.id) : [],
    }

    isSaving.value = true
    saveError.value = ''
    statusMessage.value = ''

    try {
        const { data } = await axios.put(update.url({ feature: featureKey }), payload, {
            headers: { Accept: 'application/json' },
        })

        if (data?.feature) {
            const position = features.value.findIndex((feature) => feature.key === featureKey)
            if (position !== -1) {
                features.value.splice(position, 1, data.feature)
            }
        }

        if (selectedFeatureKey.value === featureKey) {
            resetDraftForSelectedFeature()
        }
        statusMessage.value = 'Freigabe gespeichert.'
    } catch (error) {
        const status = error?.response?.status
        if (status === 409) {
            conflictMessage.value = 'Die Freigabe wurde zwischenzeitlich geändert. Dein veralteter Entwurf wurde nicht gespeichert und es wurde nichts überschrieben. Lade den gespeicherten Stand neu, bevor du erneut speicherst.'
        } else if (status === 422) {
            saveError.value = validationMessage(error)
        } else {
            saveError.value = 'Die Freigabe konnte nicht gespeichert werden. Bitte prüfe deine Verbindung und versuche es erneut.'
        }
    } finally {
        isSaving.value = false
    }
}
</script>

<style scoped>
.feature-rollouts-page {
    position: relative;
    min-height: 100vh;
    background: #f7f8fa;
    color: #192838;
}

.feature-rollouts-page :deep(.settings-page-inner),
.feature-rollouts-page .settings-page-inner {
    max-width: 1100px;
    margin-inline: auto !important;
    padding: 24px clamp(12px, 3vw, 40px) 32px !important;
}

.feature-rollouts-content {
    max-width: 960px;
}

.feature-rollouts-lead {
    margin: 0 0 20px;
    color: #42596b;
    font-size: 1rem;
}

.feature-rollouts-section-title {
    margin: 0;
    font-size: 1.35rem;
    font-weight: 700;
}

.feature-rollouts-section-note {
    margin: 4px 0 16px;
    color: #42596b;
}

.feature-list {
    display: grid;
    gap: 10px;
}

.feature-list-item {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    width: 100%;
    min-height: 52px;
    padding: 12px 16px;
    border: 1px solid #cdd8e1;
    border-radius: 12px;
    background: #ffffff;
    color: #192838;
    text-align: left;
    cursor: pointer;
}

.feature-list-item:hover {
    border-color: #174969;
}

.feature-list-item--active {
    border-color: #174969;
    box-shadow: 0 0 0 1px #174969 inset;
    background: #f2f7fb;
}

.feature-list-item__label {
    font-weight: 650;
}

.feature-list-item__status {
    color: #36556d;
    font-size: 0.875rem;
    font-weight: 550;
}

.feature-rollouts-card {
    border: 1px solid #cdd8e1;
    border-radius: 12px;
    background: #ffffff;
}

.feature-work-card__title {
    margin: 0;
    font-size: 1.2rem;
    font-weight: 700;
}

.feature-work-card__saved {
    display: flex;
    align-items: center;
    margin: 6px 0 0;
    color: #42596b;
}

.feature-work-card__hint {
    margin: 10px 0 16px;
    color: #36556d;
}

.feature-mode-fieldset {
    margin: 0;
    padding: 0;
    border: 0;
}

.feature-mode-legend {
    margin-bottom: 6px;
    font-weight: 650;
}

.feature-mode-legacy-note {
    margin: 8px 0 0;
    color: #42596b;
    font-size: 0.875rem;
}

.pilot-panel {
    padding: 16px;
    border: 1px solid #d5dde5;
    border-radius: 10px;
    background: #f8fafc;
}

.pilot-panel__title {
    margin: 0 0 10px;
    font-size: 1rem;
    font-weight: 700;
}

.pilot-subtitle {
    margin: 0 0 8px;
    font-weight: 600;
}

.pilot-empty-note,
.pilot-search-hint,
.pilot-search-note {
    margin: 0;
    color: #42596b;
    font-size: 0.875rem;
}

.pilot-selected-list,
.pilot-results-list {
    margin: 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid #d5dde5;
}

.pilot-selected-item,
.pilot-result-item {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 6px 0;
    border-bottom: 1px solid #e3eaf0;
}

.pilot-selected-item__copy {
    display: flex;
    flex-direction: column;
}

.pilot-school-label {
    color: #42596b;
    font-size: 0.875rem;
}

.pilot-search-error {
    color: #b3261e;
    font-weight: 600;
}

.feature-save-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
}

.feature-save-blocker {
    margin-right: auto;
    color: #42596b;
    font-size: 0.875rem;
}

.feature-rollouts-status {
    color: #245038;
    font-weight: 600;
}

.feature-rollouts-page :deep(button:focus-visible),
.feature-rollouts-page :deep(.v-field--focused .v-field__outline) {
    outline: 3px solid #246da1;
    outline-offset: 2px;
}

@media (max-width: 600px) {
    .feature-save-blocker {
        width: 100%;
        margin-right: 0;
    }
}
</style>

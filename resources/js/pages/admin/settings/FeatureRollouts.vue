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
                    Hier siehst du alle zentral verwalteten Funktionen. Wähle eine Funktion aus, um ihre Freigabe im selben Editor festzulegen.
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

                <div v-else class="feature-rollouts-layout">
                    <ul ref="listRef" class="feature-list" role="list" aria-label="Funktionsliste">
                        <li v-for="feature in features" :key="feature.key">
                            <button
                                type="button"
                                class="feature-list-item"
                                :class="{ 'feature-list-item--active': feature.key === selectedFeatureKey }"
                                :aria-pressed="feature.key === selectedFeatureKey ? 'true' : 'false'"
                                :disabled="isSaving"
                                @click="selectFeature(feature.key)">
                                <span class="feature-list-item__label">{{ feature.label }}</span>
                                <span v-if="audienceStatusLines(feature).length" class="feature-list-item__audience-list">
                                    <span
                                        v-for="line in audienceStatusLines(feature)"
                                        :key="line.key"
                                        class="feature-list-item__status feature-list-item__audience-line">
                                        {{ line.text }}
                                    </span>
                                </span>
                                <span v-else class="feature-list-item__status">
                                    {{ modeLabel(feature.effective_mode) }}
                                </span>
                            </button>
                        </li>
                    </ul>

                    <div
                        v-if="selectedFeature"
                        ref="workCardRef"
                        class="feature-work-card feature-rollouts-card pa-4 pa-md-5"
                        data-testid="feature-work-card"
                        tabindex="-1">
                        <div class="feature-work-card__header">
                            <div>
                                <h3 class="feature-work-card__title">{{ selectedFeature.label }}</h3>
                                <template v-if="editorSource">
                                    <p class="feature-work-card__saved">
                                        <span>Aktueller Status:</span>
                                        <v-chip size="small" variant="tonal" :color="savedStatusColor" class="ms-2" data-testid="saved-status-chip">
                                            {{ modeLabel(editorSource.effective_mode) }}
                                        </v-chip>
                                    </p>
                                    <p
                                        v-if="editorSource.status_note"
                                        class="feature-work-card__status-note"
                                        data-testid="feature-status-note">
                                        {{ editorSource.status_note }}
                                    </p>
                                    <p
                                        v-if="editorSource.mode !== 'legacy' && editorSource.mode !== editorSource.effective_mode"
                                        class="feature-work-card__configured-mode"
                                        data-testid="configured-mode-note">
                                        Eingestellte Freigabe: {{ modeLabel(editorSource.mode) }}
                                    </p>
                                </template>
                            </div>
                        </div>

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

                        <div
                            v-if="usesAudiences && availableAudiences.length"
                            class="audience-switches mb-4"
                            role="group"
                            aria-label="Freigabebereich">
                            <button
                                v-for="audience in availableAudiences"
                                :key="audience.key"
                                type="button"
                                class="audience-switch"
                                :class="{ 'audience-switch--active': audience.key === activeAudienceKey }"
                                :aria-pressed="audience.key === activeAudienceKey ? 'true' : 'false'"
                                :disabled="isSaving"
                                :data-testid="`audience-switch-${audience.key}`"
                                @click="selectAudience(audience.key)">
                                <span class="audience-switch__label">{{ audienceTitle(audience) }}</span>
                                <span class="audience-switch__status">{{ modeLabel(audience.effective_mode) }}</span>
                            </button>
                        </div>

                        <p v-if="usesAudiences && !selectedAudience" class="feature-rollouts-section-note mb-4" role="status">
                            Für diese Funktion ist kein Freigabebereich verfügbar.
                        </p>

                        <template v-if="editorSource">
                        <v-alert
                            v-if="selectedFeature.scope === 'public_access' && (!usesAudiences || selectedAudience?.key === 'public')"
                            type="info"
                            variant="tonal"
                            class="mb-4"
                            data-testid="public-access-explanation">
                            <strong>Öffentliche Zugänge:</strong> „Aus“ sperrt auch die öffentlichen Zugänge.
                            Bei „Pilot“ müssen sich die ausgewählten Konten anmelden, um die Funktion zu nutzen.
                        </v-alert>

                        <v-alert
                            v-if="selectedFeature.scope === 'public_design' && (!usesAudiences || selectedAudience?.key === 'public')"
                            type="info"
                            variant="tonal"
                            class="mb-4"
                            data-testid="public-design-explanation">
                            <strong>Homepage-Design:</strong> „Aus“ bedeutet, dass das bisherige Design weiter gilt –
                            die Webseite wird nicht gesperrt. „Pilot“ gilt nur für angemeldete Pilotkonten.
                        </v-alert>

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
                            </fieldset>

                            <v-alert
                                v-if="draftMode === 'super_admin'"
                                type="info"
                                variant="tonal"
                                class="mb-4"
                                data-testid="super-admin-mode-explanation">
                                <strong>Nur für Super-Admins:</strong> Beschränkung auf aktive Konten mit der Rolle super_admin.
                                Rollen und Lizenzen bleiben Voraussetzung; öffentliche Gäste sind ausgeschlossen.
                            </v-alert>

                            <v-alert
                                v-if="draftMode === 'all'"
                                type="info"
                                variant="tonal"
                                class="mb-4"
                                data-testid="all-mode-explanation">
                                <strong>Für alle Berechtigten:</strong> Die Funktion wird für Konten mit passender Rolle
                                und, falls erforderlich, gültiger Lizenz freigeschaltet.
                            </v-alert>

                            <fieldset
                                v-if="isAdminAudience && roleOptions.length && (draftMode === 'all' || draftMode === 'pilot')"
                                class="role-panel mb-4"
                                :disabled="isSaving"
                                data-testid="role-panel">
                                <legend class="role-panel__legend">Rollen für die Verwaltung</legend>
                                <p class="role-panel__hint">
                                    Die ausgewählten Rollen bleiben eine zusätzliche Voraussetzung.
                                </p>
                                <div class="role-options">
                                    <v-checkbox
                                        v-for="role in roleOptions"
                                        :key="role.name"
                                        :model-value="draftRoleNames.includes(role.name)"
                                        :true-value="true"
                                        :false-value="false"
                                        :label="role.label"
                                        hide-details
                                        density="compact"
                                        :data-testid="`role-checkbox-${role.name}`"
                                        @update:model-value="toggleRole(role.name, $event)" />
                                </div>
                            </fieldset>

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
                        </template>
                    </div>
                </div>
            </div>
        </v-container>
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminSectionHero from '@/pages/admin/components/AdminSectionHero.vue'
import AdminTilePageHeader from '@/pages/admin/components/AdminTilePageHeader.vue'
import { index, pilotUsers, update } from '@/actions/App/Http/Controllers/Admin/FeatureRolloutController'

const MODE_LABELS = {
    off: 'Aus',
    super_admin: 'Nur für Super-Admins',
    pilot: 'Pilot',
    all: 'Für alle Berechtigten',
}

const integratedV4Features = new Set(['admin_design', 'homepage', 'sepp'])
const germanCollator = new Intl.Collator('de')

const selectableModes = [
    { value: 'off', label: 'Aus' },
    { value: 'super_admin', label: 'Nur für Super-Admins' },
    { value: 'pilot', label: 'Pilot für ausgewählte Konten' },
    { value: 'all', label: 'Für alle Berechtigten' },
]

const adminStore = useAdminStore()
const { config } = storeToRefs(adminStore)

const features = ref([])
const schools = ref([])
const listRef = ref(null)
const workCardRef = ref(null)
const selectedFeatureKey = ref('')
const selectedAudienceKey = ref('')
const loading = ref(false)
const loadError = ref('')

const draftMode = ref(null)
const draftPilots = ref([])
const draftRoleNames = ref([])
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

const usesAudiences = computed(() => Array.isArray(selectedFeature.value?.audiences))

const availableAudiences = computed(() => usesAudiences.value ? selectedFeature.value.audiences : [])

const selectedAudience = computed(() => {
    if (!usesAudiences.value) {
        return null
    }

    return availableAudiences.value.find((audience) => audience.key === selectedAudienceKey.value)
        || availableAudiences.value[0]
        || null
})

const activeAudienceKey = computed(() => selectedAudience.value?.key || '')

const editorSource = computed(() => usesAudiences.value ? selectedAudience.value : selectedFeature.value)

const isAdminAudience = computed(() => Boolean(usesAudiences.value && selectedAudience.value?.key === 'admin'))

const roleOptions = computed(() => {
    if (!isAdminAudience.value) {
        return []
    }

    const options = selectedFeature.value?.role_options
    return Array.isArray(options) ? options : []
})

const schoolOptions = computed(() =>
    schools.value.map((school) => ({ title: school.label, value: school.id })))

const savedStatusColor = computed(() => {
    switch (editorSource.value?.effective_mode) {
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
    const source = editorSource.value

    if (!source || !draftMode.value || draftMode.value === 'legacy') {
        return false
    }

    if (draftMode.value !== source.mode) {
        return true
    }

    if (draftMode.value === 'pilot') {
        const savedIds = (Array.isArray(source.pilots) ? source.pilots : []).map((pilot) => pilot.id).sort((a, b) => a - b)
        const draftIds = draftPilots.value.map((pilot) => pilot.id).sort((a, b) => a - b)

        if (JSON.stringify(savedIds) !== JSON.stringify(draftIds)) {
            return true
        }
    }

    if (isAdminAudience.value && (draftMode.value === 'all' || draftMode.value === 'pilot')) {
        const savedNames = savedRoleNamesFor(source)
        const draftNames = [...draftRoleNames.value].sort()

        return JSON.stringify(savedNames) !== JSON.stringify(draftNames)
    }

    return false
})

const saveBlockReason = computed(() => {
    if (!selectedFeature.value) {
        return ''
    }

    if (usesAudiences.value && !selectedAudience.value) {
        return 'Für diese Funktion ist kein Freigabebereich verfügbar.'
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

    if (isAdminAudience.value && (draftMode.value === 'all' || draftMode.value === 'pilot') && !draftRoleNames.value.length) {
        return 'Mindestens eine Rolle ist erforderlich.'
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
    return MODE_LABELS[mode] || ''
}

function defaultAudienceKey(feature) {
    const audiences = Array.isArray(feature?.audiences) ? feature.audiences : []
    if (audiences.some((audience) => audience.key === 'admin')) {
        return 'admin'
    }

    return audiences[0]?.key || ''
}

function audienceTitle(audience) {
    if (audience.label) {
        return audience.label
    }

    return audience.key === 'admin' ? 'Verwaltung' : 'Schüler & öffentliche Zugänge'
}

function audienceStatusLines(feature) {
    const audiences = Array.isArray(feature?.audiences) ? feature.audiences : []
    if (!audiences.length) {
        return []
    }

    const sortedAudiences = [...audiences].sort((first, second) => {
        if (first.key === second.key) {
            return 0
        }

        return first.key === 'admin' ? -1 : 1
    })

    return sortedAudiences.map((audience) => ({
        key: audience.key,
        text: audiences.length === 1
            ? modeLabel(audience.effective_mode)
            : `${audience.key === 'admin' ? 'Verwaltung' : 'Schüler/öffentlich'}: ${modeLabel(audience.effective_mode)}`,
    }))
}

function savedRoleNamesFor(source) {
    const offeredNames = roleOptions.value.map((role) => role.name)
    if (source?.role_names === null || source?.role_names === undefined) {
        return [...offeredNames].sort()
    }

    return (Array.isArray(source.role_names) ? source.role_names : [])
        .filter((name) => offeredNames.includes(name))
        .sort()
}

function resetDraftForSelectedFeature() {
    const source = editorSource.value
    draftMode.value = source && source.mode !== 'legacy' ? source.mode : null
    draftPilots.value = source && Array.isArray(source.pilots)
        ? source.pilots.map((pilot) => ({ ...pilot }))
        : []
    draftRoleNames.value = isAdminAudience.value ? savedRoleNamesFor(source) : []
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

async function selectFeature(key) {
    if (isSaving.value) {
        return
    }

    if (key !== selectedFeatureKey.value) {
        selectedFeatureKey.value = key
        selectedAudienceKey.value = defaultAudienceKey(selectedFeature.value)
        statusMessage.value = ''
        resetDraftForSelectedFeature()
        resetPilotSearch()
        await nextTick()
    }

    bringEditorIntoViewOnStackedLayout()
}

function selectAudience(key) {
    if (isSaving.value || key === activeAudienceKey.value) {
        return
    }

    const audience = availableAudiences.value.find((item) => item.key === key)
    if (!audience) {
        return
    }

    selectedAudienceKey.value = key
    statusMessage.value = ''
    resetDraftForSelectedFeature()
    resetPilotSearch()
}

function bringEditorIntoViewOnStackedLayout() {
    const card = workCardRef.value
    const list = listRef.value
    if (!card || !list) {
        return
    }

    const isStacked = card.getBoundingClientRect().left <= list.getBoundingClientRect().left + 1
    if (!isStacked) {
        return
    }

    card.focus({ preventScroll: true })
    if (typeof card.scrollIntoView === 'function') {
        card.scrollIntoView({ block: 'start', behavior: 'auto' })
    }
}

function handleDraftEdited() {
    saveError.value = ''
    statusMessage.value = ''
}

function toggleRole(roleName, checked) {
    if (isSaving.value || typeof checked !== 'boolean') {
        return
    }

    if (checked) {
        if (!draftRoleNames.value.includes(roleName)) {
            draftRoleNames.value = [...draftRoleNames.value, roleName]
        }
    } else {
        draftRoleNames.value = draftRoleNames.value.filter((name) => name !== roleName)
    }

    handleDraftEdited()
}

async function loadFeatures() {
    loading.value = true
    loadError.value = ''

    try {
        const { data } = await axios.get(index.url(), { headers: { Accept: 'application/json' } })
        const rawFeatures = Array.isArray(data?.features) ? data.features : []
        features.value = rawFeatures
            .filter(({ key }) => !integratedV4Features.has(key))
            .sort((first, second) => germanCollator.compare(String(first.label || ''), String(second.label || '')))
        schools.value = Array.isArray(data?.schools) ? data.schools : []

        const nextFeature = features.value.find((feature) => feature.key === selectedFeatureKey.value)
            || features.value[0]
            || null

        selectedFeatureKey.value = nextFeature ? nextFeature.key : ''
        if (nextFeature && Array.isArray(nextFeature.audiences)) {
            const selectedStillAvailable = nextFeature.audiences.some((audience) => audience.key === selectedAudienceKey.value)
            if (!selectedStillAvailable) {
                selectedAudienceKey.value = defaultAudienceKey(nextFeature)
            }
        } else {
            selectedAudienceKey.value = ''
        }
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
        const query = {
            feature: selectedFeatureKey.value,
            school_id: selectedSchoolId.value,
            search: String(searchTerm.value).trim(),
        }
        if (usesAudiences.value && activeAudienceKey.value) {
            query.audience = activeAudienceKey.value
        }

        const { data } = await axios.get(
            pilotUsers.url({ query }),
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
    if (!canSave.value || !selectedFeature.value || !editorSource.value) {
        return
    }

    const featureKey = selectedFeature.value.key
    const payload = {
        mode: draftMode.value,
        revision: editorSource.value.revision,
        pilot_user_ids: draftMode.value === 'pilot' ? draftPilots.value.map((pilot) => pilot.id) : [],
    }
    if (usesAudiences.value && selectedAudience.value) {
        payload.audience = selectedAudience.value.key
    }
    if (isAdminAudience.value && (draftMode.value === 'all' || draftMode.value === 'pilot')) {
        payload.role_names = [...draftRoleNames.value]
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
    container-type: inline-size;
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

.feature-rollouts-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    grid-template-areas:
        'list'
        'editor';
    gap: 20px;
    align-items: start;
}

.feature-list {
    grid-area: list;
    display: grid;
    gap: 10px;
    min-width: 0;
    margin: 0;
    padding: 0;
    list-style: none;
}

.feature-work-card {
    grid-area: editor;
    min-width: 0;
    scroll-margin-top: 88px;
}

.feature-work-card:focus:not(:focus-visible) {
    outline: none;
}

.feature-work-card:focus-visible {
    outline: 3px solid #246da1;
    outline-offset: 2px;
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
    flex: 1 1 10rem;
    min-width: 0;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.feature-list-item__audience-list {
    display: flex;
    flex: 1 1 14rem;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
    max-width: 100%;
    text-align: right;
}

.feature-list-item__audience-line {
    white-space: normal;
    overflow-wrap: anywhere;
}

@media (max-width: 600px) {
    .feature-list-item__audience-list {
        flex-basis: 100%;
        text-align: left;
    }
}

@container (min-width: 660px) {
    .feature-rollouts-layout {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        grid-template-areas:
            'list editor';
        column-gap: 24px;
    }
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

.feature-work-card__status-note,
.feature-work-card__configured-mode {
    margin: 6px 0 0;
    color: #36556d;
    font-size: 0.875rem;
}

.audience-switches {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.audience-switch {
    display: flex;
    flex: 1 1 200px;
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
    min-height: 52px;
    padding: 10px 12px;
    border: 1px solid #cdd8e1;
    border-radius: 10px;
    background: #ffffff;
    color: #192838;
    text-align: left;
    cursor: pointer;
}

.audience-switch:hover:not(:disabled) {
    border-color: #174969;
}

.audience-switch--active {
    border-color: #174969;
    box-shadow: 0 0 0 1px #174969 inset;
    background: #f2f7fb;
}

.audience-switch:disabled {
    cursor: default;
    opacity: 0.7;
}

.audience-switch__label {
    font-size: 0.9rem;
    font-weight: 650;
}

.audience-switch__status {
    color: #36556d;
    font-size: 0.8rem;
    font-weight: 550;
}

.role-panel {
    margin: 0;
    padding: 12px 16px;
    border: 1px solid #d5dde5;
    border-radius: 10px;
    background: #f8fafc;
}

.role-panel__legend {
    padding: 0 4px;
    font-size: 0.95rem;
    font-weight: 650;
}

.role-panel__hint {
    margin: 0 0 4px;
    color: #42596b;
    font-size: 0.875rem;
}

.role-options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    column-gap: 12px;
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

<template>
    <div
        v-if="config && config.is_auth"
        class="user-licence-management-page"
        :class="{ 'settings-page': !embedded, 'settings-page--tiles': !embedded && config?.admin_tile_navigation_enabled }">
        <v-container fluid class="ma-0 w-100 pa-2 settings-page-inner">
            <template v-if="!embedded">
                <AdminTilePageHeader
                    v-if="config.admin_tile_navigation_enabled"
                    class="mb-3"
                    title="User-Lizenzen"
                    :subtitle="activeTabLabel"
                    compact />
                <AdminSectionHero
                    v-else
                    class="mb-3"
                    eyebrow="Verwaltung"
                    title="User-Lizenzen"
                    :active-section="activeSection"
                    :chips="headerChips"
                    :show-current-user-chip="true" />

                <LicenceAreaNavigation />

                <RouterLink class="d-inline-flex align-center ga-2 mb-3" to="/admin/userlizenzen/altbestand">
                    <v-icon icon="mdi-history" size="18" aria-hidden="true" />
                    Bisherige persönliche Vergaben
                </RouterLink>
            </template>

            <div class="user-licence-tabs mb-3" role="tablist" aria-label="Bereiche der User-Lizenzen" @keydown="handleTabKey">
                <button
                    id="user-licence-tab-models"
                    type="button"
                    role="tab"
                    class="user-licence-tab"
                    :class="{ 'user-licence-tab--active': activeTab === 'models' }"
                    :aria-selected="activeTab === 'models' ? 'true' : 'false'"
                    :tabindex="activeTab === 'models' ? 0 : -1"
                    aria-controls="user-licence-panel-models"
                    @click="activeTab = 'models'">
                    <v-icon icon="mdi-card-account-details-outline" size="18" aria-hidden="true" />
                    <span>Lizenzmodelle</span>
                </button>
                <button
                    id="user-licence-tab-assignments"
                    type="button"
                    role="tab"
                    class="user-licence-tab"
                    :class="{ 'user-licence-tab--active': activeTab === 'assignments' }"
                    :aria-selected="activeTab === 'assignments' ? 'true' : 'false'"
                    :tabindex="activeTab === 'assignments' ? 0 : -1"
                    aria-controls="user-licence-panel-assignments"
                    @click="activeTab = 'assignments'">
                    <v-icon icon="mdi-account-key-outline" size="18" aria-hidden="true" />
                    <span>Vergabe</span>
                </button>
            </div>

            <section
                v-if="activeTab === 'models'"
                id="user-licence-panel-models"
                role="tabpanel"
                aria-labelledby="user-licence-tab-models">
                <v-sheet rounded="xl" class="user-licence-card pa-4 pa-md-5">
                    <div class="user-licence-card-head mb-4">
                        <div>
                            <h2 class="text-h6 font-weight-bold ma-0">Lizenzmodelle</h2>
                            <p class="text-body-2 text-medium-emphasis mt-1 mb-0">
                                Modelle verbinden ein Modul mit freigegebenen Rollen. Bestehende Rollen bleiben unverändert.
                            </p>
                        </div>
                        <v-btn
                            color="primary"
                            variant="flat"
                            rounded="lg"
                            prepend-icon="mdi-plus"
                            min-height="44"
                            :disabled="loadingIndex"
                            @click="openCreateModelDialog">
                            Neues Lizenzmodell
                        </v-btn>
                    </div>

                    <p v-if="statusMessage" class="user-licence-status mb-3" role="status" aria-live="polite">
                        {{ statusMessage }}
                    </p>

                    <div v-if="loadingIndex" class="user-licence-empty" role="status">
                        Lizenzmodelle werden geladen …
                    </div>
                    <template v-else-if="indexError">
                        <v-alert type="error" variant="tonal" role="alert" class="mb-3">{{ indexError }}</v-alert>
                        <v-btn color="primary" variant="flat" min-height="44" @click="loadIndex">Erneut laden</v-btn>
                    </template>
                    <p v-else-if="models.length === 0" class="user-licence-empty">
                        Noch keine Lizenzmodelle angelegt. Lege das erste Modell für User-Lizenzen an.
                    </p>
                    <ul v-else class="user-licence-list" aria-label="Vorhandene Lizenzmodelle">
                        <li v-for="model in models" :key="model.id" class="user-licence-row user-licence-model-row">
                            <div class="user-licence-row__main">
                                <div class="font-weight-bold">{{ model.name }}</div>
                                <div class="text-body-2 text-medium-emphasis">Modul: {{ moduleLabelFor(model) }}</div>
                                <div class="d-flex flex-wrap ga-1 mt-2">
                                    <v-chip
                                        v-for="roleName in model.role_names"
                                        :key="`${model.id}-${roleName}`"
                                        size="small"
                                        variant="tonal"
                                        color="primary">
                                        {{ roleName }}
                                    </v-chip>
                                    <span v-if="!model.role_names || model.role_names.length === 0" class="text-caption text-medium-emphasis">
                                        Keine Rollen ausgewählt
                                    </span>
                                </div>
                            </div>
                            <v-btn
                                variant="outlined"
                                color="primary"
                                rounded="lg"
                                min-height="44"
                                :aria-label="`Lizenzmodell ${model.name} bearbeiten`"
                                @click="openEditModelDialog(model)">
                                Bearbeiten
                            </v-btn>
                        </li>
                    </ul>
                </v-sheet>
            </section>

            <section
                v-else
                id="user-licence-panel-assignments"
                role="tabpanel"
                aria-labelledby="user-licence-tab-assignments">
                <v-sheet rounded="xl" class="user-licence-card pa-4 pa-md-5 mb-3">
                    <div class="user-licence-card-head mb-3">
                        <div>
                            <h2 class="text-h6 font-weight-bold ma-0">Vergabe nach Schule</h2>
                            <p class="text-body-2 text-medium-emphasis mt-1 mb-0">
                                Wähle ein Lizenzmodell und eine Schule. Suche dann nach dem Namen des Kontos.
                                Eine Schullizenz ist nicht nötig.
                            </p>
                        </div>
                    </div>

                    <div class="user-licence-filter-grid">
                        <v-select
                            v-model="selectedModelId"
                            :items="modelOptions"
                            label="Lizenzmodell"
                            variant="outlined"
                            density="comfortable"
                            hide-details="auto"
                            :disabled="loadingIndex || grantDialogOpen || modelOptions.length === 0" />
                        <v-select
                            v-model="selectedSchoolId"
                            :items="schoolOptions"
                            label="Schule"
                            variant="outlined"
                            density="comfortable"
                            hide-details="auto"
                            :disabled="loadingIndex || grantDialogOpen || schoolOptions.length === 0" />
                    </div>
                </v-sheet>

                <v-sheet rounded="xl" class="user-licence-card pa-4 pa-md-5">
                    <p v-if="statusMessage" class="user-licence-status mb-3" role="status" aria-live="polite">
                        {{ statusMessage }}
                    </p>

                    <div v-if="loadingIndex" class="user-licence-empty" role="status">
                        Schulen und Lizenzmodelle werden geladen …
                    </div>
                    <template v-else-if="indexError">
                        <v-alert type="error" variant="tonal" role="alert" class="mb-3">{{ indexError }}</v-alert>
                        <v-btn color="primary" variant="flat" min-height="44" @click="loadIndex">Erneut laden</v-btn>
                    </template>
                    <div v-else-if="models.length === 0" class="user-licence-empty">
                        <p class="mb-3">Es gibt noch kein Lizenzmodell für User-Lizenzen.</p>
                        <v-btn color="primary" variant="flat" min-height="44" prepend-icon="mdi-plus" @click="openCreateModelDialog">
                            Erstes Modell anlegen
                        </v-btn>
                    </div>
                    <p v-else-if="schools.length === 0" class="user-licence-empty">
                        Keine Schule für die Lizenzvergabe verfügbar.
                    </p>
                    <template v-else>
                        <form class="user-licence-search mb-4" role="search" aria-label="Konten suchen" @submit.prevent="runSearch">
                            <v-text-field
                                v-model="searchInput"
                                label="Konto suchen"
                                placeholder="Name oder E-Mail-Adresse"
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                clearable
                                @click:clear="clearSearch" />
                            <div class="d-flex flex-wrap ga-2">
                                <v-btn
                                    type="submit"
                                    color="primary"
                                    variant="tonal"
                                    rounded="lg"
                                    min-height="44"
                                    :loading="loadingUsers"
                                    :disabled="loadingUsers">
                                    Suchen
                                </v-btn>
                                <v-btn
                                    type="button"
                                    variant="text"
                                    rounded="lg"
                                    min-height="44"
                                    :disabled="loadingUsers"
                                    @click="clearSearch">
                                    Suche leeren
                                </v-btn>
                            </div>
                        </form>

                        <div v-if="loadingUsers && users.length === 0" class="user-licence-empty" role="status">
                            Konten werden geladen …
                        </div>
                        <template v-else-if="usersError">
                            <v-alert type="error" variant="tonal" role="alert" class="mb-3">{{ usersError }}</v-alert>
                            <v-btn
                                color="primary"
                                variant="outlined"
                                min-height="44"
                                :disabled="loadingUsers"
                                @click="loadUsers(page)">
                                Erneut versuchen
                            </v-btn>
                        </template>
                        <p v-else-if="users.length === 0" class="user-licence-empty">
                            <template v-if="appliedSearch">Keine Konten für diese Suche gefunden.</template>
                            <template v-else>Für diese Schule und dieses Lizenzmodell gibt es keine Vergaben oder berechtigten Konten.</template>
                        </p>
                        <template v-else>
                            <div class="user-licence-card-head mb-3">
                                <div>
                                    <h2 class="text-h6 font-weight-bold ma-0">{{ selectedSchool?.name }}</h2>
                                    <p class="text-body-2 text-medium-emphasis mt-1 mb-0">{{ selectedModel?.name }}</p>
                                </div>
                                <v-btn
                                    v-if="hasSelectableUsers"
                                    color="primary"
                                    variant="flat"
                                    rounded="lg"
                                    min-height="44"
                                    :disabled="!selectedUserIds.length || loadingUsers || isSavingGrant || isRevoking"
                                    @click="openSelectedGrantDialog">
                                    Auswahl vergeben ({{ selectedUserIds.length }})
                                </v-btn>
                            </div>
                            <p v-if="hasSelectableUsers" class="text-body-2 text-medium-emphasis mb-3">
                                Markiere die gewünschten Konten. Die Auswahl gilt für diese Seite.
                            </p>
                            <ul class="user-licence-list" aria-label="Konten für Userlizenz">
                                <li v-for="user in users" :key="user.id" class="user-licence-row">
                                    <div class="user-licence-row__main">
                                        <div class="font-weight-bold">{{ user.name }}</div>
                                        <div class="text-body-2 text-medium-emphasis">{{ user.email }}</div>
                                        <div class="d-flex flex-wrap align-center ga-2 mt-2">
                                            <template v-if="user.grant">
                                                <v-chip size="small" variant="tonal" color="success">Vergeben</v-chip>
                                                <span class="text-body-2">
                                                    Gültig von {{ formatDate(user.grant.valid_from) }} bis {{ formatDate(user.grant.valid_until) }}
                                                </span>
                                            </template>
                                            <template v-else>
                                                <v-chip size="small" variant="tonal">Nicht vergeben</v-chip>
                                            </template>
                                            <v-chip v-if="!user.eligible" size="small" variant="tonal" color="warning">
                                                Keine zugewiesene Lizenzrolle
                                            </v-chip>
                                        </div>
                                        <p v-if="isRowLocked(user)" class="text-caption text-medium-emphasis mt-2 mb-0">
                                            Ohne zugewiesene Rolle aus dem Modell kann keine Lizenz vergeben werden.
                                        </p>
                                        <p v-else-if="!user.eligible" class="text-caption text-medium-emphasis mt-2 mb-0">
                                            Die freigegebene Rolle fehlt. Die bestehende Vergabe kann widerrufen werden.
                                        </p>
                                    </div>
                                    <div class="user-licence-row__actions">
                                        <label v-if="canSelectUser(user)" class="user-licence-select">
                                            <input
                                                v-model="selectedUserIds"
                                                type="checkbox"
                                                :value="user.id"
                                                :aria-label="`${user.name} für die Lizenzvergabe auswählen`"
                                                :disabled="loadingUsers || isSavingGrant || isRevoking" />
                                            Auswählen
                                        </label>
                                        <v-btn
                                            color="primary"
                                            :variant="user.grant ? 'outlined' : 'flat'"
                                            rounded="lg"
                                            min-height="44"
                                            :disabled="!canGrantTo(user) || loadingUsers || isSavingGrant || isRevoking"
                                            :aria-label="`${user.grant ? 'Lizenz ändern' : 'Lizenz vergeben'}: ${user.name}`"
                                            @click="openGrantDialog(user)">
                                            {{ user.grant ? 'Ändern' : 'Vergeben' }}
                                        </v-btn>
                                        <v-btn
                                            v-if="user.grant"
                                            color="error"
                                            variant="text"
                                            rounded="lg"
                                            min-height="44"
                                            :disabled="loadingUsers || isSavingGrant || isRevoking"
                                            :aria-label="`Lizenz widerrufen: ${user.name}`"
                                            @click="openRevokeDialog(user)">
                                            Widerrufen
                                        </v-btn>
                                    </div>
                                </li>
                            </ul>

                            <div v-if="usersMeta.last_page > 1" class="d-flex flex-wrap align-center justify-space-between ga-3 mt-4">
                                <span class="text-body-2">Seite {{ usersMeta.current_page }} von {{ usersMeta.last_page }}</span>
                                <div class="d-flex ga-2">
                                    <v-btn
                                        variant="outlined"
                                        color="primary"
                                        min-height="44"
                                        :disabled="loadingUsers || usersMeta.current_page <= 1"
                                        @click="changePage(usersMeta.current_page - 1)">
                                        Zurück
                                    </v-btn>
                                    <v-btn
                                        variant="outlined"
                                        color="primary"
                                        min-height="44"
                                        :disabled="loadingUsers || usersMeta.current_page >= usersMeta.last_page"
                                        @click="changePage(usersMeta.current_page + 1)">
                                        Weiter
                                    </v-btn>
                                </div>
                            </div>
                        </template>
                    </template>
                </v-sheet>
            </section>

            <v-dialog v-model="modelDialogOpen" persistent max-width="640" scrollable aria-labelledby="user-licence-model-dialog-title">
                <v-card rounded="xl" class="user-licence-dialog-card">
                    <div class="user-licence-dialog-head">
                        <div>
                            <div class="admin-card-eyebrow">Lizenzmodell</div>
                            <h2 id="user-licence-model-dialog-title" class="text-h6 font-weight-bold ma-0">
                                {{ editingModel ? 'Lizenzmodell bearbeiten' : 'Neues Lizenzmodell' }}
                            </h2>
                        </div>
                        <v-btn
                            icon="mdi-close"
                            variant="text"
                            rounded="lg"
                            aria-label="Dialog schließen"
                            :disabled="isSavingModel"
                            @click="modelDialogOpen = false" />
                    </div>

                    <form @submit.prevent="saveModel">
                        <v-card-text class="user-licence-dialog-body">
                            <p class="text-body-2 text-medium-emphasis mt-0">
                                Wähle ein vorhandenes Modul und bestehende Rollen. Rollen selbst werden hier nicht verändert.
                            </p>
                            <v-select
                                v-model="modelForm.licence_id"
                                :items="availableModuleOptions"
                                label="Modul"
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                class="mb-4"
                                :disabled="editingModel !== null || isSavingModel" />
                            <p v-if="editingModel === null && availableModuleOptions.length === 0" class="text-caption text-medium-emphasis mb-3">
                                Für alle Module ist bereits ein Lizenzmodell vorhanden.
                            </p>
                            <v-text-field
                                v-model="modelForm.name"
                                label="Name des Lizenzmodells"
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                maxlength="120"
                                class="mb-4"
                                :disabled="isSavingModel" />
                            <v-select
                                v-model="modelForm.role_names"
                                :items="roleOptions"
                                label="Freigegebene Rollen"
                                multiple
                                chips
                                closable-chips
                                variant="outlined"
                                density="comfortable"
                                hide-details="auto"
                                :disabled="isSavingModel" />

                            <v-alert v-if="modelFormError" type="error" variant="tonal" role="alert" class="mt-4">
                                {{ modelFormError }}
                            </v-alert>
                        </v-card-text>

                        <div class="user-licence-dialog-footer">
                            <v-btn
                                type="button"
                                variant="text"
                                rounded="lg"
                                min-height="44"
                                :disabled="isSavingModel"
                                @click="modelDialogOpen = false">
                                Abbrechen
                            </v-btn>
                            <v-btn
                                type="submit"
                                color="primary"
                                variant="flat"
                                rounded="lg"
                                min-height="44"
                                :loading="isSavingModel"
                                :disabled="!canSubmitModel">
                                {{ editingModel ? 'Speichern' : 'Anlegen' }}
                            </v-btn>
                        </div>
                    </form>
                </v-card>
            </v-dialog>

            <v-dialog v-model="grantDialogOpen" persistent max-width="600" scrollable aria-labelledby="user-licence-grant-dialog-title">
                <v-card rounded="xl" class="user-licence-dialog-card">
                    <div class="user-licence-dialog-head">
                        <div>
                            <div class="admin-card-eyebrow">{{ selectedModel?.name }} · {{ selectedSchool?.name }}</div>
                            <h2 id="user-licence-grant-dialog-title" class="text-h6 font-weight-bold ma-0">
                                {{ grantSelection.length ? 'User-Lizenzen vergeben' : grantTarget?.grant ? 'Userlizenz ändern' : 'Userlizenz vergeben' }}
                            </h2>
                        </div>
                        <v-btn
                            icon="mdi-close"
                            variant="text"
                            rounded="lg"
                            aria-label="Dialog schließen"
                            :disabled="isSavingGrant"
                            @click="grantDialogOpen = false" />
                    </div>

                    <form @submit.prevent="saveGrant">
                        <v-card-text class="user-licence-dialog-body">
                            <template v-if="grantSelection.length">
                                <p class="text-body-2 mb-2">Der Zeitraum gilt für alle ausgewählten Konten:</p>
                                <ul class="ps-5 mb-4" aria-label="Ausgewählte Konten">
                                    <li v-for="user in grantSelection" :key="user.id">{{ user.name }} · {{ user.email }}</li>
                                </ul>
                            </template>
                            <template v-else>
                                <p class="text-body-1 mb-1 font-weight-bold">{{ grantTarget?.name }}</p>
                                <p class="text-body-2 text-medium-emphasis mt-0 mb-4">{{ grantTarget?.email }}</p>
                            </template>

                            <div class="user-licence-date-grid">
                                <v-text-field
                                    v-model="grantForm.valid_from"
                                    type="date"
                                    label="Gültig von"
                                    variant="outlined"
                                    density="comfortable"
                                    hide-details="auto"
                                    :disabled="isSavingGrant" />
                                <v-text-field
                                    v-model="grantForm.valid_until"
                                    type="date"
                                    label="Gültig bis"
                                    variant="outlined"
                                    density="comfortable"
                                    hide-details="auto"
                                    :disabled="isSavingGrant" />
                            </div>

                            <v-alert v-if="grantError" type="error" variant="tonal" role="alert" class="mt-4">
                                {{ grantError }}
                            </v-alert>
                        </v-card-text>

                        <div class="user-licence-dialog-footer">
                            <v-btn
                                type="button"
                                variant="text"
                                rounded="lg"
                                min-height="44"
                                :disabled="isSavingGrant"
                                @click="grantDialogOpen = false">
                                Abbrechen
                            </v-btn>
                            <v-btn
                                type="submit"
                                color="primary"
                                variant="flat"
                                rounded="lg"
                                min-height="44"
                                :loading="isSavingGrant"
                                :disabled="!canSubmitGrant">
                                {{ grantSelection.length ? 'Lizenzen vergeben' : grantTarget?.grant ? 'Änderungen speichern' : 'Lizenz vergeben' }}
                            </v-btn>
                        </div>
                    </form>
                </v-card>
            </v-dialog>

            <v-dialog v-model="revokeDialogOpen" persistent max-width="520" scrollable aria-labelledby="user-licence-revoke-dialog-title">
                <v-card rounded="xl" class="user-licence-dialog-card">
                    <div class="user-licence-dialog-head">
                        <div>
                            <div class="admin-card-eyebrow">Rückfrage</div>
                            <h2 id="user-licence-revoke-dialog-title" class="text-h6 font-weight-bold ma-0">Userlizenz widerrufen</h2>
                        </div>
                        <v-btn
                            icon="mdi-close"
                            variant="text"
                            rounded="lg"
                            aria-label="Dialog schließen"
                            :disabled="isRevoking"
                            @click="revokeDialogOpen = false" />
                    </div>

                    <form @submit.prevent="confirmRevoke">
                        <v-card-text class="user-licence-dialog-body">
                            <p class="ma-0">
                                Möchtest du die Userlizenz <strong>{{ revokeTarget?.name }}</strong>
                                für <strong>{{ selectedModel?.name }}</strong> an der Schule
                                <strong>{{ selectedSchool?.name }}</strong> wirklich widerrufen?
                            </p>
                            <v-alert v-if="revokeError" type="error" variant="tonal" role="alert" class="mt-4">
                                {{ revokeError }}
                            </v-alert>
                        </v-card-text>

                        <div class="user-licence-dialog-footer">
                            <v-btn
                                type="button"
                                variant="text"
                                rounded="lg"
                                min-height="44"
                                :disabled="isRevoking"
                                @click="revokeDialogOpen = false">
                                Abbrechen
                            </v-btn>
                            <v-btn
                                type="submit"
                                color="error"
                                variant="flat"
                                rounded="lg"
                                min-height="44"
                                :loading="isRevoking"
                                :disabled="isRevoking">
                                Widerrufen
                            </v-btn>
                        </div>
                    </form>
                </v-card>
            </v-dialog>
        </v-container>
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminSectionHero from '@/pages/admin/components/AdminSectionHero.vue'
import AdminTilePageHeader from '@/pages/admin/components/AdminTilePageHeader.vue'
import { grant, grantSelected, index, revoke, store, update, users as usersRoute } from '@/actions/App/Http/Controllers/Admin/UserLicenceController'
import LicenceAreaNavigation from './components/LicenceAreaNavigation.vue'

defineProps({ embedded: Boolean })

const adminStore = useAdminStore()
const { config } = storeToRefs(adminStore)

const activeTab = ref('assignments')

function handleTabKey(event) {
    const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End']
    if (!keys.includes(event.key)) return

    event.preventDefault()
    const first = event.currentTarget.querySelector('[role="tab"]:first-child')
    const last = event.currentTarget.querySelector('[role="tab"]:last-child')
    const selectFirst = event.key === 'Home' || (event.key !== 'End' && activeTab.value === 'assignments')
    activeTab.value = selectFirst ? 'models' : 'assignments'
    const nextTab = selectFirst ? first : last
    nextTab?.focus()
}
const models = ref([])
const modules = ref([])
const roles = ref([])
const schools = ref([])
const loadingIndex = ref(false)
const indexError = ref('')

const selectedModelId = ref(null)
const selectedSchoolId = ref(null)
const searchInput = ref('')
const appliedSearch = ref('')

const users = ref([])
const usersMeta = ref({ current_page: 1, last_page: 1 })
const page = ref(1)
const loadingUsers = ref(false)
const usersError = ref('')
const selectedUserIds = ref([])

const modelDialogOpen = ref(false)
const editingModel = ref(null)
const modelForm = reactive({ licence_id: null, name: '', role_names: [] })
const isSavingModel = ref(false)
const modelFormError = ref('')

const grantDialogOpen = ref(false)
const grantTarget = ref(null)
const grantSelection = ref([])
const grantForm = reactive({ valid_from: '', valid_until: '' })
const isSavingGrant = ref(false)
const grantError = ref('')

const revokeDialogOpen = ref(false)
const revokeTarget = ref(null)
const isRevoking = ref(false)
const revokeError = ref('')

const statusMessage = ref('')

let usersSequence = 0
let usersAbortController = null

const activeTabLabel = computed(() => (activeTab.value === 'models' ? 'Lizenzmodelle' : 'Vergabe'))

const activeSection = computed(() => ({
    icon: activeTab.value === 'models' ? 'mdi-card-account-details-outline' : 'mdi-account-key-outline',
    label: activeTabLabel.value,
    note: 'Persönliche User-Lizenzen für Schulen und Rollen.',
}))

const headerChips = computed(() => {
    const school = config.value?.selected_school
    const schoolName = school?.long_name || school?.name

    return schoolName ? [{ text: schoolName, icon: 'mdi-school' }] : []
})

const modelOptions = computed(() => models.value.map((model) => ({ title: model.name, value: model.id })))
const schoolOptions = computed(() => schools.value.map((school) => ({ title: school.name, value: school.id })))
const moduleOptions = computed(() => modules.value.map((module) => ({ title: module.name, value: module.id })))
const availableModuleOptions = computed(() => {
    if (editingModel.value) {
        return moduleOptions.value.filter((option) => option.value === editingModel.value.licence_id)
    }

    return moduleOptions.value.filter(
        (option) => !models.value.some((model) => model.licence_id === option.value),
    )
})
const roleOptions = computed(() => roles.value.map((roleName) => ({ title: roleName, value: roleName })))

const selectedModel = computed(() => models.value.find((model) => model.id === selectedModelId.value) || null)
const selectedSchool = computed(() => schools.value.find((school) => school.id === selectedSchoolId.value) || null)
const hasSelectableUsers = computed(() => users.value.some(canSelectUser))

const canSubmitModel = computed(() =>
    !isSavingModel.value
    && String(modelForm.name || '').trim().length > 0
    && String(modelForm.name || '').trim().length <= 120
    && modelForm.role_names.length > 0
    && (editingModel.value !== null || Boolean(modelForm.licence_id)))

const canSubmitGrant = computed(() => {
    if (isSavingGrant.value || (!grantTarget.value && !grantSelection.value.length)) return false
    const validFrom = String(grantForm.valid_from || '').trim()
    const validUntil = String(grantForm.valid_until || '').trim()

    return isIsoDate(validFrom) && isIsoDate(validUntil) && validUntil >= validFrom
})

watch([selectedModelId, selectedSchoolId], () => {
    page.value = 1
    searchInput.value = ''
    appliedSearch.value = ''
    statusMessage.value = ''
    users.value = []
    usersError.value = ''

    if (selectedModelId.value && selectedSchoolId.value) {
        loadUsers(1)
    } else {
        cancelPendingUsersRequest()
    }
})

onMounted(() => {
    if (config.value?.is_auth) {
        loadIndex()
    }
})

onBeforeUnmount(() => {
    cancelPendingUsersRequest()
})

function moduleLabelFor(model) {
    if (model.module_name) return model.module_name

    return modules.value.find((module) => module.id === model.licence_id)?.name || 'Unbekanntes Modul'
}

function isIsoDate(value) {
    return /^\d{4}-\d{2}-\d{2}$/.test(value)
}

function toIsoDate(value) {
    const normalized = String(value ?? '').trim().slice(0, 10)
    return isIsoDate(normalized) ? normalized : ''
}

function todayIsoDate() {
    const now = new Date()
    const year = now.getFullYear()
    const month = String(now.getMonth() + 1).padStart(2, '0')
    const day = String(now.getDate()).padStart(2, '0')

    return `${year}-${month}-${day}`
}

function formatDate(value) {
    const iso = toIsoDate(value)
    if (!iso) return '–'

    const [year, month, day] = iso.split('-')
    return `${day}.${month}.${year}`
}

function isRowLocked(user) {
    return !user.eligible && !user.grant
}

function canGrantTo(user) {
    return Boolean(user.eligible)
}

function canSelectUser(user) {
    return canGrantTo(user) && !user.grant
}

function cancelPendingUsersRequest() {
    usersSequence += 1
    if (usersAbortController) {
        usersAbortController.abort()
        usersAbortController = null
    }
    loadingUsers.value = false
}

async function loadIndex() {
    if (loadingIndex.value) return

    loadingIndex.value = true
    indexError.value = ''

    try {
        const { data } = await axios.get(index.url(), { headers: { Accept: 'application/json' } })
        models.value = Array.isArray(data?.models) ? data.models : []
        modules.value = Array.isArray(data?.modules) ? data.modules : []
        roles.value = Array.isArray(data?.roles) ? data.roles : []
        schools.value = Array.isArray(data?.schools) ? data.schools : []

        const previousKey = `${selectedModelId.value ?? ''}:${selectedSchoolId.value ?? ''}`
        const nextModelId = models.value.some((model) => model.id === selectedModelId.value)
            ? selectedModelId.value
            : (models.value[0]?.id ?? null)
        const preferredSchoolId = selectedSchoolId.value ?? config.value?.selected_school?.id
        const nextSchoolId = schools.value.find((school) => school.id === preferredSchoolId)?.id ?? schools.value[0]?.id ?? null

        selectedModelId.value = nextModelId
        selectedSchoolId.value = nextSchoolId

        if (previousKey === `${nextModelId ?? ''}:${nextSchoolId ?? ''}` && nextModelId && nextSchoolId) {
            await loadUsers(1)
        }
    } catch (error) {
        models.value = []
        modules.value = []
        roles.value = []
        schools.value = []
        users.value = []
        cancelPendingUsersRequest()
        indexError.value = error?.response?.status === 503
            ? 'Die eigenständige Lizenzvergabe ist noch nicht eingerichtet.'
            : 'Lizenzmodelle und Schulen konnten nicht geladen werden. Bitte prüfe die Verbindung und versuche es erneut.'
    } finally {
        loadingIndex.value = false
    }
}

async function loadUsers(targetPage = page.value) {
    if (!selectedModelId.value || !selectedSchoolId.value) return

    const currentSequence = ++usersSequence
    if (usersAbortController) {
        usersAbortController.abort()
    }
    const controller = new AbortController()
    usersAbortController = controller

    const modelId = selectedModelId.value
    const schoolId = selectedSchoolId.value
    const search = appliedSearch.value.trim()

    loadingUsers.value = true
    usersError.value = ''
    selectedUserIds.value = []

    try {
        const query = { page: targetPage, include_eligible: 1 }
        if (search) {
            query.search = search
        }

        const { data } = await axios.get(
            usersRoute.url({ userLicence: modelId, school: schoolId }, { query }),
            { signal: controller.signal, headers: { Accept: 'application/json' } },
        )

        if (currentSequence !== usersSequence || modelId !== selectedModelId.value || schoolId !== selectedSchoolId.value) {
            return
        }

        users.value = Array.isArray(data?.data) ? data.data : []
        usersMeta.value = {
            current_page: Number(data?.meta?.current_page) || targetPage,
            last_page: Number(data?.meta?.last_page) || 1,
        }
        page.value = usersMeta.value.current_page
    } catch (error) {
        if (
            currentSequence !== usersSequence
            || axios.isCancel?.(error)
            || error?.name === 'CanceledError'
        ) {
            return
        }

        users.value = []
        usersError.value = 'Die Konten konnten nicht geladen werden. Bitte versuche es erneut.'
    } finally {
        if (currentSequence === usersSequence) {
            loadingUsers.value = false
        }
    }
}

function runSearch() {
    appliedSearch.value = searchInput.value
    page.value = 1
    loadUsers(1)
}

function clearSearch() {
    searchInput.value = ''
    appliedSearch.value = ''
    page.value = 1
    loadUsers(1)
}

function changePage(nextPage) {
    if (loadingUsers.value || nextPage < 1 || nextPage > usersMeta.value.last_page) return

    page.value = nextPage
    loadUsers(nextPage)
}

function openCreateModelDialog() {
    editingModel.value = null
    modelForm.licence_id = availableModuleOptions.value[0]?.value ?? null
    modelForm.name = ''
    modelForm.role_names = []
    modelFormError.value = ''
    modelDialogOpen.value = true
}

function openEditModelDialog(model) {
    editingModel.value = model
    modelForm.licence_id = model.licence_id
    modelForm.name = model.name
    modelForm.role_names = Array.isArray(model.role_names) ? [...model.role_names] : []
    modelFormError.value = ''
    modelDialogOpen.value = true
}

function extractModel(responseData) {
    if (responseData?.model && typeof responseData.model === 'object') return responseData.model
    if (responseData?.data && typeof responseData.data === 'object' && !Array.isArray(responseData.data)) {
        return responseData.data
    }
    if (responseData && typeof responseData === 'object' && responseData.id !== undefined) return responseData

    return null
}

function applySavedModel(savedModel) {
    if (!savedModel || savedModel.id === undefined) return

    const normalizedModel = {
        ...savedModel,
        role_names: Array.isArray(savedModel.role_names) ? savedModel.role_names : [],
        module_name: savedModel.module_name || modules.value.find((module) => module.id === savedModel.licence_id)?.name || '',
    }
    const position = models.value.findIndex((model) => model.id === normalizedModel.id)

    if (position === -1) {
        models.value.push(normalizedModel)
    } else {
        models.value.splice(position, 1, normalizedModel)
    }

    if (!selectedModelId.value) {
        selectedModelId.value = normalizedModel.id
    }
}

async function saveModel() {
    if (isSavingModel.value) return

    const name = String(modelForm.name || '').trim()
    if (!name || name.length > 120) {
        modelFormError.value = 'Bitte gib einen Namen zwischen 1 und 120 Zeichen ein.'
        return
    }
    if (!editingModel.value && !modelForm.licence_id) {
        modelFormError.value = 'Bitte wähle ein Modul aus.'
        return
    }
    if (modelForm.role_names.length === 0) {
        modelFormError.value = 'Bitte wähle mindestens eine freigegebene Rolle aus.'
        return
    }

    isSavingModel.value = true
    modelFormError.value = ''
    statusMessage.value = ''

    try {
        const roleNames = [...modelForm.role_names]
        let savedModel = null

        if (editingModel.value) {
            const { data } = await axios.put(
                update.url({ userLicence: editingModel.value.id }),
                { name, role_names: roleNames },
                { headers: { Accept: 'application/json' } },
            )
            savedModel = extractModel(data)
            statusMessage.value = 'Lizenzmodell aktualisiert.'
        } else {
            const { data } = await axios.post(
                store.url(),
                { licence_id: modelForm.licence_id, name, role_names: roleNames },
                { headers: { Accept: 'application/json' } },
            )
            savedModel = extractModel(data)
            statusMessage.value = 'Lizenzmodell angelegt.'
        }

        applySavedModel(savedModel)
        modelDialogOpen.value = false
    } catch (error) {
        modelFormError.value = errorMessageFrom(error, 'Das Lizenzmodell konnte nicht gespeichert werden. Bitte prüfe die Eingaben.')
    } finally {
        isSavingModel.value = false
    }
}

function openGrantDialog(user) {
    if (!canGrantTo(user)) return

    grantTarget.value = user
    grantSelection.value = []
    grantForm.valid_from = toIsoDate(user.grant?.valid_from) || todayIsoDate()
    grantForm.valid_until = toIsoDate(user.grant?.valid_until)
    grantError.value = ''
    grantDialogOpen.value = true
}

function openSelectedGrantDialog() {
    if (loadingUsers.value || isSavingGrant.value || isRevoking.value) return

    const selection = users.value.filter((user) => canSelectUser(user) && selectedUserIds.value.includes(user.id))
    if (!selection.length) return

    grantTarget.value = null
    grantSelection.value = selection
    grantForm.valid_from = todayIsoDate()
    grantForm.valid_until = ''
    grantError.value = ''
    grantDialogOpen.value = true
}

async function saveGrant() {
    if (isSavingGrant.value) return
    if (!canSubmitGrant.value) {
        grantError.value = 'Bitte gib ein gültiges Datum von und bis im richtigen Zeitraum an.'
        return
    }

    const modelId = selectedModelId.value
    const schoolId = selectedSchoolId.value
    const target = grantTarget.value
    const selection = grantSelection.value
    const dates = {
        valid_from: String(grantForm.valid_from).trim(),
        valid_until: String(grantForm.valid_until).trim(),
    }
    const options = { headers: { Accept: 'application/json' } }

    isSavingGrant.value = true
    grantError.value = ''
    statusMessage.value = ''

    try {
        if (selection.length) {
            const { data } = await axios.post(
                grantSelected.url({ userLicence: modelId, school: schoolId }),
                { ...dates, user_ids: selection.map((user) => user.id) },
                options,
            )
            const granted = data.granted
            const alreadyAssigned = selection.length - granted
            statusMessage.value = granted === 1 ? '1 User-Lizenz vergeben.' : `${granted} User-Lizenzen vergeben.`
            if (alreadyAssigned > 0) {
                statusMessage.value += ` Bereits vergebene Lizenzen (${alreadyAssigned}) blieben unverändert.`
            }
        } else {
            await axios.put(grant.url({ userLicence: modelId, school: schoolId, user: target.id }), dates, options)
            statusMessage.value = target.grant ? 'Lizenzvergabe aktualisiert.' : 'Userlizenz vergeben.'
        }

        grantDialogOpen.value = false
        await loadUsers(selection.length ? 1 : page.value)
    } catch (error) {
        grantError.value = errorMessageFrom(error, 'Die Userlizenz konnte nicht gespeichert werden. Bitte prüfe den Zeitraum.')
    } finally {
        isSavingGrant.value = false
    }
}

function openRevokeDialog(user) {
    if (!user.grant) return

    revokeTarget.value = user
    revokeError.value = ''
    revokeDialogOpen.value = true
}

async function confirmRevoke() {
    if (isRevoking.value || !revokeTarget.value) return

    const modelId = selectedModelId.value
    const schoolId = selectedSchoolId.value
    const userId = revokeTarget.value.id

    isRevoking.value = true
    revokeError.value = ''
    statusMessage.value = ''

    try {
        await axios.delete(revoke.url({ userLicence: modelId, school: schoolId, user: userId }), {
            headers: { Accept: 'application/json' },
        })

        revokeDialogOpen.value = false
        statusMessage.value = 'Userlizenz widerrufen.'
        await loadUsers(page.value)
    } catch (error) {
        revokeError.value = errorMessageFrom(error, 'Die Userlizenz konnte nicht widerrufen werden. Bitte versuche es erneut.')
    } finally {
        isRevoking.value = false
    }
}

function errorMessageFrom(error, fallback) {
    const errors = error?.response?.data?.errors
    if (errors && typeof errors === 'object') {
        const first = Object.values(errors).flat()[0]
        if (typeof first === 'string' && first.trim()) {
            return first.trim()
        }
    }

    const message = error?.response?.data?.message
    if (typeof message === 'string' && message.trim()) {
        return message.trim()
    }

    return fallback
}
</script>

<style scoped>
.user-licence-management-page {
    position: relative;
    min-height: 100vh;
    background: #f7f8fa;
    color: #192838;
}

.user-licence-management-page .settings-page-inner {
    max-width: 1120px;
    margin-inline: auto !important;
    padding: 24px clamp(12px, 3vw, 40px) 32px !important;
}

.user-licence-tabs {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
    padding: 6px;
    border: 1px solid var(--v4-line, var(--admin-page-border, #e2e8f0));
    border-radius: 12px;
    background: var(--v4-card, var(--admin-page-surface, #ffffff));
}

.user-licence-tab {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-width: 0;
    min-height: 48px;
    padding: 10px 12px;
    border: 0;
    border-radius: 9px;
    background: transparent;
    color: var(--v4-ink, var(--admin-page-text, #1e293b));
    font-size: 0.98rem;
    font-weight: 650;
    line-height: 1.2;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;
}

.user-licence-tab:hover {
    background: rgba(32, 85, 118, 0.06);
}

.user-licence-tab--active {
    background: var(--v4-teaching-tint, #eaf3fa) !important;
    color: var(--v4-teaching-ink, #205576) !important;
}

.user-licence-tab:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -2px;
}

.user-licence-card,
.user-licence-dialog-card {
    background: var(--v4-card, var(--admin-page-surface, #ffffff)) !important;
    border: 1px solid var(--v4-line, var(--admin-page-border, #e2e8f0));
    color: var(--v4-ink, var(--admin-page-text, #1e293b));
}

.user-licence-card-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.user-licence-filter-grid,
.user-licence-date-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}

.user-licence-search {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 12px;
}

.user-licence-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 10px;
}

.user-licence-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 14px 16px;
    border: 1px solid var(--v4-line, var(--admin-page-border, #e2e8f0));
    border-radius: 10px;
    background: var(--v4-card, #ffffff);
}

.user-licence-row__main {
    min-width: min(100%, 260px);
    flex: 1 1 260px;
}

.user-licence-row__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.user-licence-select {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    padding-inline: 8px;
    cursor: pointer;
}

.user-licence-select input {
    width: 18px;
    height: 18px;
    accent-color: rgb(var(--v-theme-primary));
}

.user-licence-empty {
    margin: 0;
    padding: 20px 16px;
    border-radius: 10px;
    background: var(--v4-teaching-tint, rgba(234, 243, 250, 0.5));
    color: var(--v4-ink, #334155);
}

.user-licence-status {
    padding: 8px 12px;
    border-radius: 8px;
    background: rgba(22, 163, 74, 0.1);
    color: #166534;
    font-size: 0.9rem;
    font-weight: 600;
}

.user-licence-dialog-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding: 20px 24px 12px;
}

.user-licence-dialog-body {
    padding-top: 8px !important;
    padding-bottom: 20px !important;
}

.user-licence-dialog-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    padding: 12px 24px 20px;
    border-top: 1px solid var(--v4-line, #e2e8f0);
}

.user-licence-dialog-footer :deep(.v-btn) {
    min-height: 44px !important;
}

@media (max-width: 640px) {
    .user-licence-filter-grid,
    .user-licence-date-grid,
    .user-licence-search {
        grid-template-columns: minmax(0, 1fr);
    }

    .user-licence-tab {
        padding-inline: 8px;
        font-size: 0.9rem;
        gap: 4px;
    }
}
</style>

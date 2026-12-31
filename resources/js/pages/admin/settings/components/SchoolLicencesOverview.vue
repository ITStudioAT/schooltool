<template>
    <v-sheet rounded="xl" border class="school-licences-overview">
        <header class="school-licences-header">
            <div class="school-licences-heading">
                <span class="school-licences-symbol" aria-hidden="true">
                    <v-icon icon="mdi-school-outline" size="24" />
                </span>
                <div>
                    <h2>Schullizenzen</h2>
                    <p class="school-licences-muted">Zugeordnete Lizenzen und ihre Gültigkeit</p>
                </div>
            </div>
            <div class="school-licences-tools">
                <v-text-field
                    ref="schoolSearch"
                    v-model="search"
                    class="school-licences-search"
                    label="Schulen suchen"
                    placeholder="Name oder Kürzel"
                    type="search"
                    prepend-inner-icon="mdi-magnify"
                    variant="outlined"
                    density="comfortable"
                    hide-details />
                <v-btn
                    color="primary"
                    prepend-icon="mdi-plus"
                    min-height="44"
                    class="text-none"
                    @click="openLicenceDialog(null, $event)">
                    Schule + Lizenz hinzufügen
                </v-btn>
            </div>
        </header>
        <p v-if="loading" class="school-licences-message school-licences-muted" role="status">
            Schulen und Lizenzen werden geladen …
        </p>
        <div v-else-if="loadError" class="school-licences-message">
            <p role="alert">Schulen und Lizenzen konnten nicht geladen werden.</p>
            <v-btn variant="outlined" class="text-none mt-2" min-height="44" @click="loadSchools">
                Erneut versuchen
            </v-btn>
        </div>
        <template v-else>
            <p class="school-licences-results school-licences-muted" role="status">
                {{ filteredSchools.length }} von {{ schools.length }} Schulen
            </p>
            <div v-if="!filteredSchools.length" class="school-licences-message">
                <p class="font-weight-medium">{{ schools.length ? 'Keine Schulen gefunden.' : 'Keine Schulen vorhanden.' }}</p>
                <p v-if="schools.length" class="school-licences-muted mt-1">
                    Versuche es mit einem anderen Namen oder Kürzel.
                </p>
            </div>
            <table v-else class="school-licences-table" role="table" aria-label="Schulen und ihre Lizenzen">
                <thead role="rowgroup">
                    <tr role="row">
                        <th role="columnheader" scope="col">Schule</th>
                        <th role="columnheader" scope="col">Zugeordnete Lizenzen</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    <tr v-for="school in filteredSchools" :key="school.id" role="row">
                        <th role="rowheader" scope="row">
                            <span class="school-licences-school-name">{{ school.title }}</span>
                            <span v-if="school.details" class="school-licences-school-code school-licences-muted">
                                {{ school.details }}
                            </span>
                        </th>
                        <td role="cell">
                            <ul v-if="school.licences.length" class="school-licences-list">
                                <li v-for="licence in school.licences" :key="licence.id">
                                    <span class="school-licences-name">{{ licence.name }}</span>
                                    <div class="school-licences-row-controls">
                                        <span class="school-licences-validity">
                                            <span
                                                class="school-licences-status"
                                                :class="licence.expired ? 'is-expired' : 'is-valid'">
                                                {{ licence.status }}
                                            </span>
                                            <span v-if="licence.validUntil" class="school-licences-muted">
                                                bis {{ licence.validUntil }}
                                            </span>
                                        </span>
                                        <v-btn
                                            v-if="licence.assignmentId"
                                            :aria-label="`Lizenz bearbeiten: ${licence.name} · ${school.title}`"
                                            color="primary"
                                            variant="text"
                                            min-height="44"
                                            class="text-none"
                                            @click="openAssignmentDialog(school, licence, $event)">
                                            Bearbeiten
                                        </v-btn>
                                    </div>
                                </li>
                            </ul>
                            <span v-else class="school-licences-muted">Keine Schullizenzen</span>
                            <div class="mt-2">
                                <v-btn
                                    :aria-label="`Lizenz hinzufügen: ${school.title}`"
                                    prepend-icon="mdi-plus"
                                    color="primary"
                                    variant="text"
                                    min-height="44"
                                    class="text-none"
                                    @click="openLicenceDialog(school.id, $event)">
                                    Lizenz hinzufügen
                                </v-btn>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>
    </v-sheet>

    <v-dialog
        v-model="dialogOpen"
        :persistent="saving || confirmationOpen"
        aria-labelledby="school-licences-dialog-title"
        max-width="520"
        @after-leave="restoreDialogFocus">
        <v-card rounded="xl">
            <v-card-title id="school-licences-dialog-title" class="text-wrap">{{ dialogTitle }}</v-card-title>
            <form @submit.prevent="submitLicence">
                <v-card-text>
                    <p v-if="targetSchool" class="font-weight-medium mb-4">{{ targetSchool.title }}</p>
                    <template v-else-if="targetSchoolId === null">
                        <v-text-field
                            v-model="form.long_name"
                            label="Schulname"
                            required
                            autofocus
                            maxlength="255"
                            :error-messages="fieldErrors.long_name" />
                        <v-text-field
                            v-model="form.short_name"
                            label="Kürzel"
                            required
                            maxlength="255"
                            :error-messages="fieldErrors.short_name" />
                        <v-text-field
                            v-model="form.email"
                            label="E-Mail der Schule"
                            type="email"
                            required
                            maxlength="255"
                            :error-messages="fieldErrors.email" />
                    </template>
                    <p v-else role="alert" class="text-error">Diese Schule ist nicht mehr verfügbar.</p>
                    <p v-if="catalogueLoading" role="status" class="school-licences-muted">
                        Verfügbare Lizenzen werden geladen …
                    </p>
                    <div v-else-if="catalogueError">
                        <p role="alert">Die verfügbaren Lizenzen konnten nicht geladen werden.</p>
                        <v-btn variant="text" color="primary" min-height="44" class="text-none" @click="loadCatalogue">
                            Erneut versuchen
                        </v-btn>
                    </div>
                    <p v-else-if="!availableLicences.length" class="school-licences-muted">
                        {{ targetSchool ? 'Für diese Schule sind keine weiteren Lizenzen verfügbar.' : 'Keine Schullizenzen verfügbar.' }}
                    </p>
                    <template v-else>
                        <v-autocomplete
                            v-model="form.licence_id"
                            :items="availableLicences"
                            item-title="label"
                            item-value="id"
                            label="Schullizenz"
                            :autofocus="Boolean(targetSchool)"
                            :disabled="saving"
                            :error-messages="fieldErrors['initial_licence.licence_id'] || fieldErrors['data.licence_id']" />
                        <v-text-field
                            v-model="form.valid_until"
                            type="date"
                            label="Gültig bis (optional)"
                            placeholder=" "
                            persistent-hint
                            hint="Ohne Datum ist die Lizenz unbefristet."
                            :disabled="saving"
                            :error-messages="fieldErrors['initial_licence.valid_until'] || fieldErrors['data.valid_until']" />
                    </template>
                    <p v-if="saveError" role="alert" class="text-error mt-3">{{ saveError }}</p>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" min-height="44" class="text-none" :disabled="saving" @click="dialogOpen = false">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        type="submit"
                        color="primary"
                        variant="flat"
                        min-height="44"
                        class="text-none"
                        :loading="saving"
                        :disabled="!canSubmit">
                        {{ targetSchoolId === null ? 'Schule anlegen' : 'Lizenz zuweisen' }}
                    </v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
    <v-dialog
        v-model="assignmentDialogOpen"
        :persistent="assignmentSaving"
        aria-labelledby="school-licence-assignment-title"
        max-width="520"
        @after-leave="restoreAssignmentFocus">
        <v-card v-if="assignmentTarget" rounded="xl">
            <v-card-title id="school-licence-assignment-title" class="text-wrap">
                {{ confirmingRemoval ? 'Schullizenz entfernen?' : 'Schullizenz bearbeiten' }}
            </v-card-title>
            <form @submit.prevent="saveAssignment">
                <v-card-text>
                    <p class="font-weight-medium mb-4">{{ assignmentTarget.schoolTitle }} · {{ assignmentTarget.name }}</p>
                    <p v-if="confirmingRemoval">
                        Die Lizenzzuweisung für diese Schule wird gelöscht. Der Zugriff auf das zugehörige Modul kann dadurch entfallen.
                    </p>
                    <SchoolLicenceValidityPicker
                        v-else
                        v-model="assignmentDate"
                        v-model:date-open="assignmentDateOpen"
                        :disabled="assignmentSaving"
                        :error-messages="assignmentDateErrors" />
                    <p v-if="assignmentError" role="alert" class="text-error mt-3">{{ assignmentError }}</p>
                </v-card-text>
                <v-card-actions class="flex-wrap">
                    <v-btn
                        v-if="!confirmingRemoval"
                        variant="text"
                        color="error"
                        min-height="44"
                        class="text-none"
                        :disabled="assignmentSaving"
                        @click="requestAssignmentRemoval">
                        Lizenz entfernen
                    </v-btn>
                    <v-spacer />
                    <v-btn
                        ref="assignmentCancel"
                        variant="text"
                        min-height="44"
                        class="text-none"
                        :disabled="assignmentSaving"
                        @click="assignmentDialogOpen = false">
                        Abbrechen
                    </v-btn>
                    <v-btn
                        v-if="confirmingRemoval"
                        type="button"
                        color="error"
                        variant="flat"
                        min-height="44"
                        class="text-none"
                        :loading="assignmentSaving"
                        @click="removeAssignment">
                        Endgültig entfernen
                    </v-btn>
                    <v-btn
                        v-else
                        type="submit"
                        color="primary"
                        variant="flat"
                        min-height="44"
                        class="text-none"
                        :loading="assignmentSaving"
                        :disabled="!canSaveAssignment">
                        Speichern
                    </v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
    <ProfileSecurityConfirmation
        v-if="confirmationContext"
        v-model="confirmationOpen"
        purpose="school-admin-change"
        title="Schule und Lizenz bestätigen"
        :context="confirmationContext"
        @confirmed="createSchoolWithLicence">
        <p class="mb-3">{{ confirmationContext.data.long_name }} · {{ confirmedLicenceLabel }}</p>
    </ProfileSecurityConfirmation>
    <SchoolAdminSetupPassword v-if="setupDetails" :details="setupDetails" @close="setupDetails = null" />
</template>

<script setup>
import axios from 'axios'
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { loadLicences as loadSchoolLicenceCatalogue } from '@/actions/App/Http/Controllers/Admin/LicenceController'
import { addLicence, deleteLicence, index as schoolsIndex, store as storeSchool } from '@/actions/App/Http/Controllers/Admin/SchoolController'
import { applicationDate, parseLocalDate } from '@/helpers/date'
import ProfileSecurityConfirmation from '@/pages/admin/profile/components/ProfileSecurityConfirmation.vue'
import SchoolAdminSetupPassword from '@/pages/admin/superAdmin/components/SchoolAdminSetupPassword.vue'
import SchoolLicenceValidityPicker from './SchoolLicenceValidityPicker.vue'

const search = ref('')
const schools = ref([])
const loading = ref(true)
const loadError = ref(false)
const requestController = new AbortController()
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium' })
const dialogOpen = ref(false)
const targetSchoolId = ref(null)
const form = ref({})
const catalogue = ref([])
const catalogueLoading = ref(false)
const catalogueError = ref(false)
const saving = ref(false)
const saveError = ref('')
const fieldErrors = ref({})
const confirmationOpen = ref(false)
const confirmationContext = ref(null)
const confirmedLicenceLabel = ref('')
const setupDetails = ref(null)
const schoolSearch = ref(null)
const assignmentCancel = ref(null)
const assignmentDialogOpen = ref(false)
const assignmentTarget = ref(null)
const assignmentDate = ref(null)
const assignmentDateOpen = ref(false)
const confirmingRemoval = ref(false)
const assignmentSaving = ref(false)
const assignmentError = ref('')
const assignmentDateErrors = ref([])
let dialogTrigger = null
let assignmentTrigger = null

const filteredSchools = computed(() => {
    const terms = normalizeSearch(search.value).split(/\s+/).filter(Boolean)

    return schools.value.filter((school) => terms.every((term) => school.searchText.includes(term)))
})

const targetSchool = computed(() => schools.value.find((school) => school.id === targetSchoolId.value))
const dialogTitle = computed(() => targetSchoolId.value === null ? 'Schule + Lizenz hinzufügen' : 'Lizenz hinzufügen')
const availableLicences = computed(() => {
    const assigned = targetSchool.value?.assignedLicenceIds ?? new Set()

    return catalogue.value.filter((licence) => !assigned.has(licence.id))
})
const canSubmit = computed(() =>
    !saving.value && !catalogueLoading.value && !catalogueError.value
    && (targetSchoolId.value === null
        ? Boolean(form.value.long_name?.trim() && form.value.short_name?.trim() && form.value.email?.trim())
        : Boolean(targetSchool.value))
    && availableLicences.value.some((licence) => licence.id === form.value.licence_id)
)
const canSaveAssignment = computed(() =>
    Boolean(assignmentTarget.value)
    && !confirmingRemoval.value && !assignmentSaving.value
    && (!assignmentDateOpen.value || Boolean(assignmentDate.value))
    && (assignmentDate.value || null) !== assignmentTarget.value.date
)

function normalizeSearch(value) {
    return String(value ?? '')
        .toLocaleLowerCase('de')
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .replaceAll('ß', 'ss')
        .trim()
}

function schoolRow(school, today) {
    const title = school.long_name || school.short_name || `Schule #${school.id}`
    const details = school.short_name !== title ? school.short_name : ''

    return {
        id: school.id,
        title,
        details,
        searchText: normalizeSearch(`${title} ${details ?? ''}`),
        assignedLicenceIds: new Set(school.licences.map((licence) => Number(licence.id))),
        licences: school.licences
            .filter((licence) => licence.school_licence_enabled && licence.school_licence_required !== false)
            .map((licence) => {
                const validUntil = licence.valid_until?.slice(0, 10)
                const expired = Boolean(validUntil && validUntil < today)

                return {
                    id: licence.school_licence_id ?? licence.id,
                    assignmentId: licence.school_licence_id,
                    modelId: licence.id,
                    date: validUntil || null,
                    name: licence.name,
                    status: validUntil ? (expired ? 'Abgelaufen' : 'Aktiv') : 'Unbefristet',
                    expired,
                    validUntil: validUntil ? dateFormatter.format(parseLocalDate(validUntil)) : null,
                }
            }),
    }
}

function openAssignmentDialog(school, licence, event) {
    assignmentTrigger = event.currentTarget
    assignmentTarget.value = { ...licence, schoolId: school.id, schoolTitle: school.title }
    assignmentDate.value = licence.date
    assignmentDateOpen.value = false
    confirmingRemoval.value = false
    assignmentError.value = ''
    assignmentDateErrors.value = []
    assignmentDialogOpen.value = true
}

async function requestAssignmentRemoval() {
    assignmentError.value = ''
    confirmingRemoval.value = true
    await nextTick()
    assignmentCancel.value?.$el.focus()
}

function restoreAssignmentFocus() {
    if (assignmentTrigger?.isConnected) {
        assignmentTrigger.focus()
    } else {
        schoolSearch.value?.focus?.()
    }
    assignmentTrigger = null
}

function saveAssignment() {
    if (!canSaveAssignment.value) return

    const target = assignmentTarget.value

    return changeAssignment(addLicence.url(), {
        data: {
            school_id: target.schoolId,
            licence_id: target.modelId,
            school_licence_id: target.assignmentId,
            valid_until: assignmentDate.value || null,
        },
    }, 'Die Gültigkeit konnte nicht gespeichert werden. Versuche es erneut.')
}

function removeAssignment() {
    if (!confirmingRemoval.value || !assignmentTarget.value) return

    return changeAssignment(deleteLicence.url(), {
        school_licence_id: assignmentTarget.value.assignmentId,
    }, 'Die Lizenz konnte nicht entfernt werden. Versuche es erneut.')
}

async function changeAssignment(url, payload, fallbackError) {
    if (assignmentSaving.value) return

    assignmentSaving.value = true
    assignmentError.value = ''
    assignmentDateErrors.value = []
    try {
        await axios.post(url, payload)
        await loadSchools({ background: true })
        assignmentDialogOpen.value = false
    } catch (error) {
        const response = error.response
        assignmentDateErrors.value = response?.data?.errors?.['data.valid_until'] ?? []
        assignmentError.value = [409, 422].includes(response?.status) ? response.data?.message || fallbackError : fallbackError
    } finally {
        assignmentSaving.value = false
    }
}

function openLicenceDialog(schoolId, event) {
    dialogTrigger = event.currentTarget
    targetSchoolId.value = schoolId
    form.value = { long_name: '', short_name: '', email: '', licence_id: null, valid_until: null }
    confirmationContext.value = null
    saveError.value = ''
    fieldErrors.value = {}
    dialogOpen.value = true
    loadCatalogue()
}

function restoreDialogFocus() {
    if (!setupDetails.value) {
        dialogTrigger?.focus()
    }
}

async function loadCatalogue() {
    if (catalogueLoading.value) return

    catalogueLoading.value = true
    catalogueError.value = false
    try {
        const { data } = await axios.post(loadSchoolLicenceCatalogue.url(), {}, { signal: requestController.signal })
        catalogue.value = data
            .filter((licence) => licence.school_licence_assignable)
            .map((licence) => ({ id: Number(licence.id), label: licence.long_name || licence.name }))
    } catch {
        catalogueError.value = !requestController.signal.aborted
    } finally {
        catalogueLoading.value = false
    }
}

function submitLicence() {
    if (!canSubmit.value || confirmationOpen.value) return

    fieldErrors.value = {}
    saveError.value = ''
    const { long_name, short_name, email, licence_id, valid_until } = form.value
    const licence = { licence_id, valid_until: valid_until || null }

    if (targetSchoolId.value === null) {
        confirmationContext.value = {
            action: 'create-school',
            data: {
                long_name: long_name.trim(),
                short_name: short_name.trim(),
                email: email.trim(),
                is_selectable: true,
                initial_licence: licence,
            },
        }
        confirmedLicenceLabel.value = availableLicences.value.find((option) => option.id === licence_id).label
        confirmationOpen.value = true
        return
    }

    saveLicence(addLicence.url(), { data: { ...licence, school_id: targetSchoolId.value, only_unassigned: true } })
}

function createSchoolWithLicence() {
    if (!confirmationContext.value) return

    saveLicence(storeSchool.url(), confirmationContext.value.data, true)
}

async function saveLicence(url, payload, createsSchool = false) {
    if (saving.value) return

    saving.value = true
    try {
        const { data } = await axios.post(url, payload)
        if (createsSchool) {
            setupDetails.value = { email: data.setup_account_email, password: data.setup_password }
            search.value = ''
        }
        dialogOpen.value = false
        await loadSchools()
    } catch (error) {
        const response = error.response
        fieldErrors.value = response?.data?.errors ?? {}
        saveError.value = response?.status === 409
            ? response.data.message
            : createsSchool
                ? 'Die Schule konnte nicht angelegt werden. Prüfe deine Angaben und versuche es erneut.'
                : 'Die Lizenz konnte nicht zugewiesen werden. Versuche es erneut.'

        if (response?.status === 409 || response?.status === 404) {
            form.value.licence_id = null
            await Promise.all([loadCatalogue(), loadSchools()])
        }
    } finally {
        saving.value = false
    }
}

async function loadSchools({ background = false } = {}) {
    loading.value = !background
    loadError.value = false
    const today = applicationDate()
    const rows = new Map()
    let page = 1
    let lastPage

    try {
        do {
            const { data } = await axios.get(schoolsIndex.url({ query: { page } }), { signal: requestController.signal })
            for (const school of data.data) {
                rows.set(school.id, schoolRow(school, today))
            }
            lastPage = data.meta.last_page
            page += 1
        } while (page <= lastPage)

        schools.value = Array.from(rows.values())
    } catch {
        loadError.value = !requestController.signal.aborted
    } finally {
        loading.value = false
    }
}

onMounted(loadSchools)
onUnmounted(() => requestController.abort())
</script>

<style scoped>
.school-licences-overview {
    --licence-inset: clamp(16px, 2.4vw, 26px);
    --licence-line: var(--v4-line, var(--admin-page-border));
    --licence-tint: var(--v4-canvas, var(--admin-page-background));
    --licence-accent: var(--v4-school-ink, #1d5c44);
    --licence-accent-surface: var(--v4-school-tint, #e6f3eb);
    container-type: inline-size;
    overflow: hidden;
    border-color: var(--licence-line);
    background: var(--v4-card, var(--admin-page-surface));
    color: var(--v4-ink, var(--admin-page-text));
}

.school-licences-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 16px 24px;
    padding: var(--licence-inset);
}

.school-licences-heading {
    display: flex;
    align-items: center;
    gap: 12px;
}

.school-licences-heading h2 {
    margin: 0 0 3px;
    font-size: 1.375rem;
    font-weight: 720;
    line-height: 1.2;
}

.school-licences-symbol {
    display: grid;
    flex: 0 0 46px;
    aspect-ratio: 1;
    place-items: center;
    border-radius: 12px;
    background: var(--licence-accent-surface);
    color: var(--licence-accent);
}

.school-licences-search {
    flex: 1 1 16rem;
    min-width: 0;
}

.school-licences-tools {
    display: flex;
    flex: 0 1 34rem;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    min-width: 0;
}

.school-licences-results {
    padding: 8px var(--licence-inset);
    border-block: 1px solid var(--licence-line);
    font-variant-numeric: tabular-nums;
}

.school-licences-message {
    padding: 18px var(--licence-inset) 24px;
}

.school-licences-table {
    width: 100%;
    table-layout: fixed;
    border-collapse: collapse;
    text-align: left;
}

.school-licences-table th,
.school-licences-table td {
    padding: 16px var(--licence-inset);
    border-bottom: 1px solid var(--licence-line);
    overflow-wrap: anywhere;
    vertical-align: top;
}

.school-licences-table thead th {
    padding-block: 10px;
    background: var(--licence-tint);
    color: var(--v4-muted, var(--admin-page-muted));
    font-size: 0.8125rem;
    font-weight: 650;
}

.school-licences-table thead th:first-child {
    width: 38%;
}

.school-licences-table tbody tr:last-child > * {
    border-bottom: 0;
}

.school-licences-muted {
    color: var(--v4-muted, var(--admin-page-muted, currentColor));
    font-size: 0.875rem;
    font-weight: normal;
}

.school-licences-school-name,
.school-licences-school-code {
    display: block;
}

.school-licences-school-name {
    font-size: 1rem;
    font-weight: 700;
    line-height: 1.35;
}

.school-licences-school-code {
    margin-top: 3px;
}

.school-licences-list {
    margin: 0;
    padding: 0;
    list-style: none;
}

.school-licences-list li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 12px;
    min-height: 26px;
}

.school-licences-list li + li {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid var(--licence-line);
}

.school-licences-name {
    min-width: 0;
    font-weight: 600;
}

.school-licences-row-controls,
.school-licences-validity {
    display: inline-flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 8px;
    font-variant-numeric: tabular-nums;
}

.school-licences-status {
    padding: 3px 8px;
    border-radius: 999px;
    background: var(--licence-tint);
    color: var(--v4-muted, var(--admin-page-muted));
    font-size: 0.75rem;
    font-weight: 650;
    line-height: 1.4;
}

.school-licences-status.is-valid {
    background: color-mix(in srgb, #288348 15%, rgb(var(--v-theme-surface)));
    color: color-mix(in srgb, #288348 50%, rgb(var(--v-theme-on-surface)));
}

.school-licences-status.is-expired {
    background: var(--v4-system-tint, #fbefe6);
    color: var(--v4-system-ink, #98441b);
}

@container (max-width: 34rem) {
    .school-licences-tools,
    .school-licences-search {
        flex-basis: 100%;
    }

    .school-licences-table,
    .school-licences-table tbody,
    .school-licences-table tbody tr,
    .school-licences-table tbody th,
    .school-licences-table td {
        display: block;
    }

    .school-licences-table thead {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }

    .school-licences-table tbody th {
        padding-bottom: 0;
        border: 0;
    }

    .school-licences-table td {
        padding-top: 8px;
    }
}
</style>

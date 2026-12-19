<template>
    <v-container fluid class="ma-0 w-100" :class="v4Workspace ? 'teaching-page--v4 pa-0' : 'teaching-page pa-2'">
        <AdminPageHeader v-if="!v4Workspace" class="mb-3" location="Unterricht Tools" single-line-account />

        <v-sheet tag="nav" class="teaching-nav mb-2" aria-label="Unterricht Tools">
            <v-btn-toggle :model-value="section" mandatory :divided="!v4Workspace"
                :color="v4Workspace ? undefined : 'primary'" class="teaching-nav__buttons">
                <v-btn
                    value="multiple-choice"
                    to="/admin/teaching-tools/multiple-choice"
                    prepend-icon="mdi-format-list-checks"
                    :aria-pressed="section === 'multiple-choice'"
                    class="teaching-nav__button">
                    <span class="teaching-nav__button-copy">
                        <span class="teaching-nav__button-title">Multiple Choice</span>
                    </span>
                </v-btn>
                <v-btn
                    value="tests"
                    to="/admin/teaching-tools/tests"
                    prepend-icon="mdi-clipboard-text-outline"
                    :aria-pressed="section === 'tests'"
                    class="teaching-nav__button">
                    <span class="teaching-nav__button-copy">
                        <span class="teaching-nav__button-title">Tests</span>
                    </span>
                </v-btn>
                <v-btn
                    value="games"
                    to="/admin/teaching-tools/games"
                    prepend-icon="mdi-controller-classic-outline"
                    :aria-pressed="section === 'games'"
                    class="teaching-nav__button">
                    <span class="teaching-nav__button-copy">
                        <span class="teaching-nav__button-title">Spiele</span>
                    </span>
                </v-btn>
                <v-btn
                    value="explanations"
                    to="/admin/teaching-tools/explanations"
                    prepend-icon="mdi-lightbulb-outline"
                    :aria-pressed="section === 'explanations'"
                    class="teaching-nav__button">
                    <span class="teaching-nav__button-copy">
                        <span class="teaching-nav__button-title">Erklärungen</span>
                    </span>
                </v-btn>
                <v-btn v-if="simulatorAvailable" value="simulator" to="/admin/teaching-tools/simulator" prepend-icon="mdi-flask-outline"
                    :aria-pressed="section === 'simulator'" class="teaching-nav__button">Aufgaben-Simulator</v-btn>
            </v-btn-toggle>
        </v-sheet>
        <div v-if="filterApplies" class="teaching-school-filter mb-3">
            <v-select v-if="schools.length > 1" :model-value="selection" :items="schoolItems" item-value="id"
                item-title="name" label="Schulen anzeigen" prepend-inner-icon="mdi-school-outline"
                variant="outlined" density="compact" multiple chips hide-details
                :disabled="filterLocked" @update:model-value="selectSchools" />
            <v-progress-linear v-else-if="loadingSchools" indeterminate aria-label="Schulen werden geladen" />
            <v-alert v-else-if="schoolError" type="warning" variant="tonal">
                Die Schulauswahl konnte nicht geladen werden.
                <v-btn size="small" variant="text" @click="loadSchools">Erneut laden</v-btn>
            </v-alert>
        </div>
        <template v-if="!loadingSchools || (!filterApplies && section !== 'multiple-choice')">
            <TeachingTests v-if="section === 'tests'" :key="accountKey" :page="testPage" :room-plan-number="roomPlanNumber" :v4="v4Workspace" />
            <TeachingGames v-else-if="section === 'games'" :key="accountKey" :game="game" :v4="v4Workspace" />
            <TeachingExplanations v-else-if="section === 'explanations'" :key="accountKey" :category="category" :explanation="explanation" :v4="v4Workspace" />
            <template v-else-if="section === 'simulator'">
                <TeachingSimulation v-if="simulatorAvailable" :v4="v4Workspace" />
                <v-alert v-else-if="isSuperAdmin" type="info" variant="tonal">Der Aufgaben-Simulator ist nur in der lokalen Testumgebung verfügbar.</v-alert>
                <v-alert v-else type="warning" variant="tonal">Für den Aufgaben-Simulator ist die Superadmin-Rolle erforderlich.</v-alert>
            </template>
            <MultipleChoiceWorkspace v-else :key="accountKey" :v4="v4Workspace" />
        </template>
    </v-container>
</template>

<script setup>
import { computed, provide, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { index as multipleChoiceIndex } from '@/actions/App/Http/Controllers/Admin/MultipleChoiceController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import AdminPageHeader from '@/pages/admin/components/AdminPageHeader.vue'
import MultipleChoiceWorkspace from './MultipleChoiceWorkspace.vue'
import TeachingGames from './TeachingGames.vue'
import TeachingExplanations from './TeachingExplanations.vue'
import TeachingSimulation from './TeachingSimulation.vue'
import TeachingTests from './TeachingTests.vue'
import { teachingToolsSchoolsKey } from './teachingToolsSchools'

const admin = useAdminStore()
const route = useRoute()
const isSuperAdmin = computed(() => admin.config?.roles?.includes('super_admin'))
const simulatorAvailable = computed(() => isSuperAdmin.value && admin.config?.teaching_email_delivery?.mode === 'mailpit')

const props = defineProps({
    section: { type: String, default: 'multiple-choice' },
    testPage: { type: String, default: 'overview' },
    roomPlanNumber: { type: Number, default: null },
    game: { type: String, default: null },
    category: { type: String, default: null },
    explanation: { type: String, default: null },
})

const v4Workspace = computed(() => admin.config?.admin_tile_navigation_enabled === true)

const allSchools = 'all'
const schools = ref([])
const selection = ref([])
const filterLocked = ref(false)
const loadingSchools = ref(false)
const schoolError = ref(false)
const currentSchoolId = computed(() => Number(admin.config?.user?.school_id ?? admin.config?.selected_school?.id) || null)
const accountKey = computed(() => admin.config?.user?.id && currentSchoolId.value
    ? `schooltool:teaching-tools:schools:${admin.config.user.id}:${currentSchoolId.value}` : null)
const schoolItems = computed(() => [{ id: allSchools, name: 'Alle meine Schulen' }, ...schools.value])
const filterApplies = computed(() => (
    (props.section === 'multiple-choice' && !route.query.catalog)
    || (props.section === 'tests' && ['networks', 'device-questions', 'additional-questions'].includes(props.testPage))
    || (props.section === 'games' && props.game === 'number-systems')
))
const scope = computed(() => {
    const all = selection.value.includes(allSchools)
    const selectedSchools = schools.value.filter(school => all || selection.value.includes(school.id))
    const schoolIds = selectedSchools.map(school => school.id)
    const customSelection = schoolIds.length > 0 && (schoolIds.length !== 1 || schoolIds[0] !== currentSchoolId.value)

    return {
        currentSchoolId: currentSchoolId.value,
        currentUserId: Number(admin.config?.user?.id) || null,
        selectedSchools,
        targetSchools: selectedSchools.filter(school => school.can_target),
        showNames: schools.value.length > 1,
        query: all ? { school_scope: 'all' } : customSelection ? { school_scope: 'selected', school_ids: schoolIds } : null,
    }
})

provide(teachingToolsSchoolsKey, {
    scope,
    schoolName: id => schools.value.find(school => school.id === Number(id))?.name ?? '',
    lockSchoolFilter: locked => { filterLocked.value = locked },
})

let schoolRequest = 0
const schoolOptionsAccount = computed(() => props.section === 'explanations' ? null : accountKey.value)
watch(schoolOptionsAccount, loadSchools, { immediate: true })

function validSelection(values) {
    if (values.includes(allSchools) && schools.value.length > 1) return [allSchools]
    const ids = schools.value.filter(school => values.includes(school.id)).map(school => school.id)
    return ids.length || !currentSchoolId.value ? ids : [currentSchoolId.value]
}

async function loadSchools() {
    const request = ++schoolRequest
    const key = schoolOptionsAccount.value
    schools.value = []
    selection.value = []
    schoolError.value = false
    loadingSchools.value = Boolean(key)
    if (!key) return

    try {
        const { data } = await window.axios.get(multipleChoiceIndex.url({ query: { school_options: 1 } }))
        if (request !== schoolRequest) return
        schools.value = data.schools ?? []
        let stored = []
        try {
            const values = JSON.parse(window.localStorage.getItem(key) ?? '[]')
            if (Array.isArray(values)) stored = values
        } catch {
            // The active school is the default when stored preferences are unavailable.
        }
        selection.value = validSelection(stored)
    } catch {
        if (request === schoolRequest) schoolError.value = true
    } finally {
        if (request === schoolRequest) loadingSchools.value = false
    }
}

function selectSchools(values) {
    if (filterLocked.value) return
    const previouslyAll = selection.value.includes(allSchools)
    selection.value = validSelection(previouslyAll && values.length > 1
        ? values.filter(value => value !== allSchools)
        : values)
    try {
        window.localStorage.setItem(accountKey.value, JSON.stringify(selection.value))
    } catch {
        // The selection remains available for this page when storage is disabled.
    }
}
</script>

<style scoped>
.teaching-school-filter {
    max-width: 640px;
}

.teaching-school-filter:empty {
    display: none;
}

.teaching-nav {
    border-radius: 16px;
    border: 1px solid rgba(148, 163, 184, 0.16);
    background: rgba(30, 41, 59, 0.8);
    padding: 10px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.teaching-nav__buttons {
    width: 100%;
    flex-wrap: wrap;
    row-gap: 6px;
    height: auto !important;
    min-width: 0;
}

.teaching-nav__button {
    min-height: 56px !important;
    height: auto !important;
    text-transform: none;
    letter-spacing: 0;
    font-weight: 650;
}

.teaching-nav__button-copy {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    line-height: 1.15;
    gap: 4px;
}

.teaching-nav__button-title {
    font-weight: 650;
}

.teaching-page--v4 { color: var(--v4-ink); }

.teaching-page--v4 .teaching-nav {
    padding: 5px;
    border-color: var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
    color: var(--v4-ink);
}

.teaching-page--v4 .teaching-nav__buttons {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 174px), 1fr));
    gap: 4px;
}

.teaching-page--v4 .teaching-nav__button {
    min-width: 0;
    min-height: 44px !important;
    padding: 6px 10px;
    border-radius: 8px;
    color: var(--v4-ink) !important;
    font-weight: 500;
}

.teaching-page--v4 .teaching-nav__button-title { font-weight: inherit; }
.teaching-page--v4 .teaching-nav__button :deep(.v-btn__content) { white-space: normal; }
.teaching-page--v4 .teaching-nav__button[aria-pressed='true'] {
    background: var(--v4-teaching-tint) !important;
    color: var(--v4-teaching-ink) !important;
    box-shadow: inset 0 -2px var(--v4-teaching-ink);
}
.teaching-page--v4 .teaching-nav__button:focus-visible {
    outline: 2px solid var(--v4-emphasis);
    outline-offset: -2px;
}

@media (max-width: 600px) {
    .teaching-page--v4 .teaching-nav__buttons { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>

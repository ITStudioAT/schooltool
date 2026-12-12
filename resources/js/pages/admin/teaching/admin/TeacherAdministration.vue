<template>
    <slot
        name="navigation"
        :panels="panels"
        :selected-panel="selectedPanel"
        :activate-panel="activatePanel"
        :has-missing-school-hours="hasMissingSchoolHours">
        <v-col cols="12" class="pa-0 pb-1">
            <section class="teaching-administration-toolbar teaching-section-nav" aria-label="Unterrichtsverwaltung">
                <v-btn-toggle v-model="selectedPanel" mandatory divided color="primary" class="teaching-section-nav__group" :disabled="navigationLocked">
                    <v-btn
                        v-for="panel in panels"
                        :key="panel.id"
                        :value="panel.id"
                        :prepend-icon="panel.icon"
                        class="teaching-section-nav__button">
                        <span class="teaching-administration-button-title teaching-section-nav__label">{{ panel.label }}</span>
                        <span
                            v-if="panel.id === 'school_hours' && hasMissingSchoolHours"
                            class="teaching-administration-warning"
                            aria-label="Keine Schulstunden vorhanden">!</span>
                    </v-btn>
                </v-btn-toggle>
            </section>
        </v-col>
    </slot>

    <v-row class="w-100 ma-0" :class="{ 'teaching-content': v4Layout }" dense>
        <Teachers v-if="selectedPanel === 'teachers'" :hide-back-button="true" />
        <Synchronisation v-else-if="selectedPanel === 'synchronisation'" />
        <v-col v-else cols="12" md="6" lg="7" xl="4">
            <section class="teaching-administration-content">
                <v-row class="w-100 ma-0" dense>
                    <Import116 v-if="selectedPanel === 'import'" />
                    <StudentEmailZipImport v-if="selectedPanel === 'email_import'" />
                    <Holidays v-if="selectedPanel === 'holidays'" />
                    <SchoolHours v-if="selectedPanel === 'school_hours'" />
                </v-row>
            </section>
        </v-col>
    </v-row>
</template>

<script setup>
import { computed, defineAsyncComponent, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { administration as teachingAdministration } from '@/routes/admin/teaching'

const props = defineProps({
    v4Layout: Boolean,
    navigationLocked: { type: Boolean, default: false },
})

const Teachers = defineAsyncComponent(() => import('@/pages/admin/superAdmin/components/Teachers.vue'))
const Import116 = defineAsyncComponent(() => import('./import116/Import116.vue'))
const StudentEmailZipImport = defineAsyncComponent(() => import('./import116/StudentEmailZipImport.vue'))
const Holidays = defineAsyncComponent(() => import('./holidays/Holidays.vue'))
const SchoolHours = defineAsyncComponent(() => import('./schoolhours/SchoolHours.vue'))
const Synchronisation = defineAsyncComponent(() => import('./Synchronisation.vue'))
const route = useRoute()
const router = useRouter()
const schoolHourStore = useSchoolHourStore()
const adminStore = useAdminStore()
const allPanels = [
    { id: 'teachers', label: 'Lehrer', icon: 'mdi-account-tie' },
    { id: 'import', label: 'Import 116', icon: 'mdi-import' },
    { id: 'email_import', label: 'E-Mail-Import', icon: 'mdi-email-plus-outline' },
    { id: 'holidays', label: 'Ferien', icon: 'mdi-beach' },
    { id: 'school_hours', label: 'Schulstunden', icon: 'mdi-clock-time-four-outline' },
    { id: 'synchronisation', label: 'Synchronisation', icon: 'mdi-sync' },
]
const panels = computed(() => {
    const roles = adminStore.config?.roles
    const canImportEmails = !Array.isArray(roles) || roles.some((role) => ['admin', 'super_admin'].includes(role))
    return allPanels.filter((panel) => panel.id !== 'email_import' || canImportEmails)
})
const hasMissingSchoolHours = computed(() => schoolHourStore.school_hours_loaded && schoolHourStore.school_hours.length === 0)
const selectedPanel = computed({
    get() {
        return panels.value.some((panel) => panel.id === route.query.panel) ? route.query.panel : 'teachers'
    },
    set(panel) {
        if (props.navigationLocked) {
            return
        }

        if (panels.value.some((item) => item.id === panel) && panel !== route.query.panel) {
            router.push({ path: teachingAdministration.url(), query: { ...route.query, panel } })
        }
    },
})

function activatePanel(panel) {
    selectedPanel.value = panel
}

watch([() => route.query.panel, selectedPanel], () => {
    if (route.path === teachingAdministration.url() && route.query.panel !== selectedPanel.value) {
        router.replace({ path: route.path, query: { ...route.query, panel: selectedPanel.value } })
    }
}, { immediate: true })
</script>

<style scoped>
.teaching-administration-warning {
    display: inline-grid;
    place-items: center;
    width: 20px;
    height: 20px;
    margin-left: 6px;
    border-radius: 50%;
    background: rgb(var(--v-theme-error));
    color: rgb(var(--v-theme-on-error));
    font-weight: 850;
}

.teaching-administration-content {
    border-radius: 16px;
    border: 1px solid rgba(16, 38, 58, 0.08);
    background: rgba(255, 255, 255, 0.66);
    padding: 8px;
}
</style>

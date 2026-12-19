<template>
    <section :aria-labelledby="isGroundFloorPlan ? 'ground-floor-title' : 'teaching-tests-title'"
        class="teaching-tests teaching-tool-workspace py-4" :class="{ 'teaching-tests--v4': v4 }">
        <v-btn v-if="currentPage.back" :to="currentPage.back.to" prepend-icon="mdi-arrow-left"
            variant="text" color="primary" class="mb-2">
            {{ currentPage.back.label }}
        </v-btn>
        <h1 v-if="!isGroundFloorPlan" id="teaching-tests-title" class="text-h5 font-weight-bold mb-4">
            {{ currentPage.title }}
        </h1>
        <nav v-if="page === 'networks' || page === 'network-tasks'" aria-label="Netzwerke"
            class="teaching-tests__network-nav mb-4">
            <v-btn :to="networkTasksPath" exact :active="page === 'network-tasks'" :ripple="false"
                :variant="page === 'network-tasks' ? 'tonal' : 'text'"
                color="primary" height="44" class="text-none">Aufgabenbereiche</v-btn>
            <v-btn :to="networkTestsPath" exact :active="page === 'networks'" :ripple="false" :variant="page === 'networks' ? 'tonal' : 'text'"
                color="primary" height="44" class="text-none">Testübersicht</v-btn>
        </nav>

        <ul v-if="page === 'overview'" class="teaching-tool-card-grid">
            <li>
                <TeachingToolCard title="Netzwerke" heading-tag="h2" :to="networkTasksPath" />
            </li>
        </ul>
        <NetworkTests v-else-if="page === 'networks'" :key="schoolId" />
        <ul v-else-if="page === 'network-tasks'" class="teaching-tool-card-grid teaching-tests__sections">
            <li>
                <TeachingToolCard title="Netzwerk bauen" heading-tag="h2" :to="networkBuildPath" />
            </li>
            <li>
                <TeachingToolCard title="Fragen zu Geräten" heading-tag="h2" :to="networkDeviceQuestionsPath" />
            </li>
            <li>
                <TeachingToolCard title="Weitere Fragen" heading-tag="h2" :to="networkAdditionalQuestionsPath" />
            </li>
        </ul>
        <ul v-else-if="page === 'build-network'" class="teaching-tool-card-grid">
            <li v-for="planNumber in networkRoomPlanNumbers" :key="planNumber">
                <TeachingToolCard :title="`Raumplan ${planNumber}`" heading-tag="h2" :to="networkRoomPlanPath(planNumber)" />
            </li>
        </ul>
        <NetworkQuestions v-else-if="page === 'device-questions' || page === 'additional-questions'"
            :key="`${page}:${schoolId}`" :device="page === 'device-questions'" />
        <component :is="roomPlanEditor" v-else-if="isGroundFloorPlan" :key="roomPlanDraftKey" :draft-key="roomPlanDraftKey" />
    </section>
</template>

<script setup>
import { computed } from 'vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import NetworkQuestions from './NetworkQuestions.vue'
import NetworkTests from './NetworkTests.vue'
import TeachingToolCard from './TeachingToolCard.vue'
import { networkRoomPlanEditor } from './networkRoomPlanEditors'
import {
    networkAdditionalQuestionsPath, networkBuildPath, networkDeviceQuestionsPath, networkRoomPlanNumbers, networkRoomPlanPath,
    networkTasksPath, networkTestsPath,
} from './networkRoomPlans'
import './teachingToolCards.css'

const props = defineProps({
    page: { type: String, default: 'overview' },
    roomPlanNumber: { type: Number, default: null },
    v4: Boolean,
})

const admin = useAdminStore()
const roomPlanEditor = computed(() => networkRoomPlanEditor(props.roomPlanNumber))
const isGroundFloorPlan = computed(() => props.page === 'room-plan' && Boolean(roomPlanEditor.value))
const schoolId = computed(() => (admin.selected_school ?? admin.config?.selected_school)?.id ?? admin.config?.user?.school_id)
const roomPlanDraftKey = computed(() => {
    const user = admin.config?.user
    return user?.id ? `schooltool:network-room-plan:v1:${user.id}:${schoolId.value ?? 'none'}:${props.roomPlanNumber}` : null
})

const testsPath = '/admin/teaching-tools/tests'
const backToTests = { to: testsPath, label: 'Zu den Tests' }
const backToTasks = { to: networkTasksPath, label: 'Zu den Aufgabenbereichen' }
const pages = {
    overview: { title: 'Tests' },
    networks: { title: 'Netzwerke', back: backToTests },
    'network-tasks': { title: 'Aufgabenbereiche', back: backToTests },
    'build-network': { title: 'Netzwerk bauen', back: backToTasks },
    'device-questions': { title: 'Fragen zu Geräten', back: backToTasks },
    'additional-questions': { title: 'Weitere Fragen', back: backToTasks },
}
const currentPage = computed(() => props.page === 'room-plan'
    ? { title: `Raumplan ${props.roomPlanNumber}`, back: { to: networkBuildPath, label: 'Zu den Raumplänen' } }
    : pages[props.page])
</script>

<style scoped>
.teaching-tests > h1 {
    margin-inline: 6px;
}

.teaching-tests__sections {
    max-width: 1080px;
}

.teaching-tests__network-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    padding-inline: 6px;
}

.teaching-tests--v4 > h1 {
    margin-inline: 0;
    color: var(--v4-ink);
}

.teaching-tests--v4 .teaching-tests__network-nav {
    padding-inline: 0;
}

.teaching-tests--v4 :deep(.teaching-tool-card) {
    border-color: var(--v4-line);
    background: var(--v4-card);
    color: var(--v4-ink);
}
</style>

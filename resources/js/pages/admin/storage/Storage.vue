<template>
    <v-container fluid class="pa-2">
        <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
            <h1 class="text-h5 font-weight-bold">Speicher</h1>
            <WindowsExplorerConnect />
        </div>

        <AdminSectionSubNavigation
            :model-value="section"
            :items="items"
            class="storage-tabs mb-3"
            aria-label="Speicher" />

        <OvhStorageTest v-if="section === 'ovh-cloud'" />
        <OvhStorageExplorer v-else :key="section" :personal="section === 'my-data'" />
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import OvhStorageExplorer from './OvhStorageExplorer.vue'
import OvhStorageTest from './OvhStorageTest.vue'
import WindowsExplorerConnect from './WindowsExplorerConnect.vue'

defineProps({ section: { type: String, default: 'my-data' } })

const items = [
    { key: 'my-data', label: 'Meine Daten', icon: 'mdi-folder-account-outline', to: { name: 'admin-my-storage' } },
    { key: 'ovh-explorer', label: 'OVH Explorer', icon: 'mdi-folder-search-outline', to: { name: 'admin-ovh-explorer' } },
    { key: 'ovh-cloud', label: 'OVH Tests', icon: 'mdi-cloud-outline', to: { name: 'admin-ovh-cloud' } },
]
</script>

<style scoped>
@media (max-width: 480px) {
    .storage-tabs :deep(.settings-section-subnav__button) {
        padding-inline: 0.75rem;
    }

    .storage-tabs :deep(.v-btn__prepend) {
        display: none;
    }
}
</style>

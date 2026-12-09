<template>
    <v-container fluid class="pa-2">
        <div class="d-flex flex-wrap align-start justify-space-between ga-2 mb-3">
            <h1 class="text-h5 font-weight-bold">Speicher</h1>
            <div class="d-flex flex-wrap justify-end align-start ga-2 ms-auto">
                <v-btn class="explorer-settings text-none" variant="outlined" prepend-icon="mdi-cog-outline"
                    min-height="44" :href="setup.url()" target="_blank" rel="noopener">
                    Explorer-Einstellungen
                </v-btn>
                <WindowsExplorerConnect />
            </div>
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
import { setup } from '@/actions/App/Http/Controllers/WindowsExplorerController'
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
.explorer-settings {
    letter-spacing: normal;
    padding-inline: 0.65rem;
}

@media (max-width: 480px) {
    .explorer-settings {
        padding-inline: 0.5rem;
        font-size: 0.8125rem;
    }

    .storage-tabs :deep(.settings-section-subnav__button) {
        padding-inline: 0.75rem;
    }

    .storage-tabs :deep(.v-btn__prepend) {
        display: none;
    }
}
</style>

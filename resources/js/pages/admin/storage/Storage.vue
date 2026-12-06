<template>
    <v-container fluid class="pa-2">
        <h1 class="text-h5 font-weight-bold mb-3">Speicher</h1>

        <AdminSectionSubNavigation
            :model-value="section"
            :items="items"
            class="mb-3"
            aria-label="Speicher" />

        <OvhStorageExplorer v-if="section === 'ovh-explorer'" />
        <OvhStorageTest v-else />
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import OvhStorageExplorer from './OvhStorageExplorer.vue'
import OvhStorageTest from './OvhStorageTest.vue'

defineProps({ section: { type: String, default: 'ovh-cloud' } })

const items = [
    { key: 'ovh-explorer', label: 'OVH Explorer', icon: 'mdi-folder-search-outline', to: { name: 'admin-ovh-explorer' } },
    { key: 'ovh-cloud', label: 'OVH Cloud', meta: 'Tests', icon: 'mdi-cloud-outline', to: { name: 'admin-ovh-cloud' } },
]
</script>

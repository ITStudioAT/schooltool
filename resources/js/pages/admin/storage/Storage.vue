<template>
    <v-container fluid class="pa-2">
        <h1 class="text-h5 font-weight-bold mb-3">Speicher</h1>

        <AdminSectionSubNavigation
            model-value="ovh-cloud"
            :items="items"
            class="mb-3"
            aria-label="Speicher" />

        <OvhStorageTest />
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import OvhStorageTest from './OvhStorageTest.vue'

const items = [
    { key: 'ovh-cloud', label: 'OVH Cloud', icon: 'mdi-cloud-outline', to: { name: 'admin-ovh-cloud' } },
]
</script>

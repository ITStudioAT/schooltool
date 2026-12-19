<template>
    <section v-if="v4" class="admin-tile-panel admin-tile-panel--blue tutoring-placeholder">
        <h1 class="admin-tile-panel__heading">Nachhilfe-Tool</h1>
        <div class="tutoring-placeholder__status" role="status">
            <v-icon icon="mdi-information-outline" aria-hidden="true" />
            <p>Das Nachhilfe-Tool ist in Schooltool derzeit noch nicht verfügbar.</p>
        </div>
    </section>
    <v-container v-else fluid>
        <AdminPageHeader location="Nachhilfe-Tool" class="mb-3" />
        <v-alert type="info" variant="tonal" role="status">
            Das Nachhilfe-Tool ist in Schooltool derzeit noch nicht verfügbar.
        </v-alert>
    </v-container>
</template>

<script setup>
import { computed } from 'vue'
import AdminPageHeader from '@/pages/admin/components/AdminPageHeader.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'

const admin = useAdminStore()
const v4 = computed(() => admin.config?.admin_tile_navigation_enabled === true)
</script>

<style scoped>
.tutoring-placeholder {
    max-width: 46rem;
}

.tutoring-placeholder__status {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 18px;
    color: var(--v4-ink);
}

.tutoring-placeholder__status .v-icon {
    flex-shrink: 0;
    color: var(--v4-teaching-ink);
}
</style>

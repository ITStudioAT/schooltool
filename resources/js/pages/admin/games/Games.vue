<template>
    <v-container fluid class="pa-2">
        <h1 class="text-h5 font-weight-bold mb-3">Spiele</h1>

        <AdminSectionSubNavigation
            model-value="gezeitenlabor"
            :items="items"
            class="mb-3"
            aria-label="Spiele">
            <template #icon-gezeitenlabor>
                <BallBopIcon class="game-nav-icon" />
            </template>
        </AdminSectionSubNavigation>

        <Gezeitenlabor />
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import BallBopIcon from './BallBopIcon.vue'
import Gezeitenlabor from './Gezeitenlabor.vue'

const items = [
    { key: 'gezeitenlabor', label: 'Ball Bop', to: { name: 'admin-gezeitenlabor' } },
]
</script>

<style scoped>
.game-nav-icon {
    margin-inline-end: 8px;
    font-size: 24px;
}
</style>

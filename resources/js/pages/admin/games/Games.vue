<template>
    <v-container fluid class="pa-2">
        <h1 class="text-h5 font-weight-bold mb-3">Spiele</h1>

        <AdminSectionSubNavigation
            :model-value="game"
            :items="items"
            class="mb-3"
            aria-label="Spiele">
            <template #icon-gezeitenlabor>
                <BallBopIcon class="game-nav-icon" />
            </template>
            <template #icon-orbitwache>
                <img :src="spaceControlLogo" class="space-control-nav-logo" width="48" height="42" alt="" />
            </template>
        </AdminSectionSubNavigation>

        <Orbitwache v-if="game === 'orbitwache'" />
        <Signalpfade v-else-if="game === 'signalpfade'" />
        <Gezeitenlabor v-else />
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import spaceControlLogo from '../../../../images/space-control-logo.png'
import BallBopIcon from './BallBopIcon.vue'
import Gezeitenlabor from './Gezeitenlabor.vue'
import Orbitwache from './Orbitwache.vue'
import Signalpfade from './Signalpfade.vue'

defineProps({ game: { type: String, default: 'gezeitenlabor' } })

const items = [
    { key: 'gezeitenlabor', label: 'Ball Bop', to: { name: 'admin-gezeitenlabor' } },
    { key: 'orbitwache', label: 'Space Control', to: { name: 'admin-orbitwache' } },
    { key: 'signalpfade', label: 'Ghost Man', icon: 'mdi-transit-connection-variant', to: { name: 'admin-signalpfade' } },
]
</script>

<style scoped>
.game-nav-icon {
    margin-inline-end: 8px;
    font-size: 24px;
}

.space-control-nav-logo {
    display: block;
    flex-shrink: 0;
    margin-inline-end: 8px;
    object-fit: contain;
}
</style>

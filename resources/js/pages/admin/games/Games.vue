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
            <template #icon-signalpfade>
                <GhostManIcon class="game-nav-icon" />
            </template>
        </AdminSectionSubNavigation>

        <KeepAlive>
            <component :is="games[game] ?? Gezeitenlabor" />
        </KeepAlive>
    </v-container>
</template>

<script setup>
import AdminSectionSubNavigation from '@/pages/admin/components/AdminSectionSubNavigation.vue'
import { onActivated, onBeforeUnmount, onDeactivated, onMounted, watch } from 'vue'
import spaceControlLogo from '../../../../images/space-control-logo.png'
import BallBopIcon from './BallBopIcon.vue'
import Gezeitenlabor from './Gezeitenlabor.vue'
import GhostManIcon from './GhostManIcon.vue'
import Orbitwache from './Orbitwache.vue'
import Signalpfade from './Signalpfade.vue'

defineOptions({ name: 'Games' })
const props = defineProps({ game: { type: String, default: 'gezeitenlabor' } })

const games = { gezeitenlabor: Gezeitenlabor, orbitwache: Orbitwache, signalpfade: Signalpfade }
const items = [
    { key: 'gezeitenlabor', label: 'Ball Bop', to: { name: 'admin-gezeitenlabor' } },
    { key: 'orbitwache', label: 'Space Control', to: { name: 'admin-orbitwache' } },
    { key: 'signalpfade', label: 'Ghost Man', to: { name: 'admin-signalpfade' } },
]

let previousTitle
let gameTitle

function updateTitle() {
    if (previousTitle === undefined) return
    gameTitle = props.game === 'gezeitenlabor' ? previousTitle : items.find(item => item.key === props.game)?.label ?? previousTitle
    document.title = gameTitle
}

function setTitle() {
    previousTitle ??= document.title
    updateTitle()
}

function restoreTitle() {
    if (document.title === gameTitle) document.title = previousTitle
    previousTitle = undefined
    gameTitle = undefined
}

watch(() => props.game, updateTitle)
onMounted(setTitle)
onActivated(setTitle)
onDeactivated(restoreTitle)
onBeforeUnmount(restoreTitle)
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

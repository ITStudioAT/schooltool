<template>
    <v-container fluid :class="v4 ? 'games-page--v4' : 'pa-2'">
        <h1 class="text-h5 font-weight-bold mb-3">Spiele</h1>

        <AdminSectionSubNavigation
            :model-value="game"
            :items="items"
            :v4="v4"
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
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, watch } from 'vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import spaceControlLogo from '../../../../images/space-control-logo.png'
import BallBopIcon from './BallBopIcon.vue'
import Gezeitenlabor from './Gezeitenlabor.vue'
import GhostManIcon from './GhostManIcon.vue'
import Orbitwache from './Orbitwache.vue'
import Signalpfade from './Signalpfade.vue'

defineOptions({ name: 'Games' })
const props = defineProps({ game: { type: String, default: 'gezeitenlabor' } })
const admin = useAdminStore()
const v4 = computed(() => admin.config?.admin_tile_navigation_enabled === true)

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
.games-page--v4 h1 {
    color: var(--v4-ink);
}

.games-page--v4 :deep(.settings-section-subnav__button[aria-current='page']) {
    background: var(--v4-teaching-tint) !important;
    color: var(--v4-teaching-ink) !important;
    box-shadow: inset 0 -2px var(--v4-teaching-ink);
}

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

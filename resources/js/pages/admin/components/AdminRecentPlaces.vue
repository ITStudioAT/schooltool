<template>
    <nav v-if="currentPlace && recentWays.length" class="admin-recent-places" aria-label="Zuletzt besucht">
        <span class="admin-recent-places__label" aria-hidden="true">
            <v-icon icon="mdi-history" size="18" />
            Zuletzt besucht
        </span>
        <ul class="admin-recent-places__list">
            <li v-for="place in recentWays" :key="place.key">
                <RouterLink v-slot="{ href }" :to="place.target" custom>
                    <a
                        class="admin-recent-places__link"
                        :href="disabled ? undefined : href"
                        :role="disabled ? 'link' : undefined"
                        :aria-disabled="disabled || undefined"
                        :aria-current="place.key === currentPlace.key ? 'page' : undefined"
                        @click.exact.prevent="!disabled && emit('navigate', place.target)">
                        {{ place.title }}
                    </a>
                </RouterLink>
            </li>
        </ul>
    </nav>
</template>

<script setup>
import { computed, onMounted, onUnmounted, shallowRef, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { adminTileSurfaceTitle, resolveAdminTileSurface } from '@/composables/adminTeachingPreview'
import {
    adminRecentPanelTitle,
    adminRecentStorageTarget,
    loadAdminRecentTargets,
    saveAdminRecentTargets,
} from '@/helpers/adminRecentPlacesStorage'

const props = defineProps({
    menu: { type: Array, default: () => [] },
    storageScope: { type: String, default: null },
    showTeachingPreview: Boolean,
    disabled: Boolean,
})
const emit = defineEmits(['navigate'])
const route = useRoute()
const router = useRouter()
const visitedPlaces = shallowRef(restorePlaces())
const currentPlace = computed(() => resolvePlace(route))
const recentWays = computed(() => [...visitedPlaces.value].reverse())

watch(currentPlace, recordPlace, { immediate: true })
onMounted(() => window.addEventListener('pageshow', restoreAfterPageCache))
onUnmounted(() => window.removeEventListener('pageshow', restoreAfterPageCache))

function restoreAfterPageCache(event) {
    if (!event.persisted) return

    visitedPlaces.value = restorePlaces()
    if (visitedPlaces.value.length) recordPlace(currentPlace.value)
}

function restorePlaces() {
    return loadAdminRecentTargets(props.storageScope).reverse().reduce((places, target) => {
        const place = resolvePlace(router.resolve(target))

        return place ? rememberWay(places, { ...place, target: place.storageTarget }) : places
    }, [])
}

function recordPlace(place) {
    if (!place) return

    visitedPlaces.value = rememberWay(visitedPlaces.value, place)
    saveAdminRecentTargets(props.storageScope, visitedPlaces.value.map(({ storageTarget }) => storageTarget))
}

function rememberWay(places, place) {
    if (place.key === 'home:home') return places

    const deepestPlace = places.find(visited => isDeeperPlace(visited, place)) ?? place
    const otherWays = places.filter(visited => visited.key !== deepestPlace.key && !isDeeperPlace(deepestPlace, visited))

    return [deepestPlace, ...otherWays].slice(0, 3)
}

function isDeeperPlace(place, parent) {
    return place.key.startsWith(`${parent.key}/`) || place.key.startsWith(`${parent.key}?`)
}

function resolvePlace(route) {
    if (!route.matched.length || route.meta.public || route.matched.at(-1)?.redirect) return null

    const path = route.path.replace(/\/+$/, '')
    const sectionTitles = route.meta.recentSections
    const section = route.params.section
    const sectionTitle = sectionTitles && Object.hasOwn(sectionTitles, section) ? sectionTitles[section] : ''
    const surface = resolveAdminTileSurface(route, props.showTeachingPreview)
    const surfaceTitle = adminTileSurfaceTitle(surface)
    const menuTitle = matchingMenuTitle(path, props.menu)
    const baseTitle = sectionTitle
        ? `${route.meta.recentTitle || surfaceTitle || menuTitle} · ${sectionTitle}`
        : route.meta.recentTitle || teachingSectionTitle(surface, surfaceTitle) || menuTitle

    if (!baseTitle) return null

    const panelTitle = adminRecentPanelTitle(route)
    const storageTarget = adminRecentStorageTarget(route)

    return {
        key: path === '/admin' ? `home:${surface}` : route.meta.recentHistoryPath ?? storageTarget,
        title: panelTitle ? `${baseTitle} · ${panelTitle}` : baseTitle,
        target: route.fullPath,
        storageTarget,
    }
}

function teachingSectionTitle(surface, title) {
    if (!title) return ''

    return surface.startsWith('teaching-') && !surface.startsWith('teaching-tools-') && title !== 'Unterricht'
        ? `Unterricht · ${title}`
        : title
}

function matchingMenuTitle(path, menu) {
    let bestMatch = ''
    let title = ''

    for (const item of menu) {
        if (!item.title || item.is_active === false) continue

        for (const target of item.active_paths ?? [item.to]) {
            if (!target || target.length <= bestMatch.length) continue
            if (path !== target && (item.active_exact || !path.startsWith(`${target}/`))) continue

            bestMatch = target
            title = item.title
        }
    }

    return title
}
</script>

<style scoped>
.admin-recent-places {
    position: sticky;
    inset-block-start: var(--admin-preview-bar-height, var(--v-layout-top, 0px));
    z-index: 20;
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    align-items: center;
    gap: 4px 14px;
    padding: 6px clamp(8px, 2vw, 24px);
    border-bottom: 1px solid var(--v4-line, var(--admin-page-border));
    background: var(--v4-card, var(--admin-page-surface));
    color: var(--v4-ink, var(--admin-page-text));
    font-size: 0.875rem;
}

.admin-recent-places__label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--v4-muted, var(--admin-page-muted));
    font-weight: 600;
}

.admin-recent-places__list {
    display: flex;
    max-width: 100%;
    flex-wrap: wrap;
    justify-content: center;
    gap: 4px 6px;
    list-style: none;
    padding: 0;
    margin: 0;
}

.admin-recent-places__list li {
    max-width: 100%;
}

.admin-recent-places__link {
    display: flex;
    align-items: center;
    justify-content: center;
    max-width: 100%;
    min-height: 34px;
    padding: 4px 10px;
    border: 1px solid var(--v4-line, var(--admin-page-border));
    border-radius: 8px;
    background: var(--v4-canvas, var(--admin-page-background));
    color: inherit;
    font-weight: 600;
    overflow-wrap: anywhere;
    text-align: center;
    text-decoration: none;
    text-underline-offset: 3px;
}

.admin-recent-places__link[href]:hover {
    background: var(--v4-hover, var(--admin-page-background));
    text-decoration: underline;
}

.admin-recent-places__link[aria-current="page"] {
    border-color: var(--v4-emphasis, rgb(var(--v-theme-primary)));
}

.admin-recent-places__link[aria-disabled="true"] {
    color: var(--v4-muted, var(--admin-page-muted));
}

.admin-recent-places__link:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -2px;
}

@media (pointer: coarse) {
    .admin-recent-places__link {
        min-height: 44px;
    }
}
</style>

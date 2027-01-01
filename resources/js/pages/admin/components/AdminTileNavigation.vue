<template>
    <div class="admin-tile-navigation">
        <div class="admin-tile-navigation__toolbar">
            <div class="admin-tile-navigation__preferences">
                <div class="admin-tile-navigation__schemes" role="group" aria-label="Farbschema" :aria-busy="colorSchemePending">
                    <button
                        v-for="scheme in adminTileColorSchemes"
                        :key="scheme.value"
                        class="admin-tile-navigation__scheme"
                        :data-swatch="scheme.value"
                        type="button"
                        :aria-label="scheme.label"
                        :title="scheme.label"
                        :aria-pressed="colorScheme === scheme.value"
                        :aria-disabled="colorSchemePending || undefined"
                        @click="!colorSchemePending && $emit('update:color-scheme', scheme.value)">
                        <v-icon class="admin-tile-navigation__choice-check" icon="mdi-check" size="14" aria-hidden="true" />
                    </button>
                </div>
                <v-btn
                    class="admin-tile-navigation__animation text-none"
                    size="small"
                    variant="outlined"
                    role="switch"
                    aria-label="Animationen"
                    :aria-checked="animationsEnabled"
                    :aria-disabled="animationsPending || undefined"
                    :prepend-icon="animationsEnabled ? 'mdi-motion-play-outline' : 'mdi-motion-pause-outline'"
                    @click="!animationsPending && emit('update:animations-enabled', !animationsEnabled)">
                    Animationen {{ animationsEnabled ? 'ein' : 'aus' }}
                </v-btn>
            </div>

            <nav
                v-if="sections[0].items.length"
                class="admin-tile-navigation__actions"
                aria-label="Kontofunktionen">
                <AdminMenuTile
                    v-for="item in sections[0].items"
                    :key="menuKey(item)"
                    :item="item"
                    :description="item.to === '/admin/profile' ? profileName : ''"
                    variant="compact"
                    :disabled="disabled"
                    @navigate-menu-route="$emit('navigate-menu-route', $event)"
                    @call-item-click="$emit('call-item-click', $event)">
                    <template v-if="item.to === '/admin/profile' && profileEmail" #additional-detail>
                        <bdi dir="ltr" class="admin-tile-navigation__profile-email">{{ profileEmail.slice(0, profileEmailBreak) }}<wbr />{{ profileEmail.slice(profileEmailBreak) }}</bdi>
                    </template>
                </AdminMenuTile>
            </nav>
        </div>

        <nav class="admin-tile-navigation__modules" aria-label="Module und Verwaltung">
            <section v-for="section in moduleSections" :key="section.title" class="admin-tile-panel" :class="section.color" :aria-label="section.title">
                <h2 class="admin-tile-panel__heading">{{ section.title }}</h2>
                <div class="admin-tile-navigation__grid">
                    <AdminMenuTile
                        v-for="item in section.items"
                        :key="menuKey(item)"
                        :item="item"
                        :icon="menuKey(item) === '/admin/helpers' ? 'mdi-widgets-outline' : undefined"
                        :disabled="disabled"
                        @navigate-menu-route="$emit('navigate-menu-route', $event)"
                        @call-item-click="$emit('call-item-click', $event)" />
                </div>
            </section>
        </nav>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { teachingPreviewTarget } from '@/composables/adminTeachingPreview'
import AdminMenuTile from '@/pages/admin/components/AdminMenuTile.vue'
import { adminTileColorSchemes } from '@/helpers/adminTileColorScheme'

const props = defineProps({
    menu: { type: Array, required: true },
    accountEmail: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
    colorScheme: { type: String, default: 'light' },
    colorSchemePending: { type: Boolean, default: false },
    animationsEnabled: { type: Boolean, default: true },
    animationsPending: { type: Boolean, default: false },
    showTeachingPreview: { type: Boolean, default: false },
})
const emit = defineEmits(['navigate-menu-route', 'call-item-click', 'update:color-scheme', 'update:animations-enabled'])

const profileEmail = computed(() => props.accountEmail.trim())
const profileEmailBreak = computed(() => profileEmail.value.lastIndexOf('@') + 1)
const profileName = computed(() => {
    const [localPart, domain] = profileEmail.value.split('@', 2)
    if (!localPart || !domain) return ''

    return localPart.split('+', 1)[0]
        .split(/[._\s]+/u)
        .filter(Boolean)
        .join(' ')
        .toLocaleLowerCase('de-AT')
        .replace(/(^|[\s-])\p{L}/gu, (wordStart) => wordStart.toLocaleUpperCase('de-AT'))
})

const layout = [
    { destinations: ['/admin/profile', 'logout'] },
    {
        title: 'Unterricht und Lernen',
        color: 'admin-tile-panel--blue',
        destinations: ['/admin/teaching', '/admin/teaching-tools', '/admin/nachhilfe', '/admin/aba', '/admin/spiele', teachingPreviewTarget],
    },
    {
        title: 'Schulbetrieb',
        color: 'admin-tile-panel--green',
        destinations: ['/admin/register_system', '/admin/students-timetables', '/admin/materials-v2', '/admin/restaurant'],
    },
    {
        title: 'Verwaltung und Hilfe',
        color: 'admin-tile-panel--orange',
        destinations: ['/admin', '/admin/settings', '/admin/verwaltung', '/admin/lizenzverwaltung', '/admin/funktionsfreigaben', '/admin/groups', '/admin/speicher', '/admin/helpers', '/documentation/index.html'],
    },
]

function menuKey(item) {
    if (item.to === teachingPreviewTarget) return teachingPreviewTarget
    return item.to?.split('?')[0] ?? item.href ?? item.click ?? item.title
}

const sections = computed(() => {
    const remaining = new Map(props.menu
        .filter((item) => item.visible_in_v4 !== false && menuKey(item) !== 'Hopp' && (item.to || item.href || item.click || item.children?.length))
        .map((item) => [
            menuKey(item),
            item.to === '/admin' ? { ...item, title: 'Übersicht', icon: 'mdi-view-dashboard-outline' } : item,
        ]))
    if (props.showTeachingPreview) {
        remaining.set(teachingPreviewTarget, {
            title: 'Lehr-Seite',
            icon: 'mdi-presentation',
            to: teachingPreviewTarget,
            is_active: true,
        })
    }
    const grouped = layout.map((section) => {
        const items = section.destinations.flatMap((destination) => {
            const item = remaining.get(destination)
            remaining.delete(destination)
            return item ? [item] : []
        })
        return { ...section, items }
    })
    grouped.at(-1).items.push(...remaining.values())
    return grouped
})

const moduleSections = computed(() => sections.value.slice(1).filter((section) => section.items.length > 0))
</script>

<style scoped>
.admin-tile-navigation {
    max-width: 1440px;
    margin-inline: auto;
    padding: 22px clamp(15px, 4vw, 56px) 32px;
    color: var(--v4-ink);
}

.admin-tile-navigation__toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 24px;
}

.admin-tile-navigation__preferences {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.admin-tile-navigation__animation {
    min-height: 40px;
    border-radius: 10px;
    border-color: var(--v4-line);
    color: var(--v4-ink);
    background: var(--v4-card);
    letter-spacing: 0;
}

.admin-tile-navigation__animation[aria-checked='true'] {
    color: var(--v4-teaching-ink);
    background: var(--v4-teaching-tint);
}

.admin-tile-navigation__schemes {
    display: flex;
    flex-wrap: wrap;
    padding: 1px 3px;
    border: 1px solid var(--v4-line);
    border-radius: 10px;
    background: var(--v4-card);
}

.admin-tile-navigation__scheme {
    position: relative;
    display: grid;
    width: 36px;
    height: 36px;
    place-items: center;
    border: 0;
    border-radius: 7px;
    background: transparent;
    color: var(--swatch-ink);
    cursor: pointer;
}

.admin-tile-navigation__scheme::before {
    position: absolute;
    inset: 6px;
    border: 1px solid var(--swatch-border);
    border-radius: 50%;
    background: var(--swatch-surface);
    content: '';
}

.admin-tile-navigation__scheme[data-swatch="light"] {
    --swatch-surface: #1b704b;
    --swatch-ink: #fff;
    --swatch-border: #134a33;
}

.admin-tile-navigation__scheme[data-swatch="navy"] {
    --swatch-surface: #243b5b;
    --swatch-ink: #eef5ff;
    --swatch-border: #617c9d;
}

.admin-tile-navigation__scheme[data-swatch="sand"] {
    --swatch-surface: #c98e47;
    --swatch-ink: #271609;
    --swatch-border: #9c632e;
}

.admin-tile-navigation__scheme[data-swatch="petrol"] {
    --swatch-surface: #087477;
    --swatch-ink: #ffffff;
    --swatch-border: #005b5e;
}

.admin-tile-navigation__scheme[data-swatch="plum"] {
    --swatch-surface: #844b76;
    --swatch-ink: #ffffff;
    --swatch-border: #643759;
}

.admin-tile-navigation__scheme:hover { background: var(--v4-hover); }
.admin-tile-navigation__scheme[aria-pressed="true"]::before { box-shadow: 0 0 0 2px var(--v4-card), 0 0 0 3px var(--v4-emphasis); }
.admin-tile-navigation__scheme[aria-disabled="true"] { cursor: progress; }
.admin-tile-navigation__scheme:focus-visible { outline: 2px solid var(--v4-emphasis); outline-offset: -2px; }
.admin-tile-navigation__scheme[aria-pressed="false"] .admin-tile-navigation__choice-check { visibility: hidden; }

.admin-tile-navigation__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: stretch;
    gap: 8px;
    min-width: 0;
}

.admin-tile-navigation__profile-email {
    color: var(--v4-muted);
    font-size: .8rem;
    line-height: 1.3;
    overflow-wrap: anywhere;
}

.admin-tile-navigation__modules {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
    align-items: start;
    gap: 16px;
    margin-top: 24px;
}

.admin-tile-navigation__modules .admin-tile-panel--blue { --home-section-accent: #245c93; }
.admin-tile-navigation__modules .admin-tile-panel--green { --home-section-accent: #216548; }
.admin-tile-navigation__modules .admin-tile-panel--orange { --home-section-accent: #914b26; }

.admin-tile-navigation__modules .admin-tile-panel__heading {
    color: #fff;
    background: color-mix(in srgb, var(--home-section-accent) 78%, var(--v4-home-accent, #1b704b));
}

.admin-tile-navigation__grid {
    display: grid;
    padding: 5px 8px;
}

@media (max-width: 520px) {
    .admin-tile-navigation { padding-top: 14px; }
    .admin-tile-navigation__modules { gap: 12px; margin-top: 16px; }
}
</style>

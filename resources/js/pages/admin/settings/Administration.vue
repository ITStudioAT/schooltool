<template>
    <v-container
        fluid
        class="settings-page settings-page-inner ma-0 w-100 pa-2"
        :class="{ 'settings-page--tiles': adminStore.config?.admin_tile_navigation_enabled }">
        <AdminTilePageHeader
            v-if="adminStore.config?.admin_tile_navigation_enabled"
            class="mb-3"
            title="Verwaltung"
            :subtitle="activeSection.label"
            compact />
        <AdminSectionHero
            v-else
            class="mb-3"
            eyebrow="Schulbetrieb"
            title="Verwaltung"
            :active-section="activeSection"
            show-current-user-chip />

        <nav class="administration-nav mb-2" aria-label="Verwaltung">
            <v-btn
                :to="{ name: 'admin.administration', query: { panel: 'webuntis' } }"
                variant="text"
                prepend-icon="mdi-calendar-clock"
                :aria-current="isOutlook ? undefined : 'page'"
                class="administration-nav__link text-none">
                WebUntis
            </v-btn>
            <v-btn
                v-if="showLocalOutlook"
                :to="{ name: 'admin.administration', query: { panel: 'outlook' } }"
                variant="text"
                prepend-icon="mdi-email-outline"
                :aria-current="isOutlook ? 'page' : undefined"
                class="administration-nav__link text-none">
                Outlook
            </v-btn>
        </nav>

        <OutlookPilot v-if="isOutlook" />
        <WebUntisClassAdministration v-else-if="isClassHead" class="mb-2" :key="`classes:${schoolContext}`" />
    </v-container>
</template>

<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import AdminSectionHero from '@/pages/admin/components/AdminSectionHero.vue'
import AdminTilePageHeader from '@/pages/admin/components/AdminTilePageHeader.vue'
import OutlookPilot from '@/pages/admin/settings/components/OutlookPilot.vue'
import WebUntisClassAdministration from '@/pages/admin/settings/components/WebUntisClassAdministration.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'

const adminStore = useAdminStore()
const route = useRoute()
const administrationTools = computed(() => adminStore.config?.capabilities?.administration_tools === true)
const isClassHead = computed(() => adminStore.config?.capabilities?.webuntis_class_head === true)
const schoolContext = computed(() => {
    const config = adminStore.config
    return `${config?.user?.id}:${config?.selected_school?.id}:${config?.selected_schoolyear?.id}`
})
const showLocalOutlook = computed(() => administrationTools.value && ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname))
const isOutlook = computed(() => showLocalOutlook.value && route.query.panel === 'outlook')
const activeSection = computed(() => isOutlook.value
    ? { label: 'Outlook', icon: 'mdi-email-outline' }
    : { label: 'WebUntis', icon: 'mdi-calendar-clock' })
</script>

<style scoped>
.v-main.admin-workspace .settings-page--tiles.settings-page-inner {
    max-width: 1440px;
    margin-inline: auto !important;
    padding: 26px clamp(15px, 4vw, 56px) 18px !important;
}

.administration-nav {
    border: 1px solid var(--v4-line, var(--admin-page-border));
    border-radius: 12px;
    padding: 10px;
    background: var(--v4-card, var(--admin-page-surface));
}

nav.administration-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.administration-nav .administration-nav__link {
    min-height: 44px;
    color: var(--v4-teaching-ink, #205576);
    font-size: 0.875rem;
    font-weight: 650;
    letter-spacing: 0;
}

.administration-nav__link[aria-current='page'] {
    background: var(--v4-teaching-tint, #eaf3fa);
}

.administration-nav__link:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}
</style>

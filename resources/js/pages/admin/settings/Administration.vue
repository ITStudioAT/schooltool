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
                v-for="section in sections"
                :key="section.id"
                :to="{ name: 'admin.administration', query: section.id === 'overview' ? {} : { panel: section.id } }"
                variant="text"
                :prepend-icon="section.icon"
                :aria-current="section.id === activeSection.id ? 'page' : undefined"
                class="administration-nav__link text-none">
                {{ section.label }}
            </v-btn>
        </nav>

        <WebUntisClassAdministration
            v-if="isClassHead"
            v-show="activeSection.id !== 'emails'"
            :key="`classes:${schoolContext}`"
            :section="activeSection.id"
            :email-count="showLocalOutlook ? emailCount : null"
            :can-show-emails="showLocalOutlook"
            :can-open-parent-import="canOpenParentImport"
            class="mb-2"
            @refreshed="outlookRefresh++" />
        <v-card v-else-if="showLocalOutlook && activeSection.id === 'overview'" variant="outlined" class="pa-4">
            <p class="mb-3"><strong>{{ emailCount ?? '–' }}</strong> E-Mails</p>
            <v-btn color="primary" prepend-icon="mdi-refresh" class="text-none" :disabled="outlookBusy"
                :loading="outlookBusy" @click="outlook?.fetchParentMail(true)">
                Neues herunterladen
            </v-btn>
            <p v-if="lastOutlookDownload" class="text-caption mt-2">Letzter Download gestartet {{ lastOutlookDownload }}</p>
            <p v-if="outlookActivity" class="mt-2" role="status">{{ outlookActivity }}</p>
        </v-card>
        <OutlookPilot
            v-if="showLocalOutlook"
            v-show="activeSection.id === 'emails'"
            :key="`outlook:${schoolContext}`"
            ref="outlook"
            :refresh-version="outlookRefresh"
            @archive-count="emailCount = $event"
            @download-at="outlookDownloadAt = $event"
            @activity="outlookActivity = $event"
            @busy="outlookBusy = $event" />
    </v-container>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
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
const canOpenParentImport = computed(() => adminStore.config?.capabilities?.teaching === true
    && (adminStore.config?.roles ?? []).some((role) => ['admin', 'super_admin', 'teaching_admin'].includes(role)))
const sections = computed(() => [
    { id: 'overview', label: 'Übersicht', icon: 'mdi-view-dashboard-outline' },
    ...(isClassHead.value ? [
        { id: 'contacts', label: 'Elternkontakte', icon: 'mdi-account-multiple-outline' },
        { id: 'absences', label: 'Fehlzeiten', icon: 'mdi-calendar-clock' },
        { id: 'messages', label: 'WebUntis-Nachrichten', icon: 'mdi-message-text-outline' },
    ] : []),
    ...(showLocalOutlook.value ? [{ id: 'emails', label: 'E-Mails', icon: 'mdi-email-outline' }] : []),
])
const activeSection = computed(() => {
    const aliases = { webuntis: 'contacts', outlook: 'emails' }
    const requested = typeof route.query.panel === 'string' ? route.query.panel : ''
    return sections.value.find((section) => section.id === (aliases[requested] ?? requested)) ?? sections.value[0]
})
const outlook = ref(null)
const emailCount = ref(null)
const outlookDownloadAt = ref(null)
const downloadFormat = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Vienna' })
const lastOutlookDownload = computed(() => outlookDownloadAt.value ? downloadFormat.format(new Date(outlookDownloadAt.value)) : '')
const outlookRefresh = ref(0)
const outlookActivity = ref('')
const outlookBusy = ref(true)

watch(schoolContext, () => {
    emailCount.value = null
    outlookDownloadAt.value = null
    outlookActivity.value = ''
    outlookBusy.value = true
})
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

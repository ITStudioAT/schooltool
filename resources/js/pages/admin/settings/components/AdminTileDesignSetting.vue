<template>
    <v-card
        flat
        :border="!compact"
        rounded="lg"
        class="admin-design-setting"
        :class="{ 'admin-design-setting--compact': compact }"
        :aria-busy="loading || saving">
        <v-icon v-if="!compact" class="admin-design-setting__icon" icon="mdi-view-grid-outline" aria-hidden="true" />
        <div>
            <span v-if="compact" id="admin-design-setting-title">Kachelansicht</span>
            <template v-else>
                <h2 id="admin-design-setting-title">Neues Admin-Design verwenden</h2>
                <p id="admin-design-setting-detail">Mit der Kachel-Navigation im Admin-Bereich arbeiten.</p>
            </template>
        </div>
        <button
            v-if="enabled !== null"
            class="admin-design-setting__switch"
            type="button"
            role="switch"
            :aria-checked="enabled"
            :disabled="loading || saving || (!compact && !schoolToolStore.data?.id)"
            aria-labelledby="admin-design-setting-title"
            :aria-describedby="compact ? undefined : 'admin-design-setting-detail'"
            @click="toggleDesign">
            {{ enabled ? 'Ein' : 'Aus' }}
            <span class="switch-track" aria-hidden="true"><span></span></span>
        </button>
        <span v-else-if="loading" role="status">Wird geladen …</span>
        <v-btn v-else variant="text" @click="loadSetting">Erneut laden</v-btn>
    </v-card>
    <p v-if="!compact" class="admin-design-setting__visibility">Nur für Superadmins sichtbar</p>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolToolStore } from '@/stores/admin/SchoolToolStore'

const props = defineProps({ compact: Boolean })
const adminStore = useAdminStore()
const schoolToolStore = useSchoolToolStore()
const loading = ref(!props.compact)
const loaded = ref(false)
const saving = ref(false)
const enabled = computed(() => {
    if (props.compact) return adminStore.config?.admin_tile_navigation_enabled ?? null
    return loaded.value ? (schoolToolStore.data?.version_four_features?.admin_design ?? null) : null
})

async function loadSetting() {
    loading.value = true
    try {
        loaded.value = await schoolToolStore.loadConfig()
    } finally {
        loading.value = false
    }
}

async function toggleDesign() {
    if (loading.value || saving.value || enabled.value === null) return

    const nextEnabled = !enabled.value
    saving.value = true
    try {
        if (props.compact && !(await schoolToolStore.loadConfig())) return
        const id = schoolToolStore.data?.id
        if (!id) return

        const saved = await schoolToolStore.saveModuleStatuses({
            id,
            version_four_features: { admin_design: nextEnabled },
        })
        const savedSetting = schoolToolStore.data?.version_four_features?.admin_design
        if (saved && adminStore.config && typeof savedSetting === 'boolean') {
            adminStore.config.admin_tile_navigation_enabled = savedSetting
        }
    } finally {
        saving.value = false
    }
}

onMounted(() => {
    if (!props.compact) loadSetting()
})
</script>

<style scoped>
.admin-design-setting {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    gap: 16px;
    align-items: center;
    min-height: 106px;
    padding: 18px 22px;
    color: var(--v4-ink, #162822);
    background: var(--v4-card, rgb(var(--v-theme-surface)));
}

.admin-design-setting__icon {
    width: 46px;
    height: 46px;
    border-radius: 9px;
    color: var(--v4-school-ink, #1d5c44);
    background: var(--v4-school-tint, #e6f3eb);
}

.admin-design-setting h2 { font-size: 1.15rem; line-height: 1.3; }
.admin-design-setting p { margin-top: 5px; color: var(--v4-muted, #4a6057); font-size: .94rem; }
.admin-design-setting__visibility { margin-top: 10px; color: #4a6057; font-size: .875rem; }

.admin-design-setting__switch {
    display: inline-flex;
    min-height: 44px;
    align-items: center;
    gap: 10px;
    border-radius: 6px;
    font-weight: 650;
}

.admin-design-setting__switch:focus-visible { outline: 2px solid var(--v4-emphasis, #1d5c44); outline-offset: 3px; }
.admin-design-setting__switch:disabled { opacity: .7; cursor: default; }
.switch-track {
    display: flex;
    align-items: center;
    width: 47px;
    height: 28px;
    padding: 4px;
    border-radius: 30px;
    background: #65796e;
}

.switch-track > span { width: 20px; height: 20px; border-radius: 50%; background: white; }
[aria-checked="true"] .switch-track { justify-content: flex-end; background: #1d5c44; }

@media (max-width: 520px) {
    .admin-design-setting { grid-template-columns: minmax(0, 1fr) auto; gap: 10px; padding: 12px; }
    .admin-design-setting__icon { display: none; }
}

.admin-design-setting--compact {
    display: flex;
    justify-self: end;
    align-items: center;
    gap: 12px;
    min-height: 0;
    padding: 0 5px;
    background: transparent;
    color: var(--v4-hero-muted, #e0efe5);
    font-size: .875rem;
}

.admin-design-setting--compact .admin-design-setting__switch:focus-visible {
    outline-color: white;
    outline-offset: -2px;
}

.admin-design-setting--compact .switch-track { border: 1px solid var(--v4-hero-muted, #92bb9f); }
</style>

<template>
    <section class="teaching-backup-panel">
        <header class="teaching-backup-panel__header">
            <div>
                <h2 class="text-subtitle-1 font-weight-bold">{{ title }}</h2>
                <p class="text-body-2 text-medium-emphasis">{{ description }}</p>
            </div>
            <div class="teaching-backup-panel__actions">
                <slot name="actions" />
            </div>
        </header>
        <details v-if="$slots.scope" class="text-body-2">
            <summary>Inhalt und Speichergrenzen</summary>
            <slot name="scope" />
        </details>
        <slot />
    </section>
</template>

<script setup>
defineProps({
    title: { type: String, required: true },
    description: { type: String, required: true },
})
</script>

<style scoped>
.teaching-backup-panel {
    display: grid;
    gap: 16px;
    width: 100%;
    max-width: 1100px;
    padding: 18px;
    border: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
}

.teaching-backup-panel__header,
.teaching-backup-panel :deep(.teaching-backup-list-item) {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    gap: 12px;
}

.teaching-backup-panel__actions,
.teaching-backup-panel :deep(.teaching-backup-list-actions) {
    display: flex;
    align-items: center;
    gap: 8px;
}

.teaching-backup-panel :deep(.teaching-backup-list) {
    display: grid;
    gap: 8px;
}

.teaching-backup-panel :deep(.teaching-backup-list-item) {
    padding: 12px;
    border: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 8px;
    overflow-wrap: anywhere;
}

.teaching-backup-panel :deep(summary) {
    cursor: pointer;
    color: rgb(var(--v-theme-primary));
}

@media (max-width: 900px) {
    .teaching-backup-panel {
        padding: 12px;
    }

    .teaching-backup-panel__header,
    .teaching-backup-panel :deep(.teaching-backup-list-item) {
        grid-template-columns: minmax(0, 1fr);
    }

    .teaching-backup-panel__actions,
    .teaching-backup-panel :deep(.teaching-backup-list-actions) {
        align-items: stretch;
        flex-wrap: wrap;
        width: 100%;
    }

    .teaching-backup-panel__actions :deep(.v-btn) {
        justify-content: start;
    }
}
</style>

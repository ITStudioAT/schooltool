<template>
    <nav class="settings-subnav settings-section-subnav" :class="{ 'settings-section-subnav--v4': v4 }">
        <v-btn-toggle
            v-model="selection"
            mandatory
            divided
            color="primary"
            class="settings-section-subnav__switcher">
            <v-btn
                v-for="item in items"
                :key="item.key"
                :value="item.key"
                :to="item.to"
                :prepend-icon="item.icon"
                :aria-pressed="item.to ? undefined : selection === item.key"
                :aria-current="item.to && selection === item.key ? 'page' : undefined"
                class="settings-section-subnav__button">
                <slot :name="`icon-${item.key}`" />
                <span class="settings-section-subnav__copy">
                    <span>{{ item.label }}</span>
                    <span v-if="item.meta" class="settings-section-subnav__meta">{{ item.meta }}</span>
                </span>
            </v-btn>
        </v-btn-toggle>
    </nav>
</template>

<script setup>
defineProps({
    items: { type: Array, required: true },
    v4: Boolean,
})

const selection = defineModel({ type: String, required: true })
</script>

<style scoped>
.settings-section-subnav {
    width: 100%;
    display: flex;
    flex-direction: column;
    justify-content: flex-start;
    gap: 8px;
    border-radius: 16px;
    border: 1px solid rgba(148, 163, 184, 0.16);
    background: rgba(30, 41, 59, 0.8);
    padding: 10px;
}

.settings-section-subnav__switcher {
    width: 100%;
    flex-wrap: wrap;
    row-gap: 6px;
    height: auto !important;
}

.settings-section-subnav__button {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 650;
    height: auto !important;
    min-height: 56px !important;
}

.settings-section-subnav__copy {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    line-height: 1.15;
    gap: 4px;
}

.settings-section-subnav__meta {
    color: rgba(255, 255, 255, 0.98);
    font-size: 0.76rem;
    font-weight: 700;
    background: rgba(15, 23, 42, 0.35);
    border: 1px solid rgba(255, 255, 255, 0.18);
    border-radius: 999px;
    padding: 2px 8px;
}

.settings-section-subnav--v4 {
    overflow: hidden;
    padding: 0;
    border-color: var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
    box-shadow: none;
}

.settings-section-subnav--v4 .settings-section-subnav__switcher {
    gap: 0;
    border-radius: inherit;
}

.settings-section-subnav--v4 .settings-section-subnav__button {
    flex: 1 1 auto;
    min-height: 44px !important;
    border: 1px solid var(--v4-line) !important;
    border-radius: 0 !important;
    background: var(--v4-card) !important;
    color: var(--v4-ink) !important;
}

.settings-section-subnav--v4 .settings-section-subnav__button:is(:hover, [aria-pressed='true']) {
    background: var(--v4-teaching-tint) !important;
    color: var(--v4-teaching-ink) !important;
}

.settings-section-subnav--v4 .settings-section-subnav__button[aria-pressed='true'] {
    box-shadow: inset 0 -2px var(--v4-teaching-ink);
}

.settings-section-subnav--v4 .settings-section-subnav__button:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}

@media (max-width: 700px) {
    .settings-section-subnav--v4 .settings-section-subnav__switcher {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .settings-section-subnav--v4 .settings-section-subnav__button {
        min-width: 0;
        padding-inline: 8px;
    }
}
</style>

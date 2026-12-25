<template>
    <v-card :to="to" border rounded="lg" class="teaching-tool-card"
        :class="{ 'teaching-tool-card--selection': isSelection }"
        :variant="isSelection ? 'flat' : undefined" :ripple="isSelection ? false : undefined"
        :aria-labelledby="isSelection ? selectionTitleId : undefined"
        :aria-describedby="isSelection && selectionHint ? selectionHintId : undefined">
        <template v-if="isSelection">
            <div class="teaching-tool-card__banner" aria-hidden="true">
                <span class="teaching-tool-card__badge">
                    <v-icon :icon="selectionIcon" size="24" aria-hidden="true" />
                </span>
                <svg class="teaching-tool-card__schematic" viewBox="0 0 144 50" width="144" height="50"
                    aria-hidden="true" focusable="false">
                    <path class="teaching-tool-card__schematic-grid" d="M6 25H138M48 5V45M96 5V45" />
                    <path class="teaching-tool-card__schematic-line" d="M22 36H46V14H98V36H122" />
                    <circle class="teaching-tool-card__schematic-node" cx="22" cy="36" r="4.5" />
                    <circle class="teaching-tool-card__schematic-node teaching-tool-card__schematic-node--hub"
                        cx="72" cy="14" r="5" />
                    <circle class="teaching-tool-card__schematic-node" cx="122" cy="36" r="4.5" />
                </svg>
            </div>
            <div class="teaching-tool-card__body">
                <div class="teaching-tool-card__copy">
                    <component :is="headingTag" :id="selectionTitleId" class="teaching-tool-card__title">{{ title }}</component>
                    <p v-if="selectionHint" :id="selectionHintId" class="teaching-tool-card__hint">{{ selectionHint }}</p>
                </div>
                <span class="teaching-tool-card__arrow" aria-hidden="true">
                    <v-icon icon="mdi-arrow-right" size="20" aria-hidden="true" />
                </span>
            </div>
        </template>
        <template v-else>
            <v-card-text>
                <slot name="status" />
                <div class="d-flex align-baseline justify-space-between ga-2">
                    <component :is="headingTag" :class="{ 'mt-4': $slots.status }">{{ title }}</component>
                    <v-icon v-if="to" icon="mdi-arrow-right" color="primary" size="20" aria-hidden="true" />
                </div>
                <slot />
            </v-card-text>
            <v-card-actions v-if="$slots.actions" class="pa-4 pt-0">
                <slot name="actions" />
            </v-card-actions>
        </template>
    </v-card>
</template>

<script setup>
import { computed, useId } from 'vue'

const props = defineProps({
    title: { type: String, required: true },
    headingTag: { type: String, default: 'h3' },
    to: { type: String, default: undefined },
    selectionIcon: { type: String, default: '' },
    selectionHint: { type: String, default: '' },
})

const isSelection = computed(() => Boolean(props.selectionIcon || props.selectionHint))
const selectionBaseId = `teaching-tool-card-${useId()}`
const selectionTitleId = `${selectionBaseId}-title`
const selectionHintId = `${selectionBaseId}-hint`
</script>

<style scoped>
.teaching-tool-card {
    display: flex;
    flex-direction: column;
    min-width: 0;
    height: 100%;
}

.teaching-tool-card :deep(.v-card-text) {
    flex: 1;
}

.teaching-tool-card :is(h2, h3) {
    font-size: 1.08rem;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.teaching-tool-card--selection {
    overflow: hidden;
    box-shadow: none;
}

.teaching-tool-card__banner {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    height: 70px;
    padding-inline: 18px;
    background: var(--v4-hero, #543149);
    pointer-events: none;
}

.teaching-tool-card__badge {
    display: grid;
    place-items: center;
    flex: none;
    width: 44px;
    height: 44px;
    border: 1px solid var(--v4-hero-control-border, #b789a8);
    border-radius: 11px;
    background: var(--v4-hero-control, #714560);
    color: var(--v4-hero-muted, #f4e3f2);
}

.teaching-tool-card__schematic {
    display: block;
    flex: none;
    width: 132px;
    height: 46px;
}

.teaching-tool-card__schematic-grid {
    fill: none;
    stroke: var(--v4-hero-grid, #e8b5dc42);
    stroke-width: 1;
}

.teaching-tool-card__schematic-line {
    fill: none;
    stroke: var(--v4-hero-muted, #f4e3f2);
    stroke-linecap: round;
    stroke-linejoin: round;
    stroke-opacity: .6;
    stroke-width: 1.75;
}

.teaching-tool-card__schematic-node {
    fill: var(--v4-hero, #543149);
    stroke: var(--v4-hero-muted, #f4e3f2);
    stroke-width: 2;
}

.teaching-tool-card__schematic-node--hub {
    fill: var(--v4-hero-muted, #f4e3f2);
}

.teaching-tool-card__body {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-width: 0;
    padding: 14px 18px 15px;
    background: var(--v4-card, rgb(var(--v-theme-surface, 255, 255, 255)));
    color: var(--v4-ink, rgb(var(--v-theme-on-surface, 33, 33, 33)));
}

.teaching-tool-card__copy {
    flex: 1;
    min-width: 0;
}

.teaching-tool-card--selection .teaching-tool-card__title {
    margin: 0;
    color: inherit;
    font-size: 1.22rem;
    font-weight: 750;
    line-height: 1.25;
    letter-spacing: -.01em;
    overflow-wrap: anywhere;
}

.teaching-tool-card__hint {
    margin: 4px 0 0;
    color: var(--v4-muted, #5b4a58);
    font-size: .875rem;
    font-weight: 500;
    line-height: 1.4;
    overflow-wrap: break-word;
}

.teaching-tool-card__arrow {
    display: grid;
    place-items: center;
    flex: none;
    width: 34px;
    height: 34px;
    border-radius: 50%;
    background: var(--v4-teaching-tint, rgba(var(--v-theme-primary, 57, 73, 171), .1));
    color: var(--v4-teaching-ink, rgb(var(--v-theme-primary, 57, 73, 171)));
}

.teaching-tool-card.teaching-tool-card--selection:hover {
    border-color: var(--v4-teaching-ink, rgb(var(--v-theme-primary, 57, 73, 171)));
}

.teaching-tool-card--selection:hover .teaching-tool-card__title {
    text-decoration: underline;
    text-underline-offset: .18em;
}

.teaching-tool-card--selection:hover :deep(.v-card__overlay),
.teaching-tool-card--selection:focus-visible :deep(.v-card__overlay) {
    opacity: 0;
}

.teaching-tool-card.teaching-tool-card--selection:focus-visible {
    outline: 3px solid var(--v4-emphasis, rgb(var(--v-theme-primary, 57, 73, 171)));
    outline-offset: 2px;
}
</style>

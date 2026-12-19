<template>
    <component :is="selectable ? 'button' : 'span'" :type="selectable ? 'button' : undefined"
        class="matura-desk-seat" :class="{ 'matura-desk-seat--usable': usable, 'matura-desk-seat--occupied': occupied }"
        :aria-description="selectable ? `Sitznummer ${number}` : undefined"
        :aria-pressed="selectable ? usable : undefined">
        <slot>
            <span>{{ number }}</span>
            <span v-if="occupied" aria-hidden="true">✓</span>
            <v-icon v-else-if="usable" icon="mdi-account" size="13" aria-hidden="true" />
            <span v-if="!selectable && usable" class="d-sr-only"> belegbar</span>
        </slot>
    </component>
</template>

<script setup>
defineProps({ number: String, usable: Boolean, selectable: Boolean, occupied: Boolean })
</script>

<style scoped>
.matura-desk-seat {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    border-radius: 3px;
    background: color-mix(in srgb, var(--v4-teaching-ink) 19%, transparent);
    color: var(--v4-ink);
    font-size: 11px;
    font-variant-numeric: tabular-nums;
    line-height: 1;
    white-space: nowrap;
}
.matura-desk-seat--usable { background: var(--v4-teaching-ink); color: var(--v4-card); }
.matura-desk-seat--occupied { background: var(--v4-school-ink); color: var(--v4-card); }
</style>

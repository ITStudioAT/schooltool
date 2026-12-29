<template>
    <button type="button" class="course-date-cell-action" aria-haspopup="dialog" :aria-label="label" :title="label">
        <span v-if="empty" class="course-date-cell-action__hint" aria-hidden="true">Öffnen</span>
        <v-icon v-else-if="!hideMore" class="course-date-cell-action__more" size="16" aria-hidden="true">mdi-dots-horizontal</v-icon>
    </button>
</template>

<script setup>
defineProps({ label: { type: String, required: true }, empty: Boolean, hideMore: Boolean })
</script>

<style scoped>
.course-date-cell-action {
    position: absolute;
    inset: 0;
    z-index: 1;
    display: grid;
    place-items: center;
    background: transparent;
    border: 0;
    padding: 0;
    color: #205576;
    font: inherit;
    cursor: pointer;
}

:where(td:hover) > .course-date-cell-action {
    background: rgba(32, 85, 118, 0.06);
    box-shadow: inset 0 0 0 1px rgba(32, 85, 118, 0.3);
}

.course-date-cell-action:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}

.course-date-cell-action__hint {
    visibility: hidden;
    font-size: 0.72rem;
    font-weight: 600;
}

.course-date-cell-action:is(:hover, :focus-visible) .course-date-cell-action__hint {
    visibility: visible;
}

.course-date-cell-action__more {
    align-self: start;
    justify-self: end;
    margin: 6px 6px 0 0;
}
</style>

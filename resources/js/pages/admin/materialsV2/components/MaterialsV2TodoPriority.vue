<template>
    <div class="todo-priority-options" role="group" :aria-label="label">
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            class="todo-priority-option"
            :aria-pressed="modelValue === option.value"
            :aria-disabled="disabled || undefined"
            @click="choose(option.value)">
            {{ option.title }}
        </button>
    </div>
</template>

<script setup>
const props = defineProps({
    modelValue: { type: String, required: true },
    options: { type: Array, required: true },
    label: { type: String, required: true },
    disabled: Boolean,
})
const emit = defineEmits(['update:modelValue'])

function choose(value) {
    if (!props.disabled && value !== props.modelValue) {
        emit('update:modelValue', value)
    }
}
</script>

<style scoped>
.todo-priority-options {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
    width: fit-content;
    max-width: 100%;
}

.todo-priority-option {
    min-height: 34px;
    padding: 0.2rem 0.55rem;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.26);
    border-radius: 0.35rem;
    background: rgb(var(--v-theme-surface));
    color: rgb(var(--v-theme-on-surface));
    font-size: 0.8rem;
    line-height: 1.15;
    cursor: pointer;
}

.todo-priority-option[aria-pressed='true'] {
    border-color: rgb(var(--v-theme-primary));
    background: color-mix(in srgb, rgb(var(--v-theme-primary)) 9%, rgb(var(--v-theme-surface)));
    font-weight: 700;
}

.todo-priority-option:hover:not([aria-disabled='true']) {
    border-color: rgb(var(--v-theme-primary));
}

.todo-priority-option:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.todo-priority-option[aria-disabled='true'] {
    opacity: 0.6;
    cursor: default;
}
</style>

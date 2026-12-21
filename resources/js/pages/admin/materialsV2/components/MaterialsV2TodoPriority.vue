<template>
    <div class="todo-priority-options" role="group" :aria-label="label">
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            class="todo-priority-option"
            :data-priority="option.value"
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
    gap: 0.2rem;
    width: fit-content;
    max-width: 100%;
}

.todo-priority-option {
    --priority-ink: #225583;
    --priority-tint: #e0eefc;
    min-height: 34px;
    padding: 0.25rem 0.65rem;
    border: 1px solid #d5dfe6;
    border-radius: 999px;
    background: #fff;
    color: #344a59;
    font: inherit;
    font-size: 0.8rem;
    line-height: 1.15;
    cursor: pointer;
}

.todo-priority-option[data-priority='high'] {
    --priority-ink: #824400;
    --priority-tint: #ffe4b9;
}

.todo-priority-option[data-priority='very_high'] {
    --priority-ink: #8c2630;
    --priority-tint: #fbd8de;
}

.todo-priority-option[aria-pressed='true'] {
    border-color: var(--priority-ink);
    background: var(--priority-tint);
    color: var(--priority-ink);
    font-weight: 700;
}

.todo-priority-option:hover:not([aria-disabled='true']) {
    border-color: var(--priority-ink);
}

.todo-priority-option:focus-visible {
    outline: 2px solid var(--priority-ink);
    outline-offset: 2px;
}

.todo-priority-option[aria-disabled='true'] {
    opacity: 0.6;
    cursor: default;
}
</style>

<template>
    <div class="layout-picker" role="group" aria-label="Admin-Login-Layout – lokale Vorschau">
        <span class="layout-picker-label" aria-hidden="true">{{ modelValue ? 'Layout · Lokal' : 'Admin-Login · Lokale Vorschau' }}</span>
        <div class="layout-picker-options">
            <template v-for="layout in layouts" :key="layout.id">
                <button
                    v-if="modelValue"
                    type="button"
                    class="layout-picker-option"
                    :aria-pressed="modelValue === layout.id"
                    @click="$emit('update:modelValue', layout.id)">
                    {{ layout.label }}
                </button>
                <a v-else class="layout-picker-option" :href="loginUrl(layout.id)">{{ layout.label }}</a>
            </template>
        </div>
    </div>
</template>

<script>
import { login } from '@/routes'

const layouts = [
    { id: 'original', label: 'Original' },
    { id: 'focus', label: 'Fokus' },
    { id: '2027', label: '2027' },
    { id: '2028', label: '2028' },
]

export function resolveAdminLoginLayout(value) {
    return layouts.find(({ id }) => id === value)?.id ?? 'original'
}

export function hasLocalAdminLoginPreview() {
    return document.querySelector('meta[name="schooltool-local-admin-login-v4"]')?.content === 'enabled'
}

export default {
    props: {
        modelValue: { type: String, default: null },
    },
    emits: ['update:modelValue'],
    setup() {
        return {
            layouts,
            loginUrl: (layout) => login.url({ query: { layout } }),
        }
    },
}
</script>

<style scoped>
.layout-picker,
.layout-picker-options {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
}

.layout-picker {
    gap: 4px 12px;
}

.layout-picker-label {
    font-size: 0.75rem;
    font-weight: 650;
}

.layout-picker-options {
    gap: 4px;
}

.layout-picker-option {
    display: inline-flex;
    align-items: center;
    min-height: 36px;
    padding: 4px 10px;
    border: 1px solid color-mix(in srgb, currentColor 28%, transparent);
    border-radius: 6px;
    background: transparent;
    color: inherit;
    font-size: 0.8rem;
    font-weight: 650;
    text-decoration: none;
}

.layout-picker-option:hover {
    background: color-mix(in srgb, currentColor 8%, transparent);
}

.layout-picker-option[aria-pressed='true'] {
    background: color-mix(in srgb, currentColor 17%, transparent);
    border-color: currentColor;
}

.layout-picker-option:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
</style>

<template>
    <v-menu v-if="item.children?.length" location="bottom start" :offset="6">
        <template #activator="{ props: activatorProps }">
            <button type="button" class="admin-menu-tile" :class="variantClass" v-bind="activatorProps" :disabled="isDisabled">
                <v-icon class="admin-menu-tile__icon" :icon="item.icon" aria-hidden="true" />
                <strong>{{ item.title }}</strong>
                <v-icon class="admin-menu-tile__trailing" icon="mdi-chevron-down" aria-hidden="true" />
            </button>
        </template>
        <v-list density="comfortable" min-width="200">
            <v-list-item
                v-for="child in item.children"
                :key="child.target_user_id ?? child.to ?? child.title"
                :title="child.title"
                :subtitle="child.subtitle"
                :prepend-icon="child.icon"
                :disabled="disabled || !child.is_active"
                @click="activate(child)" />
        </v-list>
    </v-menu>
    <component
        :is="item.href && !isDisabled ? 'a' : 'button'"
        v-else
        class="admin-menu-tile"
        :class="variantClass"
        :type="item.href && !isDisabled ? undefined : 'button'"
        :href="!isDisabled ? item.href : undefined"
        :target="item.href && !isDisabled ? '_blank' : undefined"
        :rel="item.href && !isDisabled ? 'noopener noreferrer' : undefined"
        :disabled="!item.href || isDisabled ? isDisabled : undefined"
        @click="activate(item)">
        <v-icon class="admin-menu-tile__icon" :icon="icon || item.icon" aria-hidden="true" />
        <span class="admin-menu-tile__copy">
            <strong>{{ item.title }}</strong>
            <span v-if="item.status_title || accountDetail" class="admin-menu-tile__detail">
                {{ item.status_title || accountDetail }}
            </span>
            <slot name="additional-detail" />
        </span>
        <v-icon
            class="admin-menu-tile__trailing"
            :icon="item.status_icon || (item.href ? 'mdi-open-in-new' : 'mdi-chevron-right')"
            aria-hidden="true" />
    </component>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
    item: { type: Object, required: true },
    variant: { type: String, default: 'module' },
    icon: { type: String, default: '' },
    description: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['navigate-menu-route', 'call-item-click'])
const isDisabled = computed(() => props.disabled || !props.item.is_active)
const variantClass = computed(() => `admin-menu-tile--${props.variant}`)
const accountDetail = computed(() => props.variant === 'compact' ? props.item.subtitle || props.description : '')

function activate(item) {
    if (props.disabled || !item.is_active) return

    if (item.to) {
        emit('navigate-menu-route', item.to)
    } else if (item.click) {
        emit('call-item-click', item)
    }
}
</script>

<style scoped>
.admin-menu-tile {
    position: relative;
    display: flex;
    min-width: 0;
    flex-direction: column;
    align-items: flex-start;
    gap: 5px;
    padding: 13px 15px 12px;
    border: 1px solid var(--v4-line, #d7e1da);
    border-radius: 9px;
    color: var(--v4-ink, #162822);
    background: var(--v4-card, #ffffff);
    box-shadow: 0 1px 2px #20362807;
    text-align: left;
    text-decoration: none;
    cursor: pointer;
}

.admin-menu-tile:hover:not(:disabled) { border-color: var(--v4-emphasis, #7f9e89); background: var(--v4-hover, #f9fcfa); }
.admin-menu-tile:focus-visible { outline: 2px solid var(--v4-emphasis, #1d5c44); outline-offset: 3px; }
.admin-menu-tile:disabled { background: var(--v4-disabled, #edf2ee); color: var(--v4-muted, #40574c); cursor: default; }
.admin-menu-tile__copy { display: flex; min-width: 0; flex-direction: column; gap: 5px; }
.admin-menu-tile--compact .admin-menu-tile__copy { gap: 2px; }
.admin-menu-tile strong { font-size: 1.05rem; line-height: 1.25; overflow-wrap: anywhere; }
.admin-menu-tile__detail { color: var(--v4-muted, #4a6057); font-size: .85rem; line-height: 1.3; overflow-wrap: anywhere; }

.admin-menu-tile__icon {
    display: inline-flex;
    width: 34px;
    height: 34px;
    margin-bottom: 4px;
    border-radius: 7px;
    color: var(--tile-ink, var(--v4-school-ink, #1d5c44));
    background: var(--tile-tint, var(--v4-school-tint, #e6f3eb));
    font-size: 20px;
}

.admin-menu-tile__trailing {
    position: absolute;
    top: 16px;
    right: 14px;
    color: var(--v4-arrow, #547064);
    font-size: 17px;
}

.admin-menu-tile--module {
    display: grid;
    grid-template-columns: 36px minmax(0, 1fr) 16px;
    align-items: center;
    gap: 12px;
    min-height: 58px;
    padding: 8px;
    border-color: transparent;
    border-radius: 8px;
    box-shadow: none;
}

.admin-menu-tile--module + .admin-menu-tile--module::before {
    position: absolute;
    inset: -1px 8px auto;
    height: 1px;
    background: var(--v4-line);
    content: '';
}

.admin-menu-tile--module:disabled { background: transparent; }
.admin-menu-tile--module strong { font-size: 1rem; font-weight: 500; }
.admin-menu-tile--module .admin-menu-tile__copy { gap: 2px; }
.admin-menu-tile--module .admin-menu-tile__icon { width: 36px; height: 36px; margin: 0; border-radius: 9px; }
.admin-menu-tile--module .admin-menu-tile__trailing { position: static; font-size: 16px; }

.admin-menu-tile--compact,
.admin-menu-tile--header {
    min-height: 51px;
    flex-direction: row;
    align-items: center;
    gap: 10px;
    padding: 7px 13px;
}

.admin-menu-tile--compact strong, .admin-menu-tile--header strong { font-size: .95rem; }
.admin-menu-tile--compact .admin-menu-tile__icon, .admin-menu-tile--header .admin-menu-tile__icon {
    width: 20px;
    height: 20px;
    margin: 0;
    background: transparent;
}

.admin-menu-tile--compact .admin-menu-tile__trailing, .admin-menu-tile--header .admin-menu-tile__trailing {
    position: static;
    margin-left: auto;
}

.admin-menu-tile--header { min-height: 38px; width: auto; gap: 6px; background: #f5f8f6; }

@media (max-width: 520px) {
    .admin-menu-tile--header { padding-inline: 10px; }
    .admin-menu-tile--compact { min-height: 44px; gap: 5px; padding-inline: 8px; }
    .admin-menu-tile--compact .admin-menu-tile__trailing { flex: 0 0 14px; font-size: 14px; }
}
</style>

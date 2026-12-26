<template>
    <dialog ref="dialog" class="nh-dialog" aria-labelledby="nh-dialog-title"
        @cancel.prevent="!busy && $emit('close')">
        <header class="nh-dialog-header">
            <h2 id="nh-dialog-title">{{ title }}</h2>
            <button type="button" class="nh-btn nh-plain nh-icon" aria-label="Schließen" :disabled="busy" @click="$emit('close')">
                <v-icon icon="mdi-close" aria-hidden="true" />
            </button>
        </header>
        <div class="nh-dialog-body">
            <slot />
        </div>
        <p v-if="error" class="nh-notice nh-error" role="alert">{{ error }}</p>
    </dialog>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'

defineProps({
    title: { type: String, required: true },
    busy: Boolean,
    error: { type: String, default: '' },
})
defineEmits(['close'])
const dialog = ref(null)

onMounted(() => dialog.value.showModal())
onBeforeUnmount(() => dialog.value.close())
</script>

<style scoped>
.nh-dialog {
    position: fixed;
    inset: 0;
    width: min(580px, calc(100% - 24px));
    max-height: calc(100dvh - 28px);
    max-width: none;
    margin: auto;
    padding: 0;
    border: 0;
    border-radius: 24px;
    background: #fff;
    color: var(--nh-ink);
    box-shadow: 0 18px 70px #10082e4d;
    overflow: auto;
    overscroll-behavior: contain;
}

.nh-dialog::backdrop { background: #19103299; backdrop-filter: blur(4px); }
.nh-dialog-header {
    position: sticky;
    top: 0;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    padding: 14px var(--nh-pad);
    border-bottom: 1px solid var(--nh-line);
    background: #fff;
}

.nh-dialog-header h2 { font-size: 1.25rem; }
.nh-dialog-body { padding: var(--nh-pad); }
.nh-dialog > .nh-error {
    position: sticky;
    bottom: 0;
    margin: 0;
    border-radius: 0;
    padding: 14px var(--nh-pad);
}
</style>

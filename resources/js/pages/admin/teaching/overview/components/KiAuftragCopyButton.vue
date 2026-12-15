<template>
    <div class="d-flex flex-column align-start ga-1">
        <v-btn type="button" size="small" height="44" variant="tonal" prepend-icon="mdi-content-copy"
            :disabled="!prompt || disabled" :loading="copying" @click="copyPrompt">
            {{ label }}
        </v-btn>
        <span v-if="!prompt && emptyMessage" class="text-caption">{{ emptyMessage }}</span>
        <span v-else-if="message" role="status" class="text-caption">{{ message }}</span>
        <textarea v-if="manualCopy" ref="copyText" :value="prompt" aria-label="KI-Auftrag zum Kopieren"
            class="w-100 pa-2" rows="5" readonly />
    </div>
</template>

<script setup>
import { nextTick, ref, watch } from 'vue'

const props = defineProps({
    chat: { type: String, required: true },
    prompt: { type: String, required: true },
    label: { type: String, default: 'KI-Auftrag kopieren' },
    emptyMessage: { type: String, default: '' },
    newChat: Boolean,
    disabled: { type: Boolean, default: false },
})

const copying = ref(false)
const message = ref('')
const manualCopy = ref(false)
const copyText = ref(null)

watch(() => props.prompt, () => {
    message.value = ''
    manualCopy.value = false
})

async function copyPrompt() {
    const text = props.prompt
    if (!text || copying.value || props.disabled) return

    copying.value = true
    message.value = ''
    manualCopy.value = false
    try {
        await navigator.clipboard.writeText(text)
        if (props.prompt === text) message.value = props.newChat ? 'Kopiert. Füge den Auftrag in einen neuen ChatGPT-Chat ein.' : `Kopiert. Füge den KI-Auftrag im Chat „${props.chat}“ ein.`
    } catch {
        if (props.prompt !== text) return
        manualCopy.value = true
        message.value = 'Automatisches Kopieren ist nicht verfügbar. Den markierten Text mit Strg+C kopieren.'
        await nextTick()
        copyText.value?.focus()
        copyText.value?.select()
    } finally {
        copying.value = false
    }
}
defineExpose({ copyPrompt })
</script>

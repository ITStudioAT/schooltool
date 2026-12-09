<template>
    <section class="mb-3">
        <div v-if="!choosingAssessment">
            <h3 class="text-subtitle-1 font-weight-bold mb-2">1. Typ und Titel</h3>
            <div class="d-flex flex-wrap ga-1 mb-3" role="group" aria-label="Arbeitstyp">
                <v-btn v-for="item in workTypes" :key="item.value" type="button" size="small"
                    :variant="workType === item.value ? 'flat' : 'tonal'"
                    :color="workType === item.value ? 'primary' : 'default'"
                    :aria-pressed="workType === item.value" :disabled="disabled"
                    @click="workType = item.value">
                    {{ item.title }}
                </v-btn>
            </div>
            <v-alert v-if="!workTypes.length" type="warning" variant="tonal" density="compact" class="mb-3">
                Für diesen Kurs sind keine Arbeitstypen konfiguriert.
            </v-alert>
            <v-text-field v-model="title" label="Titel" maxlength="255" required :disabled="disabled" />
            <div class="d-flex justify-end">
                <v-btn type="button" color="primary" variant="flat" min-height="44"
                    :disabled="disabled || !selectedType || !title?.trim() || title.length > 255"
                    @click="showAssessment">Weiter</v-btn>
            </div>
        </div>
        <div v-else>
            <h3 class="text-subtitle-1 font-weight-bold mb-2">2. Beurteilungsart wählen</h3>
            <p class="text-body-2 text-break mb-3">{{ selectedType?.title }} · {{ title }}</p>
            <p class="text-body-2 mb-3">Bei automatischer Beurteilung wird die Arbeit angelegt. Das Lernmodul wählst du danach unter „Vorbereiten“.</p>
            <div class="d-flex flex-wrap ga-2 mb-3" role="group" aria-label="Beurteilungsart">
                <v-btn type="button" min-height="44" prepend-icon="mdi-account-check-outline"
                    :variant="automationEnabled === false ? 'flat' : 'outlined'"
                    :color="automationEnabled === false ? 'primary' : undefined"
                    :aria-pressed="automationEnabled === false" :disabled="disabled"
                    @click="chooseAssessment(false)">Manuelle Beurteilung</v-btn>
                <v-btn type="button" min-height="44" prepend-icon="mdi-brain"
                    :variant="automationEnabled === true ? 'flat' : 'outlined'"
                    :color="automationEnabled === true ? 'primary' : undefined"
                    :aria-pressed="automationEnabled === true" :disabled="disabled"
                    @click="chooseAssessment(true)">Automatische Beurteilung</v-btn>
            </div>
            <slot v-if="ready" name="creation-settings" />
            <div class="d-flex flex-wrap justify-end ga-2 mt-2">
                <v-btn type="button" variant="text" min-height="44" :disabled="disabled"
                    @click="returnToMetadata">Zurück zu Typ und Titel</v-btn>
                <v-btn v-if="ready" type="button" color="success" variant="flat" min-height="44"
                    :loading="saving" :disabled="!canSave" @click="emit('save')">
                    {{ automationEnabled ? 'Speichern und öffnen' : 'Speichern' }}
                </v-btn>
            </div>
        </div>
    </section>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'

const ready = defineModel({ type: Boolean, default: false })
const workType = defineModel('workType', { type: String, default: '' })
const title = defineModel('title', { type: String, default: '' })
const automationEnabled = defineModel('automationEnabled', { type: Boolean, default: null })
const emit = defineEmits(['save'])
const props = defineProps({
    courseId: { type: [Number, String], required: true },
    workTypes: { type: Array, required: true },
    disabled: Boolean,
    canSave: Boolean,
    saving: Boolean,
})
const selectedType = computed(() => props.workTypes.find((item) => item.value === workType.value))
const choosingAssessment = ref(false)

watch(() => props.courseId, returnToMetadata)

function showAssessment() {
    choosingAssessment.value = true
    ready.value = typeof automationEnabled.value === 'boolean'
}

async function chooseAssessment(automatic) {
    if (props.disabled) return

    automationEnabled.value = automatic
    ready.value = true
    if (automatic) {
        await nextTick()
        if (props.canSave && automationEnabled.value === true) emit('save')
    }
}

function returnToMetadata() {
    ready.value = false
    choosingAssessment.value = false
}
</script>

<template>
    <p class="text-body-2 mb-1">Gültig bis</p>
    <v-menu location="bottom start" :disabled="disabled">
        <template #activator="{ props }">
            <v-btn
                v-bind="props"
                :aria-label="`Gültig bis: ${validityLabel}`"
                :disabled="disabled"
                variant="outlined"
                append-icon="mdi-chevron-down"
                min-height="44"
                class="text-none">
                {{ validityLabel }}
            </v-btn>
        </template>
        <v-list role="menu" aria-label="Weitere Gültigkeitsoptionen">
            <v-list-item role="menuitem" title="Unbefristet" @click="selectValidity(null)" />
            <v-list-item
                role="menuitem"
                title="Bis Schuljahresende"
                :subtitle="formattedSchoolyearEnd"
                @click="selectValidity(schoolyearEnd)" />
            <v-list-item role="menuitem" title="Bis Datum" @click="dateOpen = true" />
        </v-list>
    </v-menu>
    <v-text-field
        v-if="dateOpen"
        v-model="date"
        type="date"
        label="Datum"
        placeholder=" "
        class="mt-3"
        autofocus
        required
        :disabled="disabled"
        :error-messages="errorMessages" />
</template>

<script setup>
import { computed } from 'vue'
import { applicationDate, parseLocalDate } from '@/helpers/date'

defineProps({
    disabled: Boolean,
    errorMessages: Array,
})

const date = defineModel({ type: [String, null], required: true })
const dateOpen = defineModel('dateOpen', { type: Boolean, required: true })
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium' })
const today = applicationDate()
const year = Number(today.slice(0, 4))
const schoolyearEnd = today > `${year}-07-31` ? `${year + 1}-07-31` : `${year}-07-31`
const formattedSchoolyearEnd = dateFormatter.format(parseLocalDate(schoolyearEnd))
const validityLabel = computed(() => {
    if (!date.value) return dateOpen.value ? 'Bis Datum' : 'Unbefristet'
    if (!dateOpen.value && date.value === schoolyearEnd) {
        return `Bis Schuljahresende · ${formattedSchoolyearEnd}`
    }

    return dateFormatter.format(parseLocalDate(date.value))
})

function selectValidity(value) {
    dateOpen.value = false
    date.value = value
}
</script>

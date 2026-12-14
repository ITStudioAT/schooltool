<template>
    <dl class="d-flex flex-column ga-2 text-body-2" aria-label="Empfänger der Frühwarnung">
        <div v-for="group in groups" :key="group.type">
            <dt class="font-weight-medium">{{ group.label }}</dt>
            <dd v-for="contact in group.contacts" :key="contact.key" class="text-break">
                {{ eduFlowWarningContact(contact) }}
            </dd>
            <dd v-if="!group.contacts.length">Keine Kontakte verfügbar</dd>
        </div>
    </dl>
</template>

<script setup>
import { computed } from 'vue'
import { eduFlowWarningContact, eduFlowWarningGroups } from './eduFlowWarningAudience'

const props = defineProps({ recipients: { type: Array, required: true } })
const groups = computed(() => eduFlowWarningGroups(props.recipients))
</script>

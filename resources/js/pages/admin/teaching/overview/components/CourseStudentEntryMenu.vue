<template>
    <v-menu ref="entryMenu">
        <template #activator="{ props: activatorProps }">
            <v-btn v-bind="activatorProps" class="student-entry-action"
                color="primary" size="x-small" variant="tonal" prepend-icon="mdi-plus"
                :aria-label="label">
                Eintrag hinzufügen
            </v-btn>
        </template>
        <v-list density="compact">
            <v-list-item prepend-icon="mdi-plus" title="Neuer Eintrag" @click="select(null)" />
            <v-list-item v-for="section in studentNoteSections" :key="section.value"
                :title="section.title" :prepend-icon="section.icon"
                :disabled="section.value === 'special' && !hasMembership" @click="select(section.value)" />
        </v-list>
    </v-menu>
</template>

<script setup>
import { useTemplateRef } from 'vue'
import { studentNoteSections } from './CourseStudentNotes.vue'

defineProps({ label: { type: String, required: true }, hasMembership: Boolean })
const emit = defineEmits(['select'])
const entryMenu = useTemplateRef('entryMenu')

function select(section) {
    emit('select', section, entryMenu.value?.activatorEl)
}
</script>

<style scoped>
.student-entry-action {
    height: auto;
    min-height: var(--v-btn-height);
    max-width: 100%;
    margin-inline-start: auto;
}

.student-entry-action :deep(.v-btn__content) {
    white-space: normal;
    overflow-wrap: anywhere;
}
</style>

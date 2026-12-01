<template>
    <v-dialog :model-value="true" :persistent="saving" max-width="800" aria-labelledby="matura-selection-heading"
        @update:model-value="!$event && $emit('close')">
        <v-card border rounded="lg">
            <form @submit.prevent="saveSelection">
                <h2 id="matura-selection-heading" class="text-h6 pa-4 pb-0">{{ editor.title }} · {{ session.name }}</h2>
                <v-card-text class="matura-selection-content">
                    <p v-if="loading" role="status">{{ editor.title }} werden geladen …</p>
                    <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">
                        {{ error }}
                        <v-btn v-if="!selection" variant="text" @click="loadSelection">Erneut laden</v-btn>
                    </v-alert>
                    <template v-if="selection">
                        <p v-if="!selection.editable" class="mb-3 text-medium-emphasis">Nach dem Start oder nach Vergabe eines Zugangs ist die Auswahl schreibgeschützt.</p>
                        <template v-if="mode === 'classes'">
                            <p v-if="!selection.classes.length" class="text-medium-emphasis">Für dieses Schuljahr sind keine Klassen verfügbar.</p>
                            <div v-else class="matura-selection-grid">
                                <v-switch v-for="className in selection.classes" :key="className" :label="className"
                                    :model-value="selected.has(className)" :disabled="!selection.editable || saving"
                                    color="primary" density="compact" hide-details role="switch"
                                    @update:model-value="toggle(className, $event)" />
                            </div>
                            <p v-if="removed.length" class="mt-3 text-medium-emphasis">Beim Abwählen einer Klasse entfallen ihre Schülerauswahl und die Raumzuordnungen ihrer importierten Schüler.</p>
                        </template>
                        <template v-else>
                            <p v-if="!selection.groups.length" class="text-medium-emphasis">Ordne dieser Matura zuerst Klassen zu.</p>
                            <template v-else>
                                <p role="status" class="mb-3 text-medium-emphasis">{{ selected.size }} ausgewählt</p>
                                <fieldset v-for="group in selection.groups" :key="group.class_name" class="matura-student-group">
                                    <legend class="text-subtitle-2">{{ group.class_name }}</legend>
                                    <p v-if="!group.students.length" class="text-medium-emphasis">Keine Schüler verfügbar.</p>
                                    <template v-else>
                                        <div v-if="selection.editable" class="d-flex flex-wrap ga-2 mb-1">
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || group.students.every(student => selected.has(student.id))"
                                                @click="toggleGroup(group, true)">Alle auswählen</v-btn>
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || !group.students.some(student => selected.has(student.id))"
                                                @click="toggleGroup(group, false)">Alle abwählen</v-btn>
                                        </div>
                                        <div class="matura-selection-grid">
                                            <v-checkbox v-for="student in group.students" :key="student.id" :label="`${student.last_name} ${student.first_name}`"
                                                :model-value="selected.has(student.id)" :disabled="!selection.editable || saving"
                                                color="primary" density="compact" hide-details @update:model-value="toggle(student.id, $event)" />
                                        </div>
                                    </template>
                                </fieldset>
                            </template>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="pa-4 pt-0 justify-end flex-wrap ga-2">
                    <v-btn type="button" variant="text" :disabled="saving" @click="$emit('close')">{{ selection?.editable === false ? 'Schließen' : 'Abbrechen' }}</v-btn>
                    <v-btn v-if="selection?.editable" type="submit" color="primary" variant="flat" prepend-icon="mdi-content-save-outline"
                        :disabled="saving || !hasChanges" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { classes, students, updateClasses, updateStudents } from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true }, mode: { type: String, required: true } })
const emit = defineEmits(['close', 'saved'])
const editors = {
    classes: { title: 'Klassen', read: classes, write: updateClasses, selected: 'selected_classes', added: 'added_classes', removed: 'removed_classes' },
    students: { title: 'Schüler', read: students, write: updateStudents, selected: 'selected_student_ids', added: 'added_student_ids', removed: 'removed_student_ids' },
}
const editor = editors[props.mode]
const selection = ref(null)
const selected = ref(new Set())
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let destroyed = false
const original = computed(() => new Set(selection.value?.[editor.selected] ?? []))
const added = computed(() => [...selected.value].filter((item) => !original.value.has(item)))
const removed = computed(() => [...original.value].filter((item) => !selected.value.has(item)))
const hasChanges = computed(() => added.value.length > 0 || removed.value.length > 0)

async function loadSelection() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const { data } = await axios.get(editor.read.url(props.session.id), { timeout: 12000 })
        if (destroyed) return
        selection.value = data
        selected.value = new Set(data[editor.selected])
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) loading.value = false
    }
}

function toggle(item, enabled) {
    if (enabled) selected.value.add(item)
    else selected.value.delete(item)
}

function toggleGroup(group, enabled) {
    for (const student of group.students) toggle(student.id, enabled)
}

async function saveSelection() {
    if (!selection.value?.editable || !hasChanges.value || saving.value) return
    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.patch(editor.write.url(props.session.id), { [editor.added]: added.value, [editor.removed]: removed.value })
        if (!destroyed) emit('saved', data)
    } catch (failure) {
        if (!destroyed) error.value = errorMessage(failure)
    } finally {
        if (!destroyed) saving.value = false
    }
}

onMounted(loadSelection)
onBeforeUnmount(() => { destroyed = true })
</script>

<style scoped>
.matura-selection-content { max-height: min(60vh, 640px); overflow: auto; }
.matura-selection-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr)); gap: 4px 16px; }
.matura-student-group { border: 0; min-width: 0; padding: 8px 0 0; }
.matura-student-group + .matura-student-group { margin-top: 16px; }
</style>

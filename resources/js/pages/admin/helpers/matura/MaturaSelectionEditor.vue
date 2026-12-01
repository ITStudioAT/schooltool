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
                            <div v-else class="matura-grade-list">
                                <div v-for="[grade, names] in classesByGrade" :key="grade" class="matura-grade-row"
                                    role="group" :aria-label="grade ? `Klassenstufe ${grade}` : 'Weitere Klassen'">
                                    <v-switch v-for="className in names" :key="className" :label="className"
                                        :model-value="selected.has(className)" :disabled="!selection.editable || saving"
                                        color="primary" density="compact" hide-details role="switch"
                                        @update:model-value="toggle(className, $event)" />
                                </div>
                            </div>
                            <p v-if="removed.length" class="mt-3 text-medium-emphasis">Beim Abwählen einer Klasse entfallen ihre Schülerauswahl und die Raumzuordnungen ihrer importierten Schüler.</p>
                        </template>
                        <template v-else>
                            <p v-if="!selection.groups.length" class="text-medium-emphasis">Ordne dieser Matura zuerst Klassen zu.</p>
                            <template v-else>
                                <div class="matura-class-filters" role="group" aria-label="Sichtbare Klassen">
                                    <v-btn v-for="(group, index) in selection.groups" :key="group.class_name" type="button" color="primary"
                                        :variant="hiddenClasses.has(group.class_name) ? 'outlined' : 'flat'"
                                        :aria-pressed="!hiddenClasses.has(group.class_name)" :aria-controls="studentGroupId(index)"
                                        @click="toggleVisibility(group.class_name)">{{ group.class_name }}</v-btn>
                                </div>
                                <div v-for="(group, index) in selection.groups" v-show="!hiddenClasses.has(group.class_name)"
                                    :id="studentGroupId(index)" :key="group.class_name" class="matura-student-group"
                                    role="group" :aria-labelledby="`${studentGroupId(index)}-heading`">
                                    <div class="matura-student-group-heading">
                                        <h3 :id="`${studentGroupId(index)}-heading`" class="text-subtitle-2">{{ group.class_name }}</h3>
                                        <div v-if="selection.editable && group.students.length" class="matura-student-group-actions">
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || group.students.every(student => selected.has(student.id))"
                                                @click="toggleGroup(group, true)">Alle auswählen</v-btn>
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || !group.students.some(student => selected.has(student.id))"
                                                @click="toggleGroup(group, false)">Alle abwählen</v-btn>
                                        </div>
                                    </div>
                                    <p v-if="!group.students.length" class="text-medium-emphasis">Keine Schüler verfügbar.</p>
                                    <div v-else class="matura-selection-grid">
                                        <v-checkbox v-for="student in group.students" :key="student.id" :label="`${student.last_name} ${student.first_name}`"
                                            :model-value="selected.has(student.id)" :disabled="!selection.editable || saving"
                                            color="primary" density="compact" hide-details @update:model-value="toggle(student.id, $event)" />
                                    </div>
                                </div>
                            </template>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="pa-4 pt-0 justify-end flex-wrap ga-2">
                    <p v-if="mode === 'students' && selection?.groups?.length" class="me-auto text-body-2 text-medium-emphasis" role="status">
                        {{ selected.size }} ausgewählt
                    </p>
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
const hiddenClasses = ref(new Set())
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let destroyed = false
const original = computed(() => new Set(selection.value?.[editor.selected] ?? []))
const added = computed(() => [...selected.value].filter((item) => !original.value.has(item)))
const removed = computed(() => [...original.value].filter((item) => !selected.value.has(item)))
const hasChanges = computed(() => added.value.length > 0 || removed.value.length > 0)
const classesByGrade = computed(() => {
    const grades = new Map()
    for (const className of selection.value?.classes ?? []) {
        const grade = className.trim().match(/^\d+/)?.[0] ?? ''
        if (!grades.has(grade)) grades.set(grade, [])
        grades.get(grade).push(className)
    }
    return [...grades]
})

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

function studentGroupId(index) {
    return `matura-${props.session.id}-student-group-${index}`
}

function toggleVisibility(className) {
    if (hiddenClasses.value.has(className)) hiddenClasses.value.delete(className)
    else hiddenClasses.value.add(className)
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
.matura-grade-row { display: flex; flex-wrap: wrap; column-gap: 12px; }
.matura-grade-row > * { flex: 0 1 6rem; min-width: 0; }
.matura-grade-row :deep(.v-label) { min-width: 0; white-space: normal; overflow-wrap: anywhere; }
.matura-grade-row + .matura-grade-row { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-class-filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.matura-class-filters .v-btn { min-width: 3.25rem; padding-inline: 10px; }
.matura-class-filters .v-btn,
.matura-student-group-actions .v-btn { min-height: 44px; max-width: 100%; text-transform: none; letter-spacing: normal; }
.matura-class-filters .v-btn:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
.matura-student-group { min-width: 0; padding-top: 8px; }
.matura-student-group + .matura-student-group { border-top: 1px solid var(--admin-page-border, #e7e9ef); margin-top: 10px; }
.matura-student-group-heading,
.matura-student-group-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; }
.matura-student-group-heading h3 { overflow-wrap: anywhere; }
.matura-class-filters :deep(.v-btn__content),
.matura-student-group-actions :deep(.v-btn__content) { min-width: 0; white-space: normal; overflow-wrap: anywhere; }
@media (max-width: 600px) {
    .matura-student-group-actions .v-btn { min-width: 0; padding-inline: 6px; font-size: .8125rem; }
}
</style>

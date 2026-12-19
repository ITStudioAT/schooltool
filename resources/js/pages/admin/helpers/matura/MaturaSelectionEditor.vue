<template>
    <v-dialog :model-value="true" :persistent="saving || rosterBusy" max-width="800" aria-labelledby="matura-selection-heading"
        :theme="colorScheme === 'navy' ? 'dark' : undefined"
        @update:model-value="!$event && $emit('close')">
        <v-card border rounded="lg" :data-admin-color-scheme="colorScheme"
            :class="{ 'admin-tile-panel admin-tile-panel--green': colorScheme }">
            <form @submit.prevent="saveSelection">
                <h2 id="matura-selection-heading" class="text-h6 pa-4"
                    :class="colorScheme ? 'admin-tile-panel__heading' : 'pb-0'">{{ editor.title }} · {{ session.name }}</h2>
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
                                <div v-for="group in classGroups" :key="group.label" class="matura-grade-row"
                                    :class="{ 'matura-additional-class-list': group.additional }" role="group" :aria-label="group.label">
                                    <div v-for="className in group.names" :key="className" class="matura-class-option">
                                        <v-switch :label="className" :model-value="selected.has(className)" :disabled="!selection.editable || saving"
                                            color="primary" density="compact" hide-details role="switch"
                                            @update:model-value="toggle(className, $event)" />
                                        <v-btn v-if="selection.editable && additionalClassByName.has(className)"
                                            :id="`matura-edit-additional-class-${additionalClassByName.get(className).id}`" type="button"
                                            icon="mdi-pencil-outline" size="small" variant="text" color="primary" :disabled="saving || rosterBusy"
                                            :aria-label="`Zusatzklasse ${className} bearbeiten`" :aria-expanded="classEditor?.name === className"
                                            @click="openClassDetails(additionalClassByName.get(className))" />
                                    </div>
                                </div>
                            </div>
                            <p v-if="removed.length" class="mt-3 text-medium-emphasis">Beim Abwählen einer Klasse entfallen ihre Schülerauswahl und die Raumzuordnungen ihrer importierten Schüler.</p>
                            <div v-if="selection.editable && selection.can_manage_additional_roster !== false" class="matura-additional-class mt-3">
                                <v-btn v-if="!classEntryOpen" id="matura-additional-class-add" type="button" variant="outlined"
                                    color="primary" :disabled="saving || rosterBusy" @click="openClassEntry">Zusatzklasse anlegen</v-btn>
                                <template v-else>
                                    <v-text-field v-model="className" label="Klassenbezeichnung" variant="outlined" density="compact"
                                        hide-details maxlength="80" autofocus :disabled="rosterBusy" @keydown.enter.prevent="createClass" />
                                    <v-btn type="button" color="primary" variant="flat" :disabled="!className.trim() || rosterBusy" @click="createClass">Anlegen</v-btn>
                                    <v-btn type="button" variant="text" :disabled="rosterBusy" @click="closeClassEntry">Schließen</v-btn>
                                </template>
                            </div>
                            <section v-if="classEditor" class="matura-class-details mt-3" aria-labelledby="matura-class-details-heading">
                                <h3 id="matura-class-details-heading" class="text-subtitle-2 mb-2">Zusatzklasse {{ classEditor.name }}</h3>
                                <v-alert v-if="classEditError" type="error" variant="tonal" role="alert" class="mb-2">{{ classEditError }}</v-alert>
                                <v-btn v-if="classEditConflict" type="button" variant="text" color="primary" :disabled="rosterBusy"
                                    @click="reloadClassDetails">Klassenauswahl neu laden</v-btn>
                                <template v-if="!confirmClassRemoval">
                                    <v-text-field v-model="renameValue" label="Klassenbezeichnung" variant="outlined" density="compact"
                                        maxlength="80" hide-details autofocus :disabled="rosterBusy" @keydown.enter.prevent="renameClass" />
                                    <div class="matura-class-detail-actions mt-2">
                                        <v-btn type="button" color="primary" variant="flat" :disabled="rosterBusy || !renameValue.trim() || renameValue.trim() === classEditor.name"
                                            @click="renameClass">Änderung speichern</v-btn>
                                        <v-btn type="button" variant="text" color="error" :disabled="rosterBusy" @click="confirmClassRemoval = true">Zusatzklasse löschen</v-btn>
                                        <v-btn type="button" variant="text" :disabled="rosterBusy" @click="closeClassDetails()">Schließen</v-btn>
                                    </div>
                                </template>
                                <template v-else>
                                    <p>Zusatzklasse <strong>{{ classEditor.name }}</strong> aus der Klassenauswahl entfernen? Frühere Termin- und Schülerzuordnungen bleiben erhalten.</p>
                                    <div class="matura-class-detail-actions mt-2">
                                        <v-btn type="button" color="error" variant="flat" :disabled="rosterBusy"
                                            @click="archiveClass">{{ classEditor.name }} löschen</v-btn>
                                        <v-btn type="button" variant="text" :disabled="rosterBusy" @click="confirmClassRemoval = false">Zurück</v-btn>
                                    </div>
                                </template>
                            </section>
                        </template>
                        <template v-else>
                            <p v-if="!selection.groups.length" class="text-medium-emphasis">Ordne dieser Matura zuerst Klassen zu.</p>
                            <div v-if="selection.groups.length" class="matura-class-filters" role="group" aria-label="Sichtbare Klassen">
                                    <v-btn v-for="(group, index) in selection.groups" :key="group.class_name" type="button" color="primary"
                                        :variant="visibleClass === group.class_name ? 'flat' : 'outlined'"
                                        :aria-pressed="visibleClass === group.class_name" :aria-controls="studentGroupId(index)"
                                        @click="toggleVisibility(group.class_name)">{{ group.class_name }}</v-btn>
                            </div>
                            <p v-if="selection.groups.length && visibleClass === null" class="mb-3 text-body-2">Wähle eine Klasse aus, um ihre Schüler anzuzeigen.</p>
                            <p v-if="selection.can_manage_additional_roster !== false && !selection.additional_classes?.length" class="mb-3 text-body-2 text-medium-emphasis">
                                Zusatzklassen legst du im Dialog „Klassen“ an.
                            </p>
                            <template v-if="selection.groups.length">
                                <div v-for="(group, index) in selection.groups" v-show="visibleClass === group.class_name"
                                    :id="studentGroupId(index)" :key="group.class_name" class="matura-student-group"
                                    role="group" :aria-labelledby="`${studentGroupId(index)}-heading`">
                                    <div class="matura-student-group-heading">
                                        <h3 :id="`${studentGroupId(index)}-heading`" class="text-subtitle-2">{{ group.class_name }}</h3>
                                        <span v-if="group.additional_class_id" class="text-caption text-medium-emphasis">Zusatzklasse</span>
                                        <div v-if="selection.editable && group.selection_enabled !== false && group.students.length" class="matura-student-group-actions">
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || group.students.every(student => selected.has(studentKey(student)))"
                                                @click="toggleGroup(group, true)">Alle auswählen</v-btn>
                                            <v-btn type="button" variant="text" color="primary"
                                                :disabled="saving || !group.students.some(student => selected.has(studentKey(student)))"
                                                @click="toggleGroup(group, false)">Alle abwählen</v-btn>
                                        </div>
                                    </div>
                                    <p v-if="group.selected_for_term === false" class="text-body-2 text-medium-emphasis">Für die Teilnahme im Dialog „Klassen“ auswählen.</p>
                                    <p v-else-if="group.selection_enabled === false" class="text-body-2 text-medium-emphasis">Archivierte Zusatzklasse</p>
                                    <p v-if="!group.students.length" class="text-medium-emphasis">Keine Schüler verfügbar.</p>
                                    <div v-else class="matura-selection-grid">
                                        <div v-for="student in group.students" :key="studentKey(student)" class="matura-student-row">
                                            <v-checkbox :label="`${student.last_name} ${student.first_name}`" :aria-label="`${student.last_name} ${student.first_name}`"
                                                :aria-describedby="`${studentGroupId(index)}-${studentKey(student)}-sex`"
                                                :model-value="selected.has(studentKey(student))" :disabled="!selection.editable || group.selection_enabled === false || saving"
                                                color="primary" density="compact" hide-details @update:model-value="toggle(studentKey(student), $event)">
                                                <template #label>
                                                    <span>{{ student.last_name }} {{ student.first_name }} <span :id="`${studentGroupId(index)}-${studentKey(student)}-sex`" role="img" class="matura-sex"
                                                        :class="studentSex(student).style" :aria-label="studentSex(student).label">
                                                        <v-icon :icon="studentSex(student).icon" size="16" />
                                                    </span></span>
                                                </template>
                                            </v-checkbox>
                                            <v-btn v-if="selection.editable && group.additional_class_id && student.member_id" type="button" variant="text" color="primary"
                                                :disabled="saving || rosterBusy" :aria-label="`${student.last_name} ${student.first_name} bearbeiten`"
                                                @click="editMember(group, 'edit', student)">Bearbeiten</v-btn>
                                        </div>
                                    </div>
                                    <div v-if="selection.editable && group.additional_class_id" class="matura-student-group-actions mt-2">
                                        <v-btn type="button" variant="outlined" color="primary" :disabled="saving || rosterBusy"
                                            @click="editMember(group, 'new')">Schüler anlegen</v-btn>
                                        <v-btn type="button" variant="text" color="primary" :disabled="saving || rosterBusy"
                                            @click="editMember(group, 'link')">Vorhandenen Schüler zuordnen</v-btn>
                                    </div>
                                    <MaturaAdditionalStudentForm v-if="memberEditor && memberEditor.classId === group.additional_class_id"
                                        :key="`${memberEditor.mode}-${memberEditor.classId}-${memberEditor.student?.member_id ?? ''}`"
                                        :session-id="session.id" :editor="memberEditor" :classes="selection.additional_classes"
                                        @working="rosterBusy = $event" @close="memberEditor = null" @saved="updateRoster" />
                                </div>
                            </template>
                        </template>
                    </template>
                </v-card-text>
                <v-card-actions class="pa-4 pt-0 justify-end flex-wrap ga-2">
                    <p v-if="mode === 'students' && selection?.groups?.length" class="me-auto text-body-2 text-medium-emphasis" role="status">
                        {{ selected.size }} ausgewählt
                    </p>
                    <v-btn type="button" variant="text" :disabled="saving || rosterBusy" @click="$emit('close')">{{ mode === 'classes' || selection?.editable === false ? 'Schließen' : 'Abbrechen' }}</v-btn>
                    <v-btn v-if="selection?.editable" type="submit" color="primary" variant="flat" prepend-icon="mdi-content-save-outline"
                        :disabled="saving || rosterBusy || !hasChanges" :loading="saving">Speichern</v-btn>
                </v-card-actions>
            </form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import {
    addAdditionalClass, archiveAdditionalClass, classes, renameAdditionalClass, students, updateClasses, updateStudents,
} from '@/actions/App/Http/Controllers/Admin/MaturaController'
import MaturaAdditionalStudentForm from './MaturaAdditionalStudentForm.vue'
import { errorMessage } from './maturaFormat'

const props = defineProps({ session: { type: Object, required: true }, mode: { type: String, required: true }, colorScheme: String })
const emit = defineEmits(['close', 'saved', 'class-renamed'])
const editors = {
    classes: { title: 'Klassen', read: classes, write: updateClasses, selected: 'selected_classes', added: 'added_classes', removed: 'removed_classes' },
    students: { title: 'Schüler', read: students, write: updateStudents, selected: 'selected_student_ids', added: 'added_student_ids', removed: 'removed_student_ids' },
}
const editor = editors[props.mode]
const selection = ref(null)
const selected = ref(new Set())
const visibleClass = ref(null)
const loading = ref(false)
const saving = ref(false)
const rosterBusy = ref(false)
const classEntryOpen = ref(false)
const className = ref('')
const classEditor = ref(null)
const renameValue = ref('')
const confirmClassRemoval = ref(false)
const classEditError = ref('')
const classEditConflict = ref(false)
const memberEditor = ref(null)
const error = ref('')
let destroyed = false
const manualKey = (id) => `manual:${id}`
const original = computed(() => new Set([
    ...(selection.value?.[editor.selected] ?? []),
    ...(selection.value?.selected_manual_student_ids ?? []).map(manualKey),
]))
const added = computed(() => [...selected.value].filter((item) => !original.value.has(item)))
const removed = computed(() => [...original.value].filter((item) => !selected.value.has(item)))
const hasChanges = computed(() => added.value.length > 0 || removed.value.length > 0)
const additionalClassByName = computed(() => new Map((selection.value?.additional_classes ?? []).map((item) => [item.name, item])))
const classGroups = computed(() => {
    const grades = new Map()
    const additionalNames = []
    for (const className of selection.value?.classes ?? []) {
        if (additionalClassByName.value.has(className)) {
            additionalNames.push(className)
            continue
        }
        const grade = className.trim().match(/^\d+/)?.[0] ?? ''
        if (!grades.has(grade)) grades.set(grade, [])
        grades.get(grade).push(className)
    }
    const groups = [...grades].map(([grade, names]) => ({ label: grade ? `Klassenstufe ${grade}` : 'Weitere Klassen', names }))
    if (additionalNames.length) groups.push({ label: 'Zusatzklassen', names: additionalNames, additional: true })
    return groups
})

async function loadSelection() {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const { data } = await axios.get(editor.read.url(props.session.id), { timeout: 12000 })
        if (destroyed) return
        selection.value = data
        selected.value = new Set(original.value)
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
    for (const student of group.students) toggle(studentKey(student), enabled)
}

function studentKey(student) { return student.manual ? manualKey(student.id) : student.id }

const femaleSex = { icon: 'mdi-gender-female', label: 'weiblich', style: 'matura-sex-female' }
const sexMarkers = new Map([
    ['m', { icon: 'mdi-gender-male', label: 'männlich', style: 'matura-sex-male' }],
    ['w', femaleSex], ['f', femaleSex],
    ['d', { icon: 'mdi-gender-non-binary', label: 'divers', style: 'matura-sex-diverse' }],
])
const unknownSex = { icon: 'mdi-circle-outline', label: 'Geschlecht nicht angegeben', style: 'matura-sex-unknown' }

function studentSex(student) { return sexMarkers.get(String(student.sex ?? '').trim().toLowerCase()) ?? unknownSex }

function closeClassEntry() {
    classEntryOpen.value = false
    className.value = ''
}

function openClassEntry() {
    classEditor.value = null
    classEntryOpen.value = true
}

function openClassDetails(additionalClass) {
    closeClassEntry()
    classEditor.value = additionalClass
    renameValue.value = additionalClass.name
    confirmClassRemoval.value = false
    classEditError.value = ''
    classEditConflict.value = false
}

async function closeClassDetails() {
    const target = classEditor.value
    classEditor.value = null
    if (!target) return
    await nextTick()
    const button = document.getElementById(`matura-edit-additional-class-${target.id}`) ?? document.getElementById('matura-additional-class-add')
    button?.focus()
}

function replaceClassSelection(data) {
    const nextNames = new Map((data.additional_classes ?? []).map((item) => [item.id, item.name]))
    const remap = (name) => {
        const previous = additionalClassByName.value.get(name)
        return previous ? nextNames.get(previous.id) : name
    }
    const available = new Set(data.classes)
    const additions = added.value.map(remap).filter((name) => available.has(name))
    const removals = new Set(removed.value.map(remap))
    selection.value = data
    selected.value = new Set([...data.selected_classes.filter((name) => !removals.has(name)), ...additions])
}

async function createClass() {
    const name = className.value.trim()
    if (!name || saving.value || rosterBusy.value || !selection.value?.editable) return
    rosterBusy.value = true
    error.value = ''
    try {
        const { data } = await axios.post(addAdditionalClass.url(props.session.id), { name })
        replaceClassSelection(data)
        closeClassEntry()
    } catch (failure) {
        error.value = errorMessage(failure)
    } finally {
        rosterBusy.value = false
    }
}

async function renameClass() {
    const target = classEditor.value
    const name = renameValue.value.trim()
    if (!name || name === target?.name || !target) return
    const data = await changeClass(() => axios.patch(renameAdditionalClass.url({ matura: props.session.id, class: target.id }), {
        previous_name: target.name, name,
    }))
    if (!data) return
    const newName = data.additional_classes.find((item) => item.id === target.id)?.name
    replaceClassSelection(data)
    if (newName && newName !== target.name) emit('class-renamed', target.name, newName)
    void closeClassDetails()
}

async function archiveClass() {
    const target = classEditor.value
    if (!target || !confirmClassRemoval.value) return
    const data = await changeClass(() => axios.delete(archiveAdditionalClass.url({ matura: props.session.id, class: target.id }), {
        data: { previous_name: target.name },
    }))
    if (!data) return
    replaceClassSelection(data)
    void closeClassDetails()
}

async function reloadClassDetails() {
    const target = classEditor.value
    if (!target) return
    const data = await changeClass(() => axios.get(classes.url(props.session.id), { timeout: 12000 }))
    if (!data) return
    const fresh = data.additional_classes.find((item) => item.id === target.id)
    replaceClassSelection(data)
    if (fresh && data.editable) {
        if (fresh.name !== target.name) emit('class-renamed', target.name, fresh.name)
        openClassDetails(fresh)
    } else {
        error.value = 'Die Zusatzklasse kann nicht mehr bearbeitet werden.'
        void closeClassDetails()
    }
}

async function changeClass(action) {
    if (saving.value || rosterBusy.value || !selection.value?.editable) return
    rosterBusy.value = true
    classEditError.value = ''
    classEditConflict.value = false
    try {
        const { data } = await action()
        if (!destroyed) return data
    } catch (failure) {
        classEditError.value = errorMessage(failure)
        classEditConflict.value = failure.response?.status === 409
    } finally {
        rosterBusy.value = false
    }
}

function editMember(group, mode, student = null) {
    memberEditor.value = { classId: group.additional_class_id, mode, student }
}

function updateRoster(data, targetClassId) {
    const stagedAdditions = added.value
    const stagedRemovals = removed.value
    const eligible = new Set(data.groups.filter((group) => group.selection_enabled !== false).flatMap((group) => group.students.map(studentKey)))
    selection.value = data
    selected.value = new Set([
        ...[...original.value].filter((key) => !stagedRemovals.includes(key)),
        ...stagedAdditions.filter((key) => eligible.has(key)),
    ])
    const target = targetClassId == null ? null : data.groups.find((group) => group.additional_class_id === targetClassId)
    if (target) visibleClass.value = target.class_name
    memberEditor.value = null
}

function studentGroupId(index) {
    return `matura-${props.session.id}-student-group-${index}`
}

function toggleVisibility(className) {
    visibleClass.value = visibleClass.value === className ? null : className
}

async function saveSelection() {
    if (!selection.value?.editable || !hasChanges.value || saving.value || rosterBusy.value) return
    saving.value = true
    error.value = ''
    try {
        const changes = { [editor.added]: added.value, [editor.removed]: removed.value }
        if (props.mode === 'students') {
            for (const [direction, values] of [['added', added.value], ['removed', removed.value]]) {
                const manual = values.filter((id) => typeof id === 'string').map((id) => Number(id.slice('manual:'.length)))
                changes[`${direction}_student_ids`] = values.filter((id) => typeof id === 'number')
                if (manual.length) changes[`${direction}_manual_student_ids`] = manual
            }
        }
        const { data } = await axios.patch(editor.write.url(props.session.id), changes)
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
.matura-class-option { display: flex; align-items: center; flex: 0 1 6rem; min-width: 0; }
.matura-class-option .v-switch { min-width: 0; }
.matura-additional-class-list .matura-class-option { flex-basis: 100%; gap: 6px; }
.matura-additional-class-list .v-switch { flex: 0 1 auto; }
.matura-additional-class-list .v-btn { flex: none; }
.matura-grade-row :deep(.v-label) { min-width: 0; white-space: normal; overflow-wrap: anywhere; }
.matura-grade-row + .matura-grade-row { border-top: 1px solid var(--admin-page-border, #e7e9ef); }
.matura-additional-class { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px; }
.matura-additional-class > .v-input { flex: 1 1 12rem; min-width: 0; }
.matura-class-details { padding: 10px 12px; border: 1px solid var(--admin-page-border, #e7e9ef); border-radius: 6px; }
.matura-class-detail-actions { display: flex; flex-wrap: wrap; gap: 6px 8px; }
.matura-class-filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
.matura-class-filters .v-btn { min-width: 3.25rem; padding-inline: 10px; }
.matura-class-filters .v-btn,
.matura-student-group-actions .v-btn,
.matura-additional-class .v-btn,
.matura-class-details .v-btn,
.matura-student-row .v-btn { min-height: 44px; max-width: 100%; text-transform: none; letter-spacing: normal; }
.matura-class-filters .v-btn:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
.matura-student-group { min-width: 0; padding-top: 8px; }
.matura-student-group + .matura-student-group { border-top: 1px solid var(--admin-page-border, #e7e9ef); margin-top: 10px; }
.matura-student-group-heading,
.matura-student-group-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; }
.matura-student-group-heading h3 { overflow-wrap: anywhere; }
.matura-student-row { display: flex; flex-wrap: wrap; align-items: center; min-width: 0; }
.matura-student-row .v-checkbox { min-width: 0; max-width: 100%; }
.matura-student-row :deep(.v-label) { min-width: 0; white-space: normal; overflow-wrap: anywhere; }
.matura-sex { display: inline-flex; vertical-align: text-bottom; }
.matura-sex-male { color: light-dark(#1565c0, #90caf9); }
.matura-sex-female { color: light-dark(#ad1457, #f8bbd0); }
.matura-sex-diverse { color: light-dark(#8a5200, #ffd54f); }
.matura-sex-unknown { color: rgb(var(--v-theme-on-surface)); }
.matura-class-filters :deep(.v-btn__content),
.matura-student-group-actions :deep(.v-btn__content) { min-width: 0; white-space: normal; overflow-wrap: anywhere; }
@media (max-width: 600px) {
    .matura-student-group-actions .v-btn { min-width: 0; padding-inline: 6px; font-size: .8125rem; }
}
</style>

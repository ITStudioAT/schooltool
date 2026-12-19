<template>
    <section class="matura-member-form mt-2" :aria-label="title">
        <h4 class="text-subtitle-2 mb-2">{{ title }}</h4>
        <v-alert v-if="error" type="error" variant="tonal" role="alert" class="mb-2">{{ error }}</v-alert>
        <template v-if="!confirmRemoval">
            <label v-if="editor.mode === 'edit'" class="matura-member-field mb-2">
                Zusatzklasse
                <select ref="classField" v-model="classId" :disabled="busy">
                    <option v-for="item in classes" :key="item.id" :value="item.id">{{ item.name }}</option>
                </select>
            </label>
            <div v-if="editor.mode === 'link'" class="matura-member-fields">
                <label class="matura-member-field">
                    Name im Schülerimport suchen
                    <input v-model="query" type="search" maxlength="80" :disabled="busy" @input="clearOptions" @keydown.enter.prevent="findOptions">
                </label>
                <v-btn type="button" variant="outlined" color="primary" :disabled="query.trim().length < 2 || busy" @click="findOptions">Suchen</v-btn>
                <label v-if="candidates.length" class="matura-member-field">
                    Person aus dem Schülerimport
                    <select v-model="importId" :disabled="busy">
                        <option :value="null" disabled>Person auswählen</option>
                        <option v-for="candidate in candidates" :key="candidate.id" :value="candidate.id">
                            {{ candidate.last_name }} {{ candidate.first_name }} · {{ candidate.class }}
                        </option>
                    </select>
                </label>
                <p v-else-if="searched" role="status">Keine passenden Personen gefunden.</p>
            </div>
            <div v-else-if="manual" class="matura-member-fields">
                <label class="matura-member-field">Nachname<input ref="lastNameField" v-model="lastName" maxlength="80" :disabled="busy" @keydown.enter.prevent="save" /></label>
                <label class="matura-member-field">Vorname<input v-model="firstName" maxlength="80" :disabled="busy" @keydown.enter.prevent="save" /></label>
                <label class="matura-member-field">
                    Geschlecht
                    <select v-model="sex" :disabled="busy">
                        <option value="">Nicht angegeben</option>
                        <option value="w">Weiblich</option>
                        <option value="m">Männlich</option>
                        <option value="d">Divers</option>
                    </select>
                </label>
            </div>
            <div class="matura-member-actions mt-2">
                <v-btn type="button" color="primary" variant="flat" :disabled="!canSave || busy" @click="save">{{ actionLabel }}</v-btn>
                <v-btn v-if="editor.mode === 'edit'" type="button" color="error" variant="text" :disabled="busy"
                    @click="confirmRemoval = true">{{ removalLabel }}</v-btn>
                <v-btn type="button" variant="text" :disabled="busy" @click="$emit('close')">Schließen</v-btn>
            </div>
        </template>
        <template v-else>
            <p>{{ editor.student.first_name }} {{ editor.student.last_name }} aus dieser Zusatzklasse entfernen?</p>
            <div class="matura-member-actions mt-2">
                <v-btn type="button" color="error" variant="flat" :disabled="busy" @click="remove">{{ removalLabel }}</v-btn>
                <v-btn type="button" variant="text" :disabled="busy" @click="confirmRemoval = false">Zurück</v-btn>
            </div>
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import axios from 'axios'
import {
    additionalStudentOptions, deleteAdditionalStudent, storeAdditionalStudent, updateAdditionalStudent,
} from '@/actions/App/Http/Controllers/Admin/MaturaController'
import { errorMessage } from './maturaFormat'

const props = defineProps({ sessionId: { type: Number, required: true }, editor: { type: Object, required: true }, classes: { type: Array, required: true } })
const emit = defineEmits(['close', 'saved', 'working'])
const classId = ref(props.editor.classId)
const firstName = ref(props.editor.student?.first_name ?? '')
const lastName = ref(props.editor.student?.last_name ?? '')
const sex = ref(props.editor.student?.sex ?? '')
const classField = ref(null)
const lastNameField = ref(null)
const importId = ref(null)
const query = ref('')
const candidates = ref([])
const searched = ref(false)
const busy = ref(false)
const error = ref('')
const confirmRemoval = ref(false)
const manual = computed(() => props.editor.mode === 'new' || props.editor.student?.manual === true)
const canSave = computed(() => props.editor.mode === 'link' ? importId.value !== null : !manual.value || Boolean(firstName.value.trim() && lastName.value.trim()))
const title = computed(() => {
    if (props.editor.mode === 'edit') return `${props.editor.student.last_name} ${props.editor.student.first_name} bearbeiten`
    return props.editor.mode === 'link' ? 'Vorhandenen Schüler zuordnen' : 'Schüler anlegen'
})
const actionLabel = computed(() => ({ new: 'Anlegen', link: 'Zuordnen', edit: 'Änderungen übernehmen' })[props.editor.mode])
const removalLabel = computed(() => manual.value ? 'Schüler löschen' : 'Zuordnung lösen')

onMounted(() => {
    if (props.editor.mode !== 'edit') return
    const field = manual.value ? lastNameField.value : classField.value
    field?.focus()
})

function clearOptions() {
    candidates.value = []
    importId.value = null
    searched.value = false
}

async function request(action) {
    if (busy.value) return
    busy.value = true
    error.value = ''
    emit('working', true)
    try {
        return await action()
    } catch (failure) {
        error.value = errorMessage(failure)
    } finally {
        busy.value = false
        emit('working', false)
    }
}

async function findOptions() {
    const term = query.value.trim()
    if (term.length < 2 || busy.value) return
    clearOptions()
    await request(async () => {
        const { data } = await axios.get(additionalStudentOptions.url(props.sessionId, { query: { query: term } }))
        candidates.value = data
        searched.value = true
    })
}

async function save() {
    if (!canSave.value) return
    const data = { class_id: classId.value }
    if (manual.value) Object.assign(data, { first_name: firstName.value.trim(), last_name: lastName.value.trim(), sex: sex.value || null })
    if (props.editor.mode === 'link') data.import116_id = importId.value
    const result = await request(() => props.editor.mode === 'edit'
        ? axios.patch(updateAdditionalStudent.url({ matura: props.sessionId, member: props.editor.student.member_id }), data)
        : axios.post(storeAdditionalStudent.url(props.sessionId), data))
    if (result) emit('saved', result.data, classId.value)
}

async function remove() {
    const result = await request(() => axios.delete(deleteAdditionalStudent.url({ matura: props.sessionId, member: props.editor.student.member_id })))
    if (result) emit('saved', result.data)
}
</script>

<style scoped>
.matura-member-form { padding: 10px 12px; border: 1px solid var(--admin-page-border, #e7e9ef); border-radius: 6px; }
.matura-member-fields, .matura-member-actions { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 6px 8px; }
.matura-member-field { display: flex; flex: 1 1 12rem; flex-direction: column; min-width: 0; gap: 4px; font-size: .875rem; }
.matura-member-field :is(input, select) { appearance: auto; width: 100%; min-height: 44px; padding: 4px 8px; border: 1px solid currentColor; border-radius: 4px; }
.matura-member-form .v-btn { min-height: 44px; max-width: 100%; text-transform: none; letter-spacing: normal; }
</style>

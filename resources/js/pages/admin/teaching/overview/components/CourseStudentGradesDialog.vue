<template>
    <v-dialog :model-value="true" :theme="colorScheme === 'navy' ? 'dark' : undefined"
        persistent max-width="540" aria-labelledby="course-student-grades-heading">
        <v-card :data-admin-color-scheme="colorScheme" class="course-student-grade-dialog">
            <v-card-title id="course-student-grades-heading" tag="h2">Noten erfassen</v-card-title>
            <v-card-subtitle>{{ student.last_name }}, {{ student.first_name }}</v-card-subtitle>
            <v-form @submit.prevent="save">
                <v-card-text class="d-flex flex-column ga-4">
                    <v-alert v-if="error" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
                    <fieldset v-for="group in groups" :key="group.grade" class="course-student-grade-fields">
                        <legend v-if="group.label" class="text-subtitle-2 mb-2">{{ group.label }}</legend>
                        <div>
                            <div class="text-caption">Semesternote</div>
                            <v-btn-toggle v-model="form[group.grade]" class="semester-grade-options" color="primary"
                                density="compact" variant="outlined" divided role="group" aria-label="Semesternote"
                                :disabled="saving">
                                <v-btn v-for="grade in semesterGrades" :key="grade" :value="grade"
                                    :aria-pressed="form[group.grade] === grade">{{ grade }}</v-btn>
                            </v-btn-toggle>
                            <div v-if="form[group.grade] && !semesterGrades.includes(form[group.grade])"
                                class="d-flex align-center flex-wrap ga-1 text-caption">
                                <span>Bisheriger Wert: {{ form[group.grade] }}</span>
                                <v-btn variant="text" size="small" class="text-none"
                                    :disabled="saving" @click="form[group.grade] = null">Entfernen</v-btn>
                            </div>
                        </div>
                        <v-select
                            v-if="showBehaviour"
                            v-model="form[group.behaviour]"
                            :items="behaviourGrades"
                            label="Verhaltensnote"
                            variant="outlined"
                            density="compact"
                            clearable
                            hide-details
                            :disabled="saving" />
                    </fieldset>
                </v-card-text>
                <v-card-actions class="px-4 pb-4">
                    <v-spacer />
                    <v-btn variant="text" height="44" class="text-none" :disabled="saving" @click="emit('close')">Abbrechen</v-btn>
                    <v-btn type="submit" color="primary" variant="flat" height="44" :loading="saving"
                        class="text-none" :disabled="saving || !Object.keys(changes).length">Speichern</v-btn>
                </v-card-actions>
            </v-form>
        </v-card>
    </v-dialog>
</template>

<script setup>
import axios from 'axios'
import { computed, reactive, ref } from 'vue'
import { updateStudentGrades } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { normalizeAdminTileColorScheme } from '@/helpers/adminTileColorScheme'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'

const props = defineProps({
    courseId: { type: Number, required: true },
    student: { type: Object, required: true },
    semesterCount: { type: Number, required: true },
    showBehaviour: Boolean,
})
const emit = defineEmits(['close'])
const courseStore = useCourseStore()
const adminStore = useAdminStore()
const colorScheme = computed(() => normalizeAdminTileColorScheme(adminStore.config?.user?.admin_tile_color_scheme))
const semesterGrades = ['1', '2', '3', '4', '5']
const behaviourGrades = [
    { title: 'Sehr zufriedenstellend (1)', value: 'Sehr zufriedenstellend' },
    { title: 'Zufriedenstellend (2)', value: 'Zufriedenstellend' },
    { title: 'Wenig zufriedenstellend (3)', value: 'Wenig zufriedenstellend' },
    { title: 'Nicht zufriedenstellend (4)', value: 'Nicht zufriedenstellend' },
]
const groups = props.semesterCount === 2 ? [
    { label: '1. Semester', grade: 'sem_1_grade', behaviour: 'behaviour_1_grade' },
    { label: '2. Semester', grade: 'sem_2_grade', behaviour: 'behaviour_2_grade' },
] : [{ grade: 'sem_grade', behaviour: 'behaviour_grade' }]
const fields = groups.flatMap(({ grade, behaviour }) => props.showBehaviour ? [grade, behaviour] : [grade])
const before = Object.fromEntries(fields.map((field) => [field, String(props.student[field] ?? '').trim() || null]))
const form = reactive({ ...before })
const changes = computed(() => Object.fromEntries(fields
    .map((field) => [field, form[field] ?? null])
    .filter(([field, value]) => value !== before[field])))
const saving = ref(false)
const error = ref('')

async function save() {
    if (saving.value || !Object.keys(changes.value).length) return

    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.patch(updateStudentGrades.url({
            course: props.courseId,
            courseStudent: props.student.course_student_id,
        }), { grades: changes.value })
        courseStore.applyStudentMetadata(props.courseId, props.student.id, data.data)
        emit('close')
    } catch (failure) {
        error.value = failure.response?.data?.message || 'Die Noten konnten nicht gespeichert werden.'
    } finally {
        saving.value = false
    }
}
</script>

<style scoped>
.course-student-grade-dialog {
    border: 1px solid var(--v4-line);
    border-radius: 12px;
    background: var(--v4-card);
    color: var(--v4-ink);
}

.course-student-grade-dialog .v-card-subtitle {
    white-space: normal;
    overflow-wrap: anywhere;
}

.course-student-grade-fields {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
    gap: 8px;
    min-width: 0;
    padding: 0;
    border: 0;
}

.semester-grade-options {
    display: flex;
    max-width: 230px;
}

.semester-grade-options .v-btn {
    flex: 1;
    min-width: 0;
    min-height: 36px;
    padding-inline: 6px;
}
</style>

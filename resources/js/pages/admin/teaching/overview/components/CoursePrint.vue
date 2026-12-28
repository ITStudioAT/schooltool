<template>
    <ItsGridBox variant="overview" color="primary" title="Druck" icon="mdi-printer-outline" class="w-100"
        :class="{ 'course-print-v4': v4Layout }">
        <div class="course-print-options">
            <v-card :rounded="v4Layout ? 'lg' : 'xl'" :variant="v4Layout ? 'outlined' : 'tonal'"
                :color="v4Layout ? undefined : 'primary'" class="pa-4">
                <div v-if="!v4Layout" class="text-overline text-primary mb-1">Option 1</div>
                <h2 id="course-print-performances" class="text-h6 mb-3">Leistungen drucken</h2>

                <v-radio-group v-model="print_scope" :inline="!v4Layout" color="primary" hide-details
                    aria-labelledby="course-print-performances" class="mb-3">
                    <v-radio label="Alle Schüler:innen" value="all" />
                    <v-radio label="Eine Schüler:in" value="single" />
                    <v-radio label="Alle Kurse" value="all-courses" />
                </v-radio-group>

                <v-select
                    v-if="print_scope === 'single'"
                    v-model="selected_course_student_id"
                    label="Schüler:in auswählen"
                    :items="studentOptions"
                    item-title="title"
                    item-value="value"
                    variant="outlined"
                    class="mb-3" />

                <p v-if="print_scope === 'all-courses'" class="text-body-2 text-medium-emphasis mb-3">
                    Alle Schüler:innen der Kurse im ausgewählten Schuljahr in einem PDF.
                </p>

                <div class="course-print-action d-flex" :class="{ 'justify-end': !v4Layout }">
                    <v-btn
                        color="primary"
                        variant="flat"
                        :min-height="v4Layout ? 44 : undefined"
                        prepend-icon="mdi-printer-outline"
                        :disabled="!canPrint"
                        @click="downloadPerformancesPdf">
                        Leistungen drucken
                    </v-btn>
                </div>
            </v-card>

            <v-card :rounded="v4Layout ? 'lg' : 'xl'" :variant="v4Layout ? 'outlined' : 'tonal'"
                :color="v4Layout ? undefined : 'primary'" class="pa-4" :class="{ 'mt-4': !v4Layout }">
                <div v-if="!v4Layout" class="text-overline text-primary mb-1">Option 2</div>
                <h2 id="course-print-grades" class="text-h6 mb-3">Noten drucken</h2>

                <div role="group" aria-labelledby="course-print-grades" :class="{ 'mb-3': v4Layout }">
                    <v-checkbox
                        v-for="option in gradeSemesterOptions"
                        :key="option.value"
                        v-model="grades_semesters"
                        :label="option.label"
                        :value="option.value"
                        color="primary"
                        hide-details
                        :density="v4Layout ? 'default' : 'compact'"
                        :class="{ 'mb-3': !v4Layout }" />
                </div>

                <div class="course-print-action d-flex" :class="{ 'justify-end': !v4Layout }">
                    <v-btn
                        color="primary"
                        variant="flat"
                        :min-height="v4Layout ? 44 : undefined"
                        prepend-icon="mdi-printer-outline"
                        :disabled="!canPrintGrades"
                        @click="downloadGradesPdf">
                        Noten drucken
                    </v-btn>
                </div>
            </v-card>
        </div>
    </ItsGridBox>
</template>

<script>
import { teachingSemesterCount } from '@/helpers/teachingSemester'
import { mapWritableState } from 'pinia'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'
import { allCoursePerformancesPdf, coursePerformancesPdf } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'

export default {
    components: { ItsGridBox },
    props: { v4Layout: Boolean },
    data() {
        return {
            print_scope: 'all',
            selected_course_student_id: null,
            grades_semesters: ['1', '2'],
        }
    },
    computed: {
        ...mapWritableState(useCourseStore, ['selected_course']),
        studentOptions() {
            const students = Array.isArray(this.selected_course?.students_info) ? this.selected_course.students_info : []
            return students
                .filter((student) => !!student?.course_student_id)
                .filter((student) => !student?.canceled_at && !student?.deleted_at)
                .map((student) => ({
                    title: `${student.last_name}, ${student.first_name}${student.schoolclass || student.class ? ` (${student.schoolclass || student.class})` : ''}`,
                    value: student.course_student_id,
                }))
        },
        canPrint() {
            if (!this.selected_course?.id) {
                return false
            }

            if (this.print_scope === 'single') {
                return !!this.selected_course_student_id
            }

            if (this.print_scope === 'all-courses') {
                return true
            }

            return this.studentOptions.length > 0
        },
        canPrintGrades() {
            return !!this.selected_course?.id && this.grades_semesters.length > 0 && this.studentOptions.length > 0
        },
        semesterCount() {
            return teachingSemesterCount(this.selected_course, this.selected_course?.teacher_teaching_schema)
        },
        hasTwoSemesters() {
            return this.semesterCount === 2
        },
        gradeSemesterOptions() {
            if (!this.hasTwoSemesters) {
                return [{ label: 'Semester', value: '1' }]
            }

            return [
                { label: 'Semester 1', value: '1' },
                { label: 'Semester 2', value: '2' },
            ]
        },
    },
    watch: {
        gradeSemesterOptions: {
            immediate: true,
            handler(options) {
                const allowedValues = options.map((option) => option.value)
                const selectedValues = this.grades_semesters.filter((semester) => allowedValues.includes(semester))

                this.grades_semesters = selectedValues.length ? selectedValues : allowedValues
            },
        },
        print_scope(value) {
            if (value !== 'single') {
                this.selected_course_student_id = null
                return
            }

            if (!this.selected_course_student_id) {
                this.selected_course_student_id = this.studentOptions[0]?.value ?? null
            }
        },
        studentOptions: {
            immediate: true,
            handler(options) {
                if (this.print_scope === 'single' && !this.selected_course_student_id) {
                    this.selected_course_student_id = options[0]?.value ?? null
                }
            },
        },
    },
    methods: {
        performancesPdfUrl() {
            if (this.print_scope === 'all-courses') {
                return allCoursePerformancesPdf.url()
            }

            const courseId = this.selected_course?.id
            if (!courseId) {
                return null
            }

            const query = this.print_scope === 'single' && this.selected_course_student_id
                ? { course_student_id: this.selected_course_student_id }
                : undefined

            return coursePerformancesPdf.url(courseId, query ? { query } : undefined)
        },
        downloadPerformancesPdf() {
            const url = this.performancesPdfUrl()
            if (!url || !this.canPrint) {
                return
            }

            window.open(url, '_blank', 'noopener')
        },
        downloadGradesPdf() {
            const courseId = this.selected_course?.id
            if (!courseId || !this.canPrintGrades) {
                return
            }

            const semesters = this.grades_semesters.sort().join(',')
            window.open(`/api/admin/teaching/courses/${courseId}/grades_pdf?semesters=${semesters}`, '_blank', 'noopener')
        },
    },
}
</script>

<style scoped>
.course-print-v4 {
    max-width: 52rem;
}

.course-print-v4 .course-print-options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr));
    gap: 12px;
}

.course-print-v4 .course-print-options > .v-card {
    display: flex;
    flex-direction: column;
}

.course-print-v4 .course-print-action {
    margin-top: auto;
}
</style>

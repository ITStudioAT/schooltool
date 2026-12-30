<template>
    <v-dialog v-model="isOpen" persistent :max-width="profileMode ? 880 : 700" scrollable
        :aria-label="student ? `Schülerdetails: ${student.last_name}, ${student.first_name}` : 'Schülerdetails'"
        @after-leave="restoreFocus">
        <v-card v-if="student" :class="{ 'student-notes-card--profile': profileMode }">
            <v-card-title class="student-notes-header">
                <div class="student-notes-identity">
                    <h2 class="student-notes-name">{{ student.last_name }}, {{ student.first_name }}</h2>
                    <v-btn v-if="studentEmail" variant="text" size="small" class="student-notes-email text-none px-0"
                        append-icon="mdi-content-copy" :aria-label="`E-Mail-Adresse kopieren: ${studentEmail}`"
                        data-testid="student-notes-email" @click="copyEmail(studentEmail)">{{ studentEmail }}</v-btn>
                    <span v-if="emailCopyMessage" class="student-notes-email-status" role="status">{{ emailCopyMessage }}</span>
                    <p v-if="profileMode && studentSubtitle" class="student-notes-subtitle">{{ studentSubtitle }}</p>
                    <div v-if="profileMode" class="student-notes-status-chips d-flex flex-wrap ga-1 mt-1">
                        <v-chip v-for="chip in statusChips" :key="chip.key" :color="chip.color" :variant="chip.variant"
                            size="small" :data-testid="`student-status-chip-${chip.key}`">{{ chip.label }}</v-chip>
                        <v-chip v-if="student.has_special_information" color="deep-purple" variant="tonal" size="small"
                            prepend-icon="mdi-shield-alert-outline" :disabled="saving"
                            @click="selectSection('special')">Besondere Informationen vorhanden</v-chip>
                    </div>
                </div>
                <v-btn v-if="student.course_student_id" variant="tonal" size="small" height="44"
                    class="student-notes-files text-none"
                    prepend-icon="mdi-folder-lock-outline" :disabled="saving" @click="openFiles(student)">
                    Zugehörige Dateien
                </v-btn>
                <v-btn icon="mdi-close" aria-label="Schließen" variant="text" size="small"
                    class="student-notes-close" :disabled="saving" @click="close" />
            </v-card-title>
            <nav v-if="profileMode" class="student-profile-nav" aria-label="Schülerdetails">
                <v-btn v-for="tab in profileTabs" :key="tab.value" color="primary"
                    class="student-profile-nav-button text-none"
                    :class="{ 'student-profile-nav-button--active': mainTab === tab.value }"
                    :variant="mainTab === tab.value ? 'flat' : 'text'" :prepend-icon="tab.icon"
                    :aria-pressed="mainTab === tab.value" :data-testid="`student-profile-tab-${tab.value}`"
                    :disabled="saving" @click="selectMainTab(tab.value)">{{ tab.title }}</v-btn>
                <v-btn v-for="item in sections" :key="item.value" color="primary" size="small"
                    class="student-profile-nav-button text-none"
                    :variant="mainTab === 'notes' && section === item.value ? 'flat' : 'text'"
                    :aria-pressed="mainTab === 'notes' && section === item.value"
                    :data-testid="`student-notes-section-${item.value}`"
                    :disabled="saving" @click="selectSection(item.value)">{{ item.title }}</v-btn>
            </nav>
            <v-card-text>
                <v-alert v-if="error" type="error" variant="tonal" class="mb-3" role="alert">{{ error }}</v-alert>
                <v-alert v-if="success" type="success" variant="tonal" class="mb-3" role="status">{{ success }}</v-alert>

                <div v-if="profileMode && mainTab === 'overview'" class="student-profile-overview"
                    data-testid="student-profile-overview">
                    <div class="student-profile-columns">
                        <section class="student-profile-group" aria-labelledby="student-profile-contact-heading">
                            <h3 id="student-profile-contact-heading" class="text-subtitle-1 font-weight-bold mb-2">Kontakt und Konto</h3>
                            <dl class="student-profile-details">
                                <div class="student-profile-row">
                                    <dt>Klasse</dt>
                                    <dd>{{ studentClassLabel || 'Keine Angabe' }}</dd>
                                </div>
                                <div v-if="studentPhone" class="student-profile-row">
                                    <dt>Telefon</dt>
                                    <dd>{{ studentPhone }}</dd>
                                </div>
                                <div v-if="showProfileBirth" class="student-profile-row" data-testid="student-profile-birth">
                                    <dt>Geburtsdatum</dt>
                                    <dd>{{ tableIdentityDetails && guardiansLoading ? 'Wird geladen …' : (studentBirthDetails || 'Keine Angabe') }}</dd>
                                </div>
                                <div v-if="showProfileLastLogin" class="student-profile-row" data-testid="student-profile-last-login">
                                    <dt>Letzte Anmeldung</dt>
                                    <dd>{{ lastLoginText }}</dd>
                                </div>
                            </dl>
                        </section>
                        <section class="student-profile-group" aria-labelledby="student-profile-attendance-heading">
                            <h3 id="student-profile-attendance-heading" class="text-subtitle-1 font-weight-bold mb-2">
                                {{ attendanceVisible ? 'Anwesenheit und Noten' : 'Noten' }}
                            </h3>
                            <dl class="student-profile-details">
                                <div v-if="attendanceVisible" class="student-profile-row" data-testid="student-profile-attendance">
                                    <dt>Anwesenheit</dt>
                                    <dd>{{ studentAttendanceText }}</dd>
                                </div>
                                <div v-for="grade in gradeDetails" :key="grade.label" class="student-profile-row">
                                    <dt>{{ grade.label }}</dt>
                                    <dd>{{ grade.value }}</dd>
                                </div>
                            </dl>
                            <p v-if="!gradeDetails.length" class="text-body-2 text-medium-emphasis mb-0">Keine Noten eingetragen.</p>
                        </section>
                    </div>
                    <section v-if="tableIdentityDetails && student.course_student_id" class="student-profile-group mt-4"
                        aria-labelledby="student-profile-guardians-heading">
                        <h3 id="student-profile-guardians-heading" class="text-subtitle-1 font-weight-bold mb-2">
                            Erziehungsberechtigte
                        </h3>
                        <p v-if="guardiansLoading" class="text-body-2 mb-0" role="status">Kontakte werden geladen …</p>
                        <p v-else-if="guardiansFailed" class="text-body-2 mb-0" role="status">Kontakte konnten nicht geladen werden.</p>
                        <p v-else-if="!guardians?.length" class="text-body-2 text-medium-emphasis mb-0">
                            Keine Kontaktdaten verfügbar.
                        </p>
                        <ul v-else class="student-profile-guardians">
                            <li v-for="(guardian, index) in guardians" :key="index">
                                <strong>{{ guardian.name || `Erziehungsberechtigte Person ${index + 1}` }}</strong>
                                <div v-if="guardian.email" class="d-flex align-center ga-1">
                                    <span>{{ guardian.email }}</span>
                                    <v-btn icon="mdi-content-copy" variant="text" size="small"
                                        :aria-label="`E-Mail-Adresse kopieren: ${guardian.email}`"
                                        @click="copyEmail(guardian.email)" />
                                </div>
                                <div v-for="phone in guardian.phones" :key="phone">{{ phone }}</div>
                            </li>
                        </ul>
                    </section>
                    <div v-if="studentEarlyWarnings.length" class="student-profile-warnings mt-4 pt-2">
                        <CourseStudentEarlyWarnings
                            :course-id="courseId" :membership-id="student.course_student_id || null"
                            :warnings="studentEarlyWarnings" :editable="canOpenPerformanceEntries"
                            @open="openEarlyWarningEntry" />
                    </div>
                </div>

                <section v-else-if="profileMode && mainTab === 'performance'" class="student-profile-performance"
                    data-testid="student-profile-performance">
                    <h3 class="text-subtitle-1 font-weight-bold mb-3">Leistungen</h3>
                    <CourseStudentPerformance
                        profile-timeline
                        :show-performances="true" :works-visible="worksVisible"
                        :hide-early-warnings="true" :open-entry="performanceOpenEntryHandler"
                        :student="student" :course="course"
                        :entries="performanceEntries" :behaviour-entries="performanceBehaviourEntries"
                        :works="performanceWorks" :evaluations="performanceEvaluations"
                        :grading-report="performanceGradingReport"
                        :show-calculated-grade="showCalculatedGrade"
                        :schema="selectedCourseSchema" :uses-entry-areas="usesEntryAreas"
                        :active-semester="profileActiveSemester"
                        :semester-two-start-date="profileSemesterTwoStartDate"
                        :semester-count="semesterCount" :schoolyear="schoolyear"
                        :loading="performanceLoading" :load-failed="performanceLoadFailed" />
                </section>

                <template v-else>
                <div v-if="!profileMode" class="student-notes-section-nav d-flex flex-wrap ga-2 mb-4"
                    aria-label="Information zum Studierenden auswählen">
                    <v-btn v-for="item in sections" :key="item.value" size="small"
                        :prepend-icon="item.icon" :variant="section === item.value ? 'flat' : 'tonal'"
                        color="primary" :disabled="saving" :aria-pressed="section === item.value"
                        :data-testid="`student-notes-section-${item.value}`"
                        @click="selectSection(item.value)">{{ item.title }}</v-btn>
                </div>

                <section v-if="section === 'comment'">
                    <h3 class="text-subtitle-1 mb-2">Kommentar zum Studierenden</h3>
                    <ItsRichTextEditor v-model="comment" :disabled="saving" class="student-notes-editor" />
                </section>
                <section v-if="section === 'special'">
                    <h3 class="text-subtitle-1 mb-2">Besondere Informationen</h3>
                    <p class="text-body-2 mb-3">Vertrauliche Hinweise, beispielsweise vom Klassenvorstand. Bitte nur schulisch notwendige Informationen festhalten. In der Übersicht erscheint nur eine Kennzeichnung, nicht der Inhalt.</p>
                    <v-progress-linear v-if="specialLoading" indeterminate class="mb-3" />
                    <v-btn v-if="!specialLoaded && !specialLoading" variant="tonal" class="student-notes-retry mb-3" @click="loadSpecialInformation">Erneut laden</v-btn>
                    <v-textarea v-model="specialInformation" label="Besondere Informationen" rows="5" counter="4096"
                        maxlength="4096" :disabled="saving || !specialLoaded" />
                    <p class="text-caption">Zum Entfernen das Feld leeren und speichern. Es wird keine Nachricht versendet.</p>
                </section>
                <section v-if="section === 'reminder'">
                    <h3 class="text-subtitle-1 mb-2">Erinnerung</h3>
                    <v-progress-linear v-if="reminderLoading" indeterminate class="mb-3" />
                    <v-alert v-if="reminderUnavailable" type="info" variant="tonal" class="mb-3">{{ reminderUnavailable }}</v-alert>
                    <v-textarea v-model="reminder.description" label="Woran soll erinnert werden?" rows="3"
                        counter="1024" maxlength="1024" :disabled="saving || !!reminderUnavailable" />
                    <v-text-field v-model="reminder.dueDate" label="Erinnern am" type="date" :disabled="saving || !!reminderUnavailable" />
                    <v-text-field v-model="reminder.dueTime" label="Uhrzeit (optional)" type="time" :disabled="saving || !!reminderUnavailable" />
                    <v-checkbox v-model="reminder.emailStudent" label="Schüler/in per E-Mail erinnern"
                        density="compact" hide-details :disabled="saving || !!reminderUnavailable" />
                    <v-checkbox v-model="reminder.emailTeacher" label="Lehrperson/Benutzer per E-Mail erinnern"
                        density="compact" hide-details :disabled="saving || !!reminderUnavailable" />
                    <p class="text-caption mb-3">E-Mails werden zum gewählten Termin an die ausgewählten Empfänger gesendet. Ohne Uhrzeit gilt der Tagesbeginn. Hinweise im Unterricht bleiben aktiv.</p>
                    <div v-for="entry in reminders" :key="entry.id" class="text-body-2 mb-2">
                        <v-icon size="16">mdi-bell-outline</v-icon>
                        {{ entry.description || entry.type }}<span v-if="entry.due_date"> · Erinnern am: {{ entry.due_date.slice(0, 10) }}<span v-if="entry.due_time"> um {{ entry.due_time.slice(0, 5) }}</span></span>
                        <span v-if="entry.done_date"> · Erledigt</span>
                        <v-btn icon="mdi-delete-outline" color="error" variant="text" size="x-small"
                            aria-label="Erinnerung entfernen" title="Erinnerung entfernen" :disabled="saving"
                            @click="removeEntry('reminder', entry)" />
                    </div>
                </section>
                <section v-if="section === 'star'">
                    <h3 class="text-subtitle-1 mb-2">Star für besondere Leistungen</h3>
                    <v-textarea v-model="starReason" label="Wofür erhält der Schüler / die Schülerin den Stern?"
                        rows="3" counter="1024" maxlength="1024" :disabled="saving" />
                    <v-text-field v-model="starDate" label="Datum" type="date" :disabled="saving" />
                    <div v-for="(star, index) in student.stars || []" :key="star.id || index" class="text-body-2 mb-2">
                        <v-icon color="amber-darken-2" size="18">mdi-star</v-icon>
                        {{ star.comment }} · {{ star.date }}
                        <v-btn icon="mdi-delete-outline" color="error" variant="text" size="x-small"
                            aria-label="Stern entfernen" title="Stern entfernen" :disabled="saving"
                            @click="removeEntry('star', star, index)" />
                    </div>
                </section>
                </template>
            </v-card-text>
            <v-card-actions class="student-notes-footer">
                <v-btn v-if="allowUndatedEntry" variant="tonal" color="primary" prepend-icon="mdi-plus"
                    :disabled="saving || !student.user_id || Boolean(student.canceled_at || student.deleted_at)"
                    aria-haspopup="dialog"
                    @click="requestUndatedEntry">
                    Neuer Eintrag
                </v-btn>
                <div class="student-notes-save-actions">
                    <v-btn :disabled="saving" variant="text" @click="close">Schließen</v-btn>
                    <v-btn v-if="!profileMode || mainTab === 'notes'" color="primary" variant="flat" :loading="saving" :disabled="!canSave" @click="save">
                        {{ section === 'star' ? 'Stern vergeben' : section === 'reminder' ? 'Erinnerung speichern' : 'Speichern' }}
                    </v-btn>
                </div>
            </v-card-actions>
        </v-card>
    </v-dialog>
    <CourseStudentFiles v-if="filesStudent && course?.id"
        :key="`${course.id}:${filesStudent.course_student_id}`"
        :course-id="course.id" :student="filesStudent" @close="filesStudent = null" />
</template>

<script>
import axios from 'axios'
import { defineAsyncComponent } from 'vue'
import CourseStudentFiles from './CourseStudentFiles.vue'
import CourseStudentPerformance from './CourseStudentPerformance.vue'
import CourseStudentEarlyWarnings from './CourseStudentEarlyWarnings.vue'
import { earlyWarningsByStudent } from './earlyWarningStorage'
import { studentLoginDates } from '@/actions/App/Http/Controllers/Admin/Teaching/TeachingCourseController'
import { parseLocalDate } from '@/helpers/date'
import { isInTeachingSemester, teachingSemesterCount } from '@/helpers/teachingSemester'
import { attendanceChecked, attendancePercentage, attendanceState } from '@/helpers/courseAttendance'
import { teachingWorksVisible } from '@/helpers/workOverview'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseBehaviourEntryStore } from '@/stores/admin/teaching/CourseBehaviourEntryStore'
import { useCourseStudentEntryStore } from '@/stores/admin/teaching/CourseStudentEntryStore'
import { useCourseStudentCategoryEvaluationStore } from '@/stores/admin/teaching/CourseStudentCategoryEvaluationStore'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'

export const studentNoteSections = [
    { value: 'comment', title: 'Kommentar', icon: 'mdi-comment-text-outline' },
    { value: 'reminder', title: 'Erinnerung', icon: 'mdi-bell-outline' },
    { value: 'star', title: 'Star', icon: 'mdi-star-outline' },
    { value: 'special', title: 'Besondere Informationen', icon: 'mdi-information-outline' },
]

const studentProfileTabs = [
    { value: 'overview', title: 'Übersicht', icon: 'mdi-view-grid-outline' },
    { value: 'performance', title: 'Leistungen', icon: 'mdi-school-outline' },
]

function today() {
    const date = new Date()
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

function hasInactiveAccount(student) {
    return [false, 0, '0'].includes(student?.is_active)
}

function isImportedStudent(student) {
    return Boolean(student?.import116_id) || String(student?.id || '').startsWith('import:')
}

export default {
    components: {
        CourseStudentFiles,
        CourseStudentPerformance,
        CourseStudentEarlyWarnings,
        ItsRichTextEditor: defineAsyncComponent(() => import('@/components/ItsRichTextEditor.vue')),
    },
    props: {
        course: { type: Object, default: null },
        allowUndatedEntry: Boolean,
        profileMode: { type: Boolean, default: false },
        activeSemester: { type: Number, default: 3 },
        semesterTwoStartDate: { type: String, default: null },
        profilePerformance: { type: Object, default: null },
        studentPresencePercentage: { type: Function, default: null },
        canOpenPerformanceEntries: { type: Boolean, default: false },
        tableIdentityDetails: { type: Object, default: null },
    },
    emits: ['create-undated-entry', 'load-performance', 'open-performance-entry'],
    data() {
        return {
            isOpen: false,
            selectedStudent: null,
            openTrigger: null,
            filesStudent: null,
            courseId: null,
            mainTab: 'overview',
            section: 'comment',
            saving: false,
            error: '',
            success: '',
            emailCopyMessage: '',
            comment: '',
            specialInformation: '',
            specialLoaded: false,
            specialLoading: false,
            reminderLoading: false,
            requestVersion: 0,
            lastLoginValue: '',
            lastLoginLoading: false,
            lastLoginFailed: false,
            lastLoginLoadedFor: '',
            tableIdentityRow: null,
            guardians: null,
            guardiansLoading: false,
            guardiansFailed: false,
            restoreFocusSuppressed: false,
            starReason: '',
            starDate: '',
            reminder: { description: '', dueDate: '', dueTime: '', emailStudent: false, emailTeacher: true },
            sections: studentNoteSections,
            profileTabs: studentProfileTabs,
        }
    },
    computed: {
        profileViewerId() {
            return useAdminStore().config?.user?.id
        },
        studentEmail() {
            return typeof this.student?.email === 'string' ? this.student.email.trim() : ''
        },
        student() {
            return this.course?.students_info?.find((student) => String(student.id) === String(this.selectedStudent?.id))
                || this.selectedStudent
        },
        studentClassLabel() {
            return String(this.student?.schoolclass || this.student?.class || '').trim()
        },
        studentPhone() {
            return String(this.student?.phone || '').trim()
        },
        studentSubtitle() {
            const courseTitle = String(this.course?.title || this.course?.name || '').trim()
            return [this.studentClassLabel, courseTitle].filter(Boolean).join(' · ')
        },
        statusChips() {
            const chips = []
            if (this.student?.canceled_at || this.student?.deleted_at) {
                chips.push({ key: 'canceled', label: 'Storniert', color: 'warning', variant: 'tonal' })
            }
            if (hasInactiveAccount(this.student)) {
                chips.push({ key: 'inactive', label: 'Konto inaktiv', color: 'warning', variant: 'outlined' })
            }
            if (!this.student?.user_id) {
                chips.push({
                    key: 'no-account',
                    label: isImportedStudent(this.student) ? 'Importiert · ohne Konto' : 'Ohne Benutzerkonto',
                    color: 'secondary',
                    variant: 'tonal',
                })
            }
            if (!chips.length) chips.push({ key: 'active', label: 'Aktiv', color: 'success', variant: 'tonal' })
            return chips
        },
        studentBirthDetails() {
            const details = this.tableIdentityDetails ? this.tableIdentityRow : this.student
            const birthDate = this.formatProfileDate(details?.birth_date)
            if (!birthDate) return ''
            const age = Number(details?.age)
            const hasAge = details?.age !== null && details?.age !== undefined && details?.age !== ''
                && Number.isFinite(age) && age >= 0
            return hasAge ? `${birthDate} · ${age} Jahre` : birthDate
        },
        showProfileBirth() {
            return this.tableIdentityDetails?.birthDetails ?? this.course?.teaching_show_student_age
        },
        showProfileLastLogin() {
            return this.tableIdentityDetails?.lastLogin ?? this.course?.teaching_show_student_last_login
        },
        lastLoginText() {
            if (this.tableIdentityDetails) {
                if (this.guardiansLoading) return 'Wird geladen …'
                if (this.guardiansFailed) return 'Konnte nicht geladen werden.'
                return this.tableIdentityRow?.login_at?.replace(/\s{2,}/, ', ') || 'Keine Angabe'
            }
            if (this.lastLoginLoading) return 'Wird geladen …'
            if (this.lastLoginFailed) return 'Konnte nicht geladen werden.'
            if (!this.student?.course_student_id) return 'Keine Kurszugehörigkeit'
            if (this.lastLoginValue) return this.lastLoginValue.replace(/\s{2,}/, ', ')
            return this.lastLoginLoadedFor ? 'Keine Anmeldung erfasst' : '—'
        },
        attendanceVisible() {
            return useAdminStore().config?.user?.teaching_show_attendance !== false
        },
        studentAttendanceText() {
            if (typeof this.studentPresencePercentage === 'function') {
                const value = this.studentPresencePercentage(this.student)
                return Number.isFinite(value) ? `${value} %` : '—'
            }
            const semester = this.semesterCount === 2 && [1, 2].includes(this.profileActiveSemester) ? this.profileActiveSemester : 3
            const boundary = this.profileSemesterTwoStartDate
            const dates = (Array.isArray(this.course?.course_dates) ? this.course.course_dates : [])
                .filter((courseDate) => !(Array.isArray(courseDate?.status) ? courseDate.status : []).some((status) => ['free', 'entfaellt'].includes(status)))
                .filter((courseDate) => isInTeachingSemester(courseDate?.date, semester, boundary))
            const values = dates.map((courseDate) => attendanceState(
                courseDate?.attendance && typeof courseDate.attendance === 'object' ? courseDate.attendance : {},
                this.student?.id,
                attendanceChecked(courseDate),
            ))
            const percentage = attendancePercentage(values)
            return percentage !== null && percentage !== undefined ? `${percentage} %` : '—'
        },
        gradeDetails() {
            const fields = this.semesterCount === 1
                ? [['Jahresnote', 'sem_grade'], ['1. Semester', 'sem_1_grade'], ['2. Semester', 'sem_2_grade']]
                : [['1. Semester', 'sem_1_grade'], ['2. Semester', 'sem_2_grade'], ['Jahresnote', 'sem_grade']]
            const behaviour = [
                ['Verhalten 1. Semester', 'behaviour_1_grade'],
                ['Verhalten 2. Semester', 'behaviour_2_grade'],
                ['Verhalten gesamt', 'behaviour_grade'],
            ]
            return [...fields, ...behaviour]
                .map(([label, field]) => ({ label, value: String(this.student?.[field] ?? '').trim() }))
                .filter((item) => item.value !== '')
        },
        schoolyear() {
            return useAdminStore().config?.selected_schoolyear || null
        },
        worksVisible() {
            return teachingWorksVisible(useAdminStore().config)
        },
        selectedCourseSchema() {
            const courseSchema = this.course?.teacher_teaching_schema
            if (courseSchema?.id) return courseSchema
            const schemaId = this.course?.teaching_schema_id
            return schemaId ? useTeachingStore().schemaById(schemaId) || courseSchema || null : courseSchema || null
        },
        semesterCount() {
            return teachingSemesterCount(this.course, this.selectedCourseSchema)
        },
        profileActiveSemester() {
            return Number(this.activeSemester) || 1
        },
        profileSemesterTwoStartDate() {
            return this.semesterTwoStartDate || this.schoolyear?.sem_2_start
                || useAdminStore().config?.user?.teaching_count_for_semester_2_date || null
        },
        usesEntryAreas() {
            return Boolean(useCourseStore().uses_entry_areas_for_grading_schema && this.course?.teaching_entry_area?.id)
        },
        showCalculatedGrade() {
            if (!this.course?.id || useTeachingStore().settings?.teaching_calculations_enabled === false) return false
            const settings = useTeachingStore().settings
            return (settings?.teaching_show_calculated_grade_by_course?.[this.course.id]
                ?? settings?.teaching_show_calculated_grade) === true
        },
        performanceEntries() {
            return this.profilePerformance?.entries || useCourseStudentEntryStore().courseEntries || []
        },
        performanceBehaviourEntries() {
            return this.profilePerformance?.behaviourEntries || useCourseBehaviourEntryStore().courseEntries || []
        },
        performanceWorks() {
            return this.profilePerformance?.works || useCourseWorkStore().courseWorks || []
        },
        performanceEvaluations() {
            return this.profilePerformance?.evaluations || useCourseStudentCategoryEvaluationStore().evaluations || []
        },
        performanceGradingReport() {
            return this.profilePerformance?.gradingReport || null
        },
        performanceLoading() {
            return Boolean(this.profilePerformance?.loading)
        },
        performanceLoadFailed() {
            return Boolean(this.profilePerformance?.loadFailed)
        },
        studentEarlyWarnings() {
            if (!this.profileMode || !this.course?.id) return []
            const userId = this.student?.user_id || this.student?.resolved_user_id
            if (!userId) return []
            return earlyWarningsByStudent(this.performanceEntries, this.course, 3, null, this.schoolyear).get(String(userId)) || []
        },
        performanceOpenEntryHandler() {
            if (!this.canOpenPerformanceEntries || !this.student?.user_id || this.student?.canceled_at || this.student?.deleted_at) return null
            return this.handlePerformanceOpen
        },
        reminderUnavailable() {
            if (!this.student?.user_id) return 'Erinnerungen sind erst verfügbar, wenn ein Benutzerkonto zugeordnet ist.'
            return ''
        },
        reminders() {
            return useCourseBehaviourEntryStore().courseEntries.filter((entry) =>
                String(entry.teaching_course_id) === String(this.courseId)
                && String(entry.user_id) === String(this.student?.user_id) && entry.kind === 'notification',
            )
        },
        canSave() {
            if (this.saving || !this.student || !this.isOpen) return false
            if (this.profileMode && this.mainTab !== 'notes') return false
            if (this.section === 'special') return this.specialLoaded && !this.specialLoading && this.specialInformation.length <= 4096
            if (this.section === 'reminder') return !this.reminderLoading && !this.reminderUnavailable && !!this.reminder.dueDate
                && !!this.reminder.description.trim() && this.reminder.description.length <= 1024
            if (this.section === 'star') return !!this.starReason.trim() && this.starReason.length <= 1024 && !!this.starDate
            return true
        },
    },
    watch: {
        'course.id'() {
            this.reset()
        },
        profileViewerId() {
            this.reset()
        },
    },
    beforeUnmount() {
        this.reset()
    },
    methods: {
        openFiles(student) {
            if (this.saving || !student?.course_student_id || !this.course?.id) return

            this.filesStudent = student
        },
        async copyEmail(email) {
            if (!email) return
            const version = this.requestVersion
            this.emailCopyMessage = ''
            try {
                await navigator.clipboard.writeText(email)
                if (version === this.requestVersion) this.emailCopyMessage = 'E-Mail-Adresse kopiert.'
            } catch {
                if (version === this.requestVersion) this.emailCopyMessage = 'E-Mail-Adresse konnte nicht kopiert werden.'
            }
        },
        open(student, section = 'comment', trigger = null) {
            if (this.saving || !this.course?.id || !student) return
            this.restoreFocusSuppressed = false
            this.reset()
            this.openTrigger = trigger
            this.courseId = this.course.id
            this.selectedStudent = { ...student }
            this.comment = student.comment || ''
            this.starReason = ''
            this.starDate = today()
            this.reminder = { description: '', dueDate: today(), dueTime: '', emailStudent: false, emailTeacher: true }
            const noteSection = studentNoteSections.some((item) => item.value === section) ? section : 'comment'
            this.section = noteSection
            this.mainTab = this.profileMode
                ? (studentNoteSections.some((item) => item.value === section) ? 'notes' : section === 'performance' ? 'performance' : 'overview')
                : 'notes'
            this.isOpen = true
            if (this.mainTab === 'notes') this.selectSection(this.section)
            else this.requestProfileData()
        },
        restoreFocus() {
            if (this.isOpen) return
            if (this.restoreFocusSuppressed) {
                this.restoreFocusSuppressed = false
                this.openTrigger = null
                return
            }
            this.openTrigger?.focus({ preventScroll: true })
            this.openTrigger = null
        },
        reset() {
            this.requestVersion++
            this.emailCopyMessage = ''
            this.isOpen = false
            this.selectedStudent = null
            this.filesStudent = null
            this.specialInformation = ''
            this.specialLoaded = false
            this.specialLoading = false
            this.reminderLoading = false
            this.lastLoginValue = ''
            this.lastLoginLoading = false
            this.lastLoginFailed = false
            this.lastLoginLoadedFor = ''
            this.tableIdentityRow = null
            this.guardians = null
            this.guardiansLoading = false
            this.guardiansFailed = false
            this.mainTab = 'overview'
            this.error = ''
            this.success = ''
        },
        close() {
            if (!this.saving) this.reset()
        },
        closeForEntryDialog() {
            if (this.saving) return
            this.restoreFocusSuppressed = true
            this.close()
        },
        formatProfileDate(value) {
            if (!value) return ''
            const date = parseLocalDate(value)
            return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        requestProfileData() {
            if (!this.profileMode || !this.isOpen || !this.courseId) return
            this.$emit('load-performance')
            if (!this.tableIdentityDetails && this.showProfileLastLogin) this.loadStudentLastLogin()
            if (this.tableIdentityDetails && this.mainTab === 'overview') this.loadTableProfileDetails()
        },
        async loadTableProfileDetails() {
            const courseId = this.courseId
            const membershipId = this.student?.course_student_id
            const viewerId = this.profileViewerId
            if (!membershipId || this.guardiansLoading || this.guardians !== null) return

            const version = this.requestVersion
            const isCurrent = () => version === this.requestVersion && viewerId === this.profileViewerId
                && String(this.course?.id) === String(courseId) && String(this.student?.course_student_id) === String(membershipId)
            this.guardiansLoading = true
            this.guardiansFailed = false
            try {
                const { data: { data } } = await axios.get(studentLoginDates.url(courseId, {
                    query: {
                        ...(this.showProfileBirth ? { table_birth_details: 1 } : {}),
                        ...(this.showProfileLastLogin ? { table_last_login: 1 } : {}),
                        table_guardians: 1,
                        course_student_id: membershipId,
                    },
                }))
                if (!isCurrent()) return
                if (String(data?.course_id) !== String(courseId) || !Array.isArray(data?.students)) {
                    this.guardiansFailed = true
                    return
                }
                this.tableIdentityRow = data.students.find(row => String(row?.course_student_id) === String(membershipId)) ?? null
                this.guardians = this.tableIdentityRow?.guardians ?? []
            } catch {
                if (isCurrent()) this.guardiansFailed = true
            } finally {
                if (isCurrent()) this.guardiansLoading = false
            }
        },
        async loadStudentLastLogin() {
            const courseId = this.courseId
            const membershipId = this.student?.course_student_id
            if (!this.isOpen || !courseId || !membershipId || !this.course?.teaching_show_student_last_login) return
            const key = `${courseId}:${membershipId}`
            if (this.lastLoginLoading || this.lastLoginLoadedFor === key) return

            const version = this.requestVersion
            this.lastLoginLoading = true
            this.lastLoginFailed = false
            try {
                const response = await axios.get(studentLoginDates.url({ course: courseId }, { query: { course_student_id: membershipId } }))
                if (version !== this.requestVersion || String(this.courseId) !== String(courseId)
                    || String(this.student?.course_student_id) !== String(membershipId)) return
                const data = response?.data?.data
                if (String(data?.course_id) !== String(courseId) || !Array.isArray(data?.logins)) {
                    this.lastLoginFailed = true
                    return
                }
                const row = data.logins.find((item) => String(item?.course_student_id) === String(membershipId))
                this.lastLoginValue = typeof row?.login_at === 'string' ? row.login_at.trim() : ''
                this.lastLoginLoadedFor = key
            } catch {
                if (version === this.requestVersion && String(this.student?.course_student_id) === String(membershipId)) {
                    this.lastLoginFailed = true
                }
            } finally {
                if (version === this.requestVersion) this.lastLoginLoading = false
            }
        },
        selectMainTab(tab) {
            if (!studentProfileTabs.some((item) => item.value === tab) || this.saving || !this.profileMode) return
            this.mainTab = tab
            this.error = ''
            this.success = ''
            this.requestProfileData()
        },
        requestUndatedEntry(event) {
            if (!this.profileMode) {
                this.$emit('create-undated-entry', this.student, event.currentTarget)
                return
            }
            const student = this.student
            const trigger = this.openTrigger
            const profileSection = this.mainTab === 'notes' ? this.section : this.mainTab
            this.closeForEntryDialog()
            this.$nextTick(() => this.$emit('create-undated-entry', student, trigger, profileSection))
        },
        handlePerformanceOpen(student, entryRef, event) {
            if (!this.canOpenPerformanceEntries || !entryRef?.id) return
            this.$emit('open-performance-entry', student, { source: entryRef.source, id: entryRef.id }, event?.currentTarget || this.openTrigger)
        },
        openEarlyWarningEntry(entry) {
            if (!this.canOpenPerformanceEntries || !entry?.id) return
            this.$emit('open-performance-entry', this.student, { source: 'assessment', id: entry.id }, this.openTrigger)
        },
        async selectSection(section) {
            if (!studentNoteSections.some((item) => item.value === section)) return
            if (this.profileMode) this.mainTab = 'notes'
            this.section = section
            this.error = ''
            this.success = ''
            if (section === 'special' && !this.specialLoaded && !this.specialLoading) await this.loadSpecialInformation()
            if (section === 'reminder' && !this.reminderLoading) {
                const version = this.requestVersion
                this.reminderLoading = true
                try {
                    const result = await useCourseBehaviourEntryStore().indexByCourse(this.courseId)
                    if (!result && version === this.requestVersion) this.error = 'Bestehende Erinnerungen konnten nicht geladen werden.'
                } finally {
                    if (version === this.requestVersion) this.reminderLoading = false
                }
            }
        },
        specialInformationUrl() {
            return `/api/admin/teaching/courses/${this.courseId}/students/${this.student.course_student_id}/special-information`
        },
        async loadSpecialInformation() {
            if (!this.student?.course_student_id) {
                this.error = 'Bitte den Unterricht neu laden, bevor besondere Informationen bearbeitet werden.'
                return
            }
            const version = this.requestVersion
            this.specialLoading = true
            this.error = ''
            try {
                const response = await axios.get(this.specialInformationUrl())
                if (version !== this.requestVersion) return
                this.specialInformation = response.data.data.special_information || ''
                this.specialLoaded = true
            } catch {
                if (version === this.requestVersion) this.error = 'Besondere Informationen konnten nicht geladen werden.'
            } finally {
                if (version === this.requestVersion) this.specialLoading = false
            }
        },
        async removeEntry(section, entry, index) {
            if (this.saving || !this.isOpen || !this.student) return
            if (section === 'reminder' && !this.reminders.includes(entry)) return
            if (section === 'star' && this.student.stars?.[index] !== entry) return
            if (!['reminder', 'star'].includes(section)) return
            this.saving = true
            this.error = ''
            this.success = ''
            const version = this.requestVersion
            try {
                const result = section === 'reminder'
                    ? await useCourseBehaviourEntryStore().destroy(entry.id)
                    : await useCourseStore().updateStudentMetadata(this.courseId, this.student.id, {
                        stars: this.student.stars.filter((star, starIndex) => starIndex !== index),
                    })
                if (version !== this.requestVersion) return
                if (!result) {
                    this.error = 'Entfernen fehlgeschlagen. Der Eintrag bleibt erhalten.'
                    return
                }
                this.success = section === 'star' ? 'Stern entfernt.' : 'Erinnerung entfernt.'
            } catch {
                if (version === this.requestVersion) this.error = 'Entfernen fehlgeschlagen. Der Eintrag bleibt erhalten.'
            } finally {
                this.saving = false
            }
        },
        async save() {
            if (!this.canSave) return
            this.saving = true
            this.error = ''
            this.success = ''
            const version = this.requestVersion
            const courseId = this.courseId
            const student = this.student
            const section = this.section
            const courseStore = useCourseStore()
            try {
                let result
                if (section === 'special') {
                    const response = await axios.put(this.specialInformationUrl(), { special_information: this.specialInformation.trim() })
                    result = response.data
                    courseStore.applyStudentMetadata(courseId, student.id, { has_special_information: response.data.data.has_special_information })
                } else if (section === 'reminder') {
                    result = await useCourseBehaviourEntryStore().store({
                        teaching_course_id: courseId,
                        user_id: student.user_id,
                        kind: 'notification',
                        description: this.reminder.description.trim(),
                        date: today(),
                        is_due: !!this.reminder.dueDate,
                        due_date: this.reminder.dueDate || null,
                        due_time: this.reminder.dueTime || null,
                        remind_student_by_email: this.reminder.emailStudent === true,
                        remind_teacher_by_email: this.reminder.emailTeacher !== false,
                        is_done: false,
                        done_date: null,
                    })
                } else {
                    const changes = section === 'star'
                        ? { stars: [...(student.stars || []), { id: crypto.randomUUID(), value: 1, comment: this.starReason.trim(), date: this.starDate }] }
                        : { comment: this.comment }
                    result = await courseStore.updateStudentMetadata(courseId, student.id, changes)
                }
                if (version !== this.requestVersion) return
                if (!result) {
                    this.error = 'Speichern fehlgeschlagen. Deine Eingabe bleibt erhalten.'
                    return
                }
                if (section === 'star') this.starReason = ''
                if (section === 'reminder') this.reminder = { description: '', dueDate: today(), dueTime: '', emailStudent: false, emailTeacher: true }
                this.reset()
            } catch {
                if (version === this.requestVersion) this.error = 'Speichern fehlgeschlagen. Deine Eingabe bleibt erhalten.'
            } finally {
                this.saving = false
            }
        },
    },
}
</script>

<style scoped>
.student-notes-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    grid-template-areas: 'identity files close';
    gap: 4px 8px;
    align-items: start;
    white-space: normal;
}

.student-notes-identity {
    grid-area: identity;
    min-width: 0;
}

.student-notes-name {
    font-size: 1.125rem;
    font-weight: 700;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.student-notes-card--profile .student-notes-header {
    padding: 16px 24px;
    background: rgba(var(--v-theme-primary), 0.045);
}

.student-notes-card--profile .student-notes-name {
    font-size: 1.25rem;
}

.student-notes-header :deep(.v-btn) {
    font-size: 0.875rem;
    letter-spacing: normal;
}

.student-notes-header :deep(.v-icon) {
    font-size: 1.125rem;
}

.student-notes-header .student-notes-email {
    max-width: 100%;
    height: auto;
    font-size: 0.8125rem;
    font-weight: 400;
}

.student-notes-email-status {
    display: block;
    font-size: 0.75rem;
    font-weight: 400;
    line-height: 1.4;
}

.student-notes-email :deep(.v-btn__content) {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
    text-align: left;
}

.student-notes-files {
    grid-area: files;
    justify-self: start;
}

.student-notes-close {
    grid-area: close;
    width: 44px;
    height: 44px;
}

.student-notes-editor :deep(.v-btn-group) {
    flex-shrink: 0;
    height: 36px;
}

.student-notes-editor :deep(.v-btn-group .v-btn) {
    min-height: 36px;
}

.student-notes-editor :deep(.v-btn-group .v-btn--icon) {
    width: 36px;
    padding: 0;
}

.student-notes-subtitle {
    margin: 4px 0 0;
    font-size: 0.875rem;
    font-weight: 400;
    color: rgba(var(--v-theme-on-surface), 0.76);
    overflow-wrap: anywhere;
}

.student-profile-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    padding: 8px 24px;
    border-block: 1px solid rgba(var(--v-theme-on-surface), 0.14);
    background: rgba(var(--v-theme-on-surface), 0.025);
}

.student-profile-nav-button {
    min-height: 44px;
    height: auto;
    padding-inline: 9px;
}

.student-profile-nav-button--active {
    font-weight: 600;
}

.student-profile-columns {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.student-profile-group {
    min-width: 0;
}

.student-profile-group + .student-profile-group {
    border-inline-start: 1px solid rgba(var(--v-theme-on-surface), 0.14);
    padding-inline-start: 20px;
}

.student-profile-details {
    margin: 0;
}

.student-profile-guardians {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
    gap: 12px 24px;
    list-style: none;
    margin: 0;
    padding: 0;
    overflow-wrap: anywhere;
}

.student-profile-row {
    margin-block-end: 10px;
}

.student-profile-row:last-child {
    margin-block-end: 0;
}

.student-profile-row dt {
    font-size: 0.8125rem;
    line-height: 1.4;
    color: rgba(var(--v-theme-on-surface), 0.72);
}

.student-profile-row dd {
    margin: 0;
    font-weight: 500;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.student-profile-warnings {
    border-top: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

.student-notes-footer {
    flex-wrap: wrap;
}

.student-notes-footer .v-btn,
.student-notes-section-nav .v-btn,
.student-notes-retry {
    min-height: 44px;
}

.student-notes-save-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    column-gap: 4px;
    row-gap: 4px;
    margin-inline-start: auto;
}

@media (max-width: 600px) {
    .student-notes-card--profile .student-notes-header {
        padding-inline: 16px;
    }

    .student-profile-nav {
        padding-inline: 16px;
    }

    .student-profile-columns {
        grid-template-columns: minmax(0, 1fr);
    }

    .student-profile-group + .student-profile-group {
        border-inline-start: 0;
        padding-inline-start: 0;
        padding-block-start: 12px;
        border-block-start: 1px solid rgba(var(--v-theme-on-surface), 0.14);
    }
}

@media (max-width: 480px) {
    .student-profile-nav-button {
        min-width: 0;
        padding-inline: 8px;
    }

    .student-profile-nav-button :deep(.v-btn__prepend) {
        display: none;
    }
}

@media (max-width: 600px) {
    .student-notes-header {
        grid-template-columns: minmax(0, 1fr) auto;
        grid-template-areas: 'identity close' 'files files';
    }
}
</style>

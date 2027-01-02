<template>
    <v-container
        fluid
        class="teaching-page ma-0 w-100"
        :class="{
            'teaching-page--v4-layout pa-0': v4TeachingTable || v4TeachingSection,
            'teaching-page--v4-workspace': v4TeachingWorkspace,
            'teaching-page--v4-table': v4TeachingTable,
            'teaching-page--v4-course': v4TeachingCourse,
            'teaching-page--curricula': main_action === 'curricula',
            'pa-2': !v4TeachingTable && !v4TeachingSection,
            'teaching-page--v4-mobile-navigation': showV4MobileNavigation,
        }">
        <AdminPageHeader
            v-if="!v4TeachingWorkspace && !isCurriculumDetail"
            :context-only="v4TeachingSection"
            single-line-account
            class="mb-3"
            :location="teachingHeaderTitle"
            :context-label="teacherCoursesLabel"
            :status-label="teacherMetricsLabel"
            status-icon="mdi-account-group-outline" />

        <Transition name="teaching-chrome" :css="animateTeachingChrome">
            <div v-if="!isCurriculumDetail" class="teaching-chrome">
                <div class="teaching-chrome__body">
                    <details class="teaching-context mb-3" aria-label="Unterricht und Schuljahr">
                        <summary class="teaching-context__toggle">Unterricht und Schuljahr</summary>
                        <div class="teaching-context__body">
                            <div class="teaching-context__items">
                                <div v-for="item in headerStatusItems" :key="item.key" class="teaching-context__item">
                                    <v-icon :icon="item.icon" size="17" />
                                    <span>{{ item.text }}</span>
                                </div>
                                <div v-if="!lessonStatusNote" class="teaching-context__empty">
                                    <v-icon icon="mdi-calendar-clock" size="17" />
                                    <span>{{ lessonAvailabilityLabel }}</span>
                                </div>
                                <template v-if="v4TeachingWorkspace">
                                    <div v-if="teacherCoursesLabel" class="teaching-context__item">
                                        <v-icon icon="mdi-book-open-variant-outline" size="17" />
                                        <span>{{ teacherCoursesLabel }}</span>
                                    </div>
                                    <div v-if="teacherMetricsLabel" class="teaching-context__item">
                                        <v-icon icon="mdi-account-group-outline" size="17" />
                                        <span>{{ teacherMetricsLabel }}</span>
                                    </div>
                                </template>
                            </div>
                            <div class="teaching-context__progress">
                                <div class="teaching-context__progress-heading">
                                    <v-icon icon="mdi-chart-timeline-variant-shimmer" size="19" />
                                    <div class="teaching-context__metrics">
                                        <div class="teaching-context__progress-label">{{ schoolyearProgressLabel }}</div>
                                        <div class="teaching-context__semester">{{ currentSemesterProgressLabel || 'Semesterfortschritt nicht verfügbar' }}</div>
                                        <div v-for="period in courseUnitCounts?.periods" :key="period.label" class="teaching-context__course-period"
                                            :title="[
                                                `${period.past} beendet · ${period.future} bevorstehend`,
                                                `Unterrichtseinheiten laut Kursplan · ${selectedSchoolyearLabel}`,
                                                period.unknown ? `${period.unknown} ohne vollständige Uhrzeit` : '',
                                                courseUnitCounts.note,
                                            ].filter(Boolean).join(' · ')">
                                            {{ period.label }}:
                                            <strong aria-hidden="true"><span class="teaching-context__count--past">{{ period.past }}</span>/<span class="teaching-context__count--future">{{ period.future }}</span></strong>
                                            <span class="d-sr-only">{{ period.past }} beendet, {{ period.future }} bevorstehend</span>
                                        </div>
                                    </div>
                                </div>
                                <div v-if="schoolyearStats" class="teaching-context__progress-track">
                                    <v-progress-linear
                                        :model-value="schoolyearStats.progress"
                                        :aria-label="schoolyearProgressLabel"
                                        color="#86efac"
                                        bg-color="#ef4444"
                                        :bg-opacity="0.62"
                                        height="9"
                                        rounded
                                        rounded-bar />
                                    <span v-if="schoolyearSemesterStartProgress !== null"
                                        class="teaching-context__progress-marker"
                                        :style="{ left: `${schoolyearSemesterStartProgress}%` }"
                                        aria-label="Beginn des 2. Semesters"
                                        title="Beginn des 2. Semesters"></span>
                                </div>
                            </div>
                        </div>
                    </details>
                </div>
            </div>
        </Transition>

        <TeachingDueReminders />

        <Transition name="teaching-chrome" :css="animateTeachingChrome">
            <div v-if="showV4MobileNavigation" class="teaching-chrome teaching-chrome--mobile">
                <div class="teaching-chrome__body">
                    <v-sheet class="teaching-nav teaching-nav--v4-mobile mb-2">
                        <v-btn
                            ref="mobileNavigationTrigger"
                            block
                            variant="text"
                            class="teaching-nav__mobile-trigger text-none"
                            :disabled="isNavigationLocked"
                            :prepend-icon="mobileNavigationItem.icon"
                            :append-icon="mobileNavigationOpen ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                            :aria-label="`Unterrichtsnavigation: ${mobileNavigationItem.label}`"
                            :aria-expanded="mobileNavigationOpen"
                            aria-controls="teaching-mobile-sections"
                            @click="mobileNavigationOpen = !mobileNavigationOpen">
                            {{ mobileNavigationItem.label }}
                        </v-btn>
                        <div
                            v-show="mobileNavigationOpen"
                            id="teaching-mobile-sections"
                            class="teaching-nav__mobile-options"
                            role="group"
                            aria-label="Unterrichtsbereiche"
                            @keydown.esc.stop.prevent="closeMobileNavigation">
                            <v-btn
                                v-for="item in visibleNavigationItems"
                                :key="item.key"
                                block
                                min-height="40"
                                class="text-none"
                                :variant="activeNavigationKey === item.key ? 'tonal' : 'text'"
                                :prepend-icon="item.icon"
                                :aria-pressed="activeNavigationKey === item.key"
                                :disabled="isNavigationLocked"
                                @click="selectMobileNavigation(item.key)">
                                {{ item.label }}
                            </v-btn>
                        </div>
                    </v-sheet>
                </div>
            </div>
        </Transition>

        <Transition name="teaching-chrome" :css="animateTeachingChrome">
            <div v-if="!isCurriculumDetail && !showV4MobileNavigation && !selected_course && !v4TeachingCourse && main_action !== 'administration'" class="teaching-chrome">
                <div class="teaching-chrome__body">
                    <v-sheet class="teaching-nav mb-2" :class="{ 'is-locked': isNavigationLocked }">
                        <v-btn-toggle
                            :model-value="activeNavigationKey"
                            mandatory
                            divided
                            color="primary"
                            class="teaching-nav__buttons"
                            :disabled="isNavigationLocked"
                            @update:model-value="handleNavigation">
                            <v-btn
                                v-for="item in visibleNavigationItems"
                                :key="item.key"
                                :data-testid="`teaching-nav-${item.key}`"
                                :value="item.key"
                                :prepend-icon="item.icon"
                                :aria-pressed="activeNavigationKey === item.key"
                                class="teaching-nav__button"
                                :class="{ 'teaching-nav__button--admin': item.key === 'administration' }"
                                :disabled="isNavigationLocked">
                                <span class="teaching-nav__button-title">{{ item.label }}</span>
                            </v-btn>
                        </v-btn-toggle>
                    </v-sheet>
                </div>
            </div>
        </Transition>

        <TeacherAdministration
            v-if="main_action === 'administration' && canManageTeachingAdministration"
            :v4-layout="v4TeachingSection"
            :navigation-locked="isNavigationLocked">
            <template #navigation="{ panels, selectedPanel, activatePanel, hasMissingSchoolHours }">
                <v-sheet
                    class="teaching-nav teaching-section-nav mb-2"
                    :class="{ 'is-locked': isNavigationLocked }"
                    tag="section"
                    aria-label="Unterrichtsverwaltung"
                    data-testid="teaching-administration-nav">
                    <v-btn-toggle
                        :model-value="selectedPanel"
                        mandatory
                        divided
                        color="primary"
                        class="teaching-section-nav__group"
                        :disabled="isNavigationLocked"
                        @update:model-value="activatePanel">
                        <v-btn
                            v-for="panel in panels"
                            :key="panel.id"
                            :value="panel.id"
                            :prepend-icon="panel.icon"
                            :aria-pressed="selectedPanel === panel.id"
                            :data-testid="`teaching-administration-${panel.id}`"
                            :disabled="isNavigationLocked"
                            class="teaching-section-nav__button">
                            <span class="teaching-section-nav__label">{{ panel.label }}</span>
                            <span v-if="panel.id === 'school_hours' && hasMissingSchoolHours" class="ml-2 text-error font-weight-black" aria-label="Keine Schulstunden vorhanden">!</span>
                        </v-btn>
                    </v-btn-toggle>
                    <v-btn-toggle v-if="!showV4MobileNavigation" :model-value="main_action" mandatory color="primary" class="teaching-nav__return" :disabled="isNavigationLocked">
                        <v-btn
                            value="overview"
                            prepend-icon="mdi-school-outline"
                            class="teaching-section-nav__button"
                            data-testid="teaching-administration-back"
                            :disabled="isNavigationLocked"
                            @click="handleNavigation('overview')">
                            <span class="teaching-section-nav__label">Unterricht</span>
                        </v-btn>
                    </v-btn-toggle>
                </v-sheet>
            </template>
        </TeacherAdministration>

        <div
            v-if="main_action !== 'administration'"
            :class="v4TeachingWorkspace ? 'teaching-panel' : 'teaching-panel--legacy'">
            <v-sheet
                v-if="main_action === 'overview' && !v4TeachingCourse"
                rounded="xl"
                class="teaching-subnav mb-2"
                :class="{ 'is-locked': isNavigationLocked || isStudentDetailActive }">
                <div class="teaching-subnav__inner">
                    <div class="teaching-subnav__courses">
                        <div v-if="!courses.length" class="teaching-subnav__empty" role="status">
                            <v-icon icon="mdi-invoice-list-outline" color="primary" size="20" />
                            <span>Noch keine Fächer vorhanden.</span>
                        </div>
                        <v-btn
                            v-if="selected_course"
                            size="small"
                            variant="tonal"
                            class="teaching-subnav__course-btn teaching-subnav__course-btn--overview"
                            prepend-icon="mdi-arrow-left"
                            :disabled="isNavigationLocked || isStudentDetailActive"
                            @click="handleCourseClear">
                            Übersicht
                        </v-btn>
                        <v-btn
                            v-for="course in displayedCourses"
                            :key="course.id"
                            size="small"
                            :variant="selected_course?.id === course.id ? 'flat' : 'tonal'"
                            :class="selected_course?.id === course.id ? 'teaching-subnav__course-btn--active' : 'teaching-subnav__course-btn--idle'"
                            class="teaching-subnav__course-btn"
                            :aria-current="v4TeachingCourse && selected_course?.id === course.id ? 'true' : undefined"
                            :disabled="isNavigationLocked || isStudentDetailActive"
                            @click="handleCourseSelect(course)">
                            {{ course.title }}
                            <span
                                v-if="courseStore?.courseHasProblems(course)"
                                class="ml-1 text-error font-weight-black"
                                aria-label="Probleme im Fach">!</span>
                        </v-btn>
                    </div>
                    <div class="teaching-subnav__actions ml-auto d-flex ga-2">
                        <v-btn
                            v-if="selected_course"
                            icon="mdi-pencil-outline"
                            variant="tonal"
                            color="primary"
                            title="Fach bearbeiten"
                            :disabled="isNavigationLocked || isStudentDetailActive"
                            @click="handleEditCourse" />
                        <v-btn
                            v-if="selected_course"
                            icon="mdi-delete-outline"
                            variant="tonal"
                            color="warning"
                            title="Fach löschen"
                            :disabled="isNavigationLocked || isStudentDetailActive"
                            @click="show_delete_confirm = true" />
                        <v-btn
                            v-if="!selected_course && v4TeachingTable"
                            prepend-icon="mdi-plus"
                            variant="tonal"
                            color="primary"
                            class="teaching-v4-action"
                            :disabled="isNavigationLocked || isStudentDetailActive"
                            @click="handleNewCourse">Kurs hinzufügen</v-btn>
                        <template v-else>
                            <v-btn
                                v-if="!selected_course"
                                icon="mdi-plus"
                                variant="tonal"
                                color="success"
                                title="Neues Fach anlegen"
                                class="teaching-subnav__add-btn"
                                :disabled="isNavigationLocked || isStudentDetailActive"
                                @click="handleNewCourse" />
                        </template>
                    </div>
                </div>
            </v-sheet>

            <v-dialog v-model="show_delete_confirm" max-width="420" persistent>
                <v-card rounded="xl">
                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2 pt-4 px-4">
                        <v-icon color="error" size="20">mdi-delete-outline</v-icon>
                        Fach löschen
                    </v-card-title>
                    <v-card-text class="px-4">
                        Soll das Fach <strong>„{{ selected_course?.title }}"</strong> wirklich gelöscht werden? Diese Aktion kann nicht rückgängig gemacht werden.
                    </v-card-text>
                    <v-card-actions class="teaching-dialog-actions px-4 pb-4">
                        <v-btn variant="tonal" @click="show_delete_confirm = false">Abbrechen</v-btn>
                        <v-spacer />
                        <v-btn color="error" variant="flat" :loading="delete_loading" @click="handleDeleteCourse">Löschen</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>

            <v-row class="w-100 teaching-content" dense>
                <Overview
                    v-if="main_action === 'overview'"
                    :v4-teaching-table="v4TeachingTable"
                    :v4-course-layout="v4TeachingCourse">
                    <template v-if="v4TeachingCourse" #course-picker>
                        <div class="teaching-course-picker">
                            <v-btn
                                variant="text"
                                size="small"
                                class="teaching-course-back-btn text-none"
                                prepend-icon="mdi-arrow-left"
                                data-testid="teaching-course-back"
                                :disabled="isNavigationLocked || isStudentDetailActive"
                                @click="handleCourseClear">
                                Übersicht
                            </v-btn>
                            <select
                                aria-label="Kurs"
                                class="teaching-course-select"
                                data-testid="teaching-course-select"
                                :value="selected_course?.id ?? ''"
                                :disabled="isNavigationLocked || isStudentDetailActive || !displayedCourses.length"
                                @change="handleCoursePickerChange">
                                <option v-for="course in displayedCourses" :key="course.id" :value="course.id">{{ course.title }}{{ courseStore?.courseHasProblems(course) ? ' !' : '' }}</option>
                            </select>
                        </div>
                    </template>
                    <template v-if="v4TeachingCourse" #course-actions>
                        <v-menu location="bottom end" content-class="teaching-course-actions-menu">
                            <template #activator="{ props }">
                                <v-btn
                                    v-bind="props"
                                    variant="text"
                                    size="small"
                                    icon="mdi-dots-horizontal"
                                    class="teaching-course-actions-btn"
                                    aria-label="Kursaktionen"
                                    title="Kursaktionen"
                                    data-testid="teaching-course-actions"
                                    :disabled="isNavigationLocked || isStudentDetailActive" />
                            </template>
                            <v-list density="compact" min-width="180">
                                <v-list-item
                                    prepend-icon="mdi-pencil-outline"
                                    title="Bearbeiten"
                                    data-testid="teaching-course-edit"
                                    :disabled="isNavigationLocked || isStudentDetailActive"
                                    @click="handleEditCourse" />
                                <v-list-item
                                    prepend-icon="mdi-delete-outline"
                                    title="Löschen"
                                    data-testid="teaching-course-delete"
                                    :disabled="isNavigationLocked || isStudentDetailActive"
                                    @click="show_delete_confirm = true" />
                            </v-list>
                        </v-menu>
                    </template>
                </Overview>
                <template v-if="main_action === 'reports'">
                    <v-col cols="12" class="pb-1">
                        <section class="teaching-section-nav" aria-label="Auswertungen">
                            <v-btn-toggle model-value="warnings" mandatory color="primary" class="teaching-section-nav__group">
                                <v-btn value="warnings" prepend-icon="mdi-alert-outline" class="teaching-section-nav__button" aria-pressed="true">
                                    <span class="teaching-section-nav__label">Mahnungen</span>
                                </v-btn>
                            </v-btn-toggle>
                        </section>
                    </v-col>
                    <WarningReports
                        :works-visible="teachingWorksVisible(config)"
                        :school-id="config?.selected_school?.id"
                        :schoolyear="config?.selected_schoolyear"
                        :semester="currentSemesterStats?.semester ?? 1" />
                </template>
                <Settings v-if="main_action === 'settings'" :key="`${activeNavigationKey}-${settings_view_key}`" />
                <Admin v-if="main_action === 'admin'" />
                <Search v-if="main_action === 'search'" :v4-layout="v4TeachingWorkspace" />
                <v-col v-if="main_action === 'webuntis'" cols="12" class="pb-1">
                    <section class="teaching-section-nav" aria-label="WebUntis">
                        <v-btn-toggle
                            model-value="open-entries"
                            mandatory
                            color="primary"
                            class="teaching-section-nav__group"
                            :disabled="isNavigationLocked">
                            <v-btn
                                value="open-entries"
                                prepend-icon="mdi-calendar-clock"
                                class="teaching-section-nav__button"
                                aria-pressed="true">
                                <span class="teaching-section-nav__label">Offene Einträge</span>
                            </v-btn>
                        </v-btn-toggle>
                    </section>
                    <WebUntisOpenLessons
                        :key="`${config?.user?.id}:${config?.selected_school?.id}:${config?.selected_schoolyear?.id}`"
                        :disabled="isNavigationLocked" />
                </v-col>
                <Schoolyear v-if="main_action === 'schoolyear'" />
                <Curricula v-if="main_action === 'curricula' && curriculaEnabled" :v4-layout="v4TeachingWorkspace" />
            </v-row>
        </div>
    </v-container>
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { mapWritableState } from 'pinia'
import { resolveAdminTileSurface } from '@/composables/adminTeachingPreview'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useSchoolStore } from '@/stores/admin/SchoolStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseDateStore } from '@/stores/admin/teaching/CourseDateStore'
import { useSchoolHourStore } from '@/stores/admin/teaching/SchoolHourStore'
import { applicationDate, parseLocalDate, viennaDateTimeIso } from '@/helpers/date'
import { activeCourseDateHours } from '@/helpers/courseDateHours'
import { isInTeachingSemester, teachingCourseMatchesSchoolyear, teachingDateKey } from '@/helpers/teachingSemester'
import { teachingWorksVisible } from '@/helpers/workOverview'
import { administration as teachingAdministration } from '@/routes/admin/teaching'
import AdminPageHeader from '@/pages/admin/components/AdminPageHeader.vue'
import TeachingDueReminders from './overview/components/TeachingDueReminders.vue'

function calendarDateValue(date) {
    return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate())
}

const courseCollator = new Intl.Collator('de-AT', { numeric: true, sensitivity: 'base' })
const teachingWorkspaceSurfaces = [
    'teaching-table',
    'teaching-course',
    'teaching-search',
    'teaching-webuntis',
    'teaching-curricula',
    'teaching-reports',
    'teaching-settings',
    'teaching-administration',
]

const Overview = defineAsyncComponent(() => import('./overview/Overview.vue'))
const WarningReports = defineAsyncComponent(() => import('./reports/WarningReports.vue'))
const Settings = defineAsyncComponent(() => import('./settings/Settings.vue'))
const Admin = defineAsyncComponent(() => import('./admin/Admin.vue'))
const TeacherAdministration = defineAsyncComponent(() => import('./admin/TeacherAdministration.vue'))
const Search = defineAsyncComponent(() => import('./search/Search.vue'))
const WebUntisOpenLessons = defineAsyncComponent(() => import('./webuntis/WebUntisOpenLessons.vue'))
const Schoolyear = defineAsyncComponent(() => import('./schoolyear/Schoolyear.vue'))
const Curricula = defineAsyncComponent(() => import('./curricula/Curricula.vue'))
const teachingSections = ['overview', 'reports', 'settings', 'admin', 'administration', 'search', 'webuntis', 'schoolyear', 'curricula']

function normalizeTeachingSection(section) {
    return teachingSections.includes(section) ? section : 'overview'
}

export default {
    components: { AdminPageHeader, TeachingDueReminders, Overview, WarningReports, Settings, Admin, TeacherAdministration, Search, Schoolyear, Curricula, WebUntisOpenLessons },

    created() {
        this.syncSection(this.$route.params.section)
    },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.schoolStore = useSchoolStore()
        this.courseStore = this.ensureCourseStore()
        this.schoolHourStore = useSchoolHourStore()

        if (this.main_action === 'curricula') {
            await this.$nextTick()
        }

        if (this.lessonContextKey && this.courseStore.courses.some((course) =>
            Number(course.school_id) !== Number(this.config.selected_school.id)
            || Number(course.schoolyear_id) !== Number(this.config.selected_schoolyear.id))) {
            await this.reloadLessonContext(this.lessonContextKey)
            return
        }

        const requests = []
        if (!this.courseStore.courses.length) {
            requests.push(this.courseStore.index())
        }
        if (!this.schoolHourStore.school_hours.length) {
            requests.push(this.schoolHourStore.index())
        }

        const results = await Promise.all(requests)
        this.teacherMetricsStatus = results.includes(false) ? 'error' : 'ready'
    },

    mounted() {
        this.nowTimer = setInterval(() => { this.nowTs = Date.now() }, 1000)
    },

    unmounted() {
        useCourseStore().clearTimetableNavigation(this.config?.admin_tile_navigation_enabled === true)
        this.action = ''
        this.action_2 = ''
        if (this.nowTimer) clearInterval(this.nowTimer)
    },

    data() {
        return {
            adminStore: null,
            schoolStore: null,
            courseStore: null,
            schoolHourStore: null,
            main_action: normalizeTeachingSection(this.$route.params.section),
            settings_view_key: 0,
            show_delete_confirm: false,
            mobileNavigationOpen: false,
            delete_loading: false,
            hopper_switching_id: null,
            nowTs: Date.now(),
            nowTimer: null,
            lessonContextLoading: false,
            teacherMetricsStatus: 'loading',
            _urlRestored: false,
        }
    },

    computed: {
        teachingTileSurface() {
            return this.config?.admin_tile_navigation_enabled === true ? resolveAdminTileSurface(this.$route) : null
        },
        v4TeachingTable() {
            return this.main_action === 'overview' && this.teachingTileSurface === 'teaching-table'
        },
        v4TeachingCourse() {
            return this.teachingTileSurface === 'teaching-course'
        },
        v4TeachingWorkspace() {
            return teachingWorkspaceSurfaces.includes(this.teachingTileSurface)
        },
        displayedCourses() {
            if (!this.v4TeachingTable && !this.v4TeachingCourse) return this.courses

            return this.courses.map(course => {
                const classes = Array.isArray(course.classes) ? course.classes : []
                const firstClass = classes.filter(label => typeof label === 'string' && label.trim())
                    .map(label => label.trim()).sort(courseCollator.compare)[0] || ''

                return { course, firstClass }
            }).sort((a, b) => Number(!a.firstClass) - Number(!b.firstClass)
                || courseCollator.compare(a.firstClass, b.firstClass)
                || courseCollator.compare(a.course.title, b.course.title))
                .map(item => item.course)
        },
        v4TeachingSection() {
            return !this.v4TeachingTable && this.teachingTileSurface?.startsWith('teaching-') === true
        },
        curriculaEnabled() {
            return this.config?.user?.teaching_curricula_enabled !== false
        },
        isCurriculumDetail() {
            const curriculumId = Number(this.$route?.query?.curriculum)
            return this.main_action === 'curricula' && this.curriculaEnabled && Number.isInteger(curriculumId) && curriculumId > 0
        },
        animateTeachingChrome() {
            return this.main_action === 'curricula' || this.config?.user?.admin_tile_animations_enabled !== false
        },
        ...mapWritableState(useAdminStore, ['config', 'action', 'action_2']),
        ...mapWritableState(useSchoolStore, ['hopper_accounts']),
        ...mapWritableState(useCourseStore, ['courses', 'courses_request_promise', 'selected_course', 'selected_course_id', 'selected_course_student', 'pending_edit_course_id', 'pending_new_course_token']),
        ...mapWritableState(useCourseDateStore, ['selected_courseDate']),
        ...mapWritableState(useSchoolHourStore, ['school_hours']),
        isNavigationLocked() {
            return this.action != '' || this.isStudentDetailActive
        },
        canManageTeachingAdministration() {
            return this.hasAnyRole(['admin', 'super_admin', 'teaching_admin'])
        },
        isStudentDetailActive() {
            return this.action_2 === 'course_student_view' || !!this.selected_course_student
        },
        selectedSchoolLabel() {
            return this.config?.selected_school?.long_name || this.config?.selected_school?.name || 'Keine Schule gewählt'
        },
        selectedSchoolyearLabel() {
            return this.config?.selected_schoolyear?.name || 'Kein Schuljahr gewählt'
        },
        selectedSchoolyearShortLabel() {
            const schoolyear = this.config?.selected_schoolyear
            const startYear = String(schoolyear?.from || '').match(/^\d{4}/)?.[0]
            const endYear = String(schoolyear?.until || '').match(/^\d{4}/)?.[0]

            if (startYear && endYear) {
                return `${startYear.slice(-2)}/${endYear.slice(-2)}`
            }

            const label = schoolyear?.name || schoolyear?.concerns || ''
            const yearMatch = String(label).match(/(\d{2}|\d{4})\s*\/\s*(\d{2}|\d{4})/)

            if (!yearMatch) {
                return ''
            }

            return `${yearMatch[1].slice(-2)}/${yearMatch[2].slice(-2)}`
        },
        teachingHeaderTitle() {
            return this.selectedSchoolyearShortLabel
                ? `Lehrerbereich ${this.selectedSchoolyearShortLabel}`
                : 'Lehrerbereich'
        },
        selectedRoleLabel() {
            const roles = Array.isArray(this.config?.roles) ? this.config.roles : []
            if (!roles.length) {
                return 'Keine Rolle'
            }
            return roles.slice(0, 2).join(' / ')
        },
        myCourses() {
            if (!this.lessonContextKey) return []
            const { user, selected_school: school, selected_schoolyear: schoolyear } = this.config
            const list = Array.isArray(this.courses) ? this.courses : []
            return list.filter((course) => Number(course?.user_id) === Number(user.id)
                && Number(course?.school_id) === Number(school.id)
                && Number(course?.schoolyear_id) === Number(schoolyear.id))
        },
        teacherMetricsAvailable() {
            return !!this.lessonContextKey && !this.lessonContextLoading
                && !this.courses_request_promise && this.teacherMetricsStatus === 'ready'
        },
        teacherCoursesLabel() {
            if (!this.teacherMetricsAvailable) return 'Kurse und Schüler:innen'

            return this.myCourses.length === 1 ? '1 Kurs' : `${this.myCourses.length} Kurse`
        },
        teacherMetricsLabel() {
            if (this.teacherMetricsAvailable) {
                return this.myStudentCount === 1 ? '1 Schüler:in' : `${this.myStudentCount} Schüler:innen`
            }
            if (!this.lessonContextKey || this.teacherMetricsStatus === 'error') return 'Kennzahlen nicht verfügbar'

            return 'Kennzahlen werden geladen …'
        },
        lessonAvailabilityLabel() {
            if (!this.lessonContextKey || this.teacherMetricsStatus === 'error') return 'Unterrichtszeiten nicht verfügbar'
            if (this.lessonContextLoading || this.teacherMetricsStatus === 'loading') return 'Unterrichtszeiten werden geladen …'

            return 'Kein weiterer Unterricht geplant'
        },
        myStudentCount() {
            const ids = new Set()
            this.myCourses.forEach((course) => {
                const info = Array.isArray(course?.students_info) ? course.students_info : []
                if (info.length) {
                    info.forEach((s) => { if (!s?.canceled_at && s?.id != null) ids.add(String(s.id)) })
                    return
                }
                ;(Array.isArray(course?.students) ? course.students : []).forEach((s) => {
                    if (s == null) return
                    ids.add(String(typeof s === 'object' ? s.id : s))
                })
            })
            return ids.size
        },
        nowLabel() {
            const parts = new Intl.DateTimeFormat('de-DE', {
                weekday: 'short',
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                timeZone: 'Europe/Vienna',
            }).formatToParts(new Date(this.nowTs))
            return parts.map(part => part.type === 'weekday'
                ? part.value.replace(/\.$/, '').toLocaleUpperCase('de-DE')
                : part.value).join('')
        },
        schoolHoursByHour() {
            return (Array.isArray(this.school_hours) ? this.school_hours : []).reduce((carry, item) => {
                const hour = Number(item?.hour)
                if (Number.isFinite(hour)) carry[hour] = item
                return carry
            }, {})
        },
        hasFreeLessonToday() {
            const todayKey = this.todayDateKey()
            if (!todayKey) return false

            return this.isFreeCourseDate(this.selected_courseDate) && this.isCourseDateToday(this.selected_courseDate, todayKey)
        },
        lessonContextKey() {
            const userId = this.config?.user?.id
            const schoolId = this.config?.selected_school?.id
            const schoolyearId = this.config?.selected_schoolyear?.id
            return userId && schoolId && schoolyearId ? `${userId}:${schoolId}:${schoolyearId}` : null
        },
        lessonSlots() {
            if (!this.lessonContextKey || this.lessonContextLoading) return []
            const { user, selected_school: school, selected_schoolyear: schoolyear } = this.config
            return (Array.isArray(this.courses) ? this.courses : [])
                .filter((course) => Number(course.user_id) === Number(user.id)
                    && Number(course.school_id) === Number(school.id)
                    && Number(course.schoolyear_id) === Number(schoolyear.id))
                .flatMap((course) => this.plannedCourseDates(course, schoolyear))
                .flatMap(({ date, hours }) => hours.map((hour) => ({
                    start: this.lessonStartFromHour(date, hour),
                    end: this.lessonEndFromHour(date, hour),
                })))
                .filter((slot) => slot.start && (!slot.end || slot.end > slot.start))
        },
        selectedCourseUnits() {
            const course = this.selected_course
            const schoolyear = this.config?.selected_schoolyear
            if (!teachingCourseMatchesSchoolyear(course, schoolyear)
                || !Array.isArray(course.course_dates)) return null

            return this.plannedCourseDates(course, schoolyear).map(({ date, hours }) => ({
                date,
                start: this.lessonStartFromHour(date, hours[0]),
                end: this.lessonEndFromHour(date, hours.at(-1)),
            }))
        },
        courseUnitCounts() {
            if (!this.selectedCourseUnits) return null

            const schoolyear = this.config.selected_schoolyear
            const activeSchoolyear = this.config.schoolwide_active_schoolyear
            const matchingActiveYear = activeSchoolyear && String(activeSchoolyear.id) === String(schoolyear.id)
            const boundary = teachingDateKey(schoolyear.sem_2_start || (matchingActiveYear ? activeSchoolyear.sem_2_start : null))
            const labels = boundary ? ['1. Sem', '2. Sem'] : ['Gesamt']
            const periods = labels.map(label => ({ label, past: 0, future: 0, unknown: 0 }))
            const today = applicationDate(new Date(this.nowTs))

            for (const { date, start, end } of this.selectedCourseUnits) {
                const inSecondSemester = boundary && isInTeachingSemester(date, 2, boundary)
                const counts = periods[inSecondSemester ? 1 : 0]
                if (date > today) counts.future++
                else if (start && end && end <= start) counts.unknown++
                else if (date === today && ((!start && !end) || start?.getTime() > this.nowTs)) counts.future++
                else if (!start || !end) counts.unknown++
                else if (end.getTime() <= this.nowTs) counts.past++
            }

            return { periods, note: boundary ? '' : 'Semestergrenze nicht verfügbar' }
        },
        nextLessonStartAt() {
            const starts = this.lessonSlots.filter((slot) => slot.start.getTime() > this.nowTs)
                .map((slot) => slot.start.getTime())
            return starts.length ? new Date(Math.min(...starts)) : null
        },
        activeLessonEndAt() {
            const ends = this.lessonSlots.filter((slot) => slot.end && slot.start.getTime() <= this.nowTs && slot.end.getTime() > this.nowTs)
                .map((slot) => slot.end.getTime())
            return ends.length ? new Date(Math.min(...ends)) : null
        },
        lessonStatusNote() {
            if (this.activeLessonEndAt) {
                return `Unterricht läuft – noch ${this.formatLessonDuration(this.activeLessonEndAt)}`
            }
            if (this.nextLessonStartAt) {
                return `Unterricht in ${this.formatLessonDuration(this.nextLessonStartAt)}`
            }
            return null
        },
        schoolyearStats() {
            const from = this.config?.selected_schoolyear?.from
            const until = this.config?.selected_schoolyear?.until
            if (!from || !until) return null
            const start = parseLocalDate(from)
            const end = parseLocalDate(until)
            if (isNaN(start.getTime()) || isNaN(end.getTime())) return null
            start.setHours(0, 0, 0, 0)
            end.setHours(0, 0, 0, 0)
            const today = new Date()
            today.setHours(0, 0, 0, 0)
            const total = Math.max(1, Math.floor((end - start) / 86400000) + 1)
            const elapsed = Math.min(total, Math.max(0, Math.floor((today - start) / 86400000) + 1))
            const remaining = Math.max(0, Math.floor((end - today) / 86400000))
            const progress = Math.round((elapsed / total) * 100)
            return { elapsed, remaining, progress }
        },
        schoolyearSemesterStartProgress() {
            const schoolyear = this.config?.selected_schoolyear
            if (!schoolyear?.from || !schoolyear?.until || !schoolyear?.sem_2_start) {
                return null
            }

            const start = parseLocalDate(schoolyear.from)
            const end = parseLocalDate(schoolyear.until)
            const semesterStart = parseLocalDate(schoolyear.sem_2_start)
            const startDateValue = calendarDateValue(start)
            const endDateValue = calendarDateValue(end)
            const semesterStartDateValue = calendarDateValue(semesterStart)
            const totalMilliseconds = endDateValue - startDateValue
            const semesterStartMilliseconds = semesterStartDateValue - startDateValue

            if (
                !Number.isFinite(totalMilliseconds)
                || !Number.isFinite(semesterStartMilliseconds)
                || totalMilliseconds <= 0
                || semesterStartMilliseconds < 0
                || semesterStartMilliseconds > totalMilliseconds
            ) {
                return null
            }

            return (semesterStartMilliseconds / totalMilliseconds) * 100
        },
        currentSemesterStats() {
            const schoolyear = this.config?.selected_schoolyear
            if (!schoolyear?.from || !schoolyear?.until || !schoolyear?.sem_2_start) {
                return null
            }

            const schoolyearStartValue = calendarDateValue(parseLocalDate(schoolyear.from))
            const schoolyearEndValue = calendarDateValue(parseLocalDate(schoolyear.until))
            const semesterTwoStartValue = calendarDateValue(parseLocalDate(schoolyear.sem_2_start))

            if (
                !Number.isFinite(schoolyearStartValue)
                || !Number.isFinite(schoolyearEndValue)
                || !Number.isFinite(semesterTwoStartValue)
                || semesterTwoStartValue <= schoolyearStartValue
                || semesterTwoStartValue > schoolyearEndValue
            ) {
                return null
            }

            const currentDate = Number.isFinite(this.nowTs) ? new Date(this.nowTs) : new Date()
            const currentDateValue = calendarDateValue(currentDate)
            const millisecondsPerDay = 86400000
            const semester = currentDateValue < semesterTwoStartValue ? 1 : 2
            const semesterStartValue = semester === 1 ? schoolyearStartValue : semesterTwoStartValue
            const semesterEndValue = semester === 1 ? semesterTwoStartValue - millisecondsPerDay : schoolyearEndValue
            const totalDays = Math.floor((semesterEndValue - semesterStartValue) / millisecondsPerDay) + 1
            const elapsedDays = Math.min(
                totalDays,
                Math.max(0, Math.floor((currentDateValue - semesterStartValue) / millisecondsPerDay) + 1)
            )

            return {
                semester,
                progress: Math.round((elapsedDays / totalDays) * 100),
            }
        },
        headerStatusItems() {
            const items = [
                { key: 'current-date-time', text: this.nowLabel, icon: 'mdi-clock-outline' },
            ]
            if (this.lessonStatusNote) {
                items.push({ key: 'next-lesson', text: this.lessonStatusNote, icon: 'mdi-calendar-clock' })
            }
            return items
        },
        schoolyearProgressLabel() {
            return this.schoolyearStats !== null
                ? `Schuljahr: ${this.schoolyearStats.progress}% abgeschlossen`
                : 'Schuljahrfortschritt nicht verfügbar'
        },
        currentSemesterProgressLabel() {
            return this.currentSemesterStats !== null
                ? `${this.currentSemesterStats.semester}. Sem. ${this.currentSemesterStats.progress}% abgeschlossen`
                : ''
        },
        activeSection() {
            const progressNote = this.schoolyearStats !== null
                ? `Schuljahr: ${this.schoolyearStats.progress}% abgeschlossen`
                : ''
            const lessonNote = this.lessonStatusNote || ''
            const overviewNote = [lessonNote, progressNote].filter(Boolean).join(' · ')
            const progressValue = this.schoolyearStats !== null ? this.schoolyearStats.progress : null
            const sections = {
                overview: {
                    label: 'Übersicht',
                    icon: 'mdi-view-dashboard-outline',
                    note: overviewNote,
                    progress: progressValue,
                },
                reports: {
                    label: 'Auswertungen',
                    icon: 'mdi-chart-box-outline',
                    note: '',
                },
                settings: {
                    label: 'Einstellungen',
                    icon: 'mdi-cog-outline',
                    note: 'Schemas, Gewichtungen und Regeln anpassen.',
                },
                display: {
                    label: 'Anzeige',
                    icon: 'mdi-monitor',
                    note: '',
                },
                admin: {
                    label: 'Admin',
                    icon: 'mdi-shield-crown-outline',
                    note: 'Importe und Ferienverwaltung steuern.',
                },
                administration: {
                    label: 'Admin',
                    icon: 'mdi-shield-account-outline',
                    note: '',
                },
                search: {
                    label: 'Suche',
                    icon: 'mdi-magnify',
                    note: 'Schüler:innen und Klassen schnell finden.',
                },
                webuntis: {
                    label: 'WebUntis',
                    icon: 'mdi-calendar-clock',
                    note: '',
                },
                schoolyear: {
                    label: 'Schuljahr',
                    icon: 'mdi-calendar-month-outline',
                    note: 'Aktives Schuljahr prüfen und wechseln.',
                },
                curricula: {
                    label: 'Curricula',
                    icon: 'mdi-book-education-outline',
                    note: 'Lehrpläne und Kompetenzraster verwalten.',
                },
            }
            return sections[this.activeNavigationKey] || sections.overview
        },
        activeNavigationKey() {
            return this.main_action === 'settings' && this.$route.query.panel === 'display' ? 'display' : this.main_action
        },
        visibleNavigationItems() {
            return [
                {
                    key: 'overview',
                    label: 'Unterricht',
                    icon: 'mdi-school-outline',
                    visible: this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'search',
                    label: 'Suche',
                    icon: 'mdi-magnify',
                    visible: this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'webuntis',
                    label: 'WebUntis',
                    icon: 'mdi-calendar-clock',
                    visible: this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'curricula',
                    label: 'Curricula',
                    icon: 'mdi-book-education-outline',
                    visible: this.curriculaEnabled !== false && this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'reports',
                    label: 'Auswertungen',
                    icon: 'mdi-chart-box-outline',
                    visible: this.config?.user?.teaching_calculations_enabled !== false
                        && this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'settings',
                    label: 'Einstellungen',
                    icon: 'mdi-cog-outline',
                    visible: this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'display',
                    label: 'Anzeige',
                    icon: 'mdi-monitor',
                    visible: this.hasAnyRole(['super_admin', 'admin', 'teaching_admin', 'teacher']),
                },
                {
                    key: 'administration',
                    label: 'Admin',
                    icon: 'mdi-shield-account-outline',
                    visible: this.canManageTeachingAdministration,
                },
            ].filter((item) => item.visible)
        },
        showV4MobileNavigation() {
            return !this.isCurriculumDetail && !this.v4TeachingCourse && (this.v4TeachingTable || this.v4TeachingSection)
                && this.$vuetify?.display.xs && !this.selected_course
        },
        mobileNavigationItem() {
            return this.visibleNavigationItems.find(item => item.key === this.activeNavigationKey)
                || { label: 'Unterricht', icon: 'mdi-school-outline' }
        },
    },

    watch: {
        curriculaEnabled(enabled) {
            if (!enabled && this.main_action === 'curricula') {
                this.syncSection('curricula')
            }
        },
        lessonContextKey: 'reloadLessonContext',
        main_action(section) {
            if (section !== 'overview') {
                useCourseStore().clearTimetableNavigation(this.config?.admin_tile_navigation_enabled === true)
            }
        },
        '$route.params.section'(section) {
            this.mobileNavigationOpen = false
            this.syncSection(section)
        },
        showV4MobileNavigation(visible) {
            if (!visible) this.mobileNavigationOpen = false
        },
        canManageTeachingAdministration(allowed) {
            if (!allowed && this.main_action === 'administration') {
                this.syncSection('administration')
            }
        },
        courses: {
            immediate: true,
            handler(courses) {
                this.restoreCourseFromRoute(courses)
            },
        },
        '$route.query.course'() {
            this._urlRestored = false
            this.restoreCourseFromRoute(this.courses)
        },
        selected_course(course) {
            if (!course?.details_loaded || !this.selected_courseDate?.id) {
                return
            }

            this.selected_courseDate = (course.course_dates || [])
                .find((courseDate) => courseDate.id === this.selected_courseDate.id) || null
        },
    },

    methods: {
        teachingWorksVisible,
        restoreCourseFromRoute(courses) {
            if (this._urlRestored || !Array.isArray(courses) || !courses.length) return

            const courseStore = this.ensureCourseStore()
            const query = this.$route?.query || {}
            const courseId = Number(query.course)
            if (!courseId) {
                this.resetTeachingOverviewSelection()
                this._urlRestored = true
                return
            }
            const course = courses.find((item) => Number(item.id) === courseId)
            if (!course) return

            this._urlRestored = true
            if (Number(courseStore.selected_course?.id) !== courseId) {
                courseStore.selected_course = course
                courseStore.selected_course_id = course.id
            }
            const dateId = Number(query.date)
            const courseDateStore = useCourseDateStore()
            courseDateStore.selected_courseDate = (course.course_dates || []).find((date) => Number(date.id) === dateId) || null
        },
        async reloadLessonContext(contextKey) {
            this.lessonContextLoading = true
            this.teacherMetricsStatus = 'loading'
            if (!contextKey) return
            const courses = useCourseStore()
            const schoolHours = useSchoolHourStore()
            // Finish old-context requests before the stores start requests for the new context.
            await Promise.all([courses.courses_request_promise, schoolHours.school_hours_request_promise])
            if (contextKey !== this.lessonContextKey) return
            const results = await Promise.all([courses.index(), schoolHours.index()])
            if (contextKey === this.lessonContextKey) {
                this.teacherMetricsStatus = results.includes(false) ? 'error' : 'ready'
                if (!results.includes(false)) this.lessonContextLoading = false
            }
        },
        formatLessonDuration(until) {
            const remaining = until.getTime() - this.nowTs
            if (remaining < 60_000) return 'weniger als 1 Minute'
            const minutes = Math.floor(remaining / 60_000)
            const days = remaining > 86_400_000 ? Math.floor(minutes / 1440) : 0
            const hours = Math.floor((minutes - days * 1440) / 60)
            const parts = []
            if (days) parts.push(`${days} ${days === 1 ? 'Tag' : 'Tagen'}`)
            if (hours) parts.push(`${hours} Std.`)
            parts.push(`${minutes % 60} Min.`)
            return parts.join(' ')
        },
        normalizedSection(section) {
            if (section === 'curricula' && this.curriculaEnabled === false) {
                return 'overview'
            }
            if (section === 'administration' && !this.canManageTeachingAdministration) {
                return 'overview'
            }

            return normalizeTeachingSection(section)
        },
        syncSection(section) {
            this.main_action = this.normalizedSection(section)
            if (['administration', 'curricula'].includes(section) && this.main_action !== section) {
                this.$router.replace({ path: '/admin/teaching', query: { panel: 'table' } })
            }
            if (this.main_action === 'webuntis' && this.$route?.query?.panel !== 'open-entries') {
                this.$router.replace({
                    path: '/admin/teaching/webuntis',
                    query: { ...this.$route.query, panel: 'open-entries' },
                    hash: this.$route.hash,
                })
            }
        },
        ensureCourseStore() {
            if (!this.courseStore) {
                this.courseStore = useCourseStore()
            }

            return this.courseStore
        },
        hasAnyRole(requiredRoles) {
            const roles = Array.isArray(this.config?.roles) ? this.config.roles : []
            return roles.some((role) => requiredRoles.includes(role))
        },
        handleNavigation(target) {
            if (this.isNavigationLocked) {
                return
            }
            if (target === 'overview') {
                this.openTeachingTable()
                return
            }
            if (target === 'settings') {
                this.openSettings()
                return
            }
            if (target === 'display') {
                this.$router.replace({ path: '/admin/teaching/settings', query: { panel: 'display' } })
                return
            }
            this.navigateTo(target)
        },
        selectMobileNavigation(target) {
            this.closeMobileNavigation()
            if (target !== this.activeNavigationKey) this.handleNavigation(target)
        },
        closeMobileNavigation() {
            this.mobileNavigationOpen = false
            this.$refs.mobileNavigationTrigger?.$el.focus()
        },
        openTeachingTable() {
            this.resetTeachingOverviewSelection()
            if (!this.v4TeachingWorkspace && !this.v4TeachingSection) this.main_action = 'overview'
            this.$router.replace({ path: '/admin/teaching', query: { panel: 'table' } })
        },
        navigateTo(section) {
            if (section === 'curricula' && this.curriculaEnabled === false) return
            if (section === 'administration') {
                if (!this.canManageTeachingAdministration) {
                    return
                }

                if (!this.v4TeachingWorkspace && !this.v4TeachingSection) this.main_action = section
                this.$router.replace({ path: teachingAdministration.url(), query: { panel: 'teachers' } })
                return
            }

            if (!this.v4TeachingWorkspace && !this.v4TeachingSection) this.main_action = section
            const path = section === 'overview' ? '/admin/teaching' : `/admin/teaching/${section}`
            const query = section === 'webuntis' ? { panel: 'open-entries' }
                : section === 'reports' ? {} : { ...this.$route.query }
            this.$router.replace({ path, query })
        },
        openSettings() {
            this.settings_view_key++
            if (this.$route.query.panel === 'display') {
                const query = { ...this.$route.query }
                delete query.panel
                this.$router.replace({ path: '/admin/teaching/settings', query })
                return
            }
            this.navigateTo('settings')
        },
        resetTeachingOverviewSelection() {
            const courseStore = this.ensureCourseStore()

            courseStore.selected_course = null
            courseStore.selected_course_id = null
            courseStore.selected_course_student = null
            courseStore.show_students = true
            courseStore.show_infos = false
            courseStore.show_works = false
            courseStore.show_print = false
            courseStore.show_lists = false
            courseStore.show_dates = false
            courseStore.show_table = false
            courseStore.show_curriculum = false
            courseStore.show_attendance = false
            courseStore.show_performances = false
            courseStore.show_performances_plus = false
            this.selected_courseDate = null
            this.action_2 = ''
        },
        lessonStartFromHour(dateStr, hour) {
            return this.lessonTimeFromHour(dateStr, hour, 'from')
        },
        lessonEndFromHour(dateStr, hour) {
            return this.lessonTimeFromHour(dateStr, hour, 'until')
        },
        plannedCourseDates(course, schoolyear) {
            const from = schoolyear.from?.slice(0, 10)
            const until = schoolyear.until?.slice(0, 10)
            return (course.course_dates || []).flatMap((courseDate) => {
                if (this.isFreeCourseDate(courseDate) || courseDate.free_reason || !Array.isArray(courseDate.hours)) return []
                const date = teachingDateKey(String(courseDate.date || '').slice(0, 10))
                if (!date || (from && date < from) || (until && date > until)) return []
                const hours = activeCourseDateHours(courseDate)
                return hours.length ? [{ date, hours }] : []
            })
        },
        lessonTimeFromHour(dateStr, hour, field) {
            const schoolHour = this.schoolHoursByHour[Number(hour)]
            const time = String(schoolHour?.[field] || '').trim()
            if (!dateStr || !/^\d{1,2}:\d{2}(:\d{2})?$/.test(time)) return null
            const [hours, minutes, seconds = 0] = time.split(':').map(Number)
            if (hours > 23 || minutes > 59 || seconds > 59) return null
            const timestamp = viennaDateTimeIso(`${dateStr}T${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`)
            return timestamp ? new Date(Date.parse(timestamp) + seconds * 1000) : null
        },
        todayDateKey() {
            return applicationDate(new Date(this.nowTs))
        },
        isCourseDateToday(courseDate, todayKey = null) {
            const date = (courseDate?.date || '').toString().slice(0, 10)
            if (!date) return false
            return date === (todayKey || this.todayDateKey())
        },
        isFreeCourseDate(courseDate) {
            const status = Array.isArray(courseDate?.status) ? courseDate.status : []
            const statusStr = status.join(' ').toLowerCase()
            return statusStr.includes('frei')
                || statusStr.includes('free')
                || statusStr.includes('entfaellt')
                || statusStr.includes('entfällt')
                || statusStr.includes('entfallen')
        },
        handleCoursePickerChange(event) {
            if (this.isNavigationLocked || this.isStudentDetailActive) return
            const courseId = Number(event?.target?.value)
            if (!courseId || Number(this.selected_course?.id) === courseId) return
            const course = this.displayedCourses.find((item) => Number(item.id) === courseId)
            if (!course) return

            this.handleCourseSelect(course)
        },
        handleCourseSelect(course) {
            if (this.selected_course?.id === course.id) {
                this.handleCourseClear()
                return
            }
            if (this.isStudentDetailActive) {
                return
            }
            this.selected_courseDate = null
            this.selected_course = course
            this.selected_course_id = course.id
            const query = { course: String(course.id), panel: 'table' }
            this.$router.replace({ query }).catch(() => {})
        },
        handleCourseClear() {
            const returnState = useCourseStore().getTimetableReturn(this.$route.path)
            this.selected_course = null
            this.selected_course_id = null
            this.selected_courseDate = null
            const query = returnState ? { ...returnState.query } : {}
            this.$router.replace({ query }).catch(() => {})
        },
        async handleDeleteCourse() {
            if (!this.selected_course) {
                return
            }
            this.delete_loading = true
            const ok = await this.courseStore.destroy(this.selected_course.id)
            if (ok) {
                await this.courseStore.index()
                this.selected_course = null
                this.selected_course_id = null
                this.selected_course_student = null
                this.action_2 = ''
            }
            this.delete_loading = false
            this.show_delete_confirm = false
        },
        handleEditCourse() {
            if (!this.selected_course) {
                return
            }
            this.navigateTo('overview')
            this.pending_edit_course_id = this.selected_course.id
            this.action = 'teaching_course_new_or_edit'
        },
        handleNewCourse() {
            this.selected_course = null
            this.selected_course_id = null
            this.selected_course_student = null
            this.pending_edit_course_id = null
            this.pending_new_course_token = Number(this.pending_new_course_token || 0) + 1
            this.action_2 = ''
            this.navigateTo('overview')
            this.action = 'teaching_course_new_or_edit'
        },
        async switchTeachingHopperAccount(account) {
            const targetUserId = Number(account?.id)
            if (!Number.isInteger(targetUserId) || targetUserId <= 0 || this.isNavigationLocked) {
                return
            }

            this.hopper_switching_id = targetUserId
            const switched = await this.schoolStore.switchHopperAccount(targetUserId)
            if (switched) {
                this.redirectToTeachingAfterHopperSwitch()
            }
            this.hopper_switching_id = null
        },
        redirectToTeachingAfterHopperSwitch() {
            window.location.assign('/admin/teaching')
        },
        hopperAccountLabel(account) {
            const schoolLabel = String(account?.school_label || '').trim()
            if (schoolLabel !== '') {
                return schoolLabel
            }

            return String(account?.email || 'Hopper-Konto').trim()
        },
    },
}
</script>

<style scoped>
.teaching-page {
    --teaching-overview-accent: linear-gradient(135deg, #ea580c, #f97316);
    --teaching-course-button-font-size: 0.82rem;
    --teaching-overview-accent-font-weight: 650;
    --teaching-navigation-padding: 10px;
    --teaching-navigation-item-height: 56px;

    background: linear-gradient(180deg, #f1f6fd 0%, #e8f1fb 100%);
    min-height: 100vh;
}

.teaching-page--v4-workspace {
    --v4-teaching-panel-radius: 12px;
    background: transparent;
    color: var(--v4-ink);
}
.teaching-page--v4-workspace .teaching-context,
.teaching-page--v4-workspace .teaching-nav,
.teaching-page--v4-workspace .teaching-subnav {
    border: 1px solid var(--v4-line);
    border-radius: var(--v4-teaching-panel-radius) !important;
    background: var(--v4-card);
    color: var(--v4-ink);
    box-shadow: none;
}
.teaching-page--v4-workspace .teaching-context__empty,
.teaching-page--v4-workspace .teaching-context__semester,
.teaching-page--v4-workspace .teaching-subnav__empty { color: var(--v4-muted); }
.teaching-page--v4-workspace .teaching-context__progress-label { color: var(--v4-ink); }
.teaching-page--v4-workspace .teaching-nav__button { color: var(--v4-ink); }
.teaching-page--v4-workspace .teaching-nav__button[aria-pressed='true'] {
    color: var(--v4-teaching-ink) !important;
    background: var(--v4-teaching-tint) !important;
}
.teaching-page--v4-workspace .teaching-subnav__course-btn--idle {
    background: var(--v4-teaching-tint) !important;
    border-color: var(--v4-line) !important;
    color: var(--v4-teaching-ink) !important;
}
.teaching-page--v4-course .teaching-subnav__course-btn--overview {
    background: var(--v4-card) !important;
    border-color: var(--v4-line) !important;
    color: var(--v4-ink) !important;
}
.teaching-page--v4-course .teaching-subnav__course-btn--active {
    background: var(--v4-teaching-tint) !important;
    color: var(--v4-teaching-ink) !important;
    box-shadow: inset 0 -2px var(--v4-teaching-ink) !important;
}
.teaching-page--v4-course :deep(.v4-teaching-course-panel > .its-grid-box__card) {
    border-color: var(--v4-line);
    border-radius: var(--v4-teaching-panel-radius) !important;
    background: var(--v4-card);
    color: var(--v4-ink);
    box-shadow: none;
    animation: none;
}
.teaching-page--v4-course :deep(.v4-teaching-course-panel > .its-grid-box__card > .its-grid-box__title) {
    border-color: var(--v4-line);
    background: var(--v4-card);
}
.teaching-page--v4-course :deep(.v4-teaching-course-panel > .its-grid-box__card > .its-grid-box__content) {
    min-width: 0;
    border: 0;
    background: transparent;
    backdrop-filter: none;
}
.teaching-page--v4-table :deep(.teaching-timetable .its-grid-box__card) {
    border: 0;
    border-radius: 0 !important;
    background: transparent;
    box-shadow: none;
    animation: none;
}
.teaching-page--v4-table :deep(.teaching-timetable .its-grid-box__content) {
    min-width: 0;
    color: var(--v4-ink);
    border: 0;
    background: transparent;
    backdrop-filter: none;
}
.teaching-page--v4-table :deep(.teaching-timetable .timetable-range-toggle) {
    border: 1px solid var(--v4-line);
    border-radius: 9px;
    background: var(--v4-card);
    color: var(--v4-ink);
}
.teaching-page--v4-table :deep(.teaching-timetable .v-btn--variant-tonal),
.teaching-page--v4-table :deep(.teaching-timetable .v-btn--active) {
    color: var(--v4-teaching-ink) !important;
    background: var(--v4-teaching-tint) !important;
}
.teaching-page--v4-table :deep(.teaching-v4-action) {
    min-height: 40px;
    border-radius: 8px;
    color: var(--v4-teaching-ink) !important;
    background: var(--v4-teaching-tint);
    text-transform: none;
    letter-spacing: 0;
    font-weight: 600;
}
.teaching-page--v4-table :deep(.teaching-timetable .timetable-grid-table th),
.teaching-page--v4-table :deep(.teaching-timetable .timetable-grid-table td) { border-color: var(--v4-line); }
.teaching-page--v4-table :deep(.teaching-timetable .timetable-hour-header-cell),
.teaching-page--v4-table :deep(.teaching-timetable .timetable-hour-cell),
.teaching-page--v4-table :deep(.teaching-timetable .timetable-day-header-cell:not(.day-today, .day-holiday, .day-free)) {
    background: var(--v4-teaching-tint);
    color: var(--v4-teaching-ink);
}
.teaching-page--v4-table :deep(.teaching-timetable .timetable-grid-item) { color: #162822; }

.teaching-panel { display: flow-root; }
.teaching-panel--legacy { display: contents; }

.teaching-chrome {
    display: grid;
    grid-template-rows: 1fr;
}

.teaching-chrome__body { display: flow-root; min-height: 0; }
.teaching-chrome-enter-active,
.teaching-chrome-leave-active {
    transition: grid-template-rows 260ms ease, opacity 260ms ease;
}
.teaching-chrome-enter-active > .teaching-chrome__body,
.teaching-chrome-leave-active > .teaching-chrome__body { overflow: hidden; }
.teaching-chrome-enter-from,
.teaching-chrome-leave-to { grid-template-rows: 0fr; opacity: 0; }

@media (prefers-reduced-motion: reduce) {
    .teaching-chrome-enter-active,
    .teaching-chrome-leave-active { transition: none; }
    .teaching-page--curricula .teaching-chrome-enter-active,
    .teaching-page--curricula .teaching-chrome-leave-active {
        transition: grid-template-rows 180ms ease, opacity 180ms ease;
    }
}

.teaching-context {
    border: 1px solid #e7e9ef;
    border-radius: 12px;
    background: #ffffff;
    color: #25332c;
}

.teaching-context__toggle {
    padding: 9px 16px;
    border-radius: inherit;
    color: var(--v4-teaching-ink, #205576);
    cursor: pointer;
    font-size: 0.8rem;
    font-weight: 700;
    line-height: 1.5;
}

.teaching-context__toggle:hover {
    background: var(--v4-teaching-tint, #eaf3fa);
}

.teaching-context__toggle:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}

.teaching-context__body {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 18px 32px;
    padding: 16px 20px;
    border-top: 1px solid var(--v4-line, #e7e9ef);
}

.teaching-context__items {
    display: flex;
    flex: 0 1 auto;
    flex-wrap: wrap;
    gap: 3px 16px;
    min-width: 0;
}
.teaching-context__item,
.teaching-context__empty {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.8rem;
    line-height: 1.6;
    font-variant-numeric: tabular-nums;
}
.teaching-context__empty { color: #65716c; }
.teaching-context__progress {
    --teaching-progress-heading-inset: 28px;

    flex: 1 1 420px;
    min-width: 0;
}
.teaching-context__progress-heading { display: flex; align-items: flex-start; gap: 9px; }
.teaching-context__metrics {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 8px 16px;
    min-width: 0;
}
.teaching-context__progress-label { font-size: 0.78rem; font-weight: 700; }
.teaching-context__semester { font-size: 0.72rem; color: #65716c; }
.teaching-context__course-period { font-size: 0.78rem; line-height: 1.4; white-space: nowrap; }
.teaching-context__count--past { color: #166534; }
.teaching-context__count--future { color: #b91c1c; }
.teaching-context__progress-track {
    position: relative;
    margin-top: 10px;
    margin-inline-start: var(--teaching-progress-heading-inset);
}
.teaching-context__progress-marker {
    position: absolute;
    top: -3px;
    bottom: -3px;
    width: 2px;
    transform: translateX(-50%);
    background: #25332c;
}

@media (min-width: 960px) {
    .teaching-context__progress {
        flex: 0 1 min(100%, calc(50vw + var(--teaching-progress-heading-inset)));
        margin-inline-start: auto;
    }
}

@media (max-width: 599px) {
    .teaching-page--v4-mobile-navigation { display: flex; flex-direction: column; }
    .teaching-page--v4-mobile-navigation .teaching-chrome--mobile { order: -1; }

    .teaching-context__body { padding: 14px; }
    .teaching-context__progress { flex-basis: 100%; }
    .teaching-context__metrics {
        display: grid;
        flex: 1;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

.teaching-nav.teaching-nav--v4-mobile {
    display: block;
    padding: 3px;
    border: 1px solid var(--v4-line);
    border-radius: var(--v4-teaching-panel-radius, 12px);
    background: var(--v4-card);
    color: var(--v4-ink);
}
.teaching-nav__mobile-trigger {
    min-height: 44px;
    justify-content: space-between;
    letter-spacing: 0;
}
.teaching-nav__mobile-options {
    display: grid;
    gap: 2px;
    padding: 4px;
    border-top: 1px solid var(--v4-line);
}

.teaching-nav {
    border-radius: 16px;
    border: 1px solid rgba(148, 163, 184, 0.16);
    background: rgba(30, 41, 59, 0.8);
    padding: var(--teaching-navigation-padding);
    display: flex;
    align-items: center;
    gap: 8px;
}

.teaching-nav__buttons {
    width: 100%;
    flex-wrap: wrap;
    row-gap: 6px;
    height: auto !important;
    min-width: 0;
}

.teaching-nav__return {
    flex-shrink: 0;
    height: auto !important;
    margin-inline-start: auto;
}

.teaching-nav__button {
    min-height: var(--teaching-navigation-item-height) !important;
    height: auto !important;
    text-transform: none;
    letter-spacing: 0;
    font-weight: 650;
}

.teaching-nav__button--admin {
    margin-inline-start: auto !important;
}

.teaching-nav__button-title {
    font-weight: 650;
}

.teaching-nav.is-locked {
    opacity: 0.68;
}

.teaching-course-picker {
    display: flex;
    flex: 0 1 auto;
    flex-wrap: nowrap;
    align-items: center;
    gap: 6px;
    min-width: 0;
    max-width: 100%;
}

.teaching-course-back-btn,
.teaching-course-actions-btn {
    min-height: 36px;
    color: var(--v4-teaching-ink, #205576) !important;
    letter-spacing: 0;
}

.teaching-course-back-btn {
    flex: 0 0 auto;
}

.teaching-course-select {
    box-sizing: border-box;
    flex: 0 1 auto;
    width: auto;
    min-width: 150px;
    max-width: 280px;
    min-height: 36px;
    padding: 4px 26px 4px 9px;
    border: 1px solid #aebcc8;
    border-radius: 4px;
    background: #ffffff;
    color: #233147;
    font: inherit;
    font-size: 0.92rem;
    font-weight: 650;
    text-overflow: ellipsis;
    cursor: pointer;
}

@media (max-width: 1024px) {
    .teaching-course-picker {
        flex-wrap: nowrap;
    }

    .teaching-course-select {
        flex: 0 1 auto;
        min-width: 130px;
        max-width: 100%;
    }
}

.teaching-course-select:focus-visible {
    outline: 2px solid #155c88;
    outline-offset: 1px;
}

.teaching-course-select:disabled {
    opacity: 0.6;
    cursor: default;
}

.teaching-subnav {
    border: 1px solid rgba(37, 99, 235, 0.18);
    background: rgba(255, 255, 255, 0.84);
    box-shadow: 0 6px 16px rgba(15, 23, 42, 0.06);
    padding: 8px 12px;
}

.teaching-subnav.is-locked {
    opacity: 0.68;
    pointer-events: none;
}

.teaching-subnav__inner {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    width: 100%;
}

.teaching-subnav__courses {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    flex: 1;
}

.teaching-subnav__empty {
    display: flex;
    align-items: center;
    gap: 8px;
    min-height: 40px;
    color: rgba(30, 58, 138, 0.82);
    font-size: 0.88rem;
    font-weight: 600;
}

.teaching-subnav__course-btn {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 600;
    height: 30px !important;
    font-size: var(--teaching-course-button-font-size);
}

.teaching-subnav__course-btn--idle {
    background: rgba(219, 234, 254, 0.72) !important;
    color: #1e40af !important;
    border: 1px solid rgba(59, 130, 246, 0.28) !important;
}

.teaching-subnav__course-btn--idle:hover {
    background: rgba(191, 219, 254, 0.78) !important;
    color: #1e3a8a !important;
}

.teaching-subnav__course-btn--active {
    background: linear-gradient(135deg, #4f46e5, #6366f1) !important;
    color: #fff !important;
    box-shadow: 0 0 12px rgba(99, 102, 241, 0.45) !important;
}

.teaching-subnav__course-btn--overview {
    background: var(--teaching-overview-accent) !important;
    color: #fff !important;
    border: 1px solid rgba(234, 88, 12, 0.5) !important;
    font-weight: var(--teaching-overview-accent-font-weight);
}

.teaching-subnav__add-btn {
    color: #1e40af !important;
}

@media (max-width: 960px) {
    .teaching-subnav__inner {
        align-items: stretch;
        flex-direction: column;
    }

    .teaching-subnav__courses {
        display: grid;
        flex: none;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }

    .teaching-subnav__course-btn {
        justify-content: center;
        min-height: 44px !important;
        min-width: 0 !important;
        width: 100%;
    }

    .teaching-subnav__course-btn :deep(.v-btn__content) {
        display: block;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .teaching-subnav__course-btn--overview {
        grid-column: 1 / -1;
        justify-self: start;
        width: auto;
    }

    .teaching-subnav__empty {
        grid-column: 1 / -1;
        justify-content: center;
    }

    .teaching-subnav__actions {
        justify-content: center;
        margin-left: 0 !important;
        width: 100%;
    }

    .teaching-subnav__actions :deep(.v-btn) {
        min-height: 44px;
        min-width: 44px;
    }
}

@media (max-width: 700px) {
    .teaching-nav {
        align-items: stretch;
        flex-direction: column;
    }

    .teaching-nav__buttons {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }

    .teaching-nav__button {
        min-width: 0 !important;
        width: 100%;
    }

    .teaching-nav__button--admin {
        grid-column: 1 / -1;
        justify-self: end;
        width: auto;
    }

    .teaching-nav__button :deep(.v-btn__content) {
        min-width: 0;
    }

    .teaching-nav__button-title {
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

}

@media (max-width: 480px) {
    .teaching-nav__buttons {
        grid-template-columns: 1fr;
    }

    .teaching-dialog-actions {
        align-items: stretch;
        flex-direction: column;
        gap: 8px;
    }

    .teaching-dialog-actions :deep(.v-spacer) {
        display: none;
    }

    .teaching-dialog-actions :deep(.v-btn) {
        margin-inline: 0 !important;
        min-height: 44px;
        width: 100%;
    }
}

.teaching-content {
    margin-top: 2px;
}

.teaching-page--v4-layout :deep(.teaching-content) {
    --teaching-content-gutter: clamp(8px, 1.15vw, 16px);
    margin-inline: 0;
    padding-inline: var(--teaching-content-gutter);
}

.teaching-page--v4-course :deep(.teaching-content) {
    --teaching-content-gutter: 0px;
}

.teaching-page--v4-layout :deep(.teaching-content > :is(.v-col, .v-col-12)) {
    min-width: 0;
    margin-inline: auto;
    padding-inline: 0;
}

</style>

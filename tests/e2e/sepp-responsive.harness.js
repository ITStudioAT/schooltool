import { createApp, h, reactive, ref } from 'vue'
import axios from 'axios'
import { createPinia } from 'pinia'
import { createRouter, createWebHistory } from 'vue-router'
import { createVuetify } from 'vuetify'
import { VApp, VMain } from 'vuetify/components'
import 'vuetify/styles'
import { useStudentTimetablesUserStore } from '@/stores/studentsTimetables/StudentTimetablesUserStore'
import { useAdminStore } from '@/stores/admin/AdminStore'

const parameters = new URLSearchParams(location.search)
if (parameters.get('scenario') === 'admin-usage') {
    sessionStorage.setItem('sepp-usage-fixture', parameters.toString())
}
const usageFixture = location.pathname.startsWith('/admin/students-timetables/')
    ? new URLSearchParams(sessionStorage.getItem('sepp-usage-fixture') || '')
    : parameters
const scenario = usageFixture.get('scenario') || parameters.get('scenario') || 'student-overview'
if (scenario.startsWith('admin-')) {
    await import('../../resources/css/admin.css')
} else {
    await import('../../resources/css/homepage.css')
}
const dialog = parameters.get('dialog') || ''
const pinia = createPinia()
const student = {
    id: 1,
    code: 'fixture-student',
    student_code: 'fixture-student',
    canOpenStudentView: true,
    first_name: 'Alexandermaria',
    last_name: 'MustermannmitbesonderslangemDoppelnamen',
    email: 'alexandermaria.mustermannmitlangemnamen@example.test',
    class: '8AK',
    schoolclass: '8AK',
    religion: 'Römisch-katholisch',
    sex: 'w',
}
const courses = Array.from({ length: 8 }, (_, index) => ({
    key: `course-${index}`,
    selection_key: `course-${index}`,
    selection_keys: [`course-${index}`],
    code: `D${index + 1}`,
    course_title: 'Deutsche Sprache und Kommunikation mit wissenschaftlichen Arbeitstechniken',
    title: `D${index + 1} – Unterricht am Abend`,
    hours_label: '4 Wochenstunden',
    instruction_label: 'Präsenzunterricht und Fernunterricht',
    dates_count: 18,
    schedule_rows: [{ key: 'monday', label: 'Montag 17:50–21:05 · jede zweite Woche' }],
}))
const module = {
    code: 'D1', name: 'Deutsche Sprache und Kommunikation mit wissenschaftlichen Arbeitstechniken',
    selection_key: 'module-d1', hours: 4, courses,
}
const moduleGroups = [{ key: 'german', label: 'Sprachen und Kommunikation', modules: [module] }]
const selectionFields = [{
    key: 'instruction_type', label: 'Studienform', selected_value: 'evening',
    options: [{ value: 'evening', title: 'Abendunterricht mit Fernstudienanteilen' }],
}]
const studentStore = useStudentTimetablesUserStore(pinia)
studentStore.$patch({
    user: student,
    school: { id: 1, long_name: 'Bundesgymnasium für Berufstätige mit ausführlicher Schulbezeichnung', short_name: 'BG Wien' },
    config: { health: { queue_working: true } },
    overview: {
        student,
        selection: { instruction_type: 'evening' },
        student_information: {
            instruction_type: 'Abendunterricht mit Fernstudienanteilen', subject_plan: 'Allgemeinbildende höhere Schule',
            module_selection_groups: moduleGroups, main_module_selection_groups: moduleGroups,
            selection_fields: selectionFields, module_groups: [],
        },
    },
})
useAdminStore(pinia).config = { roles: ['admin'], selected_schoolyear: { name: '2026/2027', concerns: '2026/2027' } }

const route = reactive({ path: '/students-timetables/overview', params: {}, query: {} })
let component
const state = { pageLoading: false, studentTimetablesStore: studentStore }
let props = {}

if (scenario === 'admin-teaching-semesters') {
    component = (await import('@/pages/admin/teaching/settings/components/Entries.vue')).default
    route.query = { panel: 'entries', entry_category: 'Berechnung' }
    Object.assign(state, {
        activeAreaId: 10, activeCategory: 'Berechnung',
        areas: [{ id: 10, name: 'Unterstufe', semester_count: 1, semester_1_weight: 100, semester_2_weight: 0 }],
        gradingParts: [{ id: 1, teaching_entry_area_id: 10, name: 'Mitarbeit gesamt' }],
        entries: ['Auftrag', 'Mitarbeit', 'Typewriter', 'Prüfung'].map((name, index) => ({
            id: index + 1, name, short_name: name.slice(0, 2), category: 'Benotung',
            teaching_entry_area_id: 10, teaching_entry_grading_part_id: 1,
            has_properties: name !== 'Mitarbeit', properties_mode: name === 'Auftrag' ? 'free' : 'fixed',
            fixed_properties: name === 'Typewriter' ? ['erledigt', 'nicht erledigt', 'erledigt und gefehlt'] : name === 'Prüfung' ? ['1', '2', '3', '4', '5', 'F'] : [],
            property_evaluations: name === 'Typewriter' ? [
                { property: 'erledigt', evaluation: 'positive' },
                { property: 'nicht erledigt', evaluation: 'negative' },
                { property: 'erledigt und gefehlt', evaluation: 'neutral' },
            ] : [],
        })),
    })
} else if (['admin-week-menu', 'admin-usage'].includes(scenario)) {
    component = (await import('@/pages/admin/studentsTimetables/StudentsTimetables.vue')).default
    window.axios = axios
    const section = scenario === 'admin-week-menu' ? 'weeks' : 'usage'
    route.path = `/admin/students-timetables/${section}`
    route.params = { section }
    Object.assign(useAdminStore(pinia).config, {
        admin_tile_navigation_enabled: !usageFixture.has('classic'),
        roles: [usageFixture.get('role') || 'studentstimetables_admin'],
    })
} else if (scenario === 'admin-subjects') {
    component = (await import('@/pages/admin/studentsTimetables/subjectsOverview/SubjectsOverview.vue')).default
    route.params = { subsection: 'subject-plan-v2' }
    Object.assign(state, { subject_action: 'subject-plan-v2', studyProgram: 'normalstudium', subjectRows: [], settingsLoading: false })
} else if (scenario === 'admin-tests-dialog') {
    component = (await import('@/pages/admin/studentsTimetables/testsV3/TestsV3.vue')).default
    route.params = { subsection: 'students' }
    Object.assign(state, { studentV3TestSummaryDialog: true, testReadiness: { ready: true }, students: [] })
} else if (scenario === 'admin-import-preview') {
    window.axios = axios
    component = (await import('@/pages/admin/studentsTimetables/timetable/Timetable.vue')).default
    route.path = '/admin/students-timetables/timetable/imports/stundenplan/import'
    route.params = { subsection: 'imports', detail: 'stundenplan', action: 'import' }
    useAdminStore(pinia).config.selected_schoolyear = {
        id: 1, name: '2026/2027', concerns: '2026/2027', sem_2_start: '2027-02-15',
    }
    Object.assign(state, {
        subAction: 'imports', importPage: 'stundenplan', importSubPage: 'import',
        timetablePreview: {
            id: 42, original_filename: 'sokrates_ws26_3_260911.txt', import_status: 'preview',
            sections: { TT: 70 }, tt_courses: 2, tt_skipped_invalid: 0,
            tt_first_date: '2026-09-17', tt_last_date: '2027-02-11',
            date_plausibility: { is_plausible: true, message: 'Alle Termine liegen im persönlichen Schuljahr.' },
            replacement_scopes: [
                { key: 'semester1', label: '1. Semester', from: '2026-09-01', until: '2027-02-14' },
                { key: 'semester2', label: '2. Semester', from: '2027-02-15', until: '2027-08-31' },
            ],
        },
    })
} else if (scenario === 'admin-import-dialog') {
    component = (await import('@/pages/admin/studentsTimetables/timetable/Timetable.vue')).default
    route.params = { subsection: 'imports', detail: 'stundenplan', action: 'import' }
    Object.assign(state, {
        subAction: 'imports', importPage: 'stundenplan', importSubPage: 'import',
        recognitionDeleteDialog: true,
        recognitionDeleteTargetImport: { original_filename: 'AnerkennungsmodulemitbesonderslangemDateinamen2026.csv' },
    })
} else if (scenario.startsWith('admin-') && scenario !== 'admin-appbar') {
    component = (await import('@/pages/admin/studentsTimetables/timetableV3/TimetableV3.vue')).default
    route.path = '/admin/students-timetables/timetable-v3/overview'
    route.params = { section: 'timetable-v3', subsection: scenario.replace('admin-', '') }
    Object.assign(state, {
        isLoadingState: false, planningMode: 'with_student', selectedStudent: student,
        moduleSelectionGroups: moduleGroups, mainModuleSelectionGroups: moduleGroups,
        planningSelectionFields: selectionFields, schoolHoursLoaded: true,
        scheduleCreationMode: 'automatic', activeModuleGroupKey: 'german',
    })
    if (scenario === 'admin-availability') {
        window.axios = axios
        route.path = '/admin/students-timetables/timetable-v3/modules'
        route.params.subsection = 'modules'
        useAdminStore(pinia).config.admin_tile_navigation_enabled = true
        const timeLabel = minutes => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}:00`
        const periods = Object.fromEntries(Array.from({ length: 13 }, (_, index) => {
            const start = 650 + index * 50
            return [index + 3, [{ from: timeLabel(start), until: timeLabel(start + 45) }]]
        }))
        const grid = Object.fromEntries([1, 2, 3, 4, 5, 6].map(day => [day, {
            ...periods,
            1: [{ from: '09:00:00', until: '09:45:00' }],
            2: [{ from: '10:00:00', until: '10:45:00' }],
        }]))
        grid[4][8] = [{ from: '15:00:00', until: '15:20:00' }, { from: '15:30:00', until: '15:45:00' }]
        delete grid[5][8]
        Object.assign(state, {
            workspaceId: '66666666-6666-4666-8666-666666666666',
            availability: {
                grid,
                settings: JSON.parse(sessionStorage.getItem('sepp-fixture-availability') || '{"closed_days":[6],"closed_slots":[]}'),
                blocked_course_keys: [],
            },
        })
    }
    if (scenario === 'admin-class-selection') {
        window.axios = axios
        route.params.subsection = 'modules'
        route.path = '/admin/students-timetables/timetable-v3/modules'
        useAdminStore(pinia).config.admin_tile_navigation_enabled = !parameters.has('classic')
        useAdminStore(pinia).config.selected_schoolyear.id = 42
        const demoCourse = (key, title) => ({
            key, keys: [key], title, schedule_labels: ['Dienstag · 17:05–17:50'],
            timetable_entries: [{ key, weekday: 2, hour: 10, starts_at: '17:05', ends_at: '17:50' }],
        })
        const english = {
            selection_key: 'current:E2', code: 'E2', name: 'Englisch', hours: 2,
            courses: [
                demoCourse('e2-class', 'E2 – 2C – Angebot 1'),
                demoCourse('e2-class-alt', 'E2 – 2C – Angebot 2'),
                demoCourse('e2-blocked', 'E2 – 2C – Gesperrtes Angebot'),
                demoCourse('e2-other', 'E2 – 2A'),
                demoCourse('e2-prefix', 'E2 – 2C1'),
            ],
        }
        const german = {
            selection_key: 'current:D2', code: 'D2', name: 'Deutsch', hours: 2,
            courses: [demoCourse('d2-shared', 'D2 – 2C/2D')],
        }
        const previous = {
            selection_key: 'negative:E1', code: 'E1', name: 'Englisch', hours: 2,
            courses: [demoCourse('past-course', 'E1 – Früheres Modul')],
        }
        Object.assign(state, {
            selectedStudent: { studentCode: 'test-2c', className: '2C', firstName: 'Testperson', semester: 2 },
            workspaceId: '66666666-6666-4666-8666-666666666666',
            availability: { grid: {}, settings: { closed_days: [], closed_slots: ['2-10'] }, blocked_course_keys: ['e2-blocked'] },
            moduleSelectionGroups: [
                { key: 'finished', label: 'Abgeschlossene', count: 0, modules: [] },
                { key: 'negative', label: 'Negative', count: 1, modules: [previous] },
                { key: 'previous', label: 'Fehlende', count: 0, modules: [] },
                { key: 'current', label: 'Aktuelle', description: 'Für das aktuelle Semester', count: 2, modules: [english, german] },
                { key: 'additional', label: 'Vorziehen', count: 0, modules: [] },
            ],
            activeModuleGroupKey: 'current',
            selectedModuleKeys: ['negative:E1'],
            selectedCourseKeys: ['past-course'],
        })
    }
} else if (['student-create', 'student-results', 'student-adoption'].includes(scenario)) {
    component = (await import('@/pages/homepage/studentsTimetables/overviewV2/OverviewV2.vue')).default
    route.path = scenario === 'student-create' ? '/students-timetables/create'
        : scenario === 'student-results' ? '/students-timetables/create/results' : '/students-timetables/create/adoption'
    Object.assign(state, { scheduleCreationMode: scenario === 'student-create' ? 'automatic' : 'manual', activeModuleGroupKey: 'german' })
} else if (scenario === 'student-login') {
    component = (await import('@/pages/homepage/studentsTimetables/StudentTimetables.vue')).default
    state.login_step = 'code_sent'
} else if (scenario === 'student-profile') {
    component = (await import('@/pages/homepage/studentsTimetables/profile/Profile.vue')).default
} else if (scenario === 'student-legacy') {
    component = (await import('@/pages/homepage/studentsTimetables/overview/Overview.vue')).default
    Object.assign(state, { showManualTimetable: true, manualTimetableMode: 'personal' })
    studentStore.overview.personal_timetable = {
        id: 1,
        timetable: {
            weekdays: ['Mo', 'Di', 'Mi', 'Do', 'Fr'].map(label => ({ label })),
            semesters: [{ label: 'Wintersemester', weeks: [{ label: '14.–18. September', hours: [{
                hour: 1, from: '17:50', until: '18:35',
                cells: [{ courses: [{ label: 'D1', details: 'Deutsche Sprache und Kommunikation' }] }, {}, {}, {}, {}],
            }] }] }],
        },
    }
} else if (scenario === 'admin-appbar') {
    component = (await import('@/pages/admin/components/AdminAppBar.vue')).default
    props = {
        modelValue: false, isVisible: true, canManageSchoolwideSchoolyear: true, title: 'SEPP',
        selectedSchoolLogoSrc: '/wide-logo.svg',
        selectedSchoolyear: parameters.has('missing') ? null : { name: '2026/2027' },
        schoolwideActiveSchoolyear: parameters.has('missing') ? null : { name: '2026/2027' },
    }
} else if (scenario === 'shared-timetable') {
    component = (await import('@/pages/admin/studentsTimetables/timetableV3/TimetableV3PossibleTimetables.vue')).default
    props = {
        selectedIndex: 0, totalCount: 2, allowSaturdayLessons: true,
        timetables: [1, 2].map(number => ({
            key: `timetable-${number}`, number, type: 'full_green',
            slots: { '1-1': {
                key: 'lesson', code: 'D1', name: module.name, sourceLabel: 'D1 – Abendunterricht',
                courseGroup: { weekday: 1, hour: 1, starts_at: '17:50', ends_at: '18:35', dates: ['2026-09-14'] },
                conflicts: [], sameSlotEntries: [],
            } },
        })),
    }
} else {
    component = (await import('@/pages/homepage/studentsTimetables/overviewV2/OverviewV2.vue')).default
}

if (['student-results', 'admin-creation'].includes(scenario)) {
    Object.assign(state, {
        timetableCalculationStatus: 'success', selectedModuleKeys: ['module-d1'], selectedCourseKeys: ['course-0'],
        timetableCalculationResult: {
            summary: { possible_timetable_count: 2, checked_combinations: 128, total_combinations: 128 },
            timetables: [1, 2].map(number => ({
                key: `result-${number}`, number, type: 'full_green', metrics: { free_days: 3, gap_count: 0 },
                slots: { '1-1': {
                    key: 'course-0', code: 'D1', name: module.name, sourceLabel: 'D1 – Abendunterricht',
                    courseGroup: { weekday: 1, hour: 1, starts_at: '17:50', ends_at: '18:35', dates: ['2026-09-14'] },
                    conflicts: [], sameSlotEntries: [],
                } },
            })),
        },
    })
}

if (scenario === 'admin-creation' && parameters.has('open-slots')) {
    window.axios = axios
    useAdminStore(pinia).config.admin_tile_navigation_enabled = !parameters.has('classic')
    const workspaceId = '66666666-6666-4666-8666-666666666666'
    const context = { workspace_id: workspaceId, planning_mode: 'without_student', student_code: null }
    const lastHour = 16
    const timeLabel = minutes => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`
    const hours = Object.fromEntries(Array.from({ length: lastHour }, (_, index) => {
        const start = index < 10 ? 480 + index * 50 : 1125 + (index - 10) * 45
        return [index + 1, [{ from: timeLabel(start), until: timeLabel(start + 45) }]]
    }))
    const grid = Object.fromEntries([1, 2, 3, 4, 5, 6].map(day => [day, hours]))
    const filters = { include_saturday: true, free_days: null }
    const result = state.timetableCalculationResult
    Object.assign(state, {
        workspaceId,
        planningMode: 'without_student',
        selectedStudent: null,
        availability: { grid, settings: { closed_days: [], closed_slots: ['2-11'] }, blocked_course_keys: [] },
    })
    Object.assign(result, {
        context,
        fingerprint: 'a'.repeat(64),
        parameters: {
            ...context, selection: {}, selected_course_keys: state.selectedCourseKeys,
            constraints: { availableWeekdays: [1, 2, 3, 4, 5, 6] },
        },
        modules: [{ selection_key: 'module-d1', selected_course_keys: state.selectedCourseKeys }],
        timetables_meta: {
            current_page: 1, per_page: 100, last_page: 1, total: 2, unfiltered_total: 2, offset: 0, from: 1, to: 2, filters,
            option_counts: { include_saturday: 2, exclude_saturday: 2, free_days: { any: 2, maximum: 0, values: [] } },
        },
    })
    for (const [index, timetable] of result.timetables.entries()) {
        const original = timetable.slots['1-1']
        const firstHour = 10 + index
        const secondHour = firstHour + 2
        const entry = (weekday, hour) => ({
            ...original,
            key: `lesson-${weekday}-${hour}`,
            courseGroup: {
                ...original.courseGroup, weekday, hour, starts_at: hours[hour][0].from, ends_at: hours[hour][0].until,
                recurrence_label: '2-wöchig · B-Woche', sepp_week: 'B',
            },
        })
        timetable.slots = {
            [`2-${firstHour}`]: entry(2, firstHour),
            [`3-${secondHour}`]: entry(3, secondHour),
        }
    }

    if (parameters.has('open-slots')) {
        const meeting = (key, weekday, hour, dates, week = '') => ({
            key, weekday, hour, dates, semester: 1,
            starts_at: hours[hour][0].from, ends_at: hours[hour][0].until,
            recurrence_label: week ? `2-wöchig · ${week}-Woche` : '1-wöchig',
            ...(week ? { sepp_week: week, recurrence_interval: 2 } : {}),
        })
        const option = (title, timetable_entries, semester = 1) => ({
            key: timetable_entries[0].key, keys: timetable_entries.map(entry => entry.key),
            title, timetable_semester: semester, timetable_entries,
        })
        const monday = key => meeting(key, 1, 11, ['2026-12-28', '2027-01-11'])
        const secondMeeting = (key, dates, week = '') => meeting(key, 2, 10, dates, week)
        const expectedGroups = [
            ['negative', 'Negative', 'M2', 'Mathematik', [
                option('M2 – Konflikt am zweiten Termin', [
                    monday('m2-first'), secondMeeting('m2-second', ['2026-12-29']),
                ]),
            ]],
            ['previous', 'Fehlende', 'GW2', 'Geografie', [
                option('GW2 – Montag', [monday('geo')]),
                option('GW2 – Nicht mehr aktiv', [monday('inactive')]),
                option('GW2 – Ohne abgesagten Termin', [
                    meeting('partial-first', 5, 11, ['2027-01-08']),
                    secondMeeting('partial-second', ['2026-12-29', '2027-01-05']),
                ]),
                option('GW2 – Verschobene Uhrzeit', [
                    meeting('shift-first', 5, 11, ['2027-01-08']),
                    meeting('shift-second', 2, 9, ['2026-12-29', '2027-01-05']),
                ]),
            ]],
            ['current', 'Aktuelle', 'E2', 'Englisch', [
                option('E2 – Wechselgruppe', [
                    meeting('eng-first', 1, 11, ['2027-01-04'], 'B'),
                    meeting('eng-next', 1, 12, ['2027-01-04'], 'B'),
                    meeting('eng-other-week', 1, 13, ['2027-01-11'], 'A'),
                    secondMeeting('eng-second', ['2027-01-05'], 'B'),
                ]),
                option('E2 – Gesperrter Zusatztermin', [
                    monday('blocked-first'), meeting('blocked-second', 5, 14, ['2027-01-15']),
                ]),
                option('E2 – Nur im Sommer', [
                    meeting('summer', 1, 11, ['2027-03-01']),
                ], 2),
                option('E2 – Bereits im Plan', [
                    monday('duplicate-first'), secondMeeting('course-0', ['2026-12-29'], 'A'),
                ]),
            ]],
            ['additional', 'Vorziehen', 'GSK3', 'Geschichte', [
                option('GSK3 – Montag', [monday('history')]),
            ]],
            ['finished', 'Abgeschlossene', 'D2', 'Deutsch', [
                option('D2 – Schon bestanden', [monday('completed')]),
            ]],
        ].map(([key, label, code, name, courses]) => ({
            key, label, modules: [{ code, name, selection_key: `${key}:${code}`, hours: 2, courses }],
        }))
        if (parameters.has('long-offers')) {
            expectedGroups[3].modules[0].courses.push(...Array.from({ length: 8 }, (_, index) => {
                const number = index + 1
                return option(`GSK3 – Zusatzangebot ${number}`, [
                    monday(`history-extra-${number}`),
                    meeting(`history-extra-saturday-${number}`, 6, 15, ['2027-01-09']),
                ])
            }))
        }
        expectedGroups[2].modules.push(module)
        Object.assign(state, {
            planningMode: 'with_student',
            selectedStudent: student,
            studentSelectionDetailsCode: student.student_code,
            moduleSelectionGroups: expectedGroups,
            timetableFilters: filters,
        })
        Object.assign(state.availability, {
            settings: { closed_days: [], closed_slots: ['5-14'] },
            blocked_course_keys: ['blocked-second'],
            course_schedule_adjustments: {
                inactive: null,
                'partial-second': { dates: ['2027-01-05'], recurrence_label: '1-wöchig' },
                'shift-second': { meeting_times: [
                    { date: '2026-12-29', from: '15:20', until: '15:40' },
                    { date: '2027-01-05', from: hours[9][0].from, until: hours[9][0].until },
                ] },
            },
        })
        Object.assign(result.context, { planning_mode: 'with_student', student_code: student.student_code })
        Object.assign(result.parameters, result.context)
        sessionStorage.setItem('sepp-fixture-open-slot-availability', JSON.stringify(state.availability))
        const occupied = result.timetables[0].slots['2-10']
        occupied.courseGroup = secondMeeting('course-0', ['29.12.2026', '12.1.2027'], 'A')
        occupied.name = 'Deutsch'
        occupied.sourceLabel = 'D1 – A-Gruppe'
        result.timetables[0].slots['3-12'].courseGroup.semester = 1
        result.timetables[1].slots['2-11'].courseGroup.semester = 1
        result.timetables[1].slots['3-13'].courseGroup.semester = 1

        if (parameters.has('manual')) {
            route.params.subsection = 'adoption'
            route.path = '/admin/students-timetables/timetable-v3/adoption'
            const manualEntries = [occupied.courseGroup]
            if (parameters.has('manual-hour-toggle')) {
                manualEntries.push(meeting('course-0-later', 3, 13, ['2027-01-06']))
            }
            const manualCourse = option('D1 – A-Gruppe', manualEntries)
            expectedGroups[2].modules[1] = {
                ...module, courses: [manualCourse],
            }
            Object.assign(state, {
                timetableAdoptionReturnStep: 'modules',
                timetableCalculationResult: null,
                scheduleCreationMode: 'manual',
                manualSelectedCourseKeys: parameters.has('blank-plan') ? [] : manualCourse.keys,
            })
        } else if (parameters.has('slot-entry')) {
            state.storedState = { manualTimetableDraft: {
                source: 'automatic', mode: 'with_student', studentCode: student.student_code, planningValues: {},
                fingerprint: result.fingerprint, timetableKey: result.timetables[0].key, timetableIndex: 0,
                selectedCourseKeys: ['geo'], removedCourseKeys: [],
            } }
        }
        sessionStorage.setItem('sepp-fixture-open-slot-draft', JSON.stringify(state.storedState || null))
    }
}

if (dialog === 'module') Object.assign(state, { moduleCoursesDialogOpen: true, moduleCourseDialogModule: module })
if (dialog === 'info') state.studentInfoDialogOpen = true
if (dialog === 'study') state.studyInfoDialogOpen = true
if (dialog === 'drawer') state.showDrawer = true

// Preserve real templates, CSS, computed properties and interactions. Only replace
// network initialization and persistence; fixtures must never access live records.
const fixture = {
    ...component,
    created: ['admin-week-menu', 'admin-usage'].includes(scenario) ? component.created : undefined,
    beforeMount: undefined, mounted: undefined, beforeRouteUpdate: undefined,
    watch: scenario === 'admin-import-preview' ? {
        'timetablePreview.id': component.watch['timetablePreview.id'],
        timetableComparisonSelection: component.watch.timetableComparisonSelection,
    } : {},
    data() { return { ...component.data?.call(this), ...state } },
}
const selectedIndex = ref(0)
const app = createApp({
    render() {
        return h(VApp, {}, { default: () => h(VMain, {}, {
            default: () => h(fixture, {
                ...props,
                ...(scenario === 'shared-timetable' ? { selectedIndex: selectedIndex.value, onNavigate: index => selectedIndex.value = index } : {}),
            }),
        }) })
    },
})
app.config.globalProperties.$route = route
app.config.globalProperties.$router = {
    push({ path, query }) {
        if (scenario !== 'admin-creation' || !parameters.has('slot-entry')) return
        route.path = path
        route.params.subsection = path.split('/').at(-1)
        route.query = query
    },
    replace({ path }) {
        if (scenario === 'admin-week-menu') history.replaceState({}, '', path)
    },
}
app.use(pinia).use(createVuetify())
if (scenario === 'admin-usage') {
    const statisticsRouter = createRouter({
        history: createWebHistory(),
        routes: [
            { path: '/', redirect: '/admin/students-timetables/timetable-v3/overview' },
            { path: '/admin/students-timetables/:section/:subsection?', component: fixture },
        ],
    })
    app.use(statisticsRouter)
    await statisticsRouter.isReady()
}
app.mount('#app')
document.documentElement.dataset.fixtureReady = 'true'

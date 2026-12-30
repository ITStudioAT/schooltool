import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import axios from 'axios'
import { flushPromises, mount } from '@vue/test-utils'
import { createTestingPinia } from '@pinia/testing'
import { createPinia, setActivePinia } from 'pinia'
import CourseDates from '@/pages/admin/teaching/overview/components/CourseDates.vue'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

vi.mock('axios', () => ({
    default: {
        get: vi.fn(),
        post: vi.fn(),
        delete: vi.fn(),
    },
}))

describe('CourseDates course-specific schema', () => {
    it('omits curriculum selections and adopted content when the teacher disables curricula', () => {
        const computed = (CourseDates as any).computed
        const context = {
            config: { user: { teaching_curricula_enabled: false } },
            selected_course: { teaching_curriculum_id: 12, teaching_curriculum: { id: 12, title: 'Curriculum' } },
            curriculaEnabled: false,
        }

        expect(computed.curriculaEnabled.call(context)).toBe(false)
        expect(computed.selectedCourseCurriculumId.call(context)).toBe(null)
        expect(computed.selectedCourseCurriculumTitle.call(context)).toBe('')
        expect(computed.selectedCourseCurriculumTopics.call(context)).toEqual([])
        expect((CourseDates as any).methods.courseDateAdoptedMaterials.call(context, {
            adopted_materials: [{ title: 'Einheit' }],
        })).toEqual([])
    })

    beforeEach(() => {
        vi.clearAllMocks()
    })

    it('prefers the selected course schema snapshot for semester count', () => {
        const computed = (CourseDates as any).computed
        const ctx: Record<string, unknown> = {
            selected_course: {
                teaching_schema_id: 'schema-teacher',
                teacher_teaching_schema: {
                    id: 'schema-teacher',
                    grading: { semester_count: 2 },
                },
            },
            teachingStore: {
                schemaById: () => ({ id: 'schema-global', grading: { semester_count: 1 } }),
            },
        }

        ctx.selectedCourseSchema = computed.selectedCourseSchema.call(ctx)

        expect((ctx.selectedCourseSchema as any).id).toBe('schema-teacher')
        expect(computed.semesterCount.call(ctx)).toBe(2)
    })

    it('filters course dates by the selected semester', () => {
        const computed = (CourseDates as any).computed
        const context = {
            selected_course: {
                course_dates: [
                    { id: 1, date: '2026-01-12' },
                    { id: 2, date: '2026-02-09' },
                    { id: 3, date: '2026-06-15' },
                ],
            },
            semesterCount: 2,
            activeSemester: 1,
            sem2StartDate: '2026-02-09',
        }

        expect(computed.filteredCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([1])

        context.activeSemester = 2
        expect(computed.filteredCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([2, 3])

        context.activeSemester = 3
        expect(computed.filteredCourseDates.call(context).map((courseDate: { id: number }) => courseDate.id))
            .toEqual([1, 2, 3])
    })

    it('keeps a linked date outside the active semester in the chronological V4 overview list', () => {
        const { computed } = CourseDates as any
        const semesterDate = { id: 501, date: '2026-01-12' }
        const linkedDate = { id: 502, date: '2026-06-15', content: 'Unterrichtsstoff' }
        const context = {
            v4Layout: true,
            selected_course: { course_dates: [semesterDate, linkedDate] },
            selected_courseDate: { id: linkedDate.id },
            displayedCourseDates: [semesterDate],
            highlightedCourseDate: semesterDate,
            get workspaceSelectedDate() {
                return computed.workspaceSelectedDate.call(this)
            },
            get workspaceDateOutsideSemester() {
                return computed.workspaceDateOutsideSemester.call(this)
            },
            get workspaceDateOptions() {
                return computed.workspaceDateOptions.call(this)
            },
            get dateDetailRows() {
                return computed.dateDetailRows.call(this)
            },
        }

        expect(context.workspaceDateOptions).toEqual([linkedDate, semesterDate])
        expect(context.dateDetailRows).toEqual([semesterDate, linkedDate])
    })

    it('keeps the active V4 date selected on repeat clicks and while editing or saving', () => {
        const { selectCourseDate } = (CourseDates as any).methods
        const activeDate = { id: 501 }
        const otherDate = { id: 502 }
        const replaceRoute = vi.fn().mockResolvedValue(undefined)
        const context = {
            v4Layout: true,
            selected_courseDate: activeDate,
            isEditingContent: false,
            isBusyDateUi: false,
            $route: { query: { course: '23', panel: 'dates', date: '501' } },
            $router: { replace: replaceRoute },
        }

        selectCourseDate.call(context, activeDate)
        context.isEditingContent = true
        selectCourseDate.call(context, otherDate)
        context.isEditingContent = false
        context.isBusyDateUi = true
        selectCourseDate.call(context, otherDate)

        expect(context.selected_courseDate).toBe(activeDate)
        expect(replaceRoute).not.toHaveBeenCalled()

        context.isBusyDateUi = false
        selectCourseDate.call(context, otherDate)

        expect(context.selected_courseDate).toBe(otherDate)
        expect(replaceRoute).toHaveBeenCalledWith({ query: { course: '23', panel: 'dates', date: '502' } })
    })

    it('shows the Curriculum card beside Termine with assigned and unassigned states', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const curriculumCardStart = source.indexOf('data-testid="course-dates-curriculum-card"')
        const curriculumCardEnd = source.indexOf('<v-dialog v-model="deleteAllDatesDialogOpen"')
        const curriculumCard = source.slice(curriculumCardStart, curriculumCardEnd)

        expect(source).toContain('class="course-dates-panels"')
        expect(source).toContain('class="course-dates-panel"')
        expect(source).toContain('data-testid="course-dates-curriculum-card"')
        expect(source.indexOf('class="course-dates-panel"'))
            .toBeLessThan(source.indexOf('data-testid="course-dates-curriculum-card"'))
        expect(curriculumCard).toContain('Curriculum')
        expect(curriculumCard).toContain('v-if="!selectedCourseCurriculumId"')
        expect(curriculumCard).toContain('Diesem Kurs ist kein Curriculum zugewiesen.')
        expect(curriculumCard).toContain('Curriculum hinzufügen')
        expect(curriculumCard).toContain('@click="openCurriculumAssignmentDialog"')
        expect(curriculumCard).toContain('v-if="selectedCourseCurriculumUnitCount"')
        expect(curriculumCard).toContain('{{ selectedCourseCurriculumUnitCount }}')
        expect(curriculumCard).toContain('v-else-if="selectedCourseCurriculumTopics.length"')
        expect(curriculumCard).toContain('in selectedCourseCurriculumTopics')
        expect(curriculumCard).toContain('in topic.units')
        expect(source).toContain('class="course-date-curriculum-connector"')
        expect(source).toContain('v-if="!v4Layout && curriculaEnabled && selected_courseDate && selectedCurriculumItem && !isSelectedCurriculumItemLinked"')
        expect(source).toContain('data-testid="connect-date-curriculum-item"')
        expect(source).toContain('<v-icon size="14" color="success" class="mr-1">mdi-link-variant</v-icon>')
        expect(source.match(/^\s+icon="mdi-link-off"$/gm)).toHaveLength(3)
        expect(source.match(/^\s+icon="mdi-link-variant-off"$/gm)).toBeNull()
        expect(source.match(/^\s+title="Curriculum-Verknüpfung lösen"$/gm)).toHaveLength(2)
        expect(source.match(/^\s+size="22"$/gm)).toHaveLength(3)
        expect(source).toContain('.course-date-adopt-btn {\n    border: 2px solid rgb(var(--v-theme-surface));')
        expect(source).toContain('0 0 7px rgba(var(--v-theme-error), 0.3)')
        expect(source).toContain('.course-date-adopt-btn :deep(.v-icon) {\n    font-size: 15px;')
        expect(source).toContain('.course-date-adopt-btn:hover {')
        expect(source).toContain('.course-date-curriculum-stack {\n    display: flex;\n    flex-direction: column;\n    gap: 5px;')
        expect(source).toContain('@click.stop="linkSelectedDateAndCurriculumItem"')
        expect(source).not.toContain('course-date-curriculum-connector__button--linked')
        expect(source).toContain('@click="clearDateAndCurriculumSelection"')
        expect(source).toContain('.course-date-curriculum-connector {')
        expect(source).toContain('.course-dates-panels--connector-visible {')
        expect(source).toContain('grid-template-columns: repeat(2, minmax(0, 1fr));')
        expect(source).toContain('grid-template-columns: minmax(0, 1fr) 64px minmax(0, 1fr);')
        expect(source).toContain('size="default"')
        expect(source).toContain('.course-date-curriculum-connector__core::before {')
        expect(source).toContain('0 0 18px rgba(var(--v-theme-success), 0.14)')
        expect(source).toContain('position: fixed;')
        expect(source).toContain('top: 50vh;')
        expect(source).toContain('transform: translateY(-50%);')
        expect(curriculumCard).toContain('Dieses Curriculum enthält keine Inhalte.')
        expect(source).toContain('<v-dialog v-if="curriculaEnabled" v-model="curriculumAssignmentDialogOpen" persistent max-width="520">')
        expect(source).toContain('v-model="curriculumAssignmentSelectionId"')
        expect(source).toContain('label="Curriculum auswählen"')
        expect(source).toContain('@click="cancelCurriculumAssignment"')
        expect(source).toContain('@click="saveCurriculumAssignment"')
        expect(curriculumCard).toContain('data-testid="remove-course-curriculum"')
        expect(curriculumCard).toContain('@click="openCurriculumRemovalDialog"')
        expect(source).toContain('<v-dialog v-if="curriculaEnabled" v-model="curriculumRemovalDialogOpen" persistent max-width="560">')
        expect(source).toContain('v-if="curriculumDateAssignmentCount > 0"')
        expect(source).toContain('@click="confirmCurriculumRemoval"')
        expect(source).toContain('courseDateInlineContent(courseDate)')
        expect(source).toContain('loadSelectedCourseCurriculumDetail')
        expect(source).not.toContain('mdi-eye-off-outline')
    })

    it('normalizes assigned curriculum topics and units for the Curriculum card', () => {
        const computed = (CourseDates as any).computed
        const context = {
            selectedCourseCurriculumForContent: {
                topics: [
                    {
                        id: 'topic-1',
                        title: 'Grundlagen',
                        units: [
                            { id: 'unit-1', title: 'Office 365', is_exam: false },
                            { id: 'unit-2', title: 'Prüfung', is_exam: true },
                        ],
                    },
                ],
            },
        }

        expect(computed.selectedCourseCurriculumTopics.call(context)).toEqual([
            {
                key: 'topic-1',
                selectionKey: 'topic:topic-1',
                title: 'Grundlagen',
                units: [
                    {
                        key: 'unit-1',
                        selectionKey: 'unit:topic-1:unit-1',
                        title: 'Office 365',
                        isExam: false,
                        assignedDates: [],
                        assignedCourseDates: [],
                    },
                    {
                        key: 'unit-2',
                        selectionKey: 'unit:topic-1:unit-2',
                        title: 'Prüfung',
                        isExam: true,
                        assignedDates: [],
                        assignedCourseDates: [],
                    },
                ],
            },
        ])
    })

    it('counts all units shown in the assigned curriculum', () => {
        const computed = (CourseDates as any).computed

        expect(computed.selectedCourseCurriculumUnitCount.call({
            selectedCourseCurriculumTopics: [
                { units: [{ id: 1 }, { id: 2 }] },
                { units: [{ id: 3 }] },
            ],
        })).toBe(3)
    })

    it('shows linked course dates beneath curriculum unit titles', () => {
        const computed = (CourseDates as any).computed
        const methods = (CourseDates as any).methods
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const context = {
            selectedCourseCurriculumForContent: {
                topics: [
                    {
                        id: 'topic-1',
                        title: 'Grundlagen',
                        units: [{ id: 'unit-1', title: 'Office 365' }],
                    },
                ],
            },
            selected_course: {
                course_dates: [
                    {
                        id: 318,
                        date: '2026-07-21',
                        adopted_materials: [{ title: 'Grundlagen: Office 365' }],
                    },
                    {
                        id: 319,
                        date: '2026-07-23',
                        adopted_materials: [{ title: 'Grundlagen: Office 365' }],
                    },
                    {
                        id: 320,
                        date: '2026-07-24',
                        adopted_materials: [{ title: 'Grundlagen: Andere Einheit' }],
                    },
                ],
            },
        }

        const topics = computed.selectedCourseCurriculumTopics.call(context)
        const dateLabel = methods.formatCurriculumUnitAssignedDates.call(
            { formatDate: methods.formatDate, getWeekday: methods.getWeekday },
            topics[0].units[0].assignedDates,
        )

        expect(topics[0].units[0].assignedDates).toEqual(['2026-07-21', '2026-07-23'])
        expect(topics[0].units[0].assignedCourseDates).toEqual([
            { courseDateId: 318, date: '2026-07-21' },
            { courseDateId: 319, date: '2026-07-23' },
        ])
        expect(dateLabel).toBe('Di, 21.07.2026 · Do, 23.07.2026')
        expect(source).toContain('<v-icon icon="mdi-link-variant" size="14" color="success" />')
        expect(source).toContain('class="course-curriculum-item__assignments course-date-curriculum-stack mt-1"')
        expect(source).toContain('icon="mdi-link-off"')
        expect(source).toContain('class="course-date-adopt-btn ml-auto flex-shrink-0"')
        expect(source).toContain('course-curriculum-item__assignment d-flex align-center')
        expect(source).toContain('.course-curriculum-item__assignment {')
        expect(source).toContain('.course-curriculum-item__assignments {\n    padding-bottom: 5px;')
        expect(source).toContain('text-caption text-medium-emphasis font-weight-bold')
        expect(source).toContain('@click.stop="unlinkCurriculumUnitFromDate(topic, unit, assignment)"')
        expect(source).not.toContain('course-curriculum-item--assigned')
        expect(source).toContain("'course-curriculum-item__assignment--selected': isCurriculumAssignmentForSelectedCourseDate(assignment)")
        expect(source).toContain('.course-curriculum-item__assignment--selected {')
        expect(source).toContain('background: rgba(var(--v-theme-success), 0.16);')
        expect(source).toContain('font-size: 0.84rem !important;')
        expect(methods.curriculumUnitPrependIcon(
            topics[0].units[0],
        )).toBe('mdi-circle-small')
        expect(methods.curriculumUnitPrependIcon(
            { isExam: true },
        )).toBe('mdi-clipboard-text-outline')
        expect(methods.isCurriculumAssignmentForSelectedCourseDate.call(
            { selected_courseDate: { date: '2026-07-21' } },
            topics[0].units[0].assignedCourseDates[0],
        )).toBe(true)
        expect(methods.isCurriculumAssignmentForSelectedCourseDate.call(
            { selected_courseDate: { date: '2026-07-24' } },
            topics[0].units[0].assignedCourseDates[0],
        )).toBe(false)
        expect(methods.isCurriculumUnitForSelectedCourseDate.call(
            {
                selected_courseDate: { date: '2026-07-21' },
                isCurriculumAssignmentForSelectedCourseDate: methods.isCurriculumAssignmentForSelectedCourseDate,
            },
            topics[0].units[0],
        )).toBe(true)
        expect(methods.isCurriculumUnitForSelectedCourseDate.call(
            {
                selected_courseDate: { date: '2026-07-24' },
                isCurriculumAssignmentForSelectedCourseDate: methods.isCurriculumAssignmentForSelectedCourseDate,
            },
            topics[0].units[0],
        )).toBe(false)
        expect(source).toContain(':prepend-icon="curriculumUnitPrependIcon(unit)"')
    })

    it('allows selecting a course date by clicking its assigned curriculum list', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const assignedCurriculumListStart = source.indexOf('v-if="courseDateAdoptedMaterials(courseDate).length"')
        const assignedCurriculumListEnd = source.indexOf('<div class="course-date-curriculum-stack">', assignedCurriculumListStart)
        const assignedCurriculumListTag = source.slice(assignedCurriculumListStart, assignedCurriculumListEnd)

        expect(assignedCurriculumListTag).not.toContain('@click.stop')
        expect(source).toContain('@click.stop="deleteAdoptedMaterialGroup(group.materials[0])"')
        expect(source).toContain('@click.stop="openAdoptedMaterialOverview(material)"')
    })

    it('unlinks a curriculum unit directly from its date in the curriculum list', async () => {
        const methods = (CourseDates as any).methods
        const matchingAssignment = { id: 1, title: 'Grundlagen: Office 365' }
        const matchingMaterial = { id: 2, title: 'Grundlagen: Office 365' }
        const otherAssignment = { id: 3, title: 'Grundlagen: Andere Einheit' }
        const context: Record<string, any> = {
            deletingAdoptedId: null,
            unlinkingCurriculumAssignmentKey: null,
            selected_courseDate: null,
            selected_course: {
                course_dates: [
                    {
                        id: 318,
                        date: '2026-07-21',
                        adopted_materials: [matchingAssignment, matchingMaterial, otherAssignment],
                    },
                ],
            },
            courseStore: { index: vi.fn().mockResolvedValue(undefined) },
            syncSelectedCourseDateFromCourse: vi.fn(),
        }
        Object.assign(context, methods)
        vi.mocked(axios.delete).mockResolvedValue({ data: null })

        await methods.unlinkCurriculumUnitFromDate.call(
            context,
            { title: 'Grundlagen' },
            { title: 'Office 365', selectionKey: 'unit:topic-1:unit-1' },
            { courseDateId: 318, date: '2026-07-21' },
        )

        expect(axios.delete).toHaveBeenCalledTimes(2)
        expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching/course_date_materials/1')
        expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching/course_date_materials/2')
        expect(axios.delete).not.toHaveBeenCalledWith('/api/admin/teaching/course_date_materials/3')
        expect(context.courseStore.index).toHaveBeenCalledTimes(1)
        expect(context.unlinkingCurriculumAssignmentKey).toBeNull()
    })

    it('allows selecting units but not topics', () => {
        const computed = (CourseDates as any).computed
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const context: Record<string, any> = {
            selectedCourseCurriculumForContent: {
                topics: [
                    { id: 'topic-with-units', title: 'Grundlagen', units: [{ id: 'unit-1', title: 'Office 365' }] },
                    { id: 'topic-without-units', title: 'Projekt', units: [] },
                ],
            },
            selectedCurriculumItemKey: null,
        }

        const topics = computed.selectedCourseCurriculumTopics.call(context)

        context.selectedCurriculumItemKey = topics[0].selectionKey
        expect(computed.selectedCurriculumItem.call(context)).toBeNull()
        context.selectedCurriculumItemKey = topics[0].units[0].selectionKey
        expect(computed.selectedCurriculumItem.call(context)?.label).toBe('Grundlagen: Office 365')
        expect(source).not.toContain('@click="selectCurriculumItem(topic.selectionKey)"')
        expect(source).toContain('@click="selectCurriculumItem(unit.selectionKey)"')
        expect(source).toContain('course-curriculum-item--topic')
    })

    it('allows only one curriculum item to be selected at a time', () => {
        const methods = (CourseDates as any).methods
        const context: Record<string, string | null> = { selectedCurriculumItemKey: null }

        methods.selectCurriculumItem.call(context, 'unit:topic-1:unit-1')
        expect(context.selectedCurriculumItemKey).toBe('unit:topic-1:unit-1')

        methods.selectCurriculumItem.call(context, 'unit:topic-1:unit-2')
        expect(context.selectedCurriculumItemKey).toBe('unit:topic-1:unit-2')

        methods.selectCurriculumItem.call(context, 'unit:topic-1:unit-2')
        expect(context.selectedCurriculumItemKey).toBeNull()
    })

    it('connects the selected date with the selected curriculum unit', async () => {
        const computed = (CourseDates as any).computed
        const methods = (CourseDates as any).methods
        const sharedMaterial = { id: 10, title: 'Grundlagenblatt' }
        const context: Record<string, any> = {
            selectedCurriculumItemKey: 'unit:topic-1:unit-1',
            selectedCourseCurriculumForContent: {
                topics: [
                    {
                        id: 'topic-1',
                        title: 'Grundlagen',
                        materials: [sharedMaterial],
                        units: [
                            {
                                id: 'unit-1',
                                title: 'Office 365',
                                materials: [sharedMaterial, { id: 11, title: 'Übung' }],
                            },
                        ],
                    },
                ],
            },
            selected_courseDate: { id: 277 },
            connectingCurriculumItem: false,
            isSelectedCurriculumItemLinked: false,
            openAdoptDialog: vi.fn().mockResolvedValue(undefined),
            confirmAdopt: vi.fn().mockResolvedValue(undefined),
            deleteAdoptedMaterialGroup: vi.fn().mockResolvedValue(undefined),
            syncSelectedCourseDateFromCourse: vi.fn(),
        }

        context.selectedCurriculumItem = computed.selectedCurriculumItem.call(context)

        expect(context.selectedCurriculumItem).toEqual({
            label: 'Grundlagen: Office 365',
            materials: [sharedMaterial, { id: 11, title: 'Übung' }],
        })

        context.selectedCurriculumItemKey = 'topic:topic-1'
        expect(computed.selectedCurriculumItem.call(context)).toBeNull()
        context.selectedCurriculumItemKey = 'unit:topic-1:unit-1'

        await methods.linkSelectedDateAndCurriculumItem.call(context)

        expect(context.openAdoptDialog).toHaveBeenCalledWith(context.selected_courseDate, context.selectedCurriculumItem)
        expect(context.confirmAdopt).toHaveBeenCalledTimes(1)
        expect(context.deleteAdoptedMaterialGroup).not.toHaveBeenCalled()
        expect(context.syncSelectedCourseDateFromCourse).toHaveBeenCalledTimes(1)
        expect(context.connectingCurriculumItem).toBe(false)

        context.isSelectedCurriculumItemLinked = true

        await methods.linkSelectedDateAndCurriculumItem.call(context)

        expect(context.deleteAdoptedMaterialGroup).not.toHaveBeenCalled()
        expect(context.openAdoptDialog).toHaveBeenCalledTimes(1)
        expect(context.syncSelectedCourseDateFromCourse).toHaveBeenCalledTimes(1)
        expect(context.connectingCurriculumItem).toBe(false)
    })

    it('refreshes the selected date after the direct x button unlinks a curriculum unit', async () => {
        const methods = (CourseDates as any).methods
        const assignment = { id: 1, title: 'Einleitung/Überblick: Einleitung/Überblick' }
        const selectedCourseDate = { id: 318, adopted_materials: [assignment] }
        const refreshedCourseDate = { id: 318, adopted_materials: [] }
        const context: Record<string, any> = {
            deletingAdoptedId: null,
            selected_courseDate: selectedCourseDate,
            selected_course: { course_dates: [selectedCourseDate] },
            courseStore: {
                index: vi.fn(async () => {
                    context.selected_course = { course_dates: [refreshedCourseDate] }
                }),
            },
            syncSelectedCourseDateFromCourse: methods.syncSelectedCourseDateFromCourse,
        }

        vi.mocked(axios.delete).mockResolvedValue({ data: null })

        await methods.deleteAdoptedMaterial.call(context, assignment)

        expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching/course_date_materials/1')
        expect(context.courseStore.index).toHaveBeenCalledTimes(1)
        expect(context.selected_courseDate).toBe(refreshedCourseDate)
        expect(context.deletingAdoptedId).toBeNull()
    })

    it('clears both selections when clicking outside the connector button', () => {
        const methods = (CourseDates as any).methods
        const replace = vi.fn().mockResolvedValue(undefined)
        const context: Record<string, any> = {
            selected_courseDate: { id: 277 },
            selectedCurriculumItemKey: 'unit:topic-1:unit-1',
            $route: { query: { course: '16', date: '277', panel: 'dates' } },
            $router: { replace },
        }

        methods.clearDateAndCurriculumSelection.call(context)

        expect(context.selected_courseDate).toBeNull()
        expect(context.selectedCurriculumItemKey).toBeNull()
        expect(replace).toHaveBeenCalledWith({
            query: { course: '16', panel: 'dates' },
        })
    })

    it('loads the full assigned curriculum before rendering its topics', async () => {
        const show = vi.fn().mockResolvedValue({
            id: 3,
            title: 'DGB 1',
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [] }],
        })
        const context: Record<string, any> = {
            selectedCourseCurriculumId: 3,
            selectedCurriculumDetail: null,
            selectedCurriculumDetailLoadingId: null,
            curriculumStore: { show },
        }

        await (CourseDates as any).methods.loadSelectedCourseCurriculumDetail.call(context)

        expect(show).toHaveBeenCalledWith(3)
        expect(context.selectedCurriculumDetail).toEqual({
            id: 3,
            title: 'DGB 1',
            topics: [{ id: 'topic-1', title: 'Grundlagen', units: [] }],
        })
        expect(context.selectedCurriculumDetailLoadingId).toBeNull()
    })

    it('keeps the date actions in the legacy Termine row and removes the entry area chip', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const termineRowPosition = source.indexOf('<v-card-title v-if="!v4Layout"')
        const countPosition = source.indexOf('{{ displayedCourseDatesCount }}', termineRowPosition)
        const deletePosition = source.indexOf('title="Alle Termine löschen"', termineRowPosition)
        const addPosition = source.indexOf('title="Termin hinzufügen"', termineRowPosition)

        expect(termineRowPosition).toBeGreaterThan(-1)
        expect(termineRowPosition).toBeLessThan(countPosition)
        expect(countPosition).toBeLessThan(deletePosition)
        expect(deletePosition).toBeLessThan(addPosition)
        expect(source).not.toContain('<template #header-actions>')
        expect(source).not.toContain('selectedCourseEntryAreaName')
        expect(source).not.toContain('course-date-entry-area-chip')
        expect(source).not.toContain('title="Zugewiesener Eintragsbereich"')
    })

    it('shows the semester selector in the new Zeitraum card and keeps the date range selector compact only', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const semesterSelectionPosition = source.indexOf('data-testid="course-dates-semester-selection"')

        expect(semesterSelectionPosition).toBeGreaterThan(-1)
        expect(source).not.toContain('<ItsGridBox')
        expect(source).not.toContain('icon="mdi-calendar"')
        expect(source).not.toContain('<template #title>')
        expect(source).not.toContain('Termine – {{ selected_course.title }}')
        expect(source).not.toContain('selectedCourseClasses')
        expect(source).toContain('class="mt-3 mb-3"')
        expect(source).toContain('data-testid="course-dates-semester-selection"')
        expect(source).toContain('variant="tonal"')
        expect(source).toContain('>Zeitraum:</span>')
        expect(source).toContain('class="d-flex align-center flex-wrap ga-3 px-3 py-2"')
        expect(source).toContain('<v-btn :value="1" size="small">1. Sem</v-btn>')
        expect(source).toContain('<v-btn :value="2" size="small">2. Sem</v-btn>')
        expect(source).toContain('<v-btn :value="3" size="small">Sem 1+2</v-btn>')
        expect(semesterSelectionPosition).toBeLessThan(source.indexOf('dateRangeSelection'))
        expect(source).toContain('<v-card v-if="compactStudentView" tile flat color="transparent"')
        expect(source).toContain('<div v-if="compactStudentView" class="ml-auto d-flex">')
        expect(source).not.toContain('class="course-date-semester-selection')
    })

    it('removes the outer grid row above the Zeitraum selector', () => {
        const datesSource = readFileSync(
            resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'),
            'utf8',
        )

        expect(datesSource).not.toContain('<ItsGridBox')
        expect(datesSource).not.toContain('hide-header')
        expect(datesSource).not.toContain('icon="mdi-calendar"')
        expect(datesSource).toMatch(/<template>\s*<v-card v-if="selected_course"[^>]*:disabled="isGridDisabled">/)
    })

    it('renders each date as a full-width row', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).toContain('.course-dates-grid {\n    padding: 8px;\n    gap: 8px;')
        expect(source).toContain('grid-template-columns: minmax(0, 1fr);')
        expect(source).not.toContain('grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);')
        expect(source).toContain('min-width: 0;')
        expect(source).toContain('width: 100%;')
    })

    it('confirms and deletes all dates for the selected course', async () => {
        const methods = (CourseDates as any).methods
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const destroyAll = vi.fn().mockResolvedValue(true)
        const index = vi.fn().mockResolvedValue(true)
        const ctx: Record<string, any> = {
            selected_course: { id: 16, course_dates: [{ id: 1 }, { id: 2 }] },
            selected_courseDate: { id: 2 },
            delete_date_id: 2,
            deleteAllDatesDialogOpen: true,
            courseDateStore: { destroyAll },
            courseStore: { index },
            runDateMutation: vi.fn(async (_action, callback) => callback()),
        }

        await methods.confirmDeleteAllDates.call(ctx)

        expect(source).toContain('title="Alle Termine löschen"')
        expect(source).toContain('Sollen wirklich alle {{ totalCourseDatesCount }} Termine des Kurses gelöscht werden?')
        expect(ctx.runDateMutation).toHaveBeenCalledWith('delete-all-dates', expect.any(Function))
        expect(destroyAll).toHaveBeenCalledWith(16)
        expect(index).toHaveBeenCalledTimes(1)
        expect(ctx.selected_courseDate).toBeNull()
        expect(ctx.delete_date_id).toBeNull()
        expect(ctx.deleteAllDatesDialogOpen).toBe(false)
    })

    it('does not show the obsolete attendance checked state for dates', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).not.toContain('Anwesenheit geprüft')
        expect(source).not.toContain('isAttendanceChecked')
        expect(source).not.toContain('attendance_checked')
        expect(source).not.toContain('att_checked:1')
    })

    it('renders the hour chips next to the date', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const dateTitlePosition = source.indexOf('class="course-date-title"')
        const hourChipPosition = source.indexOf('<v-chip v-for="h in courseDate.hours"')
        const highlightedDatePosition = source.indexOf('v-if="highlightedDateId === courseDate.id"')

        expect(source).toContain('class="course-date-when"')
        expect(dateTitlePosition).toBeLessThan(hourChipPosition)
        expect(hourChipPosition).toBeLessThan(highlightedDatePosition)
        expect(source).toContain('class="course-date-hours"')
    })

    it('uses only the chip to identify the next date', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const methods = (CourseDates as any).methods
        const courseDate = { id: 278 }
        const context = {
            highlightedDateId: 278,
            selected_courseDate: courseDate,
            hasStatus: vi.fn().mockReturnValue(false),
            isDateToday: vi.fn().mockReturnValue(false),
            courseDateRowMarkingColor: vi.fn().mockReturnValue(null),
        }

        expect(methods.courseDateRowClass.call(context, courseDate)).not.toContain('course-date-row--next')
        expect(methods.courseDateRowClass.call(context, courseDate)).toContain('course-date-row--selected')
        expect(methods.courseDateHighlightStyle.call(context, courseDate, 0)).toEqual({})
        expect(source).toContain("{{ isDateToday(courseDate) ? 'Heute' : 'Nächster' }}")
        expect(source).not.toContain('.course-date-row--next')
    })

    it('shows a clear background on the selected date and curriculum item', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).toContain("classes.push('course-date-row--selected')")
        expect(source).toContain('selectedCurriculumItemKey === unit.selectionKey')
        expect(source).toContain('course-curriculum-item--topic')
        expect(source).toContain('.course-date-row--selected {')
        expect(source).toContain('.course-curriculum-item--selected {')
    })

    it('makes curriculum units for the selected date shine like a headlight', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).toContain("'course-curriculum-item--date-shine': isCurriculumUnitForSelectedCourseDate(unit)")
        expect(source).toContain('.course-curriculum-panel .course-curriculum-item--date-shine {')
        expect(source).toContain('radial-gradient(circle at 14% 50%')
        expect(source).toContain('animation: curriculum-date-headlight-pulse 1.8s ease-in-out infinite;')
        expect(source).toContain('@keyframes curriculum-date-headlight-sweep')
        expect(source).toContain('@media (prefers-reduced-motion: reduce)')
    })

    it('uses the requested purple treatment for the curriculum panel and content', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).toContain('--course-curriculum-purple: #6F42C1;')
        expect(source).toContain('background: linear-gradient(180deg, rgba(111, 66, 193, 0.07)')
        expect(source).toContain('color: var(--course-curriculum-purple);')
        expect(source).toContain('.course-curriculum-panel .course-curriculum-item {')
        expect(source).toContain('.course-curriculum-panel .course-curriculum-item--selected {')
        expect(source).toContain('background: var(--course-curriculum-purple) !important;')
        expect(source).toContain('box-shadow: 0 7px 20px rgba(111, 66, 193, 0.34);')
    })

    it('uses abbreviated German weekday labels', () => {
        const methods = (CourseDates as any).methods

        expect(methods.getWeekday('2026-07-13')).toBe('Mo')
        expect(methods.getWeekday('2026-07-14')).toBe('Di')
    })

    it('renders the date content in the date row', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const hourChipPosition = source.indexOf('<v-chip v-for="h in courseDate.hours"')
        const inlineContentPosition = source.indexOf('class="course-date-inline-content text-body-2 text-medium-emphasis"')
        const dateActionsPosition = source.indexOf('class="course-date-actions')

        expect(hourChipPosition).toBeLessThan(dateActionsPosition)
        expect(dateActionsPosition).toBeLessThan(inlineContentPosition)
        expect(source).toContain('courseDateHasContent(courseDate) ? courseDateInlineContent(courseDate)')
        expect(source).toContain('v-if="courseDateAdoptedMaterials(courseDate).length"')
        expect(source).not.toContain('v-html="courseDateDisplayHtml(courseDate)"')
    })

    it('renders assigned work chips in the date row', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const hourChipPosition = source.indexOf('<v-chip v-for="h in courseDate.hours"')
        const workChipPosition = source.indexOf('v-for="work in courseWorksForDate(courseDate)"')
        const inlineContentPosition = source.indexOf('class="course-date-inline-content text-body-2 text-medium-emphasis"')

        expect(hourChipPosition).toBeLessThan(inlineContentPosition)
        expect(inlineContentPosition).toBeLessThan(workChipPosition)
        expect(source).toContain('v-if="courseWorksForDate(courseDate).length" class="course-date-detail"')
    })

    it('shows only assigned game titles and respects the game visibility preference', () => {
        const { courseGamesForDate } = (CourseDates as any).methods
        const courseDate = { games: ['networks', 'number-systems', 'unknown'] }

        expect(courseGamesForDate.call({}, courseDate)).toEqual(['Netzwerke', 'Zahlensysteme'])
        expect(courseGamesForDate.call({}, { games: null })).toEqual([])
        expect(courseGamesForDate.call({ config: { user: { teaching_show_games: false } } }, courseDate)).toEqual([])
    })

    it('removes the per-date students button', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).not.toContain('title="Schülerliste anzeigen"')
        expect(source).not.toContain('@click="switchToStudents(courseDate)"')
        expect(source).not.toContain('switchToStudents(courseDate) {')
    })

    it('uses a configured grading work color for the complete date row', () => {
        const methods = (CourseDates as any).methods
        const courseDate = { id: 7, date: '2026-09-21', status: [] }
        const context = {
            selected_course: {
                teaching_entry_area: {
                    entry_definitions: [
                        {
                            short_name: 'PÜ',
                            category: 'Benotung',
                            has_table_marking: true,
                            table_marking_color: 'purple',
                        },
                    ],
                },
            },
            highlightedDateId: null,
            courseWorksForDate: vi.fn().mockReturnValue([{ type: 'PÜ' }]),
            hasStatus: methods.hasStatus,
            isDateToday: methods.isDateToday,
            courseDateRowMarkingColor: methods.courseDateRowMarkingColor,
        }

        expect(methods.courseDateRowMarkingColor.call(context, courseDate)).toBe('purple')
        expect(methods.courseDateRowClass.call(context, courseDate)).toContain('course-date-row--marked-purple')

        context.courseWorksForDate.mockReturnValue([{ type: 'A' }])
        expect(methods.courseDateRowMarkingColor.call(context, courseDate)).toBeNull()
    })

    it('renders the free-day reason chip in the date row', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const hourChipPosition = source.indexOf('<v-chip v-for="h in courseDate.hours"')
        const freeDayChipPosition = source.indexOf('class="course-date-free-reason"')
        const workChipPosition = source.indexOf('v-for="work in courseWorksForDate(courseDate)"')

        expect(hourChipPosition).toBeLessThan(freeDayChipPosition)
        expect(freeDayChipPosition).toBeLessThan(workChipPosition)
        expect(source).not.toContain('class="course-date-free-reason text-caption')
    })

    it('keeps date action buttons visible beside long assigned work labels', () => {
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')

        expect(source).toContain('.course-date-left {')
        expect(source).toContain('flex: 1 1 auto;')
        expect(source).toContain('.course-date-work-chip {')
        expect(source).toContain('flex: 0 1 auto;')
        expect(source).toContain('align-self: flex-start;')
    })

    it('does not show a curriculum label when none is assigned', () => {
        const computed = (CourseDates as any).computed
        const ctx: Record<string, unknown> = {
            selected_course: {
                teaching_curriculum: null,
            },
        }

        expect(computed.selectedCourseCurriculumTitle.call(ctx)).toBe('')
    })

    it('shows all filtered dates in the standalone dates panel', () => {
        const computed = (CourseDates as any).computed
        const dates = [
            { id: 1, date: '2026-01-01' },
            { id: 2, date: '2026-01-08' },
            { id: 3, date: '2026-01-15' },
            { id: 4, date: '2026-01-22' },
            { id: 5, date: '2026-01-29' },
            { id: 6, date: '2026-02-05' },
            { id: 7, date: '2026-02-12' },
        ]
        const ctx: Record<string, unknown> = {
            filteredCourseDates: dates,
            selected_courseDate: { id: 4, date: '2026-01-22' },
            highlightedDateId: 4,
            dateRangeSelection: ['today'],
            compactStudentView: false,
        }

        expect(computed.displayedCourseDates.call(ctx).map((courseDate: Record<string, unknown>) => courseDate.id)).toEqual([1, 2, 3, 4, 5, 6, 7])
    })

    it('does not limit displayed dates to a compact window', () => {
        const computed = (CourseDates as any).computed
        const dates = [
            { id: 1, date: '2026-01-01' },
            { id: 2, date: '2026-01-08' },
            { id: 3, date: '2026-01-15' },
            { id: 4, date: '2026-01-22' },
            { id: 5, date: '2026-01-29' },
            { id: 6, date: '2026-02-05' },
            { id: 7, date: '2026-02-12' },
        ]
        const ctx: Record<string, unknown> = {
            filteredCourseDates: dates,
            selected_courseDate: { id: 4, date: '2026-01-22' },
            highlightedDateId: 4,
            dateRangeSelection: ['today'],
            compactStudentView: true,
        }

        expect(computed.displayedCourseDates.call(ctx).map((courseDate: Record<string, unknown>) => courseDate.id)).toEqual([1, 2, 3, 4, 5, 6, 7])
    })

    it('targets today or the next visible date for highlighting even when dates are unsorted', () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date('2026-05-16T10:00:00'))

        try {
            const computed = (CourseDates as any).computed
            const methods = (CourseDates as any).methods
            const ctx: Record<string, unknown> = {
                displayedCourseDates: [
                    { id: 3, date: '2026-05-20' },
                    { id: 1, date: '2026-05-13' },
                    { id: 2, date: '2026-05-16' },
                ],
                toDateString: methods.toDateString,
                normalizeDateString: methods.normalizeDateString,
            }

            ctx.highlightedCourseDate = computed.highlightedCourseDate.call(ctx)

            expect(ctx.highlightedCourseDate).toEqual({ id: 2, date: '2026-05-16' })
            expect(computed.highlightedDateId.call(ctx)).toBe(2)

            ctx.displayedCourseDates = [
                { id: 5, date: '2026-05-23' },
                { id: 4, date: '2026-05-20' },
                { id: 1, date: '2026-05-13' },
            ]

            expect(computed.highlightedCourseDate.call(ctx)).toEqual({ id: 4, date: '2026-05-20' })
        } finally {
            vi.useRealTimers()
        }
    })

    it('scrolls the highlighted date into the vertical middle of the screen', () => {
        vi.useFakeTimers()

        try {
            const methods = (CourseDates as any).methods
            const scrollIntoView = vi.fn()
            const ctx = {
                $refs: {
                    highlightedDateItem: [{ $el: { scrollIntoView } }],
                },
                $nextTick: vi.fn((callback) => callback()),
                scrollElementFromRef: methods.scrollElementFromRef,
            }

            methods.scrollToHighlightedDate.call(ctx)
            vi.advanceTimersByTime(150)

            expect(scrollIntoView).toHaveBeenCalledWith({
                behavior: 'smooth',
                block: 'center',
                inline: 'nearest',
            })
        } finally {
            vi.useRealTimers()
        }
    })

    it('shows works assigned to course dates and respects group-specific work dates', () => {
        const methods = (CourseDates as any).methods
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const ctx: Record<string, any> = {
            courseWorks: [
                {
                    id: 1,
                    type: 'GA',
                    title: 'Projekt',
                    is_group_work: true,
                    date_for_all_groups: '2026-05-10',
                    groups: [
                        { date: '2026-05-16', student_ids: [1, 2] },
                        { date: '2026-05-17', student_ids: [3, 4] },
                        { date: '2026-05-16T00:00:00.000000Z', student_ids: [5, 6] },
                    ],
                },
                {
                    id: 2,
                    type: 'SA',
                    title: 'Schularbeit',
                    is_group_work: false,
                    date_for_all_groups: '2026-05-16',
                    groups: [],
                },
                {
                    id: 3,
                    type: 'GA',
                    title: 'Praesentation',
                    is_group_work: true,
                    date_for_all_groups: '2026-05-16',
                    groups: [
                        { student_ids: [1, 2] },
                        { student_ids: [3, 4] },
                    ],
                },
            ],
        }
        Object.assign(ctx, methods)

        const assignments = methods.courseWorksForDate.call(ctx, { date: '2026-05-16' })
        const globalOnlyAssignments = methods.courseWorksForDate.call(ctx, { date: '2026-05-10' })

        expect(source).toContain('courseWorksForDate(courseDate)')
        expect(source).toContain('class="course-date-work-chip cursor-pointer"')
        expect(source).toContain('@click.stop="openCourseWork(work)"')
        expect(source).toContain('icon="mdi-brain"')
        expect(assignments.map((assignment: Record<string, any>) => assignment.label)).toEqual([
            'GA: Projekt (Gr. 1, 3)',
            'SA: Schularbeit (Einzelarbeit)',
            'GA: Praesentation (alle Gruppen)',
        ])
        expect(assignments.map((assignment: Record<string, any>) => assignment.id)).toEqual([1, 2, 3])
        expect(assignments.map((assignment: Record<string, any>) => assignment.isGroupWork)).toEqual([true, false, true])
        expect(globalOnlyAssignments).toEqual([])
    })

    it('jumps from a date work chip to the works panel and selects that work', () => {
        const methods = (CourseDates as any).methods
        const source = readFileSync(resolve('resources/js/pages/admin/teaching/overview/components/CourseDates.vue'), 'utf8')
        const replace = vi.fn(() => Promise.resolve())
        const ctx: Record<string, any> = {
            courseWorks: [
                { id: 10, title: 'Andere Arbeit' },
                { id: 23, title: 'Excel' },
            ],
            selected_courseWork: null,
            show_dates: true,
            show_works: false,
            $route: { query: { course: '20', grades: 'sem1,sem2,year', panel: 'dates' } },
            $router: { replace },
        }

        methods.openCourseWork.call(ctx, { id: 23 })

        expect(source).toContain("['selected_course', 'show_dates', 'show_students', 'show_works']")
        expect(ctx.selected_courseWork).toEqual({ id: 23, title: 'Excel' })
        expect(ctx.show_dates).toBe(false)
        expect(ctx.show_works).toBe(true)
        expect(replace).toHaveBeenCalledWith({
            query: { course: '20', grades: 'sem1,sem2,year', panel: 'works', work: '23', return_panel: 'dates' },
        })
    })

    it('opens the persistent curriculum assignment dialog and loads curricula', async () => {
        const index = vi.fn().mockResolvedValue(true)
        const ctx: Record<string, any> = {
            curriculumStore: { index },
            curriculumAssignmentDialogOpen: false,
            curriculumAssignmentLoading: false,
            curriculumAssignmentSelectionId: 14,
        }

        await (CourseDates as any).methods.openCurriculumAssignmentDialog.call(ctx)

        expect(ctx.curriculumAssignmentDialogOpen).toBe(true)
        expect(ctx.curriculumAssignmentLoading).toBe(false)
        expect(ctx.curriculumAssignmentSelectionId).toBeNull()
        expect(index).toHaveBeenCalledWith({ page: 1, perPage: 250 })
    })

    it('assigns the selected curriculum and closes the dialog', async () => {
        const update = vi.fn().mockResolvedValue({ id: 20, teaching_curriculum_id: 14 })
        const refreshCourseById = vi.fn().mockResolvedValue({ id: 20, teaching_curriculum_id: 14 })
        const selectedCourse = {
            id: 20,
            title: 'Deutsch',
            teaching_schema_id: 3,
            teaching_curriculum_id: null,
        }
        const ctx: Record<string, any> = {
            selected_course: selectedCourse,
            curriculumAssignmentDialogOpen: true,
            curriculumAssignmentSaving: false,
            curriculumAssignmentSelectionId: 14,
            courseStore: { update, refreshCourseById },
        }

        await (CourseDates as any).methods.saveCurriculumAssignment.call(ctx)

        expect(update).toHaveBeenCalledWith({
            ...selectedCourse,
            teaching_curriculum_id: 14,
        })
        expect(refreshCourseById).toHaveBeenCalledWith(20)
        expect(ctx.curriculumAssignmentDialogOpen).toBe(false)
        expect(ctx.curriculumAssignmentSelectionId).toBeNull()
        expect(ctx.curriculumAssignmentSaving).toBe(false)
    })

    it('counts affected dates and curriculum assignments for the removal warning', () => {
        const computed = (CourseDates as any).computed
        const methods = (CourseDates as any).methods
        const context: Record<string, any> = {
            selected_course: {
                course_dates: [
                    { id: 1, adopted_materials: [{ id: 11, title: 'Thema: Einheit' }, { id: 12, title: 'Thema: Einheit' }] },
                    { id: 2, adopted_materials: [] },
                    { id: 3, adopted_materials: [{ id: 13, title: 'Anderes Thema: Einheit' }] },
                ],
            },
        }
        context.courseDateAdoptedMaterials = methods.courseDateAdoptedMaterials
        context.adoptedMaterialDisplayTitle = methods.adoptedMaterialDisplayTitle
        context.courseDateAdoptedMaterialGroups = methods.courseDateAdoptedMaterialGroups

        expect(computed.curriculumAssignedCourseDateCount.call(context)).toBe(2)
        expect(computed.curriculumDateAssignmentCount.call(context)).toBe(2)
    })

    it('removes the course curriculum assignment and refreshes the course', async () => {
        vi.mocked(axios.delete).mockResolvedValue({ data: { removed_date_assignments: 2 } })
        const refreshCourseById = vi.fn().mockResolvedValue({ id: 20, teaching_curriculum_id: null })
        const context: Record<string, any> = {
            selected_course: { id: 20, teaching_curriculum_id: 14 },
            courseStore: { refreshCourseById },
            curriculumRemovalDialogOpen: true,
            curriculumRemovalSaving: false,
            selectedCurriculumDetail: { id: 14 },
            selectedCurriculumDetailLoadingId: 14,
            selectedCurriculumItemKey: 'unit:1:2',
        }

        await (CourseDates as any).methods.confirmCurriculumRemoval.call(context)

        expect(axios.delete).toHaveBeenCalledWith('/api/admin/teaching/courses/20/curriculum')
        expect(refreshCourseById).toHaveBeenCalledWith(20)
        expect(context.selectedCurriculumDetail).toBeNull()
        expect(context.selectedCurriculumDetailLoadingId).toBeNull()
        expect(context.selectedCurriculumItemKey).toBeNull()
        expect(context.curriculumRemovalDialogOpen).toBe(false)
        expect(context.curriculumRemovalSaving).toBe(false)
    })

    it('keeps all selected dates visible when selecting another date', () => {
        const computed = (CourseDates as any).computed
        const dates = [
            { id: 1, date: '2026-01-01' },
            { id: 2, date: '2026-01-08' },
            { id: 3, date: '2026-01-15' },
            { id: 4, date: '2026-01-22' },
            { id: 5, date: '2026-01-29' },
            { id: 6, date: '2026-02-05' },
            { id: 7, date: '2026-02-12' },
        ]
        const ctx: Record<string, unknown> = {
            filteredCourseDates: dates,
            selected_courseDate: { id: 6, date: '2026-02-05' },
            highlightedDateId: 4,
            dateRangeSelection: ['today'],
            compactStudentView: true,
        }

        expect(computed.displayedCourseDates.call(ctx).map((courseDate: Record<string, unknown>) => courseDate.id)).toEqual([1, 2, 3, 4, 5, 6, 7])
    })

    it('keeps all selected dates visible when no highlighted date exists', () => {
        const computed = (CourseDates as any).computed
        const dates = [
            { id: 1, date: '2026-01-01' },
            { id: 2, date: '2026-01-08' },
            { id: 3, date: '2026-01-15' },
            { id: 4, date: '2026-01-22' },
            { id: 5, date: '2026-01-29' },
            { id: 6, date: '2026-02-05' },
            { id: 7, date: '2026-02-12' },
        ]
        const ctx: Record<string, unknown> = {
            filteredCourseDates: dates,
            selected_courseDate: { id: 4, date: '2026-01-22' },
            highlightedDateId: null,
            dateRangeSelection: ['today'],
            compactStudentView: true,
        }

        expect(computed.displayedCourseDates.call(ctx).map((courseDate: Record<string, unknown>) => courseDate.id)).toEqual([1, 2, 3, 4, 5, 6, 7])
    })

    it('resolves matching legacy curriculum entries without free-week overrides', () => {
        const methods = (CourseDates as any).methods
        const ctx: Record<string, any> = {
            config: {
                selected_schoolyear: {
                    from: '2025-09-01',
                    until: '2025-09-30',
                },
            },
            selectedCourseCurriculumForContent: {
                topics: [
                    {
                        id: 'topic-all-weeks',
                        title: 'Schreibuebungen',
                        assignment_type: 'all_weeks',
                        week_keys: [],
                        units: [],
                    },
                    {
                        id: 'topic-month',
                        title: 'Monatsprojekt',
                        assignment_type: 'month',
                        month_key: '2025-09',
                        units: [],
                    },
                    {
                        id: 'topic-search',
                        title: 'Suchmaschinen und Internetrecherche - Teil 1',
                        assignment_type: 'none',
                        week_keys: [],
                        units: [
                            {
                                id: 'unit-project',
                                title: 'Projekt: Internetrecherche',
                                assignment_type: 'weeks',
                                week_keys: ['2025-09-08'],
                            },
                        ],
                    },
                ],
            },
        }

        Object.assign(ctx, methods)

        expect(methods.curriculumEntriesForCourseDate.call(ctx, { date: '2025-09-08' }).map((entry: Record<string, any>) => entry.label)).toEqual([
            'Schreibuebungen',
            'Monatsprojekt',
            'Suchmaschinen und Internetrecherche - Teil 1: Projekt: Internetrecherche',
        ])
        expect(methods.curriculumEntriesForCourseDate.call(ctx, { date: '2025-09-15' }).map((entry: Record<string, any>) => entry.label)).toEqual([
            'Schreibuebungen',
            'Monatsprojekt',
        ])
    })

    it('normalizes course date content to a single inline line', () => {
        const methods = (CourseDates as any).methods

        expect(methods.courseDateInlineContent.call({}, {
            content: '<p>Algorithmen, Flussdiagramm</p><p>Schleifen, Zählen bis 5.</p>',
        })).toBe('Algorithmen, Flussdiagramm Schleifen, Zählen bis 5.')

        expect(methods.courseDateInlineContent.call({}, { content: '   ' })).toBe('')
    })

    it('enters saving mode before waiting for the date content update request', async () => {
        const methods = (CourseDates as any).methods
        let continueNextTick: (() => void) | null = null
        let resolveUpdate: ((value: unknown) => void) | null = null

        const update = vi.fn(() => new Promise((resolve) => {
            resolveUpdate = resolve
        }))
        const index = vi.fn().mockResolvedValue(true)

        const ctx: Record<string, any> = {
            action: 'edit_course_date_content',
            editing_content_id: 7,
            saving_content_id: null,
            content_drafts: { 7: '<p>Neuer Inhalt</p>' },
            courseDateStore: { update },
            courseStore: { index },
            show_contents: true,
            collapsed_content_ids: [7],
            expanded_content_ids: [],
            isSavingContent: false,
            $nextTick: vi.fn(() => new Promise<void>((resolve) => {
                continueNextTick = resolve
            })),
        }

        const savePromise = methods.saveContent.call(ctx, {
            id: 7,
            date: '2026-04-23',
        })

        expect(ctx.saving_content_id).toBe(7)
        expect(ctx.$nextTick).toHaveBeenCalledTimes(1)
        expect(update).not.toHaveBeenCalled()

        continueNextTick?.()
        await Promise.resolve()

        expect(update).toHaveBeenCalledWith({
            id: 7,
            date: '2026-04-23',
            content: '<p>Neuer Inhalt</p>',
        })

        resolveUpdate?.(true)
        await savePromise

        expect(index).toHaveBeenCalledTimes(1)
        expect(ctx.editing_content_id).toBeNull()
        expect(ctx.action).toBe('')
        expect(ctx.saving_content_id).toBeNull()
        expect(ctx.collapsed_content_ids).toEqual([])
    })

    it('selects all file attachments by default when loading adoptable materials', async () => {
        const methods = (CourseDates as any).methods
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: {
                data: {
                    id: 10,
                    attachments: [
                        { id: 101, attachment_type: 'file', name: 'Arbeitsblatt.pdf' },
                        { id: 102, attachment_type: 'link', name: 'Quelle' },
                    ],
                },
            },
        })

        const ctx: Record<string, any> = {
            selectedCourseCurriculumId: 7,
            adoptDialogCourseDate: { adopted_materials: [] },
            adoptDialogEntry: {
                materials: [{ id: 10, title: 'Arbeitsblatt' }],
            },
            adoptDialogMaterialCards: [],
            adoptDialogMaterialLoading: false,
            adoptDialogSelectedAttachmentIdsByMaterial: {},
        }
        Object.assign(ctx, methods)

        await methods.loadAdoptDialogMaterialCards.call(ctx)

        expect(axios.get).toHaveBeenCalledWith('/api/admin/teaching/curricula/7/materials/cards/10')
        expect(ctx.adoptDialogSelectedAttachmentIdsByMaterial[10]).toEqual([101])
        expect(ctx.adoptDialogMaterialCards).toHaveLength(1)
        expect(ctx.adoptDialogMaterialLoading).toBe(false)
    })

    it('does not mark a curriculum entry as fully adopted until all attachments are adopted', () => {
        const methods = (CourseDates as any).methods
        const ctx: Record<string, any> = {
            adoptDialogMaterialCards: [],
        }
        Object.assign(ctx, methods)

        const courseDate = {
            adopted_materials: [
                {
                    title: 'Quellenarbeit',
                    source_material_card_id: 10,
                    attachments: [
                        { source_material_card_attachment_id: 101 },
                    ],
                },
            ],
        }
        const entry = {
            label: 'Quellenarbeit',
            materials: [
                { id: 10, title: 'Material', attachments_count: 2 },
            ],
        }

        expect(methods.isCurriculumEntryFullyAdopted.call(ctx, courseDate, entry)).toBe(false)

        courseDate.adopted_materials[0].attachments.push({ source_material_card_attachment_id: 102 })

        expect(methods.isCurriculumEntryFullyAdopted.call(ctx, courseDate, entry)).toBe(true)
    })

    it('groups adopted curriculum materials under one curriculum title', () => {
        const methods = (CourseDates as any).methods
        const ctx: Record<string, any> = {}
        Object.assign(ctx, methods)

        const groups = methods.courseDateAdoptedMaterialGroups.call(ctx, {
            adopted_materials: [
                {
                    id: 1,
                    title: 'Suchmaschinen und Internetrecherche - Teil 1: Projekt: Internetrecherche',
                    material_title: 'Word - Einführung',
                    source_material_card_id: 10,
                    type: 'Arbeitsblatt',
                    attachments: [{ id: 101, name: 'Word.pdf' }],
                },
                {
                    id: 2,
                    title: 'Suchmaschinen und Internetrecherche - Teil 1: Projekt: Internetrecherche',
                    material_title: 'Word - Einführung',
                    source_material_card_id: 10,
                    type: 'Arbeitsblatt',
                    attachments: [{ id: 102, name: 'Übung.pdf' }],
                },
                {
                    id: 3,
                    title: 'Suchmaschinen und Internetrecherche - Teil 1: Projekt: Internetrecherche',
                    material_title: 'Browser Grundlagen',
                    source_material_card_id: 11,
                    type: 'Link',
                    attachments: [{ id: 103, name: 'Recherche.pdf' }],
                },
            ],
        })

        expect(groups).toHaveLength(1)
        expect(groups[0].title).toBe('Suchmaschinen und Internetrecherche - Teil 1: Projekt: Internetrecherche')
        expect(groups[0].materials).toHaveLength(2)
        expect(groups[0].materials[0].title).toBe('Word - Einführung')
        expect(groups[0].materials[0].attachments.map((attachment: Record<string, any>) => attachment.name)).toEqual(['Word.pdf', 'Übung.pdf'])
        expect(groups[0].materials[1].title).toBe('Browser Grundlagen')
    })

    it('marks duplicate single adopted material so only the checked curriculum title is rendered', () => {
        const methods = (CourseDates as any).methods
        const ctx: Record<string, any> = {}
        Object.assign(ctx, methods)

        const groups = methods.courseDateAdoptedMaterialGroups.call(ctx, {
            adopted_materials: [
                {
                    id: 1,
                    title: 'Schreibübungen',
                    material_title: 'Schreibübungen',
                    source_material_card_id: 10,
                    type: 'Arbeitsblatt',
                    attachments: [],
                },
            ],
        })

        expect(groups).toHaveLength(1)
        expect(groups[0].title).toBe('Schreibübungen')
        expect(groups[0].duplicateSingleMaterial).toBe(true)
        expect(groups[0].materials[0].title).toBe('Schreibübungen')
    })

    it('selects only missing attachments when reopening a partially adopted material', async () => {
        const methods = (CourseDates as any).methods
        vi.mocked(axios.get).mockResolvedValueOnce({
            data: {
                data: {
                    id: 10,
                    attachments: [
                        { id: 101, attachment_type: 'file', name: 'Bereits übernommen.pdf' },
                        { id: 102, attachment_type: 'file', name: 'Noch offen.pdf' },
                    ],
                },
            },
        })

        const ctx: Record<string, any> = {
            selectedCourseCurriculumId: 7,
            adoptDialogCourseDate: {
                adopted_materials: [
                    {
                        source_material_card_id: 10,
                        attachments: [
                            { source_material_card_attachment_id: 101 },
                        ],
                    },
                ],
            },
            adoptDialogEntry: {
                materials: [{ id: 10, title: 'Arbeitsblatt', attachments_count: 2 }],
            },
            adoptDialogMaterialCards: [],
            adoptDialogMaterialLoading: false,
            adoptDialogSelectedAttachmentIdsByMaterial: {},
            adoptDialogSelectedMaterialIds: [],
        }
        Object.assign(ctx, methods)

        await methods.loadAdoptDialogMaterialCards.call(ctx)

        expect(ctx.adoptDialogSelectedMaterialIds).toEqual([10])
        expect(ctx.adoptDialogSelectedAttachmentIdsByMaterial[10]).toEqual([102])
        expect(methods.isAdoptDialogMaterialFullyAdopted.call(ctx, { id: 10 })).toBe(false)
    })

    it('sends selected attachment ids when adopting curriculum material', async () => {
        const methods = (CourseDates as any).methods
        vi.mocked(axios.post).mockResolvedValueOnce({ data: {} })

        const ctx: Record<string, any> = {
            adoptDialogCourseDate: { id: 15 },
            adoptDialogEntry: {},
            adoptDialogText: 'Quellenarbeit',
            adoptDialogSelectedMaterialIds: [10, 11],
            adoptDialogSelectedAttachmentIdsByMaterial: {
                10: [101],
                11: [],
            },
            adoptSaving: false,
            courseStore: {
                index: vi.fn().mockResolvedValue(true),
            },
            closeAdoptDialog: vi.fn(),
        }

        await methods.confirmAdopt.call(ctx)

        expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching/course_dates/15/adopt-curriculum-content', {
            content: 'Quellenarbeit',
            material_card_ids: [10, 11],
            material_attachment_ids: {
                10: [101],
                11: [],
            },
        })
        expect(ctx.courseStore.index).toHaveBeenCalledTimes(1)
        expect(ctx.closeAdoptDialog).toHaveBeenCalledTimes(1)
        expect(ctx.adoptSaving).toBe(false)
    })
})

describe('CourseDates Planungsplatz (V4)', () => {
    it('shows linked units first and keeps the initial list short without limiting search results', () => {
        const computed = (CourseDates as any).computed
        const rows = Array.from({ length: 10 }, (_, index) => ({
            key: `unit-${index}`,
            currentAssignment: index === 9 ? { courseDateId: 1 } : null,
        }))
        const context = {
            workspaceFilteredCurriculumUnits: rows,
            workspaceShowAllUnits: false,
            curriculumUnitSearch: '',
        }

        const initial = computed.workspaceVisibleCurriculumUnits.call(context)
        const matching = computed.workspaceVisibleCurriculumUnits.call({ ...context, curriculumUnitSearch: 'Einheit' })
        const expanded = computed.workspaceVisibleCurriculumUnits.call({ ...context, workspaceShowAllUnits: true })

        expect(initial.map((row: { key: string }) => row.key)).toEqual([
            'unit-9', 'unit-0', 'unit-1', 'unit-2', 'unit-3', 'unit-4',
        ])
        expect(matching).toHaveLength(10)
        expect(expanded).toHaveLength(10)
    })

    const curriculum = {
        id: 7,
        title: 'Mathematik 1',
        topics: [
            {
                id: 11,
                title: 'Lineare Funktionen',
                materials: [{ id: 99, title: 'Einführungsfolie' }],
                units: [
                    { id: 101, title: 'Steigung und Achsenabschnitt', materials: [{ id: 10, title: 'Übungsblatt' }] },
                    { id: 102, title: 'Sachaufgaben mit sehr langem thematischen Titel zum Modellieren' },
                ],
            },
            {
                id: 12,
                title: 'Statistik',
                units: [{ id: 201, title: 'Mittelwert und Median' }],
            },
        ],
    }
    const unitOneKey = 'unit:11:101'
    const extraVuetifyStubs = Object.fromEntries([
        'v-card-subtitle',
        'v-chip-group',
        'v-date-input',
        'v-divider',
        'v-list-item-subtitle',
        'v-list-item-title',
    ].map((name) => [name, { template: '<div><slot /></div>' }]))

    function buildCourse(dates: Record<string, any>[]) {
        return {
            id: 23,
            title: 'Mathe 1A',
            teaching_curriculum_id: 7,
            teaching_curriculum: curriculum,
            course_dates: dates,
        }
    }

    beforeEach(() => {
        vi.clearAllMocks()
        setActivePinia(createPinia())
    })

    it('filters curriculum units by topic or unit title and separates current from other dates', () => {
        const computed = (CourseDates as any).computed
        const date = { id: 501, date: '2026-01-18' }
        const topics = computed.selectedCourseCurriculumTopics.call({
            selectedCourseCurriculumForContent: curriculum,
            selected_course: {
                course_dates: [
                    {
                        id: 501,
                        date: '2026-01-18',
                        adopted_materials: [{ title: 'Lineare Funktionen: Steigung und Achsenabschnitt' }],
                    },
                    {
                        id: 502,
                        date: '2026-06-15',
                        adopted_materials: [
                            { title: 'Lineare Funktionen: Steigung und Achsenabschnitt' },
                            { title: 'Statistik: Mittelwert und Median' },
                        ],
                    },
                ],
            },
        })

        const context: Record<string, any> = {
            selectedCourseCurriculumTopics: topics,
            curriculumUnitSearch: '',
            workspaceDate: date,
        }

        let rows = computed.workspaceFilteredCurriculumUnits.call(context)
        expect(rows).toHaveLength(3)
        expect(rows[0].currentAssignment).toEqual({ courseDateId: 501, date: '2026-01-18' })
        expect(rows[0].otherAssignments).toEqual([{ courseDateId: 502, date: '2026-06-15' }])
        expect(rows[1].currentAssignment).toBeNull()
        expect(rows[1].otherAssignments).toEqual([])

        context.curriculumUnitSearch = 'STATISTIK'
        rows = computed.workspaceFilteredCurriculumUnits.call(context)
        expect(rows.map((row: any) => row.title)).toEqual(['Mittelwert und Median'])
        expect(rows[0].otherAssignments).toEqual([{ courseDateId: 502, date: '2026-06-15' }])

        context.curriculumUnitSearch = 'sehr langem'
        rows = computed.workspaceFilteredCurriculumUnits.call(context)
        expect(rows.map((row: any) => row.title)).toEqual(['Sachaufgaben mit sehr langem thematischen Titel zum Modellieren'])

        context.curriculumUnitSearch = 'gibt es nicht'
        expect(computed.workspaceFilteredCurriculumUnits.call(context)).toEqual([])
    })

    it('builds overview rows with titles and excludes free/cancelled dates from unassigned filter and counts', () => {
        const { computed } = CourseDates as any
        const methods = (CourseDates as any).methods
        const assignedDate = {
            id: 501,
            date: '2026-01-11',
            status: [],
            adopted_materials: [{ title: 'Lineare Funktionen: Steigung und Achsenabschnitt' }],
        }
        const openDate = { id: 502, date: '2026-01-18', status: [], adopted_materials: [] }
        const freeDate = { id: 503, date: '2026-02-01', status: ['free'], free_reason: 'Semesterferien', adopted_materials: [] }
        const cancelledDate = { id: 504, date: '2026-01-25', status: ['entfaellt'], adopted_materials: [] }
        const context: Record<string, any> = {
            assignmentFilter: 'all',
            dateDetailRows: [assignedDate, openDate, freeDate, cancelledDate],
            selectedCourseCurriculumTopics: computed.selectedCourseCurriculumTopics.call({
                selectedCourseCurriculumForContent: curriculum,
                selected_course: { course_dates: [assignedDate, openDate, freeDate, cancelledDate] },
            }),
            selected_courseDate: openDate,
            workspaceDateOutsideSemester: null,
            $route: { query: { date: '502' } },
        }
        context.assignmentOverviewRows = computed.assignmentOverviewRows.call(context)

        const assignedRow = context.assignmentOverviewRows.find((row: any) => row.courseDate.id === 501)
        const openRow = context.assignmentOverviewRows.find((row: any) => row.courseDate.id === 502)
        expect(assignedRow.linkedUnits.map((item: any) => item.title)).toEqual(['Steigung und Achsenabschnitt'])
        expect(assignedRow.primaryActionLabel).toBe('Einheit hinzufügen')
        expect(openRow.primaryActionLabel).toBe('Zuordnen')
        expect(openRow.isOpenUnassigned).toBe(true)
        expect(openRow.isHighlighted).toBe(true)

        expect(computed.assignmentFilterCounts.call(context)).toEqual({ all: 4, unassigned: 1, assigned: 1 })

        context.assignmentFilter = 'unassigned'
        expect(computed.filteredAssignmentOverviewRows.call(context).map((row: any) => row.courseDate.id)).toEqual([502])
        context.assignmentFilter = 'assigned'
        expect(computed.filteredAssignmentOverviewRows.call(context).map((row: any) => row.courseDate.id)).toEqual([501])
        expect(methods.curriculumUnitAssignmentForDate({ assignedCourseDates: [{ courseDateId: 501, date: '2026-01-11' }] }, openDate)).toBeNull()
    })

    it('links an unlinked unit directly via openAdoptDialog/confirmAdopt with double-click guard', async () => {
        const methods = (CourseDates as any).methods
        const courseDate = { id: 501, date: '2026-01-18', adopted_materials: [] }
        const course = buildCourse([courseDate])
        let releasePost: (() => void) | null = null

        vi.mocked(axios.get).mockImplementation(async (url: string) => {
            if (String(url).endsWith('/10')) {
                return { data: { data: { id: 10, title: 'Übungsblatt', attachments: [{ id: 101, attachment_type: 'file' }] } } }
            }
            return { data: { data: null } }
        })
        vi.mocked(axios.post).mockImplementationOnce(() => new Promise((resolve) => {
            releasePost = () => resolve({ data: {} })
        }))

        const ctx: Record<string, any> = {
            curriculaEnabled: true,
            selected_course: course,
            selectedCourseCurriculumId: 7,
            selectedCourseCurriculumForContent: curriculum,
            linkingCurriculumUnitKey: null,
            connectingCurriculumItem: false,
            adoptSaving: false,
            deletingAdoptedId: null,
            unlinkingCurriculumAssignmentKey: null,
            isEditingContent: false,
            isBusyDateUi: false,
            workspacePlanningStatus: '',
            adoptDialogOpen: false,
            adoptDialogCourseDate: null,
            adoptDialogEntry: null,
            adoptDialogMaterialCards: [],
            adoptDialogMaterialLoading: false,
            adoptDialogSelectedAttachmentIdsByMaterial: {},
            adoptDialogSelectedMaterialIds: [],
            courseStore: { index: vi.fn().mockResolvedValue(true) },
        }
        Object.assign(ctx, methods)
        ctx.syncSelectedCourseDateFromCourse = vi.fn()

        const firstLink = methods.linkCurriculumUnitToDate.call(ctx, courseDate, unitOneKey)
        expect(ctx.linkingCurriculumUnitKey).toBe(`501:${unitOneKey}`)

        const doubleClick = await methods.linkCurriculumUnitToDate.call(ctx, courseDate, unitOneKey)
        expect(doubleClick).toBe(false)

        await vi.waitFor(() => expect(axios.post).toHaveBeenCalledTimes(1))
        releasePost?.()
        const linked = await firstLink

        expect(linked).toBe(true)
        expect(axios.post).toHaveBeenCalledTimes(1)
        expect(axios.post).toHaveBeenCalledWith('/api/admin/teaching/course_dates/501/adopt-curriculum-content', {
            content: 'Lineare Funktionen: Steigung und Achsenabschnitt',
            material_card_ids: [99, 10],
            material_attachment_ids: { 99: [], 10: [101] },
        })
        expect(ctx.courseStore.index).toHaveBeenCalledTimes(1)
        expect(ctx.linkingCurriculumUnitKey).toBeNull()
        expect(ctx.adoptSaving).toBe(false)
        expect(ctx.adoptDialogOpen).toBe(false)
        expect(ctx.workspacePlanningStatus).toContain('Lineare Funktionen: Steigung und Achsenabschnitt')
        expect(useNotificationStore().type).toBe('success')
    })

    it('guards direct linking for busy states, already linked units, foreign dates and disabled curricula', async () => {
        const methods = (CourseDates as any).methods
        const courseDate = { id: 501, date: '2026-01-18', adopted_materials: [] }
        const baseContext = (): Record<string, any> => ({
            curriculaEnabled: true,
            selected_course: buildCourse([courseDate]),
            selectedCourseCurriculumId: 7,
            selectedCourseCurriculumForContent: curriculum,
            linkingCurriculumUnitKey: null,
            connectingCurriculumItem: false,
            adoptSaving: false,
            deletingAdoptedId: null,
            unlinkingCurriculumAssignmentKey: null,
            isEditingContent: false,
            isBusyDateUi: false,
            adoptDialogMaterialCards: [],
        })

        const scenarios: Array<(ctx: Record<string, any>) => void> = [
            (ctx) => { ctx.isBusyDateUi = true },
            (ctx) => { ctx.adoptSaving = true },
            (ctx) => { ctx.linkingCurriculumUnitKey = '501:other' },
            (ctx) => { ctx.isEditingContent = true },
            (ctx) => { ctx.curriculaEnabled = false },
        ]

        for (const applyScenario of scenarios) {
            const ctx = { ...baseContext(), openAdoptDialog: vi.fn() }
            Object.assign(ctx, methods)
            ctx.openAdoptDialog = vi.fn()
            applyScenario(ctx)

            const result = await methods.linkCurriculumUnitToDate.call(ctx, courseDate, unitOneKey)
            expect(result).toBe(false)
            expect(ctx.openAdoptDialog).not.toHaveBeenCalled()
        }

        const alreadyLinkedDate = {
            ...courseDate,
            adopted_materials: [{ id: 1, title: 'Lineare Funktionen: Steigung und Achsenabschnitt' }],
        }
        const linkedCtx = { ...baseContext(), selected_course: buildCourse([alreadyLinkedDate]), openAdoptDialog: vi.fn() }
        Object.assign(linkedCtx, methods)
        linkedCtx.openAdoptDialog = vi.fn()
        expect(await methods.linkCurriculumUnitToDate.call(linkedCtx, alreadyLinkedDate, unitOneKey)).toBe(false)
        expect(linkedCtx.openAdoptDialog).not.toHaveBeenCalled()

        const foreignDate = { id: 999, date: '2026-01-19' }
        expect(await methods.linkCurriculumUnitToDate.call(linkedCtx, foreignDate, unitOneKey)).toBe(false)
        expect(linkedCtx.openAdoptDialog).not.toHaveBeenCalled()
        expect(axios.post).not.toHaveBeenCalled()
    })

    it('surfaces a failed direct link with feedback and resets busy guards', async () => {
        const methods = (CourseDates as any).methods
        const courseDate = { id: 501, date: '2026-01-18', adopted_materials: [] }
        vi.mocked(axios.get).mockResolvedValueOnce({ data: { data: { id: 10, attachments: [] } } })
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: { status: 422, data: { message: 'Synthetischer Verknüpfungsfehler' } },
        })

        const ctx: Record<string, any> = {
            curriculaEnabled: true,
            selected_course: buildCourse([courseDate]),
            selectedCourseCurriculumId: 7,
            selectedCourseCurriculumForContent: curriculum,
            linkingCurriculumUnitKey: null,
            connectingCurriculumItem: false,
            adoptSaving: false,
            deletingAdoptedId: null,
            unlinkingCurriculumAssignmentKey: null,
            isEditingContent: false,
            isBusyDateUi: false,
            workspacePlanningStatus: '',
            adoptDialogOpen: false,
            adoptDialogCourseDate: null,
            adoptDialogEntry: null,
            adoptDialogMaterialCards: [],
            adoptDialogMaterialLoading: false,
            adoptDialogSelectedAttachmentIdsByMaterial: {},
            adoptDialogSelectedMaterialIds: [],
            courseStore: { index: vi.fn().mockResolvedValue(true) },
        }
        Object.assign(ctx, methods)

        const linked = await methods.linkCurriculumUnitToDate.call(ctx, courseDate, unitOneKey)

        expect(linked).toBe(false)
        expect(ctx.linkingCurriculumUnitKey).toBeNull()
        expect(ctx.adoptSaving).toBe(false)
        expect(ctx.adoptDialogOpen).toBe(false)
        expect(ctx.workspacePlanningStatus).toContain('konnte nicht gespeichert werden')
        expect(useNotificationStore().type).toBe('error')
        expect(useNotificationStore().message).toBe('Synthetischer Verknüpfungsfehler')

        ctx.openAdoptDialog = vi.fn().mockRejectedValueOnce(new Error('Netzwerkfehler'))
        expect(await methods.linkCurriculumUnitToDate.call(ctx, courseDate, unitOneKey)).toBe(false)
        expect(ctx.linkingCurriculumUnitKey).toBeNull()
    })

    it('keeps documentation collapsed by default and keeps editor start/cancel intact', () => {
        const methods = (CourseDates as any).methods
        const courseDate = { id: 501, content: '<p>Brüche wiederholt</p>' }
        const ctx: Record<string, any> = {
            workspaceDokuOpen: false,
            editing_content_id: null,
            saving_content_id: null,
            isSavingContent: false,
            isBusyDateUi: false,
            isEditingContent: false,
            action: '',
            content_drafts: {},
            $nextTick: (callback: () => void) => Promise.resolve().then(callback),
            $refs: {},
        }
        Object.assign(ctx, methods)

        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(false)
        methods.toggleWorkspaceDoku.call(ctx, courseDate)
        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(true)
        methods.toggleWorkspaceDoku.call(ctx, courseDate)
        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(false)

        methods.startWorkspaceContentEdit.call(ctx, courseDate)
        expect(ctx.workspaceDokuOpen).toBe(true)
        expect(ctx.editing_content_id).toBe(501)
        expect(ctx.action).toBe('edit_course_date_content')
        expect(ctx.content_drafts[501]).toBe('<p>Brüche wiederholt</p>')

        ctx.workspaceDokuOpen = false
        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(true)
        methods.toggleWorkspaceDoku.call(ctx, courseDate)
        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(true)

        methods.cancelEditContent.call(ctx, courseDate)
        expect(ctx.editing_content_id).toBeNull()
        expect(ctx.action).toBe('')
        expect(methods.isWorkspaceDokuOpen.call(ctx, courseDate)).toBe(false)
    })

    it('renders multiple dates as an assignment overview with filters, targeted picker saving and secondary details', async () => {
        const dateAssigned = {
            id: 501,
            date: '2026-01-11',
            hours: [2, 3],
            status: [],
            content: '<p>Begriffe eingeführt</p>',
            adopted_materials: [
                { id: 900, title: 'Lineare Funktionen: Steigung und Achsenabschnitt', material_title: 'Übungsblatt', attachments: [{ id: 77, name: 'Blatt.pdf' }] },
            ],
        }
        const dateOpen = { id: 502, date: '2026-01-18', hours: [2], status: [], content: '', adopted_materials: [] }
        const dateFree = { id: 503, date: '2026-02-01', hours: [], status: ['free'], free_reason: 'Semesterferien', adopted_materials: [] }
        const dateCancelled = { id: 504, date: '2026-01-25', hours: [2], status: ['entfaellt'], adopted_materials: [] }
        const course = buildCourse([dateCancelled, dateFree, dateOpen, dateAssigned])

        vi.mocked(axios.get).mockImplementation(async (url: string) => {
            const match = String(url).match(/cards\/(\d+)$/)
            const id = Number(match?.[1] || 0)
            const rawUnit = curriculum.topics.flatMap((t) => t.units).find((u) => u.materials?.some((m) => m.id === id))
            const card = rawUnit?.materials?.find((m) => m.id === id)
            return { data: { data: card ? { ...card, attachments: [] } : { id, attachments: [] } } }
        })
        vi.mocked(axios.post).mockImplementation(async (url: string, payload: any) => {
            const match = String(url).match(/course_dates\/(\d+)\/adopt-curriculum-content$/)
            const target = course.course_dates.find((d) => d.id === Number(match?.[1]))
            if (target) {
                target.adopted_materials.push({
                    id: 999 + target.adopted_materials.length,
                    title: payload.content,
                    material_title: 'Synthetisch',
                    attachments: [],
                })
            }
            return { data: {} }
        })

        const pinia = createTestingPinia({
            createSpy: vi.fn,
            initialState: {
                AdminAdminStore: {
                    action: '',
                    config: {
                        user: { teaching_curricula_enabled: true, teaching_active_semester: 1 },
                        selected_schoolyear: { sem_2_start: '2026-02-09' },
                    },
                },
                AdminCourseStore: { selected_course: course },
                AdminCourseDateStore: { selected_courseDate: dateOpen },
                AdminCourseWorkStore: { courseWorks: [] },
            },
        })
        const replace = vi.fn().mockResolvedValue(undefined)
        const wrapper = mount(CourseDates, {
            props: { v4Layout: true },
            global: {
                plugins: [pinia],
                mocks: {
                    $route: { query: { course: '23', panel: 'dates', date: '502' } },
                    $router: { replace },
                },
                stubs: { ...extraVuetifyStubs, ItsRichTextEditor: true },
            },
        })
        try {
            await flushPromises()
            const courseStore = wrapper.vm.courseStore as any
            courseStore.index.mockImplementation(async () => {
                courseStore.selected_course = {
                    ...course,
                    course_dates: course.course_dates.map((date: Record<string, any>) => ({
                        ...date,
                        adopted_materials: [...(date.adopted_materials || [])],
                    })),
                }
                return true
            })

            expect(wrapper.find('[data-testid="course-dates-curriculum-card"]').exists()).toBe(false)
            expect(wrapper.find('.date-workspace-board').exists()).toBe(false)
            const overview = wrapper.get('[data-testid="course-dates-assignment-overview"]')

            const headers = overview.findAll('thead th')
            expect(headers.map((th) => th.text())).toEqual(['Termin', 'Curriculum-Zuordnung', 'Aktion'])

            // Chronologische Reihenfolge, mehrere Termine gleichzeitig sichtbar, Deep-Link markiert
            const rows = overview.findAll('tr.assignment-row')
            expect(rows).toHaveLength(4)
            expect(rows.map((row) => row.attributes('data-date-id'))).toEqual(['501', '502', '504', '503'])
            expect(wrapper.get('[data-testid="assignment-row-502"]').attributes('aria-current')).toBe('true')

            // Titel konkret statt nur Zahl, leere reguläre Zeile klar beschriftet
            expect(wrapper.get('[data-testid="assignment-row-501"]').text()).toContain('Steigung und Achsenabschnitt')
            expect(wrapper.get('[data-testid="assignment-row-501"]').get('[data-testid="assign-units-501"]').text()).toContain('Einheit hinzufügen')
            const openRow = wrapper.get('[data-testid="assignment-row-502"]')
            expect(openRow.text()).toContain('Noch nicht zugeordnet')
            expect(openRow.get('[data-testid="assign-units-502"]').text()).toContain('Zuordnen')

            // Freie / entfallene Termine textlich, nicht „Noch nicht zugeordnet“
            expect(wrapper.get('[data-testid="assignment-row-503"]').text()).toContain('Freier Tag')
            expect(wrapper.get('[data-testid="assignment-row-503"]').text()).toContain('Semesterferien')
            expect(wrapper.get('[data-testid="assignment-row-503"]').text()).not.toContain('Noch nicht zugeordnet')
            expect(wrapper.get('[data-testid="assignment-row-504"]').text()).toContain('Entfällt')
            expect(wrapper.get('[data-testid="assignment-row-504"]').text()).not.toContain('Noch nicht zugeordnet')

            // Filter „Ohne Zuordnung“ / „Mit Zuordnung“ mit echten Zählern
            expect(wrapper.get('[data-testid="assignment-filter-unassigned"]').text()).toContain('1')
            await wrapper.get('[data-testid="assignment-filter-unassigned"]').trigger('click')
            expect(wrapper.findAll('tr.assignment-row').map((row) => row.attributes('data-date-id'))).toEqual(['502'])
            await wrapper.get('[data-testid="assignment-filter-assigned"]').trigger('click')
            expect(wrapper.findAll('tr.assignment-row').map((row) => row.attributes('data-date-id'))).toEqual(['501'])
            await wrapper.get('[data-testid="assignment-filter-all"]').trigger('click')
            expect(wrapper.findAll('tr.assignment-row')).toHaveLength(4)

            // Sekundäre Termindetails initial zugeklappt, ohne zweites Curriculum-Verzeichnis, Editor/Speicher/Cancel erreichbar
            expect(wrapper.find('.assignment-detail-row').exists()).toBe(false)
            expect(wrapper.find('.date-workspace-editor').exists()).toBe(false)
            await wrapper.get('[data-testid="assignment-details-502"]').trigger('click')
            const detail = wrapper.get('[data-testid="assignment-detail-502"]')
            expect(detail.text()).toContain('Unterrichtsdokumentation')
            expect(detail.text()).toContain('Noch kein Stoff eingetragen.')
            expect(detail.find('.unit-picker-unit-list').exists()).toBe(false)
            expect(detail.find('[data-testid="picker-connect-unit"]').exists()).toBe(false)

            const editButton = detail.findAll('v-btn').find((btn) => btn.text().includes('Stoff eintragen'))
            expect(editButton).toBeTruthy()
            await editButton!.trigger('click')
            await flushPromises()
            expect(detail.find('[aria-label="Speichern"]').exists()).toBe(true)
            expect(detail.find('[aria-label="Abbrechen"]').exists()).toBe(true)
            await detail.find('[aria-label="Abbrechen"]').trigger('click')
            expect(wrapper.vm.editing_content_id).toBeNull()

            // Picker für konkreten Zieltermin öffnen, direkt speichern, Erfolg zeigen und zurück zur Übersicht
            await wrapper.get('[data-testid="assign-units-502"]').trigger('click')
            await flushPromises()
            const picker = wrapper.get('[data-testid="course-dates-unit-picker"]')
            expect(picker.text()).toContain('Einheit zuordnen')
            expect(picker.text()).toContain('18. Jänner 2026')
            expect(wrapper.find('.unit-picker-current').exists()).toBe(true)

            const connectButtons = picker.findAll('[data-testid="picker-connect-unit"]')
            expect(connectButtons.length).toBeGreaterThan(0)
            await connectButtons[0].trigger('click')
            await flushPromises()

            expect(axios.post).toHaveBeenCalledTimes(1)
            expect(axios.post).toHaveBeenCalledWith(
                '/api/admin/teaching/course_dates/502/adopt-curriculum-content',
                expect.objectContaining({ content: expect.any(String) }),
            )
            expect(picker.find('.unit-picker-feedback').exists()).toBe(true)
            expect(picker.find('.unit-picker-feedback').text()).toContain('wurde mit')
            expect(wrapper.get('[data-testid="assignment-row-502"]').text()).not.toContain('Noch nicht zugeordnet')
            expect(wrapper.get('[data-testid="assign-units-502"]').text()).toContain('Einheit hinzufügen')

            await wrapper.get('[data-testid="unit-picker-close"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-testid="course-dates-unit-picker"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }

        const legacyWrapper = mount(CourseDates, {
            props: { v4Layout: false },
            global: {
                plugins: [createTestingPinia({ createSpy: vi.fn, initialState: { AdminCourseStore: { selected_course: course } } })],
                mocks: {
                    $route: { query: {} },
                    $router: { replace },
                },
                stubs: { ...extraVuetifyStubs },
            },
        })
        try {
            await flushPromises()
            expect(legacyWrapper.find('[data-testid="course-dates-curriculum-card"]').exists()).toBe(true)
            expect(legacyWrapper.find('[data-testid="course-dates-assignment-overview"]').exists()).toBe(false)
        } finally {
            legacyWrapper.unmount()
        }
    })
})

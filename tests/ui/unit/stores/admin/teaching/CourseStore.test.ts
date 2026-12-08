import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

vi.mock('@/stores/admin/AdminStore', () => ({
    useAdminStore: vi.fn(),
}))

vi.mock('@/stores/spa/NotificationStore', () => ({
    useNotificationStore: vi.fn(),
}))

describe('Admin Teaching CourseStore', () => {
    const adminStoreMock = { is_loading: 0 }
    const notifyMock = vi.fn()
    const notificationStoreMock = { notify: notifyMock }
    const axiosMock = {
        get: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
    }

    beforeEach(() => {
        setActivePinia(createPinia())

        adminStoreMock.is_loading = 0
        notifyMock.mockReset()
        axiosMock.get.mockReset()
        axiosMock.post.mockReset()
        axiosMock.put.mockReset()
        axiosMock.delete.mockReset()

        vi.mocked(useAdminStore).mockReturnValue(adminStoreMock as never)
        vi.mocked(useNotificationStore).mockReturnValue(notificationStoreMock as never)

        globalThis.axios = axiosMock as never
    })

    it('marks courses without dates as problematic', () => {
        const store = useCourseStore()

        expect(store.courseHasProblems({ course_dates: [] })).toBe(true)
        expect(store.courseHasProblems({ course_dates: [{ id: 1 }] })).toBe(false)
        expect(store.courseHasProblems({})).toBe(false)
    })

    it('persists metadata in students_info and preserves classmates, deleted students and unrelated fields', async () => {
        const store = useCourseStore()
        const course = {
            id: 18, teaching_schema_id: 1, title: '3B DGB1',
            students: [12, 13],
            students_info: [{ id: 12, comment: 'Before', stars: [], sem_grade: '1' }, { id: 13, comment: 'Other' }],
            students_deleted: [99],
        }
        store.selected_course = course as never
        store.courses = [course] as never
        axiosMock.put.mockResolvedValue({ data: { data: {} } })

        expect(await store.updateStudentMetadata(18, 12, { comment: 'After' })).toBeTruthy()
        expect(axiosMock.put).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({
            students: [12, 13], students_deleted: [99],
            students_info: [{ id: 12, comment: 'After', stars: [], sem_grade: '1' }, { id: 13, comment: 'Other' }],
        }))
        expect(store.selected_course?.students_info[0].comment).toBe('After')
    })

    it('does not apply failed edits or edits for a student not in the course', async () => {
        const store = useCourseStore()
        store.selected_course = { id: 18, students_info: [{ id: 12, comment: 'Before' }] } as never
        const update = vi.spyOn(store, 'update').mockResolvedValue(false)
        expect(await store.updateStudentMetadata(18, 12, { comment: 'After' })).toBe(false)
        expect(store.selected_course?.students_info[0].comment).toBe('Before')
        expect(await store.updateStudentMetadata(18, 99, { comment: 'Wrong' })).toBe(false)
        expect(update).toHaveBeenCalledTimes(1)
    })

    it('refreshCourseById reloads courses and updates selected course with normalized student collections', async () => {
        axiosMock.get.mockResolvedValueOnce({
            data: {
                data: [
                    {
                        id: 5,
                        title: 'Biologie',
                        students: [10],
                        students_deleted: [],
                        details_loaded: false,
                    },
                ],
                classes: ['1A'],
            },
        }).mockResolvedValueOnce({
            data: {
                data: {
                    id: 5,
                    title: 'Biologie',
                    students: [{ id: 10, first_name: 'Anna' }],
                    students_deleted: [],
                    details_loaded: true,
                },
            },
        })

        const store = useCourseStore()
        const course = await store.refreshCourseById(5)

        expect(course?.id).toBe(5)
        expect(store.selected_course?.id).toBe(5)
        expect(store.selected_course_id).toBe(5)
        expect(store.selected_course?.students).toEqual([10])
        expect(store.selected_course?.students_info).toEqual([{ id: 10, first_name: 'Anna' }])
        expect(store.selected_course?.details_loaded).toBe(true)
        expect(axiosMock.get).toHaveBeenNthCalledWith(1, '/api/admin/teaching/courses', {})
        expect(axiosMock.get).toHaveBeenNthCalledWith(2, '/api/admin/teaching/courses/5')
    })

    it('loads and merges course details only once for concurrent callers', async () => {
        let resolveRequest: ((value: unknown) => void) | null = null
        axiosMock.get.mockReturnValueOnce(
            new Promise((resolve) => {
                resolveRequest = resolve
            }),
        )

        const store = useCourseStore()
        store.courses = [{
            id: 8,
            title: 'Summary',
            students: [20],
            students_deleted: [],
            details_loaded: false,
        }]
        store.selected_course = store.courses[0]
        store.selected_course_id = 8

        const firstRequest = store.loadCourseDetails(8)
        const secondRequest = store.loadCourseDetails(8)

        expect(axiosMock.get).toHaveBeenCalledTimes(1)
        expect(axiosMock.get).toHaveBeenCalledWith('/api/admin/teaching/courses/8')

        resolveRequest?.({
            data: {
                data: {
                    id: 8,
                    title: 'Detailed',
                    description: 'Loaded on demand',
                    students: [{ id: 20, first_name: 'Mira' }],
                    students_deleted: [],
                    details_loaded: true,
                },
            },
        })

        await expect(firstRequest).resolves.toMatchObject({ id: 8, title: 'Detailed', details_loaded: true })
        await expect(secondRequest).resolves.toMatchObject({ id: 8, title: 'Detailed', details_loaded: true })
        expect(store.courses[0].description).toBe('Loaded on demand')
        expect(store.selected_course?.students_info).toEqual([{ id: 20, first_name: 'Mira' }])
        expect(store.course_detail_request_promises).toEqual({})
    })

    it('replaces a selected summary with the already loaded details on warm navigation', async () => {
        const store = useCourseStore()
        const summary = { id: 8, title: 'Synthetischer Kurs', details_loaded: false }
        const loaded = { ...summary, details_loaded: true, course_dates: [{ id: 14 }] }
        store.courses = [loaded] as never
        store.selected_course = summary as never
        store.selected_course_id = summary.id

        await expect(store.loadCourseDetails(summary.id)).resolves.toMatchObject(loaded)
        expect(store.selected_course).toMatchObject(loaded)
        expect(axiosMock.get).not.toHaveBeenCalled()
    })

    it('keeps the selection made while the course list is loading', async () => {
        const store = useCourseStore()
        const response = Promise.withResolvers()
        axiosMock.get.mockReturnValueOnce(response.promise)
        store.selected_course = { id: 8 } as never
        const loading = store.index()
        store.selected_course = { id: 9 } as never
        store.selected_course_id = 9
        response.resolve({ data: { data: [{ id: 8 }, { id: 9 }] } })

        expect(await loading).toBe(true)
        expect(store.selected_course?.id).toBe(9)
    })

    it('forced participant refresh waits for an older request and then fetches the post-import roster', async () => {
        let resolveOlder: (value: unknown) => void = () => {}
        axiosMock.get.mockReturnValueOnce(new Promise(resolve => { resolveOlder = resolve }))
        const students = Array.from({ length: 13 }, (_, index) => ({ id: index + 1, first_name: 'Student' }))
        axiosMock.get.mockResolvedValueOnce({ data: { data: { id: 28, students, students_deleted: [], details_loaded: true } } })
        const store = useCourseStore()
        store.courses = [{ id: 28, students: [], students_deleted: [] }] as never
        store.selected_course = store.courses[0]
        const older = store.loadCourseDetails(28)
        const fresh = store.loadCourseDetails(28, { force: true })
        expect(axiosMock.get).toHaveBeenCalledTimes(1)
        resolveOlder({ data: { data: { id: 28, students: students.slice(0, 12), students_deleted: [], details_loaded: true } } })
        await older
        await fresh
        expect(axiosMock.get).toHaveBeenCalledTimes(2)
        expect(store.selected_course?.students_info).toHaveLength(13)
        expect(store.courses[0].students_info).toHaveLength(13)
    })

    it('normalizes student collections for courses loaded before URL selection', async () => {
        axiosMock.get.mockResolvedValue({
            data: {
                data: [
                    {
                        id: 16,
                        title: 'DGB1',
                        students: [
                            { id: 10, first_name: 'Anna' },
                            { id: 11, first_name: 'Paul' },
                        ],
                        students_deleted: [{ id: 12, first_name: 'Mara' }],
                    },
                ],
                classes: ['3B'],
            },
        })

        const store = useCourseStore()

        await expect(store.index()).resolves.toBe(true)
        expect(store.courses[0].students).toEqual([10, 11])
        expect(store.courses[0].students_info).toEqual([
            { id: 10, first_name: 'Anna' },
            { id: 11, first_name: 'Paul' },
        ])
        expect(store.courses[0].students_deleted).toEqual([12])
        expect(store.courses[0].students_deleted_info).toEqual([{ id: 12, first_name: 'Mara' }])
    })

    it('stores the authenticated users entry areas from the course index response', async () => {
        axiosMock.get.mockResolvedValue({
            data: {
                data: [],
                classes: ['1A'],
                class_head_emails: [
                    { class_name: '1A', teacher_1_id: 4, teacher_2_id: 7 },
                ],
                class_head_teachers: [
                    { id: 4, first_name: 'Anna', last_name: 'Huber', short: 'HA' },
                    { id: 7, first_name: 'Paul', last_name: 'Moser', short: 'MP' },
                ],
                entry_areas: [
                    { id: 11, name: 'DGB' },
                    { id: 4, name: 'INF' },
                ],
                uses_entry_areas_for_grading_schema: true,
            },
        })

        const store = useCourseStore()

        await expect(store.index()).resolves.toBe(true)
        expect(store.entry_areas).toEqual([
            { id: 11, name: 'DGB' },
            { id: 4, name: 'INF' },
        ])
        expect(store.class_head_emails).toEqual([
            { class_name: '1A', teacher_1_id: 4, teacher_2_id: 7 },
        ])
        expect(store.class_head_teachers).toEqual([
            { id: 4, first_name: 'Anna', last_name: 'Huber', short: 'HA' },
            { id: 7, first_name: 'Paul', last_name: 'Moser', short: 'MP' },
        ])
        expect(store.uses_entry_areas_for_grading_schema).toBe(true)
    })

    it('synchronizes a saved entry definition into loaded courses immediately', () => {
        const store = useCourseStore()
        const entryArea = {
            id: 15,
            name: 'DGB',
            entry_definitions: [{
                id: 7,
                teaching_entry_area_id: 15,
                short_name: 'PÜ',
                has_table_marking: true,
                table_marking_color: 'red',
            }],
        }
        store.entry_areas = [entryArea]
        store.courses = [{ id: 18, teaching_entry_area: entryArea }]
        store.selected_course = store.courses[0]

        const savedEntryDefinition = {
            id: 7,
            teaching_entry_area_id: 15,
            short_name: 'PÜ',
            has_table_marking: true,
            table_marking_color: 'green',
        }

        store.syncEntryDefinition(savedEntryDefinition)

        expect(store.selected_course.teaching_entry_area.entry_definitions).toEqual([savedEntryDefinition])
        expect(store.courses[0].teaching_entry_area.entry_definitions[0].table_marking_color).toBe('green')
        expect(store.entry_areas[0].entry_definitions[0].table_marking_color).toBe('green')
        expect(axiosMock.get).not.toHaveBeenCalled()
    })

    it('stores a course with a Bereich and without a legacy schema in new schoolyears', async () => {
        axiosMock.post.mockResolvedValue({ data: { id: 5 } })
        const store = useCourseStore()
        store.uses_entry_areas_for_grading_schema = true
        const payload = {
            title: 'Mathematik',
            teaching_schema_id: null,
            teaching_entry_area_id: 11,
            students: [],
            students_deleted: [],
        }

        await expect(store.store(payload)).resolves.toEqual({ id: 5 })
        expect(axiosMock.post).toHaveBeenCalledWith('/api/admin/teaching/courses', payload)
        expect(notifyMock).not.toHaveBeenCalled()
    })

    it('rejects a legacy schema without a Bereich in new schoolyears', async () => {
        const store = useCourseStore()
        store.uses_entry_areas_for_grading_schema = true

        await expect(store.store({ teaching_schema_id: 'legacy', teaching_entry_area_id: null })).resolves.toBe(false)
        expect(axiosMock.post).not.toHaveBeenCalled()
        expect(notifyMock).toHaveBeenCalledWith(expect.objectContaining({ status: 422 }))
    })

    it('refreshCourseById returns null when course does not exist after reload', async () => {
        axiosMock.get.mockResolvedValue({
            data: {
                data: [{ id: 7, title: 'Deutsch', students: [], students_deleted: [] }],
                classes: ['1A'],
            },
        })

        const store = useCourseStore()
        const course = await store.refreshCourseById(999)

        expect(course).toBeNull()
        expect(store.selected_course).toBeNull()
        expect(store.selected_course_id).toBeNull()
    })

    it('reuses the same in-flight course index request for concurrent callers', async () => {
        let resolveRequest: ((value: unknown) => void) | null = null
        axiosMock.get.mockReturnValueOnce(
            new Promise((resolve) => {
                resolveRequest = resolve
            })
        )

        const store = useCourseStore()
        const firstRequest = store.index()
        const secondRequest = store.index()

        expect(axiosMock.get).toHaveBeenCalledTimes(1)
        expect(store.courses_request_promise).not.toBeNull()

        resolveRequest?.({
            data: {
                data: [{ id: 9, title: 'Physik', students: [], students_deleted: [] }],
                classes: ['2A'],
            },
        })

        await expect(firstRequest).resolves.toBe(true)
        await expect(secondRequest).resolves.toBe(true)
        expect(store.courses).toEqual([{
            id: 9,
            title: 'Physik',
            students: [],
            students_deleted: [],
            students_deleted_info: [],
            students_info: [],
        }])
        expect(store.classes).toEqual(['2A'])
        expect(store.courses_request_promise).toBeNull()
    })
})

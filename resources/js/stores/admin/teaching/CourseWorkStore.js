import { defineStore } from 'pinia'
import { useCourseStudentEntryStore } from '@/stores/admin/teaching/CourseStudentEntryStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { update as updateCourseWork } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import { deliveryStatus } from '@/actions/App/Http/Controllers/Admin/Teaching/WorkResultNotificationController'
import { resultMailShouldPoll } from '@/helpers/workProgress'
import { createWorkCheckStream } from '@/pages/admin/teaching/overview/components/workCheckProgress'

export const useCourseWorkStore = defineStore('AdminCourseWorkStore', {
    state: () => {
        return {
            courseWorks: [],
            loadedCourseId: null,
            selected_courseWork: null,
            completionSavingId: null,
            resultMailRefreshing: false,
        }
    },

    actions: {
        updateNetworkTestSummary(test) {
            if (!test?.work_id || !test.course_id || !test.id) return
            const matches = work => String(work?.id) === String(test.work_id)
                && String(work?.teaching_course_id) === String(test.course_id)
                && String(work?.network_test?.id) === String(test.id)
            const work = this.courseWorks.find(matches)
            if (work) work.network_test = test
            if (matches(this.selected_courseWork)) this.selected_courseWork.network_test = test
        },

        async refreshResultMailEvidence(courseId, now = Date.now()) {
            const courses = useCourseStore()
            if (this.resultMailRefreshing || !courseId || String(courseId) !== String(courses.selected_course?.id)) return
            const works = this.courseWorks.filter(work => String(work.teaching_course_id) === String(courseId) && resultMailShouldPoll(work, now))
            if (!works.length) return
            this.resultMailRefreshing = true
            try {
                await Promise.allSettled(works.slice(0, 8).map(async work => {
                    const { data: { data } } = await axios.get(deliveryStatus.url(work.id))
                    if (String(courses.selected_course?.id) !== String(courseId) || String(data?.work_id) !== String(work.id)
                        || String(data?.course_id) !== String(courseId) || !Array.isArray(data.result_mail_deliveries)) return
                    const current = this.courseWorks.find(item => String(item.id) === String(work.id))
                    if (current) current.result_mail_deliveries = data.result_mail_deliveries
                    if (String(this.selected_courseWork?.id) === String(work.id)) this.selected_courseWork.result_mail_deliveries = data.result_mail_deliveries
                }))
            } finally {
                this.resultMailRefreshing = false
            }
        },

        async setCompletion(work, completed) {
            const courses = useCourseStore()
            const courseId = String(work.teaching_course_id)
            const workId = String(work.id)
            if (this.completionSavingId || courseId !== String(courses.selected_course?.id)) return

            this.completionSavingId = work.id
            try {
                const response = await axios.put(updateCourseWork.url(work.id), { completion_override: completed })
                if (courseId !== String(courses.selected_course?.id)) return

                const saved = response.data?.data
                if (String(saved?.id) !== workId || String(saved?.teaching_course_id) !== courseId
                    || saved.status?.completion_override !== completed) {
                    throw new Error('Die gespeicherte Abschlussmarkierung fehlt in der Antwort.')
                }

                const current = this.courseWorks.find(item => String(item.id) === workId && String(item.teaching_course_id) === courseId)
                if (current) current.status = { ...current.status, completion_override: completed }
                if (String(this.selected_courseWork?.id) === workId && String(this.selected_courseWork.teaching_course_id) === courseId) {
                    this.selected_courseWork.status = { ...this.selected_courseWork.status, completion_override: completed }
                }
            } finally {
                this.completionSavingId = null
            }
        },

        async index(courseId) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const selectedId = this.selected_courseWork?.id
                const response = await axios.get(`/api/admin/teaching/course_works`, {
                    params: { course_id: courseId },
                })
                this.courseWorks = response.data.data
                this.loadedCourseId = Number(courseId)
                if (selectedId) {
                    this.selected_courseWork = this.courseWorks.find((w) => w.id === selectedId) || null
                }
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async store(data) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.post(`/api/admin/teaching/course_works`, data)
                return response.data
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async update(data, onDeadlineConflict) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            if (!data?.id) {
                notification.notify({
                    status: 422,
                    message: 'Arbeit-ID fehlt. Bitte Seite neu laden.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            }
            adminStore.is_loading++
            try {
                const response = await axios.put(`/api/admin/teaching/course_works/${data.id}`, data)
                const saved = response.data?.data
                if (saved?.id && String(saved.id) === String(data.id)) {
                    const index = this.courseWorks.findIndex(work => String(work.id) === String(saved.id))
                    if (index !== -1) this.courseWorks.splice(index, 1, saved)
                    if (String(this.selected_courseWork?.id) === String(saved.id)) this.selected_courseWork = saved
                }
                if (response.data?.deadline_sync_warning) {
                    notification.notify({ type: 'warning', message: response.data.deadline_sync_warning, timeout: 8000 })
                }
                return response.data
            } catch (error) {
                const deadline = error.response?.data?.current_final_deadline
                if (error.response?.status === 409 && deadline && onDeadlineConflict) {
                    onDeadlineConflict(deadline)
                    return false
                }
                notification.notify({
                    status: error.response?.status,
                    message: Object.values(error.response?.data?.errors || {}).flat()[0] || error.response?.data?.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async destroy(workId, onProgress = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                let result = null
                if (onProgress) {
                    const stream = createWorkCheckStream(onProgress)
                    const response = await axios.delete(`/api/admin/teaching/course_works/${workId}`,
                        { params: { stream_progress: 1 }, ...stream.options })
                    result = stream.result(response)
                    if (result?.deleted !== true) throw new Error('Das Löschen wurde nicht bestätigt.')
                } else {
                    const response = await axios.delete(`/api/admin/teaching/course_works/${workId}`)
                    result = response.data
                }
                this.courseWorks = this.courseWorks.filter((work) => String(work.id) !== String(workId))
                if (String(this.selected_courseWork?.id) === String(workId)) this.selected_courseWork = null
                const entryStore = useCourseStudentEntryStore()
                const keepEntry = (entry) => entry.source !== 'course_work' || String(entry.teaching_course_work_id) !== String(workId)
                entryStore.entries = entryStore.entries.filter(keepEntry)
                entryStore.courseEntries = entryStore.courseEntries.filter(keepEntry)
                const detail = result?.skipped_unverified
                    ? (result.message || 'Nicht eindeutig zugeordnete Prüfungsordner oder MC-Tests blieben erhalten.') : ''
                notification.notify({
                    message: detail && /^Arbeit gelöscht/i.test(detail) ? detail : `Arbeit gelöscht.${detail ? ` ${detail}` : ''}`,
                    type: result?.skipped_unverified ? 'warning' : 'success',
                    timeout: result?.skipped_unverified ? 15000 : 4000,
                })
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || error.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: 12000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        clearWorks() {
            this.courseWorks = []
            this.loadedCourseId = null
            this.selected_courseWork = null
        },
    },
})

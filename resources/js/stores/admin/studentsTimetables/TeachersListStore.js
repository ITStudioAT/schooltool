import { defineStore } from 'pinia'
import {
    activate as activateTeacherAccount,
    destroy as removeImportedTeacherAccount,
    destroyUser as removeRegisteredTeacherAccount,
    index as teacherAccountsIndex,
    previewActiveState as previewTeacherAccountsActiveState,
    previewImportedTeacherRemoval,
    setActiveState as setTeacherAccountsActiveState,
    setRole as setTeacherAccountRole,
    store as storeTeacherAccount,
    toggleActive as toggleTeacherAccountActive,
    update as updateImportedTeacherAccount,
    updateUser as updateRegisteredTeacherAccount,
} from '@/actions/App/Http/Controllers/Admin/StudentsTimetables/TeacherAccountController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

export const useStudentsTimetablesTeachersListStore = defineStore('AdminStudentsTimetablesTeachersListStore', {
    state: () => ({
        teachers: [],
        selected_teachers: [],
        search_string: '',
        pending_action: null,
        action_errors: {},
        action_message: '',
        meta: {
            current_page: 1,
            per_page: 0,
            total: 0,
            last_page: 1,
            from: 0,
            to: 0,
        },
    }),

    actions: {
        async index(page = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++

            try {
                const response = await axios.get(teacherAccountsIndex.url(), {
                    params: {
                        search_string: this.search_string,
                        page,
                    },
                })
                this.teachers = response.data.data ?? []
                this.meta = response.data.meta ?? this.meta

                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status ?? 500,
                    message: error.response?.data?.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: 3000,
                })

                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async activateTeacher(teacherId, rowId) {
            return this.runTeacherAction(
                `status:${rowId}`,
                () => axios.post(activateTeacherAccount.url(teacherId)),
                'Lehrerkonto wurde aktiviert.',
            )
        },

        async toggleActive(userId, rowId) {
            return this.runTeacherAction(
                `status:${rowId}`,
                () => axios.post(toggleTeacherAccountActive.url(userId)),
                'Aktivstatus wurde geändert.',
            )
        },

        async previewAllActive(isActive) {
            const notification = useNotificationStore()
            this.pending_action = `bulk:${isActive ? 'active' : 'inactive'}`
            try {
                const response = await axios.post(previewTeacherAccountsActiveState.url(), { is_active: isActive })
                return response.data.data
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Vorschau konnte nicht geladen werden.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                this.pending_action = null
            }
        },

        async setAllActive(isActive, preview) {
            return this.runTeacherAction(
                `bulk:${isActive ? 'active' : 'inactive'}`,
                () => axios.put(setTeacherAccountsActiveState.url(), { is_active: isActive, preview }),
                isActive ? 'Alle Lehrkräfte wurden aktiviert.' : 'Alle deaktivierbaren Lehrkräfte wurden deaktiviert.',
            )
        },

        async createTeacher(values) {
            return this.runTeacherAction(
                'create',
                () => axios.post(storeTeacherAccount.url(), values),
                'Lehrkraft wurde hinzugefügt.',
            )
        },

        async setRole(userId, role, rowId, pendingRole = role) {
            return this.runTeacherAction(
                `tt-role:${rowId}:${pendingRole}`,
                () => axios.put(setTeacherAccountRole.url(userId), { role }),
                'TT-Rolle wurde geändert.',
            )
        },

        async updateTeacher(teacher, values) {
            const request = teacher.user_id === null
                ? () => axios.put(updateImportedTeacherAccount.url(teacher.teacher_id), values)
                : () => axios.put(updateRegisteredTeacherAccount.url(teacher.user_id), values)

            return this.runTeacherAction(
                `edit:${teacher.id}`,
                request,
                'Lehrerdaten wurden geändert.',
            )
        },

        async previewRemoval(teacher) {
            this.action_message = ''
            try {
                const response = await axios.post(previewImportedTeacherRemoval.url(teacher.teacher_id))
                return response.data.data
            } catch (error) {
                this.action_message = error.response?.data?.message || 'Die Löschvorschau konnte nicht geladen werden.'
                useNotificationStore().notify({ type: 'error', status: error.response?.status, message: this.action_message })
                return null
            }
        },

        async removeTeacher(teacher, preview) {
            const request = teacher.user_id === null
                ? () => axios.delete(removeImportedTeacherAccount.url(teacher.teacher_id), { data: { preview } })
                : () => axios.delete(removeRegisteredTeacherAccount.url(teacher.user_id))

            return this.runTeacherAction(
                `remove:${teacher.id}`,
                request,
                'Lehrkraft wurde aus der Lehrerliste entfernt.',
            )
        },

        async runTeacherAction(actionKey, request, successMessage) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            this.pending_action = actionKey
            this.action_errors = {}
            this.action_message = ''
            adminStore.is_loading++

            try {
                const response = await request()
                notification.notify({
                    status: 200,
                    message: successMessage,
                    type: 'success',
                    timeout: 3000,
                })
                await this.index(this.meta.current_page)

                return response.data ?? true
            } catch (error) {
                this.action_errors = error.response?.data?.errors ?? {}
                this.action_message = error.response?.data?.message || 'Fehler passiert.'
                notification.notify({
                    status: error.response?.status ?? 500,
                    message: this.action_message,
                    type: 'error',
                    timeout: 3000,
                })

                return false
            } finally {
                this.pending_action = null
                adminStore.is_loading--
            }
        },
    },
})

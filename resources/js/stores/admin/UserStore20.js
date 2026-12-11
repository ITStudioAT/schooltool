import { defineStore } from 'pinia'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import {
    deleteUsers, editDetails, loadUsers, markAccountStatus as markAccountStatusRequest,
    storeUser, toggleIsActive, updateUser,
} from '@/actions/App/Http/Controllers/Admin/UserController'

export const useUserStore = defineStore('AdminUser20Store', {
    state: () => ({
        users: [],
        selected_users: [],
        search_string: '',
        meta: [],
        data: {},
        answer: null,
        switchable_users: [],
        saved_user: null,
        role: '',
        managementSchoolId: null,
        listRequest: 0,
    }),

    getters: {
        schoolScope: (state) => state.managementSchoolId === null ? {} : { school_id: state.managementSchoolId },
    },

    actions: {
        async index(page = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            const search_string = this.search_string
            const role = this.role
            const request = ++this.listRequest
            try {
                const response = await axios.get(loadUsers.url({ query: { role, search_string, page, ...this.schoolScope } }))
                if (request !== this.listRequest) return false
                this.users = response.data.data
                this.meta = response.data.meta
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Benutzer konnten nicht geladen werden.',
                    type: 'error',
                    timeout: 3000,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        selectManagementSchool(schoolId) {
            if (schoolId === this.managementSchoolId) return
            this.listRequest++
            this.managementSchoolId = schoolId
            this.users = []
            this.selected_users = []
            this.meta = {}
            this.data = {}
        },

        async editDetails(id) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.get(editDetails.url(id, { query: this.schoolScope }))
                return response.data
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Die Benutzerdetails konnten nicht geladen werden.',
                    type: 'error',
                    timeout: 3000,
                })
                return null
            } finally {
                adminStore.is_loading--
            }
        },

        async update(data) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.post(updateUser.url(), { ...data, ...this.schoolScope })
                this.saved_user = response.data
                return true
            } catch (error) {
                notification.notify({
                    status: error.response.status,
                    message: error.response.data.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: this.timeout,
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
                const response = await axios.post(storeUser.url(), { ...data, ...this.schoolScope })
                this.saved_user = response.data
                return true
            } catch (error) {
                notification.notify({
                    status: error.response.status,
                    message: error.response.data.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async deleteUsers(data) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                this.answer = await axios.post(deleteUsers.url(), { data, ...this.schoolScope })

                notification.notify({
                    message: 'Die Benutzer wurden gelöscht.',
                    type: 'success',
                    timeout: 3000,
                })

                return true
            } catch (error) {
                notification.notify({
                    status: error.response.status,
                    message: error.response.data.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async toggleIsActive(userIdOrIds, isActive = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const userIds = Array.isArray(userIdOrIds) ? userIdOrIds.map((id) => Number(id)).filter((id) => id > 0) : null
                const payload = userIds ? { user_ids: userIds } : { user_id: Number(userIdOrIds) }
                if (typeof isActive === 'boolean') payload.is_active = isActive
                this.answer = await axios.post(toggleIsActive.url(), { ...payload, ...this.schoolScope })
                return true
            } catch (error) {
                notification.notify({
                    status: error.response.status,
                    message: error.response.data.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },

        async markAccountStatus(userIdOrIds, field, reason) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const userIds = Array.isArray(userIdOrIds) ? userIdOrIds.map((id) => Number(id)).filter((id) => id > 0) : [Number(userIdOrIds)]
                const response = await axios.post(markAccountStatusRequest.url(), {
                    user_ids: userIds,
                    field,
                    reason,
                    ...this.schoolScope,
                })
                for (const updatedUser of response.data.data) {
                    const userIndex = this.users.findIndex((user) => user.id === updatedUser.id)
                    if (userIndex >= 0) {
                        this.users[userIndex] = updatedUser
                    }
                }
                if (field === 'verification_link') {
                    notification.notify({ message: 'Bestätigungslink für offene E-Mail-Adressen angefordert.', type: 'success' })
                }
                return true
            } catch (error) {
                notification.notify({
                    status: error.response.status,
                    message: error.response.data.message || 'Fehler passiert.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },
    },
})

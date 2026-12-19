import { defineStore } from 'pinia'
import { deleteLog as deleteLogAction } from '@/actions/App/Http/Controllers/Admin/LogController'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'

export const useLogStore = defineStore('AdminLogStore', {
    state: () => ({
        logs: [],
        log: null,
    }),

    actions: {
        async listLogs() {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const response = await axios.get(`/api/admin/list_logs`)
                this.logs = response.data
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.message || 'Log-Dateien konnten nicht geladen werden.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },
        async getLog(filename = null) {
            const notification = useNotificationStore()
            const adminStore = useAdminStore()
            adminStore.is_loading++
            try {
                const params = filename ? { filename } : {}
                const response = await axios.get(`/api/admin/get_log`, { params })
                this.log = response.data
                return true
            } catch (error) {
                notification.notify({
                    status: error.response?.status,
                    message: error.response?.data?.error || error.response?.data?.message || 'Log-Datei konnte nicht gelesen werden.',
                    type: 'error',
                    timeout: this.timeout,
                })
                return false
            } finally {
                adminStore.is_loading--
            }
        },
        async deleteLog(filename) {
            await axios.delete(deleteLogAction.url(), { data: { filename } })
            this.logs = this.logs.filter((logFile) => logFile.name !== filename)
        },
    },
})

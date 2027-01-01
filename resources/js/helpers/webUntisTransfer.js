import axios from 'axios'
import { OBSOLETE_AUTH_CONTEXT_STATUS } from '@/helpers/impersonationTransition'
import { webuntisStoffStatus } from '@/routes/admin/teaching'

const pendingTransfers = new Set()
const pollInterval = 3000
const statusTimeout = 15 * 60 * 1000
const unconfirmed = 'In Schooltool gespeichert. Die WebUntis-Übertragung konnte nicht bestätigt werden.'

export async function watchQueuedWebUntisTransfer(courseDateId, operation, notify) {
    if (pendingTransfers.has(operation)) return

    pendingTransfers.add(operation)
    const deadline = Date.now() + statusTimeout
    try {
        while (Date.now() < deadline) {
            await new Promise(resolve => setTimeout(resolve, pollInterval))
            let result
            try {
                const { data } = await axios.get(webuntisStoffStatus.url(courseDateId), { timeout: 8000 })
                result = data
            } catch (error) {
                if ([OBSOLETE_AUTH_CONTEXT_STATUS, 401, 403, 404, 419].includes(error.response?.status)) return
                continue
            }
            if (result?.id !== operation) return

            if (result.state === 'saved') {
                notify({ type: 'success', message: result.message || 'Stoff in Schooltool und WebUntis gespeichert.' })
                return
            }
            if (['failed', 'login_required'].includes(result.state)) {
                notify({ type: 'warning', message: result.message ? `In Schooltool gespeichert. ${result.message}` : unconfirmed })
                return
            }
        }
        notify({ type: 'warning', message: unconfirmed })
    } finally {
        pendingTransfers.delete(operation)
    }
}

import { onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { errorMessage } from './maturaFormat'

export function useMaturaCatalog(routes) {
    const data = ref(null)
    const loading = ref(false)
    const saving = ref(false)
    const error = ref('')
    const formError = ref('')
    const request = new AbortController()

    async function load() {
        if (loading.value) return
        loading.value = true
        error.value = ''
        try {
            const response = await axios.get(routes.index.url(), { signal: request.signal, timeout: 12000 })
            if (!request.signal.aborted) data.value = response.data
        } catch (failure) {
            if (!request.signal.aborted) error.value = errorMessage(failure)
        } finally {
            loading.value = false
        }
    }

    async function save(id, payload) {
        if (saving.value) return false
        saving.value = true
        formError.value = ''
        const options = { signal: request.signal, timeout: 12000 }
        try {
            const response = id === null ? await axios.post(routes.store.url(), payload, options)
                : await axios.patch(routes.update.url(id), payload, options)
            if (request.signal.aborted) return false
            data.value = response.data
            return true
        } catch (failure) {
            if (!request.signal.aborted) formError.value = errorMessage(failure)
            return false
        } finally {
            saving.value = false
        }
    }

    onMounted(load)
    onBeforeUnmount(() => request.abort())

    return { data, loading, saving, error, formError, load, save }
}

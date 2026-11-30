<template>
    <v-alert type="warning" variant="tonal" class="mb-3" role="status">
        {{ message }}
        <div>
            <v-btn class="mt-2" type="button" min-height="44" variant="tonal" :loading="busy" :disabled="busy" @click="retry">
                Prüfungsordner erneut anlegen
            </v-btn>
        </div>
    </v-alert>
</template>

<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { retryWorkFolderPreparation, workDropboxKey, workDropboxStates } from '@/helpers/workDropbox'
import { useAdminStore } from '@/stores/admin/AdminStore'

const props = defineProps({ work: { type: Object, required: true }, initialMessage: { type: String, required: true } })
const emit = defineEmits(['prepared'])
const admin = useAdminStore()
const message = ref(props.initialMessage)
const busy = ref(false)
const controller = new AbortController()
const unconfirmed = 'Der Prüfungsordner ist noch nicht bestätigt. Bitte erneut versuchen.'

async function retry() {
    const workKey = workDropboxKey(admin.config?.user?.id, props.work)
    if (busy.value || !workKey) return

    busy.value = true
    try {
        const result = await retryWorkFolderPreparation(props.work.id, controller.signal)
        if (controller.signal.aborted || workDropboxKey(admin.config?.user?.id, props.work) !== workKey) return
        if (result?.module_link?.folder?.id) {
            workDropboxStates.set(workKey, result)
            if (['initialized', 'already_prepared'].includes(result.link_preparation?.status)) {
                emit('prepared')
                return
            }
        }
        message.value = result?.link_preparation?.message || unconfirmed
    } catch (exception) {
        if (!controller.signal.aborted) message.value = exception.response?.data?.message || unconfirmed
    } finally {
        busy.value = false
    }
}

onBeforeUnmount(() => controller.abort())
</script>

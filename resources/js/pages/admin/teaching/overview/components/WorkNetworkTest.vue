<template>
    <div v-if="!preparationLocked && (current.status !== 'ended' || current.start_mode === 'scheduled' || error)"
        class="d-flex flex-column align-start ga-2">
        <p v-if="current.start_mode === 'scheduled'" class="text-body-2">
            Geplanter Start<template v-if="current.starts_at"> · {{ formatViennaDateTime(current.starts_at) }}</template>
        </p>
        <p v-if="current.status !== 'ended'" class="text-body-2">
            <strong>{{ current.status === 'waiting' ? 'Wartet auf manuellen Start' : networkTestStatusLabel(current) }}</strong>
            <template v-if="current.status === 'running'"> · bis {{ formatViennaDateTime(current.ends_at) }}</template>
            <template v-else-if="current.status === 'paused'"> · Restzeit {{ networkRemainingTime(current.remaining_seconds) }}</template>
        </p>
        <NetworkTestControls v-if="['waiting', 'running', 'paused'].includes(current.status)"
            :test="current" :disabled="disabled" @updated="updateTest" @busy="controlling = $event" @error="error = $event" />
        <v-alert v-if="error" type="error" variant="tonal">{{ error }}</v-alert>
    </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { formatViennaDateTime } from '@/helpers/date'
import { state } from '@/routes/admin/teaching-tools/network-tests'
import NetworkTestControls from '@/pages/admin/teachingTools/NetworkTestControls.vue'
import { networkRemainingTime, networkTestStatusAt, networkTestStatusLabel } from '@/pages/admin/teachingTools/networkTestDisplay'

const props = defineProps({
    test: { type: Object, required: true }, disabled: Boolean, preparationLocked: Boolean, now: Number,
    active: { type: Boolean, default: true },
})
const emit = defineEmits(['updated'])
const result = ref(null)
const controlling = ref(false)
const error = ref('')
let refreshTimer
let refreshPending = false
let generation = 0
const current = computed(() => {
    const test = result.value ?? props.test
    const serverTime = Date.parse(result.value?.server_time)
    const now = Math.max(props.now ?? Date.now(), Number.isFinite(serverTime) ? serverTime : 0)
    return { ...test, status: networkTestStatusAt(test, now) }
})

watch(() => props.test, () => {
    generation++
    result.value = null
}, { flush: 'sync' })

onMounted(() => {
    if (props.test.dropbox_folder?.status === 'pending') refresh()
    refreshTimer = window.setInterval(refresh, 5000)
})
watch(() => props.active, (active, previous) => { if (active && previous === false) refresh() })
onUnmounted(() => {
    generation++
    window.clearInterval(refreshTimer)
})

function updateTest(data) {
    generation++
    result.value = data
    emit('updated', data)
}

async function refresh() {
    const known = result.value ?? props.test
    if (!props.active || document.hidden || controlling.value || refreshPending
        || (known.status === 'ended' && known.dropbox_folder?.status !== 'pending')) return
    const version = generation
    refreshPending = true
    try {
        const { data } = await window.axios.get(state.url(props.test.id))
        if (String(data?.id) !== String(known.id)
            || (known.work_id != null && String(data.work_id) !== String(known.work_id))) return
        if (!controlling.value && version === generation && (data.status !== known.status
            || data.clock_version !== known.clock_version
            || data.preparation_blocked !== known.preparation_blocked
            || JSON.stringify(data.dropbox_folder) !== JSON.stringify(known.dropbox_folder))) updateTest(data)
    } catch {
        // A temporary connection failure is retried on the next refresh.
    } finally {
        refreshPending = false
    }
}
</script>

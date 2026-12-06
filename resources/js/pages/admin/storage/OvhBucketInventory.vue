<template>
    <section class="ovh-inventory mb-4" aria-labelledby="ovh-inventory-heading">
        <h3 id="ovh-inventory-heading" class="text-subtitle-1 font-weight-bold mb-2">Aktueller Bestand im OVH-Testbucket</h3>
        <dl class="ovh-inventory__totals" aria-label="Aktueller Bestand">
            <div v-for="({ key, label }) in metrics" :key="key" class="ovh-inventory__metric">
                <dt>{{ label }}</dt>
                <dd :title="key === 'bytes' && current?.snapshot ? formatNumber(current.snapshot.bytes) + ' Byte' : undefined">
                    {{ current?.snapshot ? (key === 'bytes' ? formatBytes(current.snapshot.bytes) : formatNumber(current.snapshot[key])) : '–' }}
                </dd>
            </div>
        </dl>
        <p class="text-body-2 text-medium-emphasis mt-2">
            <template v-if="current?.snapshot">
                Stand <time :datetime="isoDate(current.snapshot.captured_at)">{{ formatDate(current.snapshot.captured_at) }}</time>
                <span v-if="current.status === 'stale'"> · Älterer Stand</span>
            </template>
            <template v-else>
                {{ missingText(current, enabled ? 'Bestand wird gelesen …' : 'Bestand nicht verfügbar') }}
            </template>
        </p>
        <p v-if="multipart" class="text-body-2 mt-1">
            <strong>Multipart-Upload</strong> · {{ formatBytes(multipart.bytes) }} von OVH bestätigt
            <span v-if="multipart.total"> · {{ multipart.parts }} von {{ multipart.total }} Teilen</span>
        </p>
        <div class="ovh-inventory__scroll">
            <table class="ovh-inventory__table text-body-2">
                <thead>
                    <tr>
                        <th scope="col">Messung</th>
                        <th scope="col">Ordner</th>
                        <th scope="col">Dateien</th>
                        <th scope="col">Belegter Speicher</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="{ label, measurement } in measurementsRows" :key="label">
                        <th scope="row">
                            {{ label }}
                            <span v-if="measurement?.snapshot" class="d-block text-medium-emphasis">
                                <time :datetime="isoDate(measurement.snapshot.captured_at)">{{ formatDate(measurement.snapshot.captured_at) }}</time>
                                <span v-if="measurement.status === 'stale'"> · Älterer Stand</span>
                            </span>
                        </th>
                        <template v-if="measurement?.snapshot">
                            <td>{{ formatNumber(measurement.snapshot.folders) }}</td>
                            <td>{{ formatNumber(measurement.snapshot.files) }}</td>
                            <td :title="formatNumber(measurement.snapshot.bytes) + ' Byte'">{{ formatBytes(measurement.snapshot.bytes) }}</td>
                        </template>
                        <td v-else colspan="3" class="text-medium-emphasis">
                            {{ missingText(measurement, 'Noch nicht erfasst') }}
                            <time v-if="measurement?.attempted_at" :datetime="isoDate(measurement.attempted_at)">
                                · {{ formatDate(measurement.attempted_at) }}
                            </time>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="text-caption text-medium-emphasis mt-2">
            Sichtbarer Testbereich. Ordner zählen als Pfade unter dem Teststamm, auch wenn sie leer sind.
            Der Speicherwert summiert die gelisteten Objektgrößen. Frühere Versionen und offene Multipart-Uploads fehlen in dieser Liste.
        </p>
    </section>
</template>

<script setup>
import axios from 'axios'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { inventory } from '@/actions/App/Http/Controllers/Admin/OvhStorageTestController'

const props = defineProps({
    enabled: Boolean,
    active: { type: Object, default: null },
    measurements: { type: Object, default: () => ({}) },
})

const current = ref(null)
const request = new AbortController()
const numberFormatter = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeStyle: 'medium' })
let timer
let refreshing = false
let refreshQueued = false

const metrics = [
    { key: 'folders', label: 'Ordner' },
    { key: 'files', label: 'Dateien' },
    { key: 'bytes', label: 'Belegter Speicher' },
]
const measurementsRows = computed(() => [
    { label: 'Vor dem Standardtest', measurement: props.measurements.standard_before },
    { label: 'Standardtest · Vor Bereinigung', measurement: props.measurements.standard_before_cleanup },
    { label: 'Vor dem Großdateitest', measurement: props.measurements.large_before },
    { label: 'Großdateitest · Vor Bereinigung', measurement: props.measurements.large_before_cleanup },
])
const measurementTimes = computed(() => measurementsRows.value.map(row => row.measurement?.attempted_at ?? '').join(':'))
const phase = computed(() => {
    const active = props.active
    return active ? [active.mode, active.status, active.preflight?.message, ...Object.values(active.steps ?? {}).map(step => step.status)].join(':') : null
})
const multipart = computed(() => {
    const active = props.active
    const upload = active?.steps?.upload
    if (active?.mode !== 'large' || upload?.status !== 'running') return null
    return { bytes: upload.bytes ?? 0, parts: active.counts?.upload ?? 0, total: active.counts?.total }
})

function formatNumber(number) {
    return numberFormatter.format(number)
}

function formatBytes(bytes) {
    if (bytes < 1024) return formatNumber(bytes) + ' Byte'
    const units = ['KiB', 'MiB', 'GiB', 'TiB', 'PiB']
    const level = Math.min(units.length, Math.floor(Math.log(bytes) / Math.log(1024)))
    return formatNumber(bytes / 1024 ** level) + ' ' + units[level - 1]
}

function formatDate(timestamp) {
    return dateFormatter.format(timestamp * 1000)
}

function isoDate(timestamp) {
    return new Date(timestamp * 1000).toISOString()
}

function missingText(measurement, fallback) {
    if (measurement?.status === 'unavailable') return 'Bestand nicht verfügbar'
    if (measurement?.status === 'incomplete') return 'Testobjekte im OVH-Bestand noch nicht vollständig sichtbar'
    if (measurement?.status === 'aborted') return 'Phase vor der Messung abgebrochen'
    if (measurement?.status === 'skipped') return 'Phase übersprungen'
    if (measurement?.status === 'not_recorded') return 'Bei diesem früheren Lauf nicht erfasst'
    return fallback
}

async function refresh() {
    if (!props.enabled || request.signal.aborted) return
    if (refreshing) {
        refreshQueued = true
        return
    }
    window.clearTimeout(timer)
    refreshing = true
    let retry = true
    try {
        const { data } = await axios.get(inventory.url(), { signal: request.signal, timeout: 30000, headers: { Accept: 'application/json' } })
        if (props.enabled) current.value = data
    } catch (error) {
        if (request.signal.aborted) return
        retry = ![401, 403, 404, 419].includes(error.response?.status)
        const snapshot = current.value?.snapshot
        current.value = { snapshot, status: snapshot ? 'stale' : 'unavailable' }
    } finally {
        refreshing = false
        const delay = refreshQueued ? 0 : phase.value ? 8000 : 15000
        refreshQueued = false
        if (retry && props.enabled && !request.signal.aborted) {
            timer = window.setTimeout(refresh, delay)
        }
    }
}

watch(() => props.enabled, enabled => {
    if (enabled) {
        void refresh()
    } else {
        window.clearTimeout(timer)
        if (current.value?.snapshot) current.value = { ...current.value, status: 'stale' }
    }
}, { immediate: true })

watch([phase, measurementTimes], () => {
    void refresh()
})

onBeforeUnmount(() => {
    window.clearTimeout(timer)
    request.abort()
})
</script>

<style scoped>
.ovh-inventory__scroll {
    overflow-x: auto;
}

.ovh-inventory__table {
    width: 100%;
    border-collapse: collapse;
}

.ovh-inventory__table :is(th, td) {
    padding: 6px 12px 6px 0;
    text-align: start;
    border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.15);
}

.ovh-inventory__table td {
    font-variant-numeric: tabular-nums;
}

.ovh-inventory__totals {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr));
    gap: 8px;
}

.ovh-inventory__metric {
    padding: 8px 12px;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.18);
    border-radius: 6px;
}

.ovh-inventory__metric dt {
    font-weight: 500;
}

.ovh-inventory__metric dd {
    margin: 0;
    font-size: clamp(1.75rem, 3vw, 2.4rem);
    font-weight: 700;
    line-height: 1.15;
    font-variant-numeric: tabular-nums;
}
</style>

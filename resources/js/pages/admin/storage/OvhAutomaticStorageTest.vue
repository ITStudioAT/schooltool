<template>
    <section class="mt-4 pt-3 border-t" :aria-labelledby="'ovh-test-' + mode">
        <h3 :id="'ovh-test-' + mode" class="text-subtitle-1 font-weight-bold">{{ title }}</h3>
        <p>{{ description }}</p>
        <p v-if="mode === 'standard'" class="text-body-2 mb-2">
            Vier Hauptordner mit je drei Unterordnern. Die Dateien werden für jeden Lauf zufällig befüllt.
        </p>
        <p v-else class="text-body-2 mb-2">
            Schooltool erzeugt und überträgt die Datei im Hintergrund in 48 Teilen zu je 64 MiB.
        </p>
        <p v-if="statusText" role="status" class="font-weight-medium mt-3">{{ statusText }}</p>
        <p v-if="inProgress" class="text-body-2">
            {{ transferStatus }} · seit {{ duration(elapsed) }}
            <span v-if="idle > 180"> · seit {{ duration(idle) }} kein neuer Messwert</span>
        </p>
        <OvhTestSteps class="mt-3" :steps="visibleRun?.steps ?? {}" :total-bytes="visibleRun?.bytes ?? 0" />
        <p v-if="transferRates.length" class="mt-2 text-body-2">
            Gemessener Durchsatz zum OVH-Testbucket · {{ transferRates.join(' · ') }}
        </p>
        <p v-if="generated.count" class="mt-2 text-body-2">
            Erzeugt · {{ generated.count }} {{ generated.count === 1 ? 'Datei' : 'Dateien' }} ·
            {{ formatBytes(generated.bytes) }} gesamt · größte Datei {{ formatBytes(generated.largest) }}
        </p>
        <p v-if="myResult?.sha256" class="mt-2 result-hash" role="status">
            {{ myResult.bytes.toLocaleString('de-AT') }} Bytes bestätigt · SHA-256 <code>{{ myResult.sha256 }}</code>
        </p>
        <details v-if="myResult?.files?.length" class="mt-3">
            <summary>
                {{ myResult.files.length }} {{ myResult.files.length === 1 ? 'Datei' : 'Dateien' }} und gemessene Zeiten
            </summary>
            <v-table class="mt-2 file-results" density="comfortable">
                <thead>
                    <tr>
                        <th scope="col">Relativer Pfad</th>
                        <th scope="col">Größe</th>
                        <th v-for="label in fileSteps" :key="label" scope="col">{{ label }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="file in myResult.files" :key="file.path">
                        <th scope="row">{{ file.path }}</th>
                        <td>{{ formatBytes(file.bytes) }}</td>
                        <td v-for="(_, step) in fileSteps" :key="step">
                            <span v-if="file.steps[step]?.status === 'success'" class="d-inline-flex align-center ga-1">
                                <span class="text-success font-weight-bold" aria-hidden="true">✓</span>
                                <span v-if="file.steps[step]?.seconds !== undefined">
                                    <span class="sr-only">Bestätigt, </span>{{ formatTime(file.steps[step].seconds) }}
                                </span>
                                <span v-else>Bestätigt</span>
                            </span>
                            <span v-else-if="file.steps[step]?.status === 'running'" class="d-inline-flex align-center ga-1">
                                <v-progress-circular indeterminate color="primary" :size="12" :width="2" aria-hidden="true" />
                                Läuft …
                            </span>
                            <span v-else-if="file.steps[step]?.status === 'error'" class="text-error">
                                {{ file.steps[step].message ?? 'Fehlgeschlagen' }}
                            </span>
                            <span v-else>{{ myResult.done || myResult.status === 'interrupted' ? 'Nicht ausgeführt' : 'Ausstehend' }}</span>
                        </td>
                    </tr>
                </tbody>
            </v-table>
        </details>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import OvhTestSteps from './OvhTestSteps.vue'

const props = defineProps({
    mode: { type: String, required: true },
    run: { type: Object, default: null },
    otherRun: { type: Object, default: null },
})
const visibleRun = computed(() => props.otherRun ?? props.run)
const myResult = computed(() => props.otherRun ? null : props.run)
const inProgress = computed(() => ['queued', 'running'].includes(visibleRun.value?.status))
const now = ref(Math.floor(Date.now() / 1000))
const elapsed = computed(() => Math.max(0, now.value - (visibleRun.value?.started_at ?? now.value)))
const idle = computed(() => Math.max(0, now.value - (visibleRun.value?.updated_at ?? now.value)))
const stepLabels = {
    connection: 'Verbindung', upload: 'Upload', download: 'Download', compare: 'Integrität', cleanup: 'Bereinigung',
}
const phase = computed(() => Object.keys(stepLabels).find(step => visibleRun.value?.steps[step]?.status === 'running'))
const statusText = computed(() => {
    const state = visibleRun.value?.status
    if (state === 'queued') return 'In der Warteschlange. Der lokale Hintergrunddienst hat den Lauf noch nicht übernommen.'
    if (state === 'waiting') return 'Beginnt automatisch nach erfolgreichem Standardtest.'
    if (state === 'skipped') return 'Wegen eines Fehlers in der vorherigen Phase übersprungen.'
    if (state === 'running') return props.otherRun ? 'Ein anderer Lauf belegt diesen Testplatz.' : 'Der Test läuft.'
    if (state === 'finished') return props.otherRun
        ? 'Vorangegangener Hintergrundtest abgeschlossen. Das Testobjekt wurde geprüft und entfernt.'
        : 'Abgeschlossen. Alle Testdateien waren bytegleich und wurden entfernt.'
    if (state === 'failed') return 'Fehlgeschlagen. Details stehen beim jeweiligen Prüfschritt.'
    if (state === 'interrupted') return 'Der Lauf wurde unterbrochen. Der Hintergrunddienst meldet keinen aktiven Test mehr.'
    return ''
})
const transferStatus = computed(() => {
    const current = visibleRun.value
    if (!phase.value) return current.status === 'queued' ? 'Wartet auf den Hintergrunddienst' : 'Wechselt zum nächsten Schritt'
    const name = stepLabels[phase.value]
    if (phase.value === 'connection') return name
    const counts = current.counts
    if (props.mode === 'standard') return name + ' · ' + (counts?.[phase.value] ?? 0) + ' von 120 Dateien'
    if (phase.value === 'compare' || phase.value === 'cleanup') return name + ' · 1 Datei'
    const bytes = current.steps[phase.value]?.bytes ?? 0
    return name + ' · ' + (counts?.[phase.value] ?? 0) + ' von 48 Teilen · ' + formatBytes(bytes) + ' von 3 GiB'
})
const transferRates = computed(() => {
    const steps = visibleRun.value?.steps ?? {}
    const format = value => value.toLocaleString('de-AT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    return ['upload', 'download'].flatMap(direction => {
        const transfer = steps[direction]
        if (transfer?.status !== 'success' || !transfer.bytes || !transfer.seconds) return []
        const bytesPerSecond = transfer.bytes / transfer.seconds
        const megabits = format(bytesPerSecond * 8 / 1_000_000)
        const mebibytes = format(bytesPerSecond / 1024 ** 2)
        return [stepLabels[direction] + ' ' + megabits + ' Mbit/s (' + mebibytes + ' MiB/s)']
    })
})
const generated = computed(() => {
    const files = myResult.value?.files?.filter(file => file.steps.generate?.status === 'success') ?? []
    let bytes = 0
    let largest = 0
    for (const file of files) {
        bytes += file.bytes
        largest = Math.max(largest, file.bytes)
    }
    return { count: files.length, bytes, largest }
})
const title = props.mode === 'standard' ? 'Standardtest' : 'Großdateitest (3 GiB)'
const description = props.mode === 'standard'
    ? '120 Dateien in 16 Ordnern · insgesamt 96 MiB · größte Datei 8 MiB'
    : '1 Datei in einem Testordner · insgesamt 3 GiB · größte Datei 3 GiB'
const fileSteps = {
    generate: 'Erzeugen', upload: 'Upload', download: 'Download', compare: 'Integrität', cleanup: 'Bereinigung',
}
let timer

function formatBytes(bytes) {
    const units = [[1024 ** 3, 'GiB'], [1024 ** 2, 'MiB'], [1024, 'KiB']]
    const [unit, name] = units.find(([unit]) => bytes >= unit) ?? [1, 'B']
    return (bytes / unit).toLocaleString('de-AT', { maximumFractionDigits: 3 }) + ' ' + name
}

function formatTime(seconds) {
    if (seconds === 0) return '< 0,001 s'
    return seconds.toLocaleString('de-AT', { maximumFractionDigits: 3 }) + ' s'
}

function duration(seconds) {
    if (seconds < 60) return seconds + ' s'
    return Math.floor(seconds / 60) + ' min ' + (seconds % 60) + ' s'
}

onMounted(() => {
    timer = window.setInterval(() => { now.value = Math.floor(Date.now() / 1000) }, 1000)
})

onBeforeUnmount(() => window.clearInterval(timer))
</script>

<style scoped>
.result-hash {
    overflow-wrap: anywhere;
}

.file-results th[scope="row"] {
    font-weight: 400;
    min-width: 180px;
}

summary {
    cursor: pointer;
    padding-block: 4px;
}
</style>

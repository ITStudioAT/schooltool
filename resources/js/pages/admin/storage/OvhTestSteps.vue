<template>
    <ol class="ovh-steps" aria-label="Prüfschritte">
        <li v-for="(label, name) in labels" :key="name" class="ovh-steps__step">
            <div class="d-flex align-center ga-2 font-weight-medium">
                <span
                    v-if="steps[name]?.status === 'success'"
                    class="ovh-steps__symbol text-success"
                    aria-hidden="true">✓</span>
                <span
                    v-else-if="steps[name]?.status === 'error'"
                    class="ovh-steps__symbol text-error"
                    aria-hidden="true">!</span>
                <v-progress-circular
                    v-else-if="steps[name]?.status === 'running'"
                    indeterminate
                    :size="18"
                    :width="2"
                    color="primary"
                    aria-hidden="true" />
                <span v-else class="ovh-steps__symbol" aria-hidden="true">○</span>
                {{ label }}
            </div>
            <div class="text-body-2 mt-1" :class="{ 'text-error': steps[name]?.status === 'error' }">
                {{ steps[name]?.message ?? statusText[steps[name]?.status ?? 'pending'] }}
                <span v-if="steps[name]?.seconds !== undefined"> · {{ formatSeconds(steps[name].seconds) }} s</span>
            </div>
            <v-progress-linear
                v-if="steps[name]?.status === 'running' && totalBytes && steps[name]?.bytes !== undefined"
                :model-value="steps[name].bytes / totalBytes * 100"
                :aria-label="label"
                color="primary"
                class="mt-2" />
        </li>
    </ol>
</template>

<script setup>
defineProps({
    steps: { type: Object, required: true },
    totalBytes: { type: Number, default: 0 },
})

const labels = {
    connection: 'Verbindung',
    upload: 'Upload',
    download: 'Download',
    compare: 'Bytegenauer Vergleich',
    cleanup: 'Bereinigung',
}
const statusText = {
    pending: 'Ausstehend',
    running: 'Läuft …',
    success: 'Bestätigt',
    error: 'Fehlgeschlagen',
    skipped: 'Übersprungen',
}
const formatSeconds = seconds => seconds < 0.01
    ? '< 0,01'
    : seconds.toLocaleString('de-AT', { maximumFractionDigits: 2 })
</script>

<style scoped>
.ovh-steps {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(155px, 1fr));
    gap: 8px;
    padding: 0;
    list-style: none;
}

.ovh-steps__step {
    padding: 10px 12px;
    border: 1px solid rgba(var(--v-theme-on-surface), 0.16);
    border-radius: 6px;
}

.ovh-steps__symbol {
    display: inline-block;
    min-width: 20px;
    font-weight: 700;
    font-size: 19px;
    line-height: 1;
    text-align: center;
}
</style>

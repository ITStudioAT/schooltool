<template>
    <div class="d-flex flex-column align-end ga-1">
        <v-tooltip :text="label" location="bottom">
            <template #activator="{ props }">
                <v-btn v-bind="props" class="download-action text-none" min-height="44"
                    :variant="downloadAvailable ? 'flat' : 'tonal'"
                    :color="downloadAvailable ? 'primary' : undefined"
                    :href="downloadAvailable ? download.url : undefined"
                    :aria-label="label"
                    :aria-disabled="downloadAvailable !== true">
                    <span class="download-mark" aria-hidden="true">
                        <img src="/documentation/img/schooltool.ico" alt="" width="21" height="21">
                        <v-icon class="download-arrow" icon="mdi-arrow-down" size="13" />
                    </span>
                    <span>Client herunterladen</span>
                </v-btn>
            </template>
        </v-tooltip>
        <p v-if="downloadAvailable === false" class="download-status text-body-2 text-right" role="status">
            Der Download ist noch nicht verfügbar.
        </p>
    </div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { packageMethod } from '@/actions/App/Http/Controllers/WindowsExplorerController'

const label = 'Windows-Explorer-Client herunterladen'
const download = packageMethod.head()
const downloadAvailable = ref(null)

onMounted(async () => {
    try {
        const response = await fetch(download.url, { method: download.method, cache: 'no-store' })
        const type = response.headers.get('Content-Type')
        downloadAvailable.value = response.ok && (type === 'application/msix' || type === 'application/zip')
    } catch {
        downloadAvailable.value = false
    }
})
</script>

<style scoped>
.download-action {
    letter-spacing: normal;
    padding-inline: 0.65rem;
}

.download-mark {
    position: relative;
    display: inline-grid;
    place-items: center;
    width: 1.65rem;
    height: 1.65rem;
    margin-inline-end: 0.5rem;
    border-radius: 0.3rem;
    background: white;
}

.download-arrow {
    position: absolute;
    right: 0;
    bottom: 0;
    border-radius: 50%;
    background: white;
    color: rgb(var(--v-theme-primary));
}

.download-status {
    inline-size: 0;
    min-inline-size: 100%;
}

@media (max-width: 480px) {
    .download-action {
        padding-inline: 0.5rem;
        font-size: 0.8125rem;
    }
}
</style>

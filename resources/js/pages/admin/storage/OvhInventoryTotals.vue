<template>
    <dl class="ovh-inventory__totals" aria-label="Aktueller Bestand">
        <div v-for="{ key, label } in metrics" :key="key" class="ovh-inventory__metric">
            <dt>{{ label }}</dt>
            <dd :title="key === 'bytes' && totals ? formatNumber(totals.bytes) + ' Byte' : undefined">
                {{ totals ? (key === 'bytes' ? formatBytes(totals.bytes) : formatNumber(totals[key])) : '–' }}
            </dd>
        </div>
    </dl>
</template>

<script setup>
import { formatBytes, formatNumber } from './ovhInventoryFormat'

defineProps({ totals: { type: Object, default: null } })

const metrics = [
    { key: 'folders', label: 'Ordner' },
    { key: 'files', label: 'Dateien' },
    { key: 'bytes', label: 'Belegter Speicher' },
]
</script>

<style scoped>
.ovh-inventory__totals {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr));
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

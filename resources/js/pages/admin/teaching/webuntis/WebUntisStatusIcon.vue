<template>
    <span
        v-if="!cancelled"
        class="webuntis-status-icon"
        role="img"
        :aria-label="label"
        :title="label">
        <img :src="favicon" alt="" width="17" height="17" />
        <span class="webuntis-status-badge" :class="`webuntis-status-badge--${display.tone}`" aria-hidden="true">
            {{ display.mark }}
        </span>
    </span>
</template>

<script setup>
import { computed } from 'vue'
import favicon from '/resources/images/webuntis-favicon.svg'

const props = defineProps({
    status: String,
    checkedAt: String,
    kind: { type: String, required: true },
    cancelled: Boolean,
})

const states = {
    entered: { mark: '✓', tone: 'success', text: 'eingetragen' },
    missing: { mark: '!', tone: 'error', text: 'offen' },
    partial: { mark: '◐', tone: 'warning', text: 'teilweise eingetragen' },
    differs: { mark: '?', tone: 'warning', text: 'weicht vom Schooltool-Stoff ab' },
}
const unknown = { mark: '?', tone: 'neutral', text: 'noch nicht abgefragt' }
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Europe/Vienna' })
const display = computed(() => (
    states[props.status] || (props.checkedAt ? { ...unknown, text: 'nicht eindeutig feststellbar' } : unknown)
))
const label = computed(() => {
    const status = `WebUntis · ${props.kind}: ${display.value.text}`
    return props.checkedAt
        ? `${status} · Abgefragt am ${dateFormatter.format(new Date(props.checkedAt))}`
        : status
})
</script>

<style scoped>
.webuntis-status-icon {
    display: inline-flex;
    flex: none;
    position: relative;
    width: 21px;
    height: 19px;
    vertical-align: middle;
}

.webuntis-status-badge {
    position: absolute;
    display: grid;
    place-items: center;
    inset-inline-end: 0;
    inset-block-end: 0;
    box-sizing: border-box;
    width: 11px;
    height: 11px;
    border: 1px solid #fff;
    border-radius: 50%;
    color: #fff;
    font: 700 8px/1 system-ui, sans-serif;
}

.webuntis-status-badge--success { background: #167146; }
.webuntis-status-badge--error { background: #b82e40; }
.webuntis-status-badge--warning { background: #975000; }
.webuntis-status-badge--neutral { background: #626b79; }
</style>

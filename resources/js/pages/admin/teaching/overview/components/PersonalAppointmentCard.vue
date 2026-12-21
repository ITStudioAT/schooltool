<template>
    <component :is="readOnly ? 'article' : 'button'" :type="readOnly ? undefined : 'button'" class="personal-appointment-card"
        :class="{ 'personal-appointment-card--break': compactBreak, 'personal-appointment-card--read-only': readOnly, 'timetable-item--free': appointment.cancelled }"
        :title="`${personalAppointmentLabel(appointment)}, ${personalAppointmentKinds.find((kind) => kind.value === appointment.kind)?.title}, ${personalAppointmentTimeLabel(appointment)}`"
        :aria-label="readOnly ? undefined : editLabel"
        @click="!readOnly && $emit('edit', appointment)">
        <div v-if="school && appointment.cancelled" class="timetable-card-labels">
            <span class="timetable-school-label">{{ school }}</span>
            <span class="timetable-cancelled-label">Entfallen</span>
        </div>
        <span v-else-if="school" class="timetable-school-label">{{ school }}</span>
        <span v-else-if="appointment.cancelled" class="timetable-cancelled-label">Entfallen</span>
        <template v-if="compactBreak">
            <strong class="personal-appointment-break-title">{{ personalAppointmentLabel(appointment) }}</strong>
            <span class="personal-appointment-break-time">{{ personalAppointmentSegments(appointment).map((segment) => `${segment.starts_at}–${segment.ends_at}`).join(' · ') }}</span>
        </template>
        <template v-else>
        <span v-if="showDate" class="personal-appointment-date">{{ appointment.occurrenceDate.split('-').reverse().join('.') }}</span>
        <strong>{{ personalAppointmentLabel(appointment) }}</strong>
        <span v-for="(segment, index) in personalAppointmentSegments(appointment)" :key="index">{{ segment.hour ? `${segment.hour}. Std · ` : '' }}{{ segment.starts_at }}–{{ segment.ends_at }}</span>
        <span v-if="appointment.title" class="personal-appointment-kind">{{ personalAppointmentKinds.find((kind) => kind.value === appointment.kind)?.title }}</span>
        </template>
    </component>
</template>

<script setup>
import { computed } from 'vue'
import { personalAppointmentKinds, personalAppointmentLabel, personalAppointmentSegments, personalAppointmentTimeLabel } from '@/helpers/teachingPersonalAppointments'

const props = defineProps({ appointment: { type: Object, required: true }, showDate: Boolean, readOnly: Boolean, school: String })
defineEmits(['edit'])

const compactBreak = computed(() => props.appointment.kind === 'break_supervision' && !props.appointment.cancelled)
const editLabel = computed(() => [
    props.school, props.appointment.cancelled ? 'Entfallen' : '', personalAppointmentLabel(props.appointment),
    personalAppointmentTimeLabel(props.appointment), 'bearbeiten',
].filter(Boolean).join(', '))
</script>

<style scoped>
.personal-appointment-card {
    display: flex;
    flex-direction: column;
    gap: 2px;
    width: 100%;
    padding: 8px;
    color: var(--teaching-timetable-special-text);
    background: var(--teaching-timetable-special);
    border-radius: 6px;
    text-align: left;
    font-size: 0.75rem;
    overflow-wrap: anywhere;
    cursor: pointer;
}
.personal-appointment-card:not(.personal-appointment-card--read-only, .timetable-item--free):hover { background: #e5d7f5; }
.personal-appointment-card--read-only { cursor: default; }
.personal-appointment-card:focus-visible { outline: 2px solid #76549e; outline-offset: 2px; }
.personal-appointment-kind, .personal-appointment-date { font-size: 0.65rem; }
.personal-appointment-card--break { flex-flow: row wrap; align-items: center; justify-content: space-between; padding: 4px 5px; gap: 6px; }
.personal-appointment-break-title { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.personal-appointment-break-time { margin-left: auto; flex-shrink: 0; max-width: calc(100% - 12px); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 0.65rem; }
</style>

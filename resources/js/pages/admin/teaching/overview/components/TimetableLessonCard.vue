<template>
    <div class="timetable-grid-item" @click="$emit('open', item)">
        <div v-if="school" class="timetable-card-labels">
            <span class="timetable-school-label">{{ school }}</span>
            <span v-if="cancelled" class="timetable-cancelled-label">Entfallen</span>
        </div>
        <div class="timetable-card-header">
            <div class="timetable-card-heading">
                <div v-if="cancelled && !school" class="timetable-cancelled-label">Entfallen</div>
                <div class="timetable-grid-course">{{ item.courseTitle }}</div>
            </div>
            <div v-if="!cancelled" class="timetable-status-icons">
                <VIcon class="timetable-attendance-status" size="16"
                    :icon="item.attendanceChecked ? 'mdi-check' : 'mdi-alert-circle-outline'"
                    :color="item.attendanceChecked ? 'success' : 'warning'" role="img" :aria-hidden="false"
                    :aria-label="item.attendanceChecked ? 'Anwesenheit geprüft' : 'Anwesenheit noch nicht geprüft'"
                    :title="item.attendanceChecked ? 'Anwesenheit geprüft' : 'Anwesenheit noch nicht geprüft'" />
                <VIcon class="timetable-content-status" size="16" icon="mdi-text-box-outline"
                    :color="item.contentEntered ? 'success' : 'warning'" role="img" :aria-hidden="false"
                    :aria-label="item.contentEntered ? 'Unterrichtsstoff eingetragen' : 'Unterrichtsstoff noch nicht eingetragen'"
                    :title="item.contentEntered ? 'Unterrichtsstoff eingetragen' : 'Unterrichtsstoff noch nicht eingetragen'" />
                <VIcon v-if="curriculumEnabled && item.curriculumAssigned" class="timetable-curriculum-status" size="16"
                    icon="mdi-book-education-outline" color="deep-purple" role="img" :aria-hidden="false"
                    aria-label="Curriculum-Eintrag zugeordnet" title="Curriculum-Eintrag zugeordnet" />
                <VIcon v-if="item.workScheduled" class="timetable-work-status" size="16"
                    icon="mdi-brain" :color="workIconColor" role="img" :aria-hidden="false"
                    aria-label="Arbeit vorgesehen" title="Arbeit vorgesehen" />
            </div>
        </div>
        <div class="timetable-grid-class">{{ item.classLabel }}</div>
        <div v-if="timeLabel" class="timetable-grid-class">{{ timeLabel }}</div>
        <div v-if="lessonContent" class="timetable-grid-content" v-html="lessonContent"></div>
        <div v-if="!cancelled && item.attendanceCounts" class="timetable-attendance-counts"
            :aria-label="`${item.attendanceCounts.present} anwesend / ${item.attendanceCounts.absent} abwesend`">
            <span class="text-success">{{ item.attendanceCounts.present }}</span>
            <span>/</span>
            <span class="text-error">{{ item.attendanceCounts.absent }}</span>
        </div>
    </div>
</template>

<script setup>
import { VIcon } from 'vuetify/components/VIcon'

defineProps({
    item: { type: Object, required: true },
    cancelled: Boolean,
    curriculumEnabled: Boolean,
    lessonContent: String,
    timeLabel: String,
    school: String,
    workIconColor: String,
})

defineEmits(['open'])
</script>

<template>
    <v-btn v-if="pdfUrl" size="small" :icon="iconOnly" :width="iconOnly ? 44 : undefined"
        :min-height="iconOnly ? 44 : undefined" :variant="iconOnly ? 'text' : 'tonal'"
        :prepend-icon="iconOnly ? undefined : 'mdi-file-pdf-box'" :aria-label="iconOnly ? label : undefined"
        :href="pdfUrl" :title="iconOnly ? undefined : pdf.name" target="_blank" rel="noopener" @click.stop>
        <template v-if="iconOnly">
            <v-icon icon="mdi-file-pdf-box" size="20" aria-hidden="true" />
            <v-tooltip activator="parent" location="top" open-on-focus :text="label" />
        </template>
        <template v-else>{{ label }}</template>
    </v-btn>
</template>

<script setup>
import { computed } from 'vue'
import { downloadEvaluation } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'

const props = defineProps({
    work: { type: Object, default: null },
    studentId: { type: [Number, String], default: null },
    iconOnly: Boolean,
})

const label = computed(() => props.studentId === null ? 'Gesamtauswertung (PDF)' : 'Auswertung (PDF)')
const pdf = computed(() => (props.work?.status?.evaluation_pdfs || []).filter((attachment) => {
    if (attachment.origin !== 'evaluation_import') return false
    if (props.studentId === null) return attachment.student_id === null

    return attachment.student_id !== null && String(attachment.student_id) === String(props.studentId)
}).at(-1))

const pdfUrl = computed(() => {
    if (!props.work?.id || !pdf.value?.sha256) return null

    return downloadEvaluation.url({ course_work: props.work.id, sha256: pdf.value.sha256 }, { query: { inline: 1 } })
})
</script>

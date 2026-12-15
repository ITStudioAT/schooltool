<template>
    <div class="d-flex flex-column ga-2 mb-3">
        <p v-if="loadingRecipients" role="status" class="text-body-2">Empfänger werden geladen …</p>
        <EduflowWarningRecipients v-else :recipients="recipients" />
        <KiAuftragCopyButton chat="Sokrates Bund" :prompt="prompt" :disabled="disabled || loadingRecipients"
            empty-message="Für den KI-Auftrag müssen Person, Kurs, Art und Datum eindeutig feststehen." />
    </div>
</template>

<script setup>
import axios from 'axios'
import { computed, ref, watch } from 'vue'
import { preview } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseStudentEntryNotificationController'
import KiAuftragCopyButton from './KiAuftragCopyButton.vue'
import EduflowWarningRecipients from './EduflowWarningRecipients.vue'
import { sokratesWarningPrompt } from './sokratesWarningPrompt'

const props = defineProps({
    warning: { type: String, required: true },
    entryType: { type: String, default: '' },
    student: { type: Object, required: true },
    studentAccountId: { type: [Number, String], required: true },
    studentClass: { type: String, required: true },
    course: { type: Object, required: true },
    date: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
})

const recipients = ref([])
const loadingRecipients = ref(false)

watch([() => props.course.id, () => props.studentAccountId, () => props.entryType], async (
    [courseId, studentId, entryType], previous, onCleanup,
) => {
    recipients.value = []
    loadingRecipients.value = Boolean(courseId && studentId && entryType)
    if (!loadingRecipients.value) return

    const controller = new AbortController()
    onCleanup(() => controller.abort())
    try {
        const { data } = await axios.get(preview.url({
            query: { course_id: courseId, user_id: studentId, type: entryType, channel: 'eduflow' },
        }), { signal: controller.signal })
        if (!controller.signal.aborted && Array.isArray(data?.data)) recipients.value = data.data
    } catch {
        // The recipient list shows which contacts still need to be identified.
    } finally {
        if (!controller.signal.aborted) loadingRecipients.value = false
    }
}, { immediate: true })

const prompt = computed(() => sokratesWarningPrompt(props, recipients.value))
</script>

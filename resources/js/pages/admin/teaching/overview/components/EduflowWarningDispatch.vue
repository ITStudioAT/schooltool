<template>
    <div class="d-flex flex-column ga-3">
        <EduflowWarningRecipients :recipients="recipients" />
        <KiAuftragCopyButton chat="edu.FLOW" label="edu.FLOW-Auftrag kopieren"
            :prompt="prompt" :disabled="disabled"
            empty-message="Für den Auftrag fehlen Angaben zur Frühwarnung." />
    </div>
</template>

<script setup>
import { computed } from 'vue'
import KiAuftragCopyButton from './KiAuftragCopyButton.vue'
import EduflowWarningRecipients from './EduflowWarningRecipients.vue'
import { earlyWarningFolder, eduFlowWarningReceipt } from './earlyWarningStorage'
import { eduFlowWarningAudience } from './eduFlowWarningAudience'

const props = defineProps({
    recipients: { type: Array, required: true },
    warning: { type: String, required: true },
    student: { type: String, required: true },
    studentAccountId: { type: [Number, String], default: null },
    studentClass: { type: String, default: '' },
    course: { type: Object, required: true },
    date: { type: String, required: true },
    pdfUrl: { type: String, required: true },
    disabled: { type: Boolean, default: false },
})

const prompt = computed(() => {
    const course = props.course.title?.trim()
    if (!props.student || !course || !props.warning || !/^\d{4}-\d{2}-\d{2}$/.test(props.date) || !props.pdfUrl) return ''

    const courseGroup = /^(.+?)\s+-\s+(.+?)\s+-\s+[1-9]\d*$/.exec(course)
    const schoolClass = props.studentClass || courseGroup?.[2] || ''
    const subject = courseGroup && schoolClass === courseGroup[2] ? courseGroup[1] : course
    const details = {
        'Schüler:in': props.student,
        Klasse: schoolClass,
        Fach: subject,
        'Schooltool-Kurs': course,
        Art: props.warning.replace(/^Frühwarnung:\s*/, ''),
        Stichtag: props.date.split('-').reverse().join('.'),
        'Original-PDF': new URL(props.pdfUrl, window.location.origin).href,
    }

    return [
        'Verwende den Chat „edu.FLOW“. Lege ihn nur an, wenn er noch fehlt.',
        'Nutze den edu.FLOW-Skill „Mitteilungen erstellen“ in AI 2027 und die gespeicherte private Vorlage „Frühwarnung“ dieser Schule.',
        'Bereite für genau diese Person einen Vorgang vor. Verwende Fach, Stichtag und Art aus den folgenden Angaben und hänge die unveränderte Original-PDF an.',
        ...eduFlowWarningAudience(props.recipients),
        '',
        JSON.stringify(details, null, 2),
        '',
        'Zeige die tatsächliche Vorschau des gespeicherten Entwurfs mit vollständigem Text, Empfängern, Kopien oder Benachrichtigungen, Original-PDF und Kenntnisnahme.',
        'Halte bei der Vorschau an und warte auf meine ausdrückliche Versandfreigabe. Dieser Auftrag gibt keinen Versand frei.',
        ...eduFlowWarningReceipt(earlyWarningFolder(props.course, props.studentAccountId, props.warning), props.date),
    ].join('\n')
})
</script>

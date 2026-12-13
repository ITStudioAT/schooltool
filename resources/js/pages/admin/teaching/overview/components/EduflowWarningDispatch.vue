<template>
    <div class="d-flex flex-column ga-3">
        <dl class="d-flex flex-column ga-2 text-body-2">
            <div v-for="group in groups" :key="group.type">
                <dt class="font-weight-medium">{{ group.label }}</dt>
                <dd v-for="recipient in group.recipients" :key="recipient.key" class="text-break">
                    {{ recipient.recipient_label }}<span v-if="recipient.email" class="text-medium-emphasis"> · {{ recipient.email }}</span>
                </dd>
            </div>
        </dl>
        <KiAuftragCopyButton chat="edu.FLOW" label="edu.FLOW-Auftrag kopieren"
            :prompt="prompt" :disabled="disabled"
            empty-message="Für den Auftrag fehlen Angaben zur Frühwarnung." />
    </div>
</template>

<script setup>
import { computed } from 'vue'
import KiAuftragCopyButton from './KiAuftragCopyButton.vue'
import { earlyWarningFolder, eduFlowWarningReceipt } from './earlyWarningStorage'
import { eduFlowWarningAudience } from './eduFlowWarningAudience'

const props = defineProps({
    recipients: { type: Array, required: true },
    warning: { type: String, required: true },
    student: { type: String, required: true },
    studentAccountId: { type: [Number, String], default: null },
    studentClass: { type: String, default: '' },
    course: { type: Object, required: true },
    school: { type: Object, default: null },
    date: { type: String, required: true },
    pdfUrl: { type: String, required: true },
    disabled: { type: Boolean, default: false },
})

const groups = computed(() => [
    { type: 'parents', label: 'Erziehungsberechtigte · Kenntnisnahme' },
    { type: 'class_teacher', label: 'Klassenvorstände · Information' },
    { type: 'student', label: 'Schüler:in · Information' },
].map(group => ({
    ...group,
    recipients: props.recipients.filter(recipient => recipient.recipient_type === group.type),
})))

const prompt = computed(() => {
    const course = props.course.title?.trim()
    if (!props.student || !course || !props.warning || !/^\d{4}-\d{2}-\d{2}$/.test(props.date) || !props.pdfUrl) return ''

    const courseGroup = /^(.+?)\s+-\s+(.+?)\s+-\s+[1-9]\d*$/.exec(course)
    const schoolClass = props.studentClass || courseGroup?.[2] || ''
    const subject = courseGroup && schoolClass === courseGroup[2] ? courseGroup[1] : course
    const recipients = groups.value.map(group => ({
        Rolle: group.label,
        Kontakte: group.recipients.map(recipient => ({
            Name: recipient.recipient_label,
            'E-Mail': recipient.email,
        })),
    }))
    const details = {
        'Schüler:in': props.student,
        Klasse: schoolClass,
        Fach: subject,
        'Schooltool-Kurs': course,
        Art: props.warning.replace(/^Frühwarnung:\s*/, ''),
        Stichtag: props.date.split('-').reverse().join('.'),
        'Original-PDF': new URL(props.pdfUrl, window.location.origin).href,
        Empfänger: recipients,
    }

    return [
        'Verwende den Chat „edu.FLOW“. Lege ihn nur an, wenn er noch fehlt.',
        'Nutze den edu.FLOW-Skill „Mitteilungen erstellen“ in AI 2027 und die gespeicherte private Vorlage „Frühwarnung“ dieser Schule.',
        'Bereite für genau diese Person einen Vorgang vor. Verwende Fach, Stichtag und Art aus den folgenden Angaben und hänge die unveränderte Original-PDF an.',
        ...eduFlowWarningAudience(props.school, props.course),
        '',
        JSON.stringify(details, null, 2),
        '',
        'Zeige die tatsächliche Vorschau des gespeicherten Entwurfs mit vollständigem Text, Empfängern, Kopien oder Benachrichtigungen, Original-PDF und Kenntnisnahme.',
        'Halte bei der Vorschau an und warte auf meine ausdrückliche Versandfreigabe. Dieser Auftrag gibt keinen Versand frei.',
        ...eduFlowWarningReceipt(earlyWarningFolder(props.course, props.studentAccountId, props.warning), props.date),
    ].join('\n')
})
</script>

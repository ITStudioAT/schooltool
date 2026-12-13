<template>
    <KiAuftragCopyButton class="mb-3" chat="Sokrates Bund" :prompt="prompt" :disabled="disabled"
        empty-message="Für den KI-Auftrag müssen Person, Kurs, Art und Datum eindeutig feststehen." />
</template>

<script setup>
import { computed } from 'vue'
import KiAuftragCopyButton from './KiAuftragCopyButton.vue'
import { earlyWarningFolder, eduFlowWarningReceipt } from './earlyWarningStorage'
import { eduFlowWarningAudience } from './eduFlowWarningAudience'

const props = defineProps({
    warning: { type: String, required: true },
    student: { type: Object, required: true },
    studentAccountId: { type: [Number, String], required: true },
    studentClass: { type: String, required: true },
    course: { type: Object, required: true },
    school: { type: Object, default: null },
    date: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
})

function singleLine(value) {
    return String(value ?? '').replace(/\s+/g, ' ').trim()
}

const prompt = computed(() => {
    const firstName = singleLine(props.student.first_name)
    const lastName = singleLine(props.student.last_name)
    const studentClass = singleLine(props.studentClass)
    const title = singleLine(props.course.title)
    const classes = Array.isArray(props.course.classes) ? props.course.classes : []
    const courseGroupTitle = /^(.+?)\s+-\s+(.+?)\s+-\s+[1-9]\d*$/.exec(title)
    const subject = courseGroupTitle && classes.map(singleLine).includes(courseGroupTitle[2])
        ? courseGroupTitle[1]
        : title
    const folder = earlyWarningFolder(props.course, props.studentAccountId, props.warning)
    if (!firstName || !lastName || !studentClass || !subject || !folder || !/^\d{4}-\d{2}-\d{2}$/.test(props.date)) return ''

    return [
        'Verwende für diesen Auftrag den Chat „Sokrates Bund“. Falls er schon existiert, führe den Auftrag in diesem Chat aus. Lege ihn nur an, wenn er noch fehlt.',
        'Nutze den Skill sokrates-fruehwarnung unter /AI 2027/10_Arbeitsbereiche/Schule/Skills/Sokrates/Frühwarnung/SKILL.md in Dropbox.',
        'Nutze für die direkte Ablage den Skill ovh-object-storage unter /AI 2027/.agents/skills/ovh-object-storage/SKILL.md in Dropbox.',
        'Prüfe in Sokrates Bund den passenden Eintrag. Lege ihn gemäß Skill an, falls er noch fehlt. Bearbeite ausschließlich die folgende Person.',
        '',
        `Name: ${firstName} ${lastName}`,
        `Klasse: ${studentClass}`,
        `Fach: ${subject}`,
        `Schooltool-Kurs: ${title}`,
        `Art: ${props.warning}`,
        `Datum: ${props.date.split('-').reverse().join('.')}`,
        '',
        'Exportiere und prüfe die unveränderte Original-PDF gemäß Skill.',
        'Speichere die unveränderte Original-PDF direkt über den separaten OVH-S3-Zugang.',
        'OVH-Bucket: schooltool-prod-eu-par',
        `OVH-Zielordner: ${folder}`,
        `Ablagedatum für put-pdf: ${props.date}`,
        'Verwende put-pdf aus dem OVH-Skill. Der Helfer prüft die gespeicherten Bytes und erkennt identische Originale.',
        'Falls die Zuordnung nicht eindeutig ist oder die Ablage fehlschlägt, melde den konkreten Grund. Verwende keinen anderen Ablageort.',
        '',
        'Sobald der Sokrates-Eintrag bestätigt und die Ablage in OVH verifiziert ist, bereite die passende edu.FLOW-Mitteilung für dieselbe Person vor.',
        'Lies dafür /AI 2027/10_Arbeitsbereiche/Schule/Skills/edu.FLOW/Mitteilungen erstellen/SKILL.md frisch über die authentifizierte Dropbox-API und verwende die private Vorlage „Frühwarnung“ derselben Schule.',
        'Nutze Fach, Art und Stichtag aus diesem Auftrag und hänge die unveränderte Original-PDF an.',
        ...eduFlowWarningAudience(props.school, props.course),
        'Speichere den Vorgang als Entwurf. Zeige vor dem Versand die tatsächliche Vorschau mit vollständigem Text, Empfängern, Kopien oder Benachrichtigungen, Original-PDF und Kenntnisnahme.',
        'Halte bei der Vorschau an und warte auf meine ausdrückliche Versandfreigabe. Dieser Auftrag gibt keinen Versand frei.',
        ...eduFlowWarningReceipt(folder, props.date),
    ].join('\n')
})

</script>

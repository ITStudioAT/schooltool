<template>
    <div class="d-flex flex-column align-start ga-1 mb-3">
        <v-btn
            type="button"
            size="small"
            height="44"
            variant="tonal"
            prepend-icon="mdi-content-copy"
            :disabled="!prompt || disabled"
            :loading="copying"
            @click="copyPrompt">
            KI-Auftrag kopieren
        </v-btn>
        <span v-if="!prompt" class="text-caption">Für den KI-Auftrag müssen Person, Kurs, Art und Datum eindeutig feststehen.</span>
        <span v-else-if="message" role="status" class="text-caption">{{ message }}</span>
        <textarea
            v-if="manualCopy"
            ref="copyText"
            :value="prompt"
            aria-label="KI-Auftrag zum Kopieren"
            class="w-100 pa-2"
            rows="5"
            readonly />
    </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'

const props = defineProps({
    warning: { type: String, required: true },
    student: { type: Object, required: true },
    studentAccountId: { type: [Number, String], required: true },
    studentClass: { type: String, required: true },
    course: { type: Object, required: true },
    date: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
})

const copying = ref(false)
const message = ref('')
const manualCopy = ref(false)
const copyText = ref(null)
const warningFolders = {
    'Frühwarnung: Mahnung': 'mahnungen',
    'Frühwarnung: Leistungsabfall': 'leistungsabfall',
    'Frühwarnung: Nicht beurteilt': 'nichtbeurteilung',
}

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
    const schoolId = singleLine(props.course.school_id)
    const studentId = singleLine(props.studentAccountId)
    const courseId = singleLine(props.course.id)
    const warningFolder = Object.hasOwn(warningFolders, props.warning) ? warningFolders[props.warning] : null
    if (!firstName || !lastName || !studentClass || !subject || !warningFolder || !/^\d{4}-\d{2}-\d{2}$/.test(props.date)
        || ![schoolId, studentId, courseId].every((id) => /^[1-9]\d*$/.test(id))) return ''

    const folder = `teaching/students/${schoolId}/user-${studentId}/documents/${warningFolder}/kurs-${courseId}/`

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
    ].join('\n')
})

watch(prompt, () => {
    message.value = ''
    manualCopy.value = false
})

async function copyPrompt() {
    const text = prompt.value
    if (!text || copying.value || props.disabled) return

    copying.value = true
    message.value = ''
    manualCopy.value = false
    try {
        await navigator.clipboard.writeText(text)
        if (prompt.value === text) message.value = 'Kopiert. Füge den KI-Auftrag im Chat „Sokrates Bund“ ein.'
    } catch {
        if (prompt.value !== text) return
        manualCopy.value = true
        message.value = 'Automatisches Kopieren ist nicht verfügbar. Den markierten Text mit Strg+C kopieren.'
        await nextTick()
        copyText.value?.focus()
        copyText.value?.select()
    } finally {
        copying.value = false
    }
}
</script>

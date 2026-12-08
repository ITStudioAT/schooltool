<template>
    <div class="d-flex flex-column align-start ga-1 mb-3">
        <div class="text-subtitle-2 font-weight-bold">Erstellen</div>
        <v-btn
            type="button"
            size="small"
            variant="tonal"
            prepend-icon="mdi-content-copy"
            aria-label="KI-Auftrag kopieren"
            :disabled="!prompt || disabled"
            :loading="copying"
            @click="copyPrompt">
            KI
        </v-btn>
        <span v-if="!prompt" class="text-caption">Für den KI-Auftrag werden Name, Klasse, Fach und Datum benötigt.</span>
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
    studentClass: { type: String, required: true },
    course: { type: Object, required: true },
    date: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
})

const copying = ref(false)
const message = ref('')
const manualCopy = ref(false)
const copyText = ref(null)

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
    if (!firstName || !lastName || !studentClass || !subject || !/^\d{4}-\d{2}-\d{2}$/.test(props.date)) return ''

    return [
        'Nutze den Skill sokrates-fruehwarnung unter /AI 2027/10_Arbeitsbereiche/Schule/Skills/Sokrates/Frühwarnung/SKILL.md in Dropbox.',
        'Prüfe in Sokrates Bund den passenden Eintrag. Lege ihn gemäß Skill an, falls er noch fehlt. Bearbeite ausschließlich die folgende Person.',
        '',
        `Name: ${firstName} ${lastName}`,
        `Klasse: ${studentClass}`,
        `Fach: ${subject}`,
        `Art: ${props.warning}`,
        `Datum: ${props.date.split('-').reverse().join('.')}`,
        '',
        'Exportiere die unveränderte Original-PDF. Verwende den ausdrücklich benannten Ablageordner. Falls er fehlt, frage einmal gezielt danach.',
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
        if (prompt.value === text) message.value = 'KI-Auftrag kopiert.'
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

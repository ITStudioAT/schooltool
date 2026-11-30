<template>
    <div class="d-flex flex-column align-start">
        <v-btn type="button" variant="tonal" size="small" :min-height="recommended ? 48 : 44"
            prepend-icon="mdi-content-copy" :loading="copying" :disabled="copying || disabled"
            @click="copyPrompt">Bewertungskontext kopieren</v-btn>
        <span class="text-body-2" role="status">{{ message }}</span>
        <NetworkTestPracticalAssessment v-if="practical" :key="practical.id" :result="practical.data"
            :maximum-points="practical.maximum" score-only @score-ready="finishPractical" />
    </div>
</template>

<script setup>
import { onBeforeUnmount, ref, shallowRef } from 'vue'
import { courseTextPrompt } from '@/routes/admin/teaching-tools/network-tests'
import { formatNetworkAssessmentPrompt, networkAssessmentFingerprint, networkPracticeMinor } from './networkAssessmentPrompt'
import NetworkTestPracticalAssessment from './NetworkTestPracticalAssessment.vue'

const props = defineProps({ testId: { type: [Number, String], required: true }, recommended: Boolean, disabled: Boolean })
const copying = ref(false)
const message = ref('')
const practical = shallowRef(null)
let controller
let finishPractical

onBeforeUnmount(() => {
    controller?.abort()
    finishPractical?.()
})

function writeFromClick(request, signal) {
    if (typeof ClipboardItem !== 'function' || !navigator.clipboard?.write) return null

    const content = request.then(({ text }) => {
        if (!text || signal.aborted) throw new Error('No prompt to copy.')
        return new Blob([text], { type: 'text/plain' })
    })
    // Reserve the clipboard write while the click is still active, even if the server takes longer.
    content.catch(() => {})
    try {
        return navigator.clipboard.write([new ClipboardItem({ 'text/plain': content })]).then(() => true, () => false)
    } catch {
        return null
    }
}

async function copyPrompt() {
    if (copying.value || props.disabled) return
    controller = new AbortController()
    const { signal } = controller
    copying.value = true
    message.value = ''
    let result
    try {
        const request = window.axios.get(courseTextPrompt.url(props.testId), { params: { assessment: 1 }, signal, timeout: 15000 })
            .then(({ data }) => preparePrompt(data, signal))
        const write = writeFromClick(request, signal)
        result = await request
        if (signal.aborted) return
        if (!result.text) {
            message.value = result.reason === 'no_text_tasks'
                ? 'Unter den abgeschlossenen Abgaben gibt es keine zugewiesenen Freitextaufgaben.'
                : 'Die abgeschlossenen Abgaben enthalten keine auswertbaren Textantworten.'
            return
        }
        if (!await write) {
            if (signal.aborted) return
            await navigator.clipboard.writeText(result.text)
        }
        if (signal.aborted) return
        message.value = 'Bewertungskontext kopiert.'
    } catch (error) {
        if (!signal.aborted) message.value = result ? 'Der KI-Prompt konnte nicht kopiert werden.'
            : (error.response?.data?.message || error.message || 'Der KI-Prompt konnte nicht geladen werden.')
    } finally {
        if (!signal.aborted) copying.value = false
    }
}

async function preparePrompt(context, signal) {
    const people = []
    for (const { source_key, practical: plan, ...person } of context.people) {
        if (signal.aborted) return { text: null }
        const score = plan ? await assessPlan(person.participant_id, plan, context.practical_maximum) : null
        const practiceMinor = networkPracticeMinor(score?.points)
        people.push({
            ...person,
            source_fingerprint: await networkAssessmentFingerprint(source_key, practiceMinor),
            practice_minor: practiceMinor,
            practice_criteria: score?.criteria ?? [],
        })
    }
    return { text: formatNetworkAssessmentPrompt(context, people) }
}

function assessPlan(id, data, maximum) {
    return new Promise((resolve, reject) => {
        const timeout = window.setTimeout(() => {
            finishPractical = null
            practical.value = null
            reject(new Error('Die Praxiswertung konnte nicht rechtzeitig berechnet werden. Bitte erneut kopieren.'))
        }, 8000)
        finishPractical = (points, criteria) => {
            window.clearTimeout(timeout)
            finishPractical = null
            practical.value = null
            resolve({ points, criteria })
        }
        practical.value = { id, data, maximum }
    })
}
</script>

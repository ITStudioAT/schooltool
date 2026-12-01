<template>
    <div class="d-flex flex-column align-start">
        <v-btn type="button" variant="tonal" size="small" :min-height="recommended ? 48 : 44"
            prepend-icon="mdi-content-copy" :loading="copying" :disabled="copying || disabled"
            @click="copyPrompt()">Bewertungskontext kopieren</v-btn>
        <span class="text-body-2" role="status">{{ message }}</span>
        <v-dialog :model-value="Boolean(confirmation)" :persistent="copying" max-width="560"
            aria-label="Fragen-Punkteschlüssel bestätigen" @update:model-value="closeConfirmation">
            <v-card v-if="confirmation">
                <v-card-title class="text-wrap">Fragen-Punkteschlüssel bestätigen</v-card-title>
                <v-card-text>
                    <p class="mb-3">Für „{{ confirmation.title }}“ werden die Bereichspunkte gleichmäßig auf die zugewiesenen Fragen verteilt.</p>
                    <ul class="pl-5 mb-3">
                        <li v-for="area in confirmation.areas" :key="area.section" class="mb-2">
                            <strong>{{ area.criterion }}</strong>
                            <div v-if="area.full_minor !== null">
                                {{ area.question_count }} {{ area.question_count === 1 ? 'Frage' : 'Fragen' }}, je {{ formatPoints(area.full_minor) }},
                                {{ formatPoints(area.partial_minor) }} bei teilweise richtiger Antwort
                            </div>
                            <div v-else>{{ area.reason || 'Für diesen Bereich bleiben die Punkte offen.' }}</div>
                        </li>
                    </ul>
                    <p>Falsche oder fehlende Einzelantworten erhalten in auswertbaren Bereichen 0 Punkte. Die Regel wird für diesen Test gespeichert.</p>
                    <v-alert v-if="confirmationError" class="mt-3" type="error" variant="tonal" role="alert">{{ confirmationError }}</v-alert>
                </v-card-text>
                <v-card-actions class="flex-wrap justify-end">
                    <v-btn variant="text" min-height="44" :disabled="copying" @click="closeConfirmation(false)">Abbrechen</v-btn>
                    <v-btn color="primary" variant="flat" min-height="44" :loading="copying" :disabled="copying || disabled"
                        @click="copyPrompt(confirmation)">Bestätigen und kopieren</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <NetworkTestPracticalAssessment v-if="practical" :key="practical.id" :result="practical.data"
            :maximum-points="practical.maximum" score-only @score-ready="finishPractical" />
    </div>
</template>

<script setup>
import { onBeforeUnmount, ref, shallowRef } from 'vue'
import { confirmQuestionScoring, courseTextPrompt } from '@/routes/admin/teaching-tools/network-tests'
import { formatNetworkAssessmentPrompt, networkAssessmentFingerprint, networkPracticeMinor } from './networkAssessmentPrompt'
import NetworkTestPracticalAssessment from './NetworkTestPracticalAssessment.vue'

const props = defineProps({ testId: { type: [Number, String], required: true }, recommended: Boolean, disabled: Boolean })
const copying = ref(false)
const message = ref('')
const confirmation = shallowRef(null)
const confirmationError = ref('')
const practical = shallowRef(null)
const pointsFormat = new Intl.NumberFormat('de-AT', { maximumFractionDigits: 2 })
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

function formatPoints(minor) {
    return pointsFormat.format(minor / 100) + (minor === 100 ? ' Punkt' : ' Punkte')
}

function closeConfirmation(open) {
    if (!open && !copying.value) confirmation.value = null
}

async function copyPrompt(selection = null) {
    if (copying.value || props.disabled) return
    controller = new AbortController()
    const { signal } = controller
    copying.value = true
    message.value = ''
    confirmationError.value = ''
    let ruleSaved = false
    let result
    try {
        const request = (async () => {
            if (selection) {
                await window.axios.put(confirmQuestionScoring.url(props.testId),
                    { rule: selection.rule, confirmation_token: selection.confirmation_token }, { signal, timeout: 15000 })
                if (signal.aborted) return { text: null }
                ruleSaved = true
                confirmation.value = null
            }
            const { data } = await window.axios.get(courseTextPrompt.url(props.testId), { params: { assessment: 1 }, signal, timeout: 15000 })
            if (data.question_scoring?.status === 'confirmation_required') {
                return { confirmation: { ...data.question_scoring, title: data.exercise.title } }
            }
            return preparePrompt(data, signal)
        })()
        const write = writeFromClick(request, signal)
        result = await request
        if (signal.aborted) return
        if (result.confirmation) {
            confirmation.value = result.confirmation
            return
        }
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
        message.value = ruleSaved ? 'Punkteschlüssel gespeichert. Bewertungskontext kopiert.' : 'Bewertungskontext kopiert.'
        if (result.scoringUnavailable) message.value += ' Fragenpunkte bleiben offen. ' + result.scoringUnavailable
    } catch (error) {
        if (signal.aborted) return
        const problem = error.response?.data?.message || error.message
        if (selection && !ruleSaved && error.response?.status !== 409) {
            confirmationError.value = problem || 'Der Fragen-Punkteschlüssel konnte nicht gespeichert werden.'
        } else if (selection && !ruleSaved) {
            confirmation.value = null
            message.value = problem || 'Bitte den Bewertungskontext erneut öffnen und den aktualisierten Vorschlag prüfen.'
        } else if (ruleSaved) {
            message.value = 'Punkteschlüssel gespeichert. Bitte den Bewertungskontext erneut kopieren.'
        } else {
            message.value = result ? 'Der KI-Prompt konnte nicht kopiert werden.' : (problem || 'Der KI-Prompt konnte nicht geladen werden.')
        }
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
    return {
        text: formatNetworkAssessmentPrompt(context, people),
        scoringUnavailable: context.question_scoring?.status === 'unavailable' ? context.question_scoring.reason : null,
    }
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

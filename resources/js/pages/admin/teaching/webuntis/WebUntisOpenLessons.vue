<template>
    <v-card flat :class="courseId ? 'd-flex align-center flex-wrap ga-2' : 'mt-3 pa-4'">
        <v-btn
            color="primary"
            prepend-icon="mdi-refresh"
            :size="courseId ? 'small' : undefined"
            :variant="courseId ? 'outlined' : undefined"
            :loading="pending"
            :disabled="disabled || pending"
            @click="load">
            {{ courseId ? 'WebUntis-Status abfragen' : 'Abfragen' }}
        </v-btn>
        <v-alert v-if="error" type="error" variant="tonal" class="mt-3" role="alert">
            {{ error }}
        </v-alert>
        <p v-if="result && Number.isInteger(result.checked)" :class="courseId ? 'text-caption' : 'mt-3 mb-2'" role="status">
            WebUntis geprüft · Stoff {{ result.topicChecked }}/{{ result.checked }} · Abwesenheiten {{ result.attendanceChecked }}/{{ result.checked }}
        </p>
        <template v-if="result && !courseId">
            <section v-if="topicComparisons.length" class="mt-4" aria-label="Abweichender Stoff">
                <h2 class="text-subtitle-1">Abweichender Stoff</h2>
                <v-table density="compact">
                    <thead>
                        <tr>
                            <th scope="col">Kurs</th>
                            <th scope="col">Datum</th>
                            <th scope="col" class="webuntis-topic-column">Stoff in Schooltool</th>
                            <th scope="col" class="webuntis-topic-column">Stoff in WebUntis</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(entry, index) in topicComparisons" :key="index">
                            <td>{{ entry.course }}</td>
                            <td>{{ formatDate(entry.date) }}</td>
                            <td class="py-2 align-top">
                                <div class="webuntis-topic-text"><template v-if="entry.schooltoolTopic">{{ entry.schooltoolParts.before }}<mark v-if="entry.schooltoolParts.changed">{{ entry.schooltoolParts.changed }}</mark>{{ entry.schooltoolParts.after }}</template><template v-else>Kein Stoff eingetragen</template></div>
                            </td>
                            <td class="py-2 align-top">
                                <div v-for="(topic, variant) in entry.webUntisTopics" :key="variant" :class="{ 'mt-2': variant > 0 }">
                                    <div class="text-caption font-weight-medium">
                                        {{ topic.hours.length === 1 ? 'Stunde' : 'Stunden' }} {{ topic.hours.join(', ') }}
                                    </div>
                                    <div class="webuntis-topic-text">{{ topic.parts.before }}<mark v-if="topic.parts.changed">{{ topic.parts.changed }}</mark>{{ topic.parts.after }}</div>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </v-table>
            </section>
            <p class="mt-3 mb-2" role="status">
                {{ result.rows.length === 1 ? '1 offener Eintrag' : `${result.rows.length} offene Einträge` }}
                seit {{ formatDate(result.from) }}
            </p>
            <v-table v-if="result.rows.length" density="compact">
                <thead>
                    <tr>
                        <th v-for="(header, column) in result.headers" :key="column" scope="col">{{ header }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, index) in result.rows" :key="index">
                        <td v-for="(cell, column) in row" :key="column">{{ cell }}</td>
                    </tr>
                </tbody>
            </v-table>
        </template>
    </v-card>
</template>

<script setup>
import axios from 'axios'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { webUntisTopicDifference } from '@/helpers/webUntisTopicDifference'
import { webuntisOpenLessons, webuntisOpenLessonsLogin } from '@/routes/admin/teaching'

const props = defineProps({ disabled: Boolean, courseId: Number })
const emit = defineEmits(['course-status'])
const dateFormatter = new Intl.DateTimeFormat('de-AT')
const pending = ref(false)
const result = ref(null)
const error = ref('')
const topicComparisons = computed(() => (result.value?.differences ?? []).map(entry => {
    const variants = entry.webUntisTopics.map(topic => ({
        ...topic, parts: webUntisTopicDifference(entry.schooltoolTopic, topic.text),
    }))
    return {
        ...entry,
        schooltoolParts: variants[0].parts.schooltool,
        webUntisTopics: variants.map(variant => ({ ...variant, parts: variant.parts.webUntis })),
    }
}))
let loginWindow
let closeCheck
let request

function formatDate(date) {
    return dateFormatter.format(new Date(`${date}T12:00:00`))
}

onMounted(() => window.addEventListener('message', receiveResult))
onUnmounted(() => {
    window.removeEventListener('message', receiveResult)
    request?.abort()
    closeLogin()
})

function load() {
    if (pending.value || props.disabled) return

    error.value = ''
    const url = props.courseId
        ? webuntisOpenLessonsLogin.url({ query: { course_id: props.courseId } })
        : webuntisOpenLessonsLogin.url()
    loginWindow = window.open(url, '_blank', 'popup,width=600,height=550')
    if (!loginWindow) {
        error.value = 'Das Anmeldefenster wurde vom Browser blockiert.'
        return
    }

    loginWindow.focus()
    result.value = null
    pending.value = true
    closeCheck = window.setInterval(() => {
        if (!loginWindow?.closed) return
        closeLogin()
        error.value = 'Die WebUntis-Abfrage wurde abgebrochen.'
    }, 500)
}

function receiveResult(event) {
    if (!loginWindow || event.origin !== window.location.origin || event.source !== loginWindow) return

    if (event.data?.type === 'webuntis-open-lessons-login') {
        closeLogin()
        void finishAfterLogin(event.data.login)
    } else if (event.data?.type === 'webuntis-open-lessons') {
        acceptResult(event.data.result)
        closeLogin()
    }
}

async function finishAfterLogin(login) {
    pending.value = true
    request = new AbortController()
    try {
        const body = props.courseId ? { login, course_id: props.courseId } : { login }
        const { data } = await axios.post(webuntisOpenLessons.url(), body, {
            signal: request.signal, timeout: 175_000,
        })
        if (data.login) {
            error.value = data.message || 'Die Anmeldung konnte nicht bestätigt werden. Bitte erneut abfragen.'
        } else {
            acceptResult(data)
        }
    } catch (failure) {
        if (!request.signal.aborted) {
            error.value = failure?.response?.data?.message || 'Die WebUntis-Einträge konnten nicht abgefragt werden.'
        }
    } finally {
        pending.value = false
        request = null
    }
}

function acceptResult(data) {
    result.value = data
    if (props.courseId && data.courseId === props.courseId) emit('course-status', props.courseId)
}

function closeLogin() {
    window.clearInterval(closeCheck)
    loginWindow?.close()
    loginWindow = null
    pending.value = false
}
</script>

<style scoped>
.webuntis-topic-column {
    width: 40%;
    min-width: 12rem;
}

.webuntis-topic-text {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.webuntis-topic-text mark {
    background: #fde68a;
    color: #422006;
}
</style>

<template>
    <v-btn v-if="standalone" variant="tonal" size="small" min-height="44" prepend-icon="mdi-inbox-arrow-down-outline"
        :disabled="disabled || !work?.id" aria-haspopup="dialog" @click.stop="open">{{ actionLabel }}</v-btn>
    <v-btn v-else icon width="40" height="40" variant="text" :aria-label="actionLabel" aria-haspopup="dialog"
        :disabled="disabled || !work?.id" @click.stop="open">
        <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
        <v-tooltip activator="parent" location="top" open-on-focus :text="actionLabel" />
    </v-btn>
    <v-dialog v-model="dialog" max-width="590" scrollable :persistent="saving">
        <v-card v-if="dialog">
            <v-card-title class="text-wrap">{{ actionLabel }} · {{ work.title }}</v-card-title>
            <v-card-text>
                <WorkSubmissionFields v-model:channel="channel" v-model:email="email"
                    :disabled="saving || disabled" :lock-reason="lockReason" :portal-closure-notice="portalClosureNotice" />
                <p v-if="!standalone && !releaseEnded" class="text-body-2 mt-4">Abgaben können erst nach „Freigabe beenden“ eingesammelt werden.</p>
                <div v-if="submissionRows.length" class="mt-5">
                    <h3 class="text-subtitle-1 font-weight-bold">Abgaben im Schülerbereich</h3>
                    <ul class="submission-files">
                        <li v-for="row in submissionRows" :key="row.id">
                            <strong>{{ [row.student.last_name, row.student.first_name].filter(Boolean).join(', ') }}</strong>
                            <small v-if="!row.files.some(file => !file.withdrawn_at)">
                                {{ row.groupSubmitted ? 'Gruppenabgabe vorhanden' : 'keine Abgabe' }}
                            </small>
                            <div v-for="file in row.files" :key="file.id" class="submission-file">
                                <div>
                                    <span>{{ file.name }}</span>
                                    <small>{{ file.withdrawn_at ? 'Zurückgezogen' : 'Abgegeben' }} · {{ dateTime(file.withdrawn_at || file.submitted_at) }}</small>
                                </div>
                                <v-btn v-if="!file.withdrawn_at" variant="text" icon="mdi-download-outline" size="small"
                                    :href="download.url({ course_work: work.id, fileId: file.id })"
                                    :download="file.name" :aria-label="file.name + ' herunterladen'" />
                            </div>
                        </li>
                    </ul>
                </div>
                <v-alert v-if="error" type="error" variant="tonal" class="mt-3" role="alert">{{ error }}</v-alert>
            </v-card-text>
            <v-card-actions class="flex-wrap">
                <v-spacer />
                <v-btn variant="text" min-height="44" :disabled="saving" @click="dialog = false">Schließen</v-btn>
                <v-btn v-if="!lockReason" color="primary" variant="flat" min-height="44" :loading="saving"
                    :disabled="saving || !channel || (channel === 'email' && !email)" @click="save(channel)">Speichern</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { update } from '@/actions/App/Http/Controllers/Admin/Teaching/WorkSubmissionController'
import { download } from '@/routes/browser/teaching/work-submissions'
import { comparePersonNames } from '@/helpers/personNames'
import { activeStudentIds, workParticipantIds, workStudentAccountId } from '@/helpers/workCellStatus'
import { workForProgressDate } from '@/helpers/workProgress'
import { portalSubmissionFiles } from '@/helpers/workSubmission'

import WorkSubmissionFields from './WorkSubmissionFields.vue'

const props = defineProps({
    work: { type: Object, required: true }, date: String, disabled: Boolean, portalClosureNotice: String, standalone: Boolean,
    students: { type: Array, default: () => [] },
})
const emit = defineEmits(['saved'])
const dialog = ref(false)
const releaseEnded = computed(() => Boolean(props.work.status?.student_distribution?.ended_at))
const method = computed(() => props.work.status?.submission_method || null)
const actionLabel = computed(() => method.value || releaseEnded.value ? 'Abgabeweg verwalten' : 'Abgabeweg festlegen')
const submissionRows = computed(() => {
    if (!dialog.value || (!props.standalone && !releaseEnded.value)) return []

    const scopedWork = workForProgressDate(props.work, props.date)
    const files = scopedWork.status?.portal_submissions || []
    const students = new Map()
    for (const student of props.students) {
        const accountId = workStudentAccountId(student)
        if (accountId) students.set(String(accountId), student)
    }

    const rows = new Map()
    if (method.value?.channel === 'portal' || (!method.value && files.length)) {
        const participantIds = props.work.groups?.length
            ? workParticipantIds(scopedWork, props.students)
            : activeStudentIds(props.students)
        for (const id of participantIds) {
            const groupSubmitted = scopedWork.is_group_work
                && portalSubmissionFiles(scopedWork, id)?.some(file => !file.withdrawn_at)
            rows.set(id, { id, student: students.get(id), files: [], groupSubmitted })
        }
    }

    for (const file of [...files].reverse()) {
        const id = file.student_id != null ? String(file.student_id) : `file:${file.id}`
        if (!rows.has(id)) {
            rows.set(id, { id, student: students.get(id) || { last_name: file.student_name }, files: [] })
        }
        rows.get(id).files.push(file)
    }

    return [...rows.values()].sort((first, second) => comparePersonNames(first.student, second.student))
})
const channel = ref(null)
const email = ref('')
const expected = ref(null)
const error = ref('')
const saving = ref(false)
const serverLock = ref(null)
const lockReason = computed(() => {
    const reason = serverLock.value || props.work.submission_lock_reason
    if (releaseEnded.value) return 'ended'
    if (method.value?.channel === 'portal' && props.portalClosureNotice) return 'deadline'
    return expected.value || reason === 'email_pending' ? reason : null
})
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Europe/Vienna' })
const dateTime = value => dateFormatter.format(new Date(value))

function open() {
    if (props.disabled || !props.work.id) return
    expected.value = method.value ? { ...method.value } : null
    channel.value = expected.value?.channel || null
    email.value = expected.value?.email || ''
    serverLock.value = null
    error.value = ''
    dialog.value = true
}

async function save(selection) {
    if (saving.value || props.disabled || lockReason.value || !selection) return
    const workId = props.work.id
    saving.value = true
    error.value = ''
    try {
        const { data } = await axios.put(update.url(workId), {
            channel: selection, email: selection === 'email' ? email.value : null, expected: expected.value,
        })
        if (workId !== props.work.id) return
        emit('saved', data.data)
        dialog.value = false
    } catch (failure) {
        const conflict = failure.response?.data
        if (workId === props.work.id && conflict?.submission_lock_reason) {
            serverLock.value = conflict.submission_lock_reason
            expected.value = conflict.current_submission
            channel.value = expected.value?.channel ?? null
            email.value = expected.value?.email ?? ''
        }
        if (workId === props.work.id) error.value = Object.values(failure.response?.data?.errors || {}).flat()[0]
            || failure.response?.data?.message || 'Der Abgabeweg konnte nicht gespeichert werden.'
    } finally {
        saving.value = false
    }
}

watch(() => props.work.id, () => { dialog.value = false })
</script>

<style scoped>
.submission-files { list-style: none; padding: 0; margin: .25rem 0 0; }
.submission-files li { display: grid; border-top: 1px solid rgba(var(--v-theme-on-surface), .15); padding: .5rem 0; overflow-wrap: anywhere; }
.submission-file { display: flex; justify-content: space-between; align-items: center; gap: .75rem; }
.submission-file > div { display: grid; min-width: 0; }
.submission-files small { color: rgba(var(--v-theme-on-surface), .72); }
</style>

<template>
    <v-dialog v-model="open" max-width="680" scrollable :aria-labelledby="titleId">
        <template #activator="{ props: activator }">
            <v-btn v-bind="activator" icon width="40" height="40" variant="text"
                aria-label="Verbindung verwalten" aria-haspopup="dialog">
                <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                <v-tooltip activator="parent" location="top" open-on-focus text="Verbindung verwalten" />
            </v-btn>
        </template>
        <v-card>
            <v-card-title :id="titleId" class="text-wrap">Verbindung verwalten</v-card-title>
            <v-card-text>
                <v-alert v-if="error" type="error" variant="tonal" role="alert">{{ error }}</v-alert>
                <p v-else-if="!details" role="status">Netzwerktest wird geladen …</p>
                <template v-else>
                    <h3 class="text-h6 font-weight-bold mb-4">{{ details.title }}</h3>
                    <dl class="network-test-overview__facts mb-4">
                        <div v-if="details.course_title"><dt>Kurs</dt><dd>{{ courseTitle }}</dd></div>
                        <div v-if="details.school_name"><dt>Schule</dt><dd>{{ details.school_name }}</dd></div>
                        <div v-if="status"><dt>Status</dt><dd>{{ status }}</dd></div>
                        <div v-if="details.dropbox_folder?.name"><dt>Testordner</dt><dd>{{ details.dropbox_folder.name }}</dd></div>
                        <div v-if="startMode"><dt>Start</dt><dd>{{ startMode }}<template v-if="startTime"> · {{ startTime }}</template></dd></div>
                        <div v-if="details.duration_minutes != null"><dt>Dauer</dt><dd>{{ details.duration_minutes }} Minuten</dd></div>
                        <div v-if="details.ends_at"><dt>Testende</dt><dd>{{ formatViennaDateTime(details.ends_at) }}</dd></div>
                    </dl>
                    <v-btn v-if="canManageConnection" type="button" variant="tonal" min-height="44"
                        prepend-icon="mdi-folder-cog-outline" class="text-none mb-4" @click="folderBrowser?.open()">
                        Dropbox-Verbindung verwalten
                    </v-btn>
                    <WorkFolderBrowser v-if="canManageConnection" ref="folderBrowser" :work="work" :date="date" module />
                    <h4 class="text-subtitle-1 font-weight-bold">Unterlagen</h4>
                    <v-list density="compact" class="mb-3" aria-label="Unterlagen des Netzwerktests">
                        <v-list-item v-for="item in details.documents" :key="item.id" :title="item.label" :subtitle="item.format"
                            :href="document.url({ networkTest: test.id, document: item.id })"
                            :target="item.id === 'beurteilungsgrundlage' ? '_blank' : undefined" rel="noopener"
                            prepend-icon="mdi-file-pdf-box" />
                        <v-list-item v-for="item in evaluationPdfs" :key="item.student_id ?? 'overall'"
                            :title="item.student_id == null ? 'Gesamtauswertung' : item.name" subtitle="Ergebnis-PDF"
                            :href="downloadEvaluation.url({ course_work: workId, sha256: item.sha256 }, {
                                query: item.student_id == null ? { inline: 1, overall: 1 } : { inline: 1, student_id: item.student_id },
                            })"
                            prepend-icon="mdi-file-pdf-box" target="_blank" rel="noopener" />
                    </v-list>
                    <h4 class="text-subtitle-1 font-weight-bold mb-2">Aufgaben und Punkte</h4>
                    <dl class="network-test-overview__facts">
                        <div>
                            <dt>Netzwerk bauen</dt>
                            <dd v-if="roomLabel">{{ roomLabel }}</dd>
                            <dd v-if="details.points?.build != null">Maximal {{ formatPoints(details.points.build) }}</dd>
                        </div>
                        <div v-for="section in sections" :key="section.id">
                            <dt>{{ section.label }}</dt>
                            <dd v-if="details.question_counts?.[section.id] != null">
                                {{ details.question_counts[section.id] }} {{ details.question_counts[section.id] === 1 ? 'Frage' : 'Fragen' }}
                            </dd>
                            <dd v-if="details.points?.[section.id] != null">Maximal {{ formatPoints(details.points[section.id]) }}</dd>
                        </div>
                    </dl>
                </template>
            </v-card-text>
            <v-card-actions class="justify-end">
                <v-btn type="button" min-height="44" class="text-none" @click="open = false">Schließen</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, ref, useId, watch } from 'vue'
import { formatViennaDateTime } from '@/helpers/date'
import { document, overview } from '@/routes/admin/teaching-tools/network-tests'
import { downloadEvaluation } from '@/actions/App/Http/Controllers/Admin/Teaching/CourseWorkController'
import WorkFolderBrowser from '@/pages/admin/teaching/overview/components/WorkFolderBrowser.vue'
import { formatPoints, networkQuestionSections as sections, networkTestStatusLabel } from './networkTestDisplay'

const props = defineProps({ test: { type: Object, required: true }, work: Object, workId: [String, Number],
    courseId: [String, Number], date: { type: String, default: '' } })
const titleId = useId()
const open = ref(false)
const folderBrowser = ref(null)
const details = ref(null)
const error = ref('')
const canManageConnection = computed(() => props.work && details.value?.can_manage_connection
    && props.test.dropbox_folder?.status !== 'pending' && details.value.dropbox_folder?.status !== 'pending')
const evaluationPdfs = computed(() => [...new Map((props.work?.status?.evaluation_pdfs ?? [])
    .filter(item => item.origin === 'evaluation_import' && item.sha256).map(item => [item.student_id, item])).values()]
    .sort((first, second) => Number(first.student_id != null) - Number(second.student_id != null)))
const courseTitle = computed(() => details.value.course_classes?.length
    ? `${details.value.course_title} (${details.value.course_classes.join(', ')})`
    : details.value.course_title)
const status = computed(() => networkTestStatusLabel(details.value))
const startMode = computed(() => ({ manual: 'Manueller Start', scheduled: 'Geplanter Start' })[details.value.start_mode])
const startTime = computed(() => formatViennaDateTime(details.value.starts_at))
const roomLabel = computed(() => {
    if (details.value.room_plan_mode === 'random') return 'Zufälliger Raumplan'
    if (details.value.room_plan_mode === 'fixed') return ['Fixer Raumplan', details.value.room_plan_title].filter(Boolean).join(' · ')
    return details.value.room_plan_title
})

watch(() => [open.value, props.test.id, props.workId, props.courseId], async ([show, id, workId, courseId], _, onCleanup) => {
    details.value = null
    error.value = ''
    if (!show) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    try {
        const { data } = await window.axios.get(overview.url(id), { signal: controller.signal })
        if (controller.signal.aborted) return
        if (String(data.id) !== String(id) || String(data.work_id) !== String(workId)
            || String(data.course_id) !== String(courseId)) {
            error.value = 'Die Angaben passen nicht zum verknüpften Netzwerktest dieser Arbeit.'
            return
        }
        details.value = data
    } catch {
        if (!controller.signal.aborted) error.value = 'Die Angaben zum Netzwerktest konnten nicht geladen werden.'
    }
})
</script>

<style scoped>
.network-test-overview__facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
    gap: 12px 20px;
    overflow-wrap: anywhere;
}
.network-test-overview__facts dt { font-weight: 650; }
</style>

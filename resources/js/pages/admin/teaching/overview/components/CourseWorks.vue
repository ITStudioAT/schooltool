<template>
    <ItsGridBox
        variant="overview"
        color="primary"
        icon="mdi-brain"
        class="w-100"
        :class="{ 'course-works-v4': v4Layout }"
        v-if="selected_course"
        :disabled="action != '' && action != 'new_course_work' && action != 'edit_course_work'">
        <template #title>
            <div class="course-works-heading">
                Arbeiten – {{ selected_course.title }}<template v-if="selectedCourseClasses"> ({{ selectedCourseClasses }})</template>
            </div>
        </template>
        <template #header-actions>
            <v-btn v-if="action !== 'new_course_work' && action !== 'edit_course_work'" icon="mdi-plus" size="small" variant="tonal"
                title="Arbeit hinzufügen" aria-label="Arbeit hinzufügen" @click="newWork" :disabled="!hasStudents" />
            <v-btn v-if="action === 'new_course_work' || action === 'edit_course_work'" icon="mdi-close" size="small" color="warning" variant="tonal" @click="abortEdit" :disabled="is_saving || is_deleting_work || workChecking || workExerciseBusy || isEditingExistingDetails" />
            <v-btn v-if="action === 'new_course_work' || action === 'edit_course_work'" icon="mdi-content-save" size="small" color="success" variant="tonal" @click="saveWork(false)" :disabled="!canSaveWork" />
        </template>
        <v-card
            tile
            flat
            color="transparent"
            class="w-100"
            v-if="semesterCount === 2 && action !== 'edit_course_work' && action !== 'new_course_work'">
            <v-card-text class="text-body-1 d-flex flex-column ga-2">
                <div class="d-flex flex-wrap align-center ga-2 mt-2">
                    <v-btn-toggle v-model="activeSemester" mandatory density="compact" color="primary">
                        <v-btn :value="1" size="small">1. Sem</v-btn>
                        <v-btn :value="2" size="small">2. Sem</v-btn>
                        <v-btn :value="3" size="small">1+2</v-btn>
                    </v-btn-toggle>
                </div>
            </v-card-text>
        </v-card>

        <!-- Arbeiten (Anzeige) -->
        <v-card variant="outlined" class="mt-4" v-if="filteredCourseWorks?.length && action !== 'new_course_work' && action !== 'edit_course_work'">
            <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                <v-icon color="error" size="18">mdi-brain</v-icon>
                Arbeiten
                <v-chip size="x-small" color="primary" variant="tonal">
                    {{ filteredCourseWorks.length }}
                </v-chip>
                <v-chip v-if="courseWorks?.length && courseWorks.length !== filteredCourseWorks.length" size="x-small" color="secondary" variant="outlined">
                    Gesamt {{ courseWorks.length }}
                </v-chip>
            </v-card-title>
            <v-divider />
            <v-card-text class="pa-0">
                <v-list density="compact" class="work-list-grid">
                    <v-list-item v-for="{ work, workflowLabel, completed, assessed, positive } in workListRows" :key="work.id" class="work-list-item cursor-pointer"
                        :link="v4Layout ? false : undefined" @click="editWork(work)">
                        <div class="work-row w-100" :class="workEntryBackgroundClass(work)">
                            <template v-if="workIsInitial(work)">
                                <div class="d-flex flex-wrap align-center ga-2">
                                    <v-icon :icon="workUsesDropboxAssessment(work) ? 'mdi-brain' : 'mdi-account-check-outline'" color="#1e3a8a" size="18"
                                        :title="workUsesDropboxAssessment(work) ? 'Automatische Beurteilung' : 'Manuelle Beurteilung'"
                                        :aria-label="workUsesDropboxAssessment(work) ? 'Automatische Beurteilung' : 'Manuelle Beurteilung'"
                                        role="img" :aria-hidden="false" />
                                    <span class="work-initial-type text-primary">{{ workTypeModeLabel(work) }}</span>
                                    <WorkSimulationBadge :work="work" />
                                    <span class="d-inline-flex align-center ga-1 ml-auto work-initial-type" :class="!completed && (workHasAllGrades(work) ? 'text-success' : 'text-error')" :aria-label="`${totalCourseStudentsCount} Schüler:innen`">
                                        <v-icon icon="mdi-account-multiple" size="18" aria-hidden="true" />{{ totalCourseStudentsCount }}
                                    </span>
                                </div>
                                <div class="text-body-2 work-title-second-line text-primary">{{ work.title || '—' }}</div>
                                <div v-if="v4Layout && workMaximumLabel(work)" class="text-caption">{{ workMaximumLabel(work) }}</div>
                                <div v-if="workListDate(work)" class="text-caption text-medium-emphasis">{{ formatDate(workListDate(work)) }}</div>
                                <div v-if="work.finish_until_date" class="text-caption d-flex align-center ga-1" :class="`text-${workDeadlineColor(work, deadlineNow)}`">
                                    <v-icon icon="mdi-calendar-clock-outline" size="12" title="Abgabefrist" aria-label="Abgabefrist" role="img" :aria-hidden="false" />
                                    {{ formatDateShort(work.finish_until_date) }}<template v-if="work.finish_until_time"> · {{ work.finish_until_time }}</template>
                                </div>
                                <div v-if="workAutomationEnabled(work) && !completed && assessmentActivity(work)" class="text-caption text-info">{{ assessmentLabel(work) }}</div>
                                <div v-else-if="assessed || workflowLabel" class="text-caption font-weight-bold d-flex flex-wrap ga-2">
                                    <span v-if="assessed" class="text-success">Bewertet</span>
                                    <span v-if="workflowLabel" :class="positive ? 'text-success' : 'text-orange-darken-2'">{{ workflowLabel }}</span>
                                </div>
                                <div class="work-initial-actions d-flex mt-auto" :class="{ 'justify-end': !v4Layout }">
                                    <v-btn v-if="v4Layout" prepend-icon="mdi-pencil-outline" size="small" min-height="44"
                                        variant="tonal" @click.stop="editWork(work)">Bearbeiten</v-btn>
                                    <v-btn :size="v4Layout ? 'small' : 'x-small'" variant="text" :min-height="v4Layout ? 44 : undefined"
                                        :disabled="Boolean(assessmentActivity(work))" @click.stop="openDeleteWorkDialog(work)">Löschen</v-btn>
                                </div>
                            </template>
                            <template v-else>
                            <div class="work-card-header">
                                <div class="work-meta-row">
                                    <div class="text-caption text-medium-emphasis work-type-first-line">
                                        {{ workTypeModeLabel(work) }}
                                    </div>
                                    <WorkSimulationBadge :work="work" />
                                    <div class="work-meta-actions">
                                        <v-chip
                                            v-if="!completed && workHasUnassignedStudents(work)"
                                            size="x-small"
                                            variant="flat"
                                            color="warning"
                                            class="work-unassigned-chip"
                                            title="Nicht alle Schüler:innen sind einer Gruppe zugeordnet">
                                            !
                                        </v-chip>
                                        <v-chip v-if="workListDate(work)" size="x-small" variant="tonal" :color="workListDateColor(work)" class="work-date-chip">
                                            {{ formatDate(workListDate(work)) }}
                                        </v-chip>
                                        <v-chip v-else size="x-small" variant="outlined" class="work-date-chip">ohne Datum</v-chip>
                                    </div>
                                </div>
                                <div class="text-body-2 work-title-second-line" :class="!completed && workHasAllGrades(work) ? 'text-success' : ''">
                                    {{ work.title || '—' }}
                                </div>
                                <div v-if="v4Layout && workMaximumLabel(work)" class="text-caption">{{ workMaximumLabel(work) }}</div>
                                <div class="text-caption" data-work-deadline="second">
                                    <span class="d-inline-flex align-center ga-1" role="img" aria-label="Endgültige Abgabefrist" title="Endgültige Abgabefrist"><v-icon icon="mdi-calendar-clock-outline" size="12" aria-hidden="true" /></span> <template v-if="work.finish_until_date">{{ formatDate(work.finish_until_date) }}<template v-if="work.finish_until_time"> · {{ work.finish_until_time }}</template></template><template v-else>—</template>
                                </div>
                                <div v-if="!completed && formatImportDate(work.status?.folder_imported_at)" class="text-caption text-medium-emphasis">
                                    Zuletzt importiert: {{ formatImportDate(work.status.folder_imported_at) }}
                                </div>
                                <div v-if="work.description" class="text-caption work-description-line">
                                    {{ work.description }}
                                </div>
                                <div v-if="workAutomationEnabled(work) && !completed && assessmentActivity(work)" class="text-caption text-info">{{ assessmentLabel(work) }}</div>
                                <div v-else-if="assessed || workflowLabel" class="text-caption font-weight-bold d-flex flex-wrap ga-2">
                                    <span v-if="assessed" class="text-success">Bewertet</span>
                                    <span v-if="workflowLabel" :class="positive ? 'text-success' : 'text-orange-darken-2'">{{ workflowLabel }}</span>
                                </div>
                            </div>
                            <div class="work-bottom-row">
                                <div v-if="!completed && workGradeDistribution(work).length" class="work-grade-distribution d-flex flex-wrap ga-1">
                                    <v-chip
                                        v-for="item in workGradeDistribution(work)"
                                        :key="`${work.id}-grade-${item.grade}`"
                                        size="x-small"
                                        :color="item.color"
                                        variant="tonal"
                                        class="work-grade-distribution-chip">
                                        {{ item.grade }}: {{ item.count }}
                                    </v-chip>
                                </div>
                                <div v-else class="work-grade-distribution-placeholder"></div>
                                <div class="work-actions work-import-actions d-flex align-center flex-wrap ga-2">
                                    <v-btn v-if="v4Layout" prepend-icon="mdi-pencil-outline" size="small"
                                        variant="tonal" @click.stop="editWork(work)">Bearbeiten</v-btn>
                                    <WorkImportActions :work="work" :disabled="Boolean(assessmentActivity(work))" @open="openImport" @link="openLink" />
                                    <WorkExerciseExport v-if="!work.network_test" :work="work" :course="selected_course" :date="work.date_for_all_groups || ''" :active="false" hide-activator />
                                    <WorkEvaluationPdf :work="work" />
                                    <v-btn icon="mdi-delete" size="x-small" color="warning" variant="tonal" aria-label="Arbeit löschen"
                                        title="Arbeit löschen" :disabled="Boolean(assessmentActivity(work))" @click.stop="openDeleteWorkDialog(work)" />
                                </div>
                            </div>
                            </template>
                            <div v-if="work.id && !workAutomationEnabled(work)" class="work-card-visibility" @click.stop @keydown.stop>
                                <WorkGradeVisibility mode="visibility" :work="work"
                                    :disabled="Boolean(assessmentActivity(work)) || is_saving || is_deleting_work"
                                    @saved="workflowWorkSaved($event, work)" />
                            </div>
                        </div>
                    </v-list-item>
                </v-list>
            </v-card-text>
        </v-card>
        <div v-if="!filteredCourseWorks?.length && hasStudents && !courseWorks?.length && action !== 'new_course_work' && action !== 'edit_course_work'" class="text-caption text-medium-emphasis mt-2">
            Keine Arbeiten vorhanden
        </div>
        <div v-if="!filteredCourseWorks?.length && hasStudents && courseWorks?.length && action !== 'new_course_work' && action !== 'edit_course_work'" class="text-caption text-warning mt-2">
            Es gibt {{ courseWorks.length }} Arbeit(en), aktuell durch den Semester-Filter ausgeblendet.
        </div>
        <div v-if="!hasStudents && action !== 'new_course_work' && action !== 'edit_course_work'" class="text-caption text-warning mt-2">
            Keine Schüler:innen im Kurs. Bitte zuerst Schüler:innen hinzufügen.
        </div>

        <!-- NEUE/BEARBEITEN ARBEIT (TEMPLATE) -->
        <v-card tile flat color="transparent" class="w-100" v-if="action === 'new_course_work' || action === 'edit_course_work'">
            <v-form ref="form" v-model="is_valid" :readonly="assessmentLocked" @submit.prevent class="mb-4">
                <div v-if="savedWorkForTitle && !creatingWork && !handshakeAwaitingLink" ref="workWorkflow" tabindex="-1" class="mt-3 px-4">
                    <WorkCompletionToggle :work="savedWorkForTitle" :date="workflowDate" :now="deadlineNow" class="mb-3"
                        :disabled="assessmentLocked || workChecking || workExerciseBusy || is_saving || is_deleting_work" />
                    <v-select v-if="workEditorShowsWorkflow && !savedWorkForTitle.network_test && workflowDates.length > 1"
                        :model-value="workflowDate" @update:model-value="workflowSelectedDate = $event"
                        :items="workflowDates" label="Durchführungstermin für den Ablauf"
                        density="compact" variant="outlined" hide-details class="mb-2" :disabled="workChecking || workExerciseBusy" />
                    <WorkWorkflowOverview v-if="workEditorShowsWorkflow"
                        :work="savedWorkForTitle" :course="selected_course" :date="workflowDate" :now="deadlineNow"
                        :assessment="workflowAssessment" :exercise-ready="workStudentDistributionAvailable(savedWorkForTitle)"
                        :disabled="workChecking || is_saving || is_deleting_work || isEditingExistingDetails
                            || Boolean(savedWorkForTitle.network_test && assessmentLocked)"
                        :link-error="work_folder_errors[workDropboxKey(config?.user?.id, savedWorkForTitle)]" :check-progress="workHasProgress(savedWorkForTitle)"
                        :assessment-count="`${workAssessedCount(savedWorkForTitle)} von ${totalCourseStudentsCount} beurteilt`"
                        :last-check="workflowLastCheck"
                        @link="openLink" @import="openImport" @saved="workflowWorkSaved"
                        @test-updated="courseWorkStore.updateNetworkTestSummary"
                        @exercise-status="workExerciseStatus = $event" @progress-checked="rememberWorkflowCheck"
                        @check-busy="workChecking = $event" @busy="workExerciseBusy = $event" @deadline-saved="refreshWorks">
                        <template #secondary-actions>
                            <WorkContextCopy :work="savedWorkForTitle" :course="selected_course" :date="workflowDate" />
                        </template>
                    </WorkWorkflowOverview>
                    <div v-else-if="!workAutomationEnabled(work_form)" class="d-flex flex-column align-start ga-2">
                        <div class="d-flex flex-wrap align-center ga-2">
                            <v-btn variant="tonal" size="small" min-height="44" prepend-icon="mdi-pencil-outline"
                                :disabled="assessmentLocked || is_saving || is_deleting_work || isEditingExistingDetails"
                                @click="focusWorkSection('workGrading')">Beurteilungen erfassen</v-btn>
                            <WorkSubmissionMethod standalone :work="savedWorkForTitle" :date="workflowDate"
                                :students="selected_course?.students_info"
                                :disabled="is_saving || is_deleting_work || workExerciseBusy || workChecking || isEditingExistingDetails"
                                @saved="workflowWorkSaved" />
                            <WorkGradeVisibility mode="visibility" :work="savedWorkForTitle"
                                :disabled="assessmentLocked || is_saving || is_deleting_work || isEditingExistingDetails"
                                @saved="workflowWorkSaved" />
                            <WorkContextCopy :work="savedWorkForTitle" :course="selected_course" :date="workflowDate" />
                            <WorkEvaluationPdf :work="savedWorkForTitle" />
                        </div>
                        <details>
                            <summary>Kursmitteilung</summary>
                            <WorkGradeVisibility mode="notice" class="mt-2" :work="savedWorkForTitle"
                                :disabled="assessmentLocked || is_saving || is_deleting_work || isEditingExistingDetails"
                                @saved="workflowWorkSaved" />
                        </details>
                    </div>
                </div>
                <div v-if="creatingWork || handshakeAwaitingLink" class="mt-3 px-4">
                    <WorkCreationProgress v-if="!handshakeAwaitingLink" />
                    <WorkCreationProgress v-else-if="!handshakeInlineStarted" :step="1" status="waiting" with-dropbox />
                    <v-btn v-if="handshakeAwaitingLink && work_form.id && !handshakeInlineStarted" class="mt-2"
                        :disabled="is_saving" variant="tonal" @click="resumeHandshakeLink()">Lernmodul prüfen</v-btn>
                    <WorkDropboxLink v-if="handshakeAwaitingLink && work_form.id" ref="creationLink" inline :course-id="selected_course?.id"
                        @linked="handshakeLinked" @link-saved="handshakeLinkSaved" @defer="deferHandshakeLink" @closed="handshakeInlineStarted = false" />
                </div>
                <v-card-text class="pt-2">
                    <WorkCreationModule v-if="!work_form.id && selected_course?.id" v-model="creationReady"
                        v-model:work-type="work_form.type" v-model:title="work_form.title" :work-types="workTypeItems"
                        v-model:automation-enabled="work_form.automation_enabled" :course-id="selected_course.id"
                        v-model:submission-method="work_form.submission_method"
                        :disabled="is_saving || Boolean(handshakePendingCreation)" :can-save="canSaveWork"
                        :saving="is_saving" @save="saveWork(true)">
                        <template #creation-settings>
                            <v-text-field v-if="workRequiresMaximumPlus" v-model="work_form.maximum_plus"
                                label="Maximale Plusanzahl" type="text" inputmode="numeric" variant="outlined"
                                hint="So viele Plus sind bei dieser Arbeit insgesamt möglich." persistent-hint
                                :error-messages="workMaximumError" :disabled="is_saving" />
                            <WorkFinalDeadline :date="work_form.finish_until_date" :time="work_form.finish_until_time"
                                :color="workDeadlineColor(work_form, deadlineNow)" :disabled="assessmentLocked || is_saving"
                                :pending="finalDeadlinePending" @change="applyFinalDeadline" />
                        </template>
                    </WorkCreationModule>
                    <v-alert v-if="handshakeNotice && !handshakeAwaitingLink" type="warning" variant="tonal" class="mb-3">{{ handshakeNotice }}</v-alert>
                    <v-btn v-if="handshakeNotice && !work_form.id" variant="text" @click="recoverHandshakeCreation">Frühere Anlage prüfen</v-btn>
                    <v-btn v-if="!work_form.id" variant="text" min-height="44" :disabled="is_saving" @click="abortEdit">Abbrechen</v-btn>
                    <v-card v-show="work_form.id || creationReady" variant="outlined" class="pa-3 mb-4">
                        <div :style="isEditingExistingDetails ? 'pointer-events:none; opacity:0.45' : ''">
                            <div class="d-flex align-center ga-2 mb-1 flex-wrap">
                                <div v-if="work_form.id" class="d-flex flex-wrap ga-1">
                                    <v-btn
                                        v-for="item in workTypeItems"
                                        :key="item.value"
                                        :variant="work_form.type === item.value ? 'flat' : 'tonal'"
                                        :color="work_form.type === item.value ? 'primary' : 'default'"
                                        size="small" :disabled="assessmentLocked"
                                        @click="work_form.type = work_form.type === item.value ? null : item.value">
                                        {{ item.value }}
                                    </v-btn>
                                </div>
                                <v-spacer />
                                <v-chip
                                    v-if="!canChangeGroupWorkMode"
                                    size="small"
                                    variant="flat"
                                    :color="workModeColor"
                                    :prepend-icon="workModeIcon"
                                    class="work-mode-chip">
                                    {{ workModeLabel }}
                                </v-chip>
                                <v-switch
                                    v-else
                                    :key="group_work_switch_key"
                                    :model-value="work_form.is_group_work"
                                    :color="work_form.is_group_work ? 'success' : ''"
                                    label="Gruppenarbeit"
                                    inset
                                    density="compact"
                                    hide-details
                                    class="group-work-switch ma-0"
                                    @update:model-value="setGroupWork" />
                            </div>
                            <div v-if="work_form.id" class="text-caption text-primary mb-4" style="min-height: 1.2em;">
                                {{ workTypeItems.find(i => i.value === work_form.type)?.title ?? '' }}
                            </div>
                        </div>
                        <div class="d-flex align-center ga-2 mt-3 mb-2">
                            <div class="text-caption text-medium-emphasis text-uppercase">Details</div>
                            <v-spacer />
                            <template v-if="action === 'edit_course_work' && details_editable">
                                <v-btn
                                    icon="mdi-close"
                                    size="x-small"
                                    variant="tonal"
                                    color="warning"
                                    title="Abbrechen"
                                    @click="cancelDetailsEdit" />
                                <v-btn
                                    icon="mdi-check"
                                    size="x-small"
                                    variant="tonal"
                                    color="success"
                                    title="Übernehmen"
                                    @click="applyDetailsEdit" />
                            </template>
                            <v-btn
                                v-else-if="action === 'edit_course_work'"
                                icon="mdi-pencil"
                                size="x-small"
                                variant="tonal"
                                color="primary"
                                title="Bearbeiten"
                                :disabled="assessmentLocked" @click="startDetailsEdit" />
                        </div>

                        <v-text-field v-if="work_form.id && workRequiresMaximumPlus" v-model="work_form.maximum_plus"
                            label="Maximale Plusanzahl" type="text" inputmode="numeric" variant="outlined"
                            hint="So viele Plus sind bei dieser Arbeit insgesamt möglich." persistent-hint
                            :error-messages="workMaximumError" :disabled="is_saving" />
                        <div v-if="work_form.id" class="mb-3">
                            <div class="text-caption text-medium-emphasis">Titel</div>
                            <WorkTitleEditor :work-id="work_form.id" :title="savedWorkForTitle?.title ?? work_form.title"
                                :can-edit="canEditWorkTitle(config, selected_course, savedWorkForTitle)" :disabled="assessmentLocked || is_saving || is_deleting_work" @saved="workTitleSaved" />
                        </div>
                        <template v-if="action === 'new_course_work' || details_editable">
                            <template v-if="work_form.id && !savedWorkForTitle?.network_test">
                                <div class="text-caption text-medium-emphasis mb-2" id="work-assessment-mode-label">Beurteilung</div>
                                <v-btn-toggle v-model="work_form.automation_enabled" mandatory color="primary" variant="outlined"
                                    :disabled="is_saving || workChecking || workExerciseBusy || assessmentLocked" aria-labelledby="work-assessment-mode-label" class="work-assessment-mode">
                                    <v-btn :value="false" prepend-icon="mdi-account-check-outline">Manuelle Beurteilung</v-btn>
                                    <v-btn :value="true" prepend-icon="mdi-brain">Automatische Beurteilung</v-btn>
                                </v-btn-toggle>
                                <div class="text-caption text-medium-emphasis mt-2 mb-3">
                                    {{ work_form.automation_enabled ? 'Beurteilungen importieren; Ordner, Abgaben und Versand verfolgen.' : 'Beurteilungen direkt in Schooltool eintragen.' }}
                                </div>
                            </template>
                            <v-date-input v-model="work_form.date_for_all_groups" label="Datum (für alle Gruppen)" />
                            <div class="d-flex flex-wrap ga-1 mt-1" v-if="nextDates.length">
                                <v-chip v-for="date in nextDates" :key="date.id" size="x-small" variant="outlined" class="cursor-pointer" @click="selectDate(date.date)">
                                    {{ formatDateWithWeekday(date.date) }}
                                </v-chip>
                            </div>
                            <v-textarea v-model="work_form.description" label="Beschreibung" rows="3" class="mt-4" />
                        </template>

                        <div v-else class="details-readonly">
                            <div class="details-readonly__row">
                                <div class="details-readonly__label">Datum</div>
                                <div class="details-readonly__value d-flex align-center ga-2">
                                    <v-icon size="18" color="primary">mdi-calendar</v-icon>
                                    <span>{{ work_form.date_for_all_groups ? formatDateWithWeekday(work_form.date_for_all_groups) : '—' }}</span>
                                </div>
                            </div>
                            <div class="details-readonly__row details-readonly__row--block">
                                <div class="details-readonly__label">Beschreibung</div>
                                <div class="details-readonly__value details-readonly__value--multiline">
                                    {{ work_form.description || '—' }}
                                </div>
                            </div>
                        </div>
                        <WorkFinalDeadline v-if="work_form.id" :key="work_form.id" class="mt-4"
                            :date="work_form.finish_until_date" :time="work_form.finish_until_time"
                            :color="workDeadlineColor(work_form, deadlineNow)" :disabled="assessmentLocked || is_saving"
                            :pending="finalDeadlinePending" :conflict="workDeadlineConflict" @change="applyFinalDeadline" />
                    </v-card>

                    <div v-show="work_form.id || creationReady" ref="workGrading" tabindex="-1"
                        :style="isEditingExistingDetails ? 'pointer-events:none; opacity:0.45' : ''">
                    <v-btn v-if="workEditorShowsWorkflow" size="small" min-height="44"
                        variant="text" prepend-icon="mdi-arrow-up" @click="focusWorkSection('workWorkflow')">Zum Ablauf</v-btn>

                    <div v-if="pending_group_work !== null" class="d-flex align-center ga-2 mt-2">
                        <div class="text-body-2">
                            {{ pending_group_work ? 'Beim Wechsel zur Gruppenarbeit gehen vorhandene Noten/Kommentare verloren.' : 'Beim Wechsel zur Einzelarbeit gehen vorhandene Gruppen und Noten/Kommentare verloren.' }}
                        </div>
                        <v-btn color="warning" flat tile @click="cancelGroupWorkChange">Abbruch</v-btn>
                        <v-btn color="success" flat tile @click="confirmGroupWorkChange">Wechseln</v-btn>
                    </div>

                    <div :style="pending_group_work !== null ? 'pointer-events:none; opacity:0.6' : ''">
                        <div v-if="work_form.is_group_work">
                            <v-card variant="outlined" class="pa-3 mb-3">
                                <div class="d-flex align-center flex-wrap ga-2 mb-2">
                                    <div class="text-caption text-medium-emphasis text-uppercase">Gruppen</div>
                                    <v-spacer />
                                    <WorkGroupOverviewPdf :work="savedWorkForTitle" :disabled="is_saving" />
                                    <v-chip size="x-small" variant="tonal" :color="assignedStudentsCount === totalCourseStudentsCount && totalCourseStudentsCount > 0 ? 'success' : 'default'">
                                        {{ assignedStudentsCount }} / {{ totalCourseStudentsCount }} Schüler:innen zugeordnet
                                    </v-chip>
                                </div>
                                <div class="d-flex flex-column ga-2">
                                    <div class="d-flex align-center ga-3 flex-wrap">
                                        <v-switch
                                            v-model="work_form.is_random_groups"
                                            :color="work_form.is_random_groups ? 'success' : ''"
                                            label="Gruppen zufällig erstellen"
                                            inset
                                            density="compact"
                                            hide-details
                                            class="ma-0 flex-grow-0 random-groups-switch" />
                                        <v-text-field
                                            v-model.number="work_form.group_size"
                                            type="number"
                                            min="2"
                                            label="Gruppengröße"
                                            density="compact"
                                            hide-details
                                            style="max-width: 160px" />
                                        <v-spacer />
                                        <v-btn
                                            v-if="work_form.is_random_groups && !pending_random_groups"
                                            color="primary"
                                            variant="tonal"
                                            size="small"
                                            :disabled="!work_form.group_size || work_form.group_size < 2"
                                            @click="requestRandomGroups">
                                            {{ work_form.groups?.length ? 'Neu erstellen' : 'Erstellen' }}
                                        </v-btn>
                                        <v-btn
                                            v-if="(!work_form.is_random_groups || !hasUnassignedStudents) && work_form.groups?.length"
                                            color="error"
                                            variant="tonal"
                                            size="small"
                                            prepend-icon="mdi-delete"
                                            @click="requestRemoveAllGroups">
                                            Alle Gruppen löschen
                                        </v-btn>
                                    </div>
                                    <div v-if="pending_random_groups" class="d-flex align-center ga-2 mt-2">
                                        <div class="text-body-2">
                                            Beim Neuerstellen der Gruppen gehen vorhandene Gruppen und Noten/Kommentare verloren.
                                        </div>
                                        <v-btn color="warning" flat tile @click="cancelRandomGroups">Abbruch</v-btn>
                                        <v-btn color="success" flat tile @click="confirmRandomGroups">Neu erstellen</v-btn>
                                    </div>
                                    <v-btn v-if="hasUnassignedStudents" color="primary" variant="tonal" size="small" @click="addGroup">Gruppe hinzufügen</v-btn>
                                </div>
                            </v-card>

                            <div class="group-card-grid mt-3">
                                <v-card
                                    v-for="(group, index) in work_form.groups"
                                    :key="`group-${index}`"
                                    variant="outlined"
                                    class="group-card-block pa-2">
                                    <v-alert
                                        v-if="groupSizeHint(group)"
                                        density="compact"
                                        variant="tonal"
                                        color="warning"
                                        icon="mdi-alert"
                                        class="text-caption py-1 mb-2">
                                        {{ groupSizeHint(group) }}
                                    </v-alert>
                                    <div class="d-flex align-center flex-wrap ga-2 w-100">
                                        <div class="text-caption text-medium-emphasis">Gruppe {{ index + 1 }}</div>
                                        <v-chip v-if="group.date" size="x-small" variant="tonal" :color="workDateColor(group.date)">
                                            {{ formatDate(group.date) }}
                                        </v-chip>
                                        <v-chip v-for="studentId in sortedGroupStudentIds(group)" :key="`g-${index}-s-${studentId}`" size="x-small" variant="tonal">
                                            {{ studentNameById(studentId) }}
                                        </v-chip>
                                        <v-spacer />
                                        <v-btn
                                            icon="mdi-pencil"
                                            size="x-small"
                                            color="primary"
                                            variant="tonal"
                                            title="Gruppe bearbeiten"
                                            @click="openGroupDialog(index)" />
                                        <v-btn
                                            icon="mdi-delete"
                                            size="x-small"
                                            color="error"
                                            variant="tonal"
                                            title="Gruppe löschen"
                                            @click.stop="requestRemoveGroup(index)" />
                                    </div>
                                    <div v-if="group.comment && group.comment.toString().trim()" class="text-caption text-medium-emphasis mt-1">
                                        {{ group.comment }}
                                    </div>
                                    <div class="group-grade-overview mt-2">
                                        <template v-if="group.use_individual_grades">
                                            <div class="d-flex align-center ga-2 mb-1">
                                                <v-chip size="x-small" color="secondary" variant="tonal">
                                                    Einzelwertung
                                                </v-chip>
                                            </div>
                                            <div class="group-grade-list">
                                                <div
                                                    v-for="row in groupStudentGradeRows(group)"
                                                    :key="`group-grade-${index}-${row.studentId}`"
                                                    class="group-grade-row">
                                                    <div class="d-flex align-center flex-wrap ga-2">
                                                        <div class="text-body-2 font-weight-medium group-grade-row__student">
                                                            {{ row.studentLabel }}
                                                        </div>
                                                        <v-chip
                                                            size="x-small"
                                                            :color="row.gradeValue ? 'success' : 'warning'"
                                                            :variant="row.gradeValue ? 'tonal' : 'outlined'">
                                                            {{ row.gradeLabel }}
                                                        </v-chip>
                                                    </div>
                                                    <div v-if="row.commentPreview" class="text-caption text-medium-emphasis group-grade-row__comment">
                                                        {{ row.commentPreview }}
                                                    </div>
                                                </div>
                                            </div>
                                        </template>
                                        <template v-else>
                                            <div class="d-flex flex-wrap align-center ga-1">
                                                <v-chip size="x-small" color="primary" variant="tonal">
                                                    Gruppenwertung
                                                </v-chip>
                                                <v-chip
                                                    size="x-small"
                                                    :color="sharedGroupGradeValue(group) ? 'success' : 'warning'"
                                                    :variant="sharedGroupGradeValue(group) ? 'tonal' : 'outlined'">
                                                    Note: {{ sharedGroupGradeLabel(group) }}
                                                </v-chip>
                                            </div>
                                        </template>
                                    </div>
                                </v-card>
                            </div>

                            <v-dialog v-model="pending_delete_all_groups" persistent max-width="440">
                                <v-card>
                                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                                        <v-icon size="20" color="error">mdi-alert</v-icon>
                                        Alle Gruppen löschen
                                    </v-card-title>
                                    <v-divider />
                                    <v-card-text>
                                        Sollen wirklich alle Gruppen gelöscht werden?
                                        Vorhandene Noten und Kommentare gehen dabei verloren.
                                    </v-card-text>
                                    <v-divider />
                                    <v-card-actions>
                                        <v-spacer />
                                        <v-btn color="warning" flat tile @click="cancelRemoveAllGroups">Abbruch</v-btn>
                                        <v-btn color="error" flat tile @click="confirmRemoveAllGroups">Löschen</v-btn>
                                    </v-card-actions>
                                </v-card>
                            </v-dialog>

                            <v-dialog :model-value="pending_delete_group_index !== null" persistent max-width="440">
                                <v-card>
                                    <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                                        <v-icon size="20" color="error">mdi-alert</v-icon>
                                        Gruppe löschen
                                    </v-card-title>
                                    <v-divider />
                                    <v-card-text>
                                        Soll Gruppe {{ pending_delete_group_index !== null ? pending_delete_group_index + 1 : '' }} wirklich gelöscht werden?
                                        Vorhandene Noten und Kommentare dieser Gruppe gehen dabei verloren.
                                    </v-card-text>
                                    <v-divider />
                                    <v-card-actions>
                                        <v-spacer />
                                        <v-btn color="warning" flat tile @click="cancelRemoveGroup">Abbruch</v-btn>
                                        <v-btn color="error" flat tile @click="confirmRemoveGroup">Löschen</v-btn>
                                    </v-card-actions>
                                </v-card>
                            </v-dialog>

                            <v-dialog v-model="group_dialog_open" persistent max-width="720">
                            <v-card v-if="group_dialog_index !== null && work_form.groups[group_dialog_index]">
                                <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                                    <v-icon size="20">mdi-account-group</v-icon>
                                    Gruppe {{ group_dialog_index + 1 }}
                                </v-card-title>
                                <v-divider />
                                <v-card-text>
                                    <div class="d-flex flex-column ga-2">
                                        <div class="d-flex flex-column ga-2">
                                            <div class="d-flex align-center ga-2">
                                                <div class="text-caption text-medium-emphasis">Schüler:innen</div>
                                                <v-spacer />
                                                <v-btn
                                                    :icon="group_dialog_add_students_open ? 'mdi-close' : 'mdi-plus'"
                                                    size="small"
                                                    color="primary"
                                                    variant="tonal"
                                                    :disabled="!availableStudentItems(group_dialog_index).length"
                                                    @click="toggleGroupStudentPicker" />
                                            </div>
                                            <div v-if="sortedGroupStudentIds(work_form.groups[group_dialog_index]).length" class="d-flex flex-wrap ga-2">
                                                <v-chip
                                                    v-for="studentId in sortedGroupStudentIds(work_form.groups[group_dialog_index])"
                                                    :key="`group-dialog-chip-${group_dialog_index}-${studentId}`"
                                                    size="small"
                                                    closable
                                                    @click:close="removeStudentFromGroup(group_dialog_index, studentId)">
                                                    {{ studentNameById(studentId) }}
                                                </v-chip>
                                            </div>
                                            <div v-else class="text-caption text-medium-emphasis">
                                                Noch keine Schüler:innen in dieser Gruppe.
                                            </div>
                                            <v-expand-transition>
                                                <div v-if="group_dialog_add_students_open" class="group-dialog-add-students">
                                                    <div class="text-caption text-medium-emphasis mb-2">Schüler:in hinzufügen</div>
                                                    <div class="d-flex flex-wrap ga-2">
                                                        <v-chip
                                                            v-for="student in availableStudentItems(group_dialog_index)"
                                                            :key="`group-dialog-student-${group_dialog_index}-${student.value}`"
                                                            size="small"
                                                            variant="tonal"
                                                            color="primary"
                                                            @click="addStudentToGroup(group_dialog_index, student.value)">
                                                            {{ student.title }}
                                                        </v-chip>
                                                    </div>
                                                </div>
                                            </v-expand-transition>
                                        </div>
                                        <v-date-input v-model="work_form.groups[group_dialog_index].date" label="Datum" />
                                        <v-switch
                                            v-model="work_form.groups[group_dialog_index].use_individual_grades"
                                            :color="work_form.groups[group_dialog_index].use_individual_grades ? 'success' : ''"
                                            label="Einzelnoten pro Schüler:in"
                                            inset />
                                        <div v-if="!work_form.groups[group_dialog_index].use_individual_grades" class="d-flex flex-column ga-2">
                                            <div class="text-caption text-medium-emphasis">Note (für alle)</div>
                                            <div class="d-flex flex-wrap ga-1 group-dialog-grade-chips">
                                                <v-chip
                                                    size="small"
                                                    :variant="work_form.groups[group_dialog_index].grade ? 'outlined' : 'flat'"
                                                    :color="work_form.groups[group_dialog_index].grade ? 'default' : 'success'"
                                                    @click="setGroupGrade(group_dialog_index, '')">
                                                    —
                                                </v-chip>
                                                <v-chip
                                                    v-for="grade in gradeItemsForType"
                                                    :key="`group-dialog-grade-${group_dialog_index}-${grade.value}`"
                                                    size="small"
                                                    :title="grade.title"
                                                    :variant="work_form.groups[group_dialog_index].grade === grade.value ? 'flat' : 'tonal'"
                                                    :color="work_form.groups[group_dialog_index].grade === grade.value ? 'success' : 'default'"
                                                    @click="setGroupGrade(group_dialog_index, grade.value)">
                                                    {{ grade.value }}
                                                </v-chip>
                                            </div>
                                        </div>
                                        <v-textarea
                                            v-model="work_form.groups[group_dialog_index].comment"
                                            :label="work_form.groups[group_dialog_index].use_individual_grades ? 'Kommentar (Gruppe)' : 'Kommentar (für alle)'"
                                            rows="2"
                                            :counter="2048"
                                            :maxlength="2048" />
                                        <div v-if="work_form.groups[group_dialog_index].use_individual_grades" class="d-flex flex-column ga-2">
                                            <v-card
                                                v-for="studentId in sortedGroupStudentIds(work_form.groups[group_dialog_index])"
                                                :key="`dlg-chip-${group_dialog_index}-${studentId}`"
                                                variant="outlined"
                                                class="pa-2 student-card-block"
                                                :class="studentBlockBackgroundClass(studentId)">
                                                <div class="d-flex align-center ga-2 flex-wrap">
                                                    <v-chip
                                                        v-if="studentObjectById(studentId) && studentClassValue(studentObjectById(studentId))"
                                                        size="x-small"
                                                        variant="tonal"
                                                        color="primary">
                                                        {{ studentClassValue(studentObjectById(studentId)) }}
                                                    </v-chip>
                                                <div class="text-body-2 font-weight-medium">
                                                    {{ studentNameById(studentId) }}
                                                </div>
                                                <WorkEvaluationPdf :work="work_form" :student-id="studentId" />
                                                <WorkDispatchStatus :work="work_form" :student-id="studentId" show-result-time />
                                                    <v-spacer />
                                                    <v-btn
                                                        size="x-small"
                                                        variant="tonal"
                                                        :color="getGroupStudentComment(work_form.groups[group_dialog_index], studentId) ? 'warning' : 'primary'"
                                                        icon="mdi-pencil"
                                                        @click="openCommentDialog(group_dialog_index, studentId)" />
                                                </div>
                                                <div class="d-flex flex-wrap ga-1 mt-2">
                                                    <v-chip
                                                        size="x-small"
                                                        :variant="getGroupStudentGrade(work_form.groups[group_dialog_index], studentId) ? 'outlined' : 'flat'"
                                                        :color="getGroupStudentGrade(work_form.groups[group_dialog_index], studentId) ? 'default' : 'success'"
                                                        @click="setStudentGrade(group_dialog_index, studentId, '')">
                                                        —
                                                    </v-chip>
                                                    <v-chip
                                                        v-for="grade in gradeItemsForType"
                                                        :key="`dlg-chip-grade-${group_dialog_index}-${studentId}-${grade.value}`"
                                                        size="x-small"
                                                        :variant="getGroupStudentGrade(work_form.groups[group_dialog_index], studentId) === grade.value ? 'flat' : 'tonal'"
                                                        :color="getGroupStudentGrade(work_form.groups[group_dialog_index], studentId) === grade.value ? 'success' : 'default'"
                                                        @click="setStudentGrade(group_dialog_index, studentId, grade.value)">
                                                        {{ grade.value }}
                                                    </v-chip>
                                                </div>
                                                <div v-if="getGroupStudentComment(work_form.groups[group_dialog_index], studentId)" class="text-caption text-medium-emphasis mt-1 student-comment-preview">
                                                    {{ getGroupStudentComment(work_form.groups[group_dialog_index], studentId).toString().trim() }}
                                                </div>
                                            </v-card>
                                        </div>
                                    </div>
                                </v-card-text>
                                <v-divider />
                                <v-card-actions class="px-4 py-3">
                                    <v-spacer />
                                    <v-btn color="primary" variant="flat" @click="closeGroupDialog">Schließen</v-btn>
                                </v-card-actions>
                            </v-card>
                            </v-dialog>
                        </div>
                        <div v-else>
                            <div class="d-flex flex-wrap align-center ga-2 mt-2 mb-2">
                                <div class="text-caption text-medium-emphasis">Sortierung Schüler:innen</div>
                                <span class="text-caption">Nachname, Vorname</span>
                            </div>
                            <div class="d-flex align-center justify-space-between ga-2">
                                <div class="d-flex align-center ga-2">
                                    <v-btn
                                        size="x-small"
                                        :variant="show_bulk_action ? 'flat' : 'outlined'"
                                        :color="show_bulk_action ? 'warning' : 'primary'"
                                        :disabled="!(work_form.groups || []).length"
                                        @click="toggleBulkAction">
                                        {{ show_bulk_action ? 'Sammelaktion schließen' : 'Sammelaktion' }}
                                    </v-btn>
                                    <v-btn
                                        v-if="selectedTypeSupportsPoints"
                                        size="x-small"
                                        :variant="show_points_grading_view ? 'flat' : 'outlined'"
                                        :color="show_points_grading_view ? 'success' : 'primary'"
                                        @click="togglePointsGradingView">
                                        {{ show_points_grading_view ? 'Punkte schließen' : 'Punkte' }}
                                    </v-btn>
                                </div>
                            </div>
                            <!-- Bulk action panel -->
                            <v-card v-if="show_bulk_action" variant="outlined" class="mt-3 pa-3">
                                <div class="text-caption text-medium-emphasis mb-2">Note und/oder Kommentar für mehrere Schüler:innen setzen</div>
                                <div class="d-flex flex-column ga-2">
                                    <div class="d-flex flex-column ga-1">
                                        <div class="text-caption text-medium-emphasis">Note</div>
                                        <div class="d-flex flex-wrap ga-1">
                                            <v-chip
                                                size="small"
                                                :variant="bulk_grade ? 'outlined' : 'flat'"
                                                :color="bulk_grade ? 'default' : 'success'"
                                                @click="bulk_grade = null">
                                                —
                                            </v-chip>
                                            <v-chip
                                                v-for="grade in gradeItemsForType"
                                                :key="`bulk-grade-${grade.value}`"
                                                size="small"
                                                :title="grade.title"
                                                :variant="bulk_grade === grade.value ? 'flat' : 'tonal'"
                                                :color="bulk_grade === grade.value ? 'success' : 'default'"
                                                @click="bulk_grade = grade.value">
                                                {{ grade.value }}
                                            </v-chip>
                                        </div>
                                    </div>
                                    <v-textarea
                                        v-model="bulk_comment"
                                        label="Kommentar"
                                        density="compact"
                                        hide-details
                                        rows="2"
                                        :maxlength="2048" />
                                    <div class="d-flex align-center justify-space-between mt-2">
                                        <div class="d-flex align-center ga-2">
                                            <v-btn size="small" variant="text" @click="selectAllStudents">Alle auswählen</v-btn>
                                            <v-btn size="small" variant="text" @click="deselectAllStudents">Keine auswählen</v-btn>
                                        </div>
                                        <v-btn
                                            size="small"
                                            color="primary"
                                            variant="tonal"
                                            :loading="is_applying_bulk_action"
                                            :disabled="is_applying_bulk_action || (!bulk_grade && !bulk_comment)"
                                            @click="applyBulkAction">
                                            {{ is_applying_bulk_action ? 'Wird angewendet...' : (selected_student_ids.length ? `Auf ${selected_student_ids.length} Schüler:in(nen) anwenden` : 'Auf alle anwenden') }}
                                        </v-btn>
                                    </div>
                                </div>
                            </v-card>
                            <div v-if="show_points_grading_view" class="mt-3 student-card-grid">
                                <v-card
                                    v-for="row in pointsViewRows"
                                    :key="`points-${row.groupIndex}-${row.studentId}`"
                                    variant="outlined"
                                    class="pa-3 student-card-block"
                                    :class="studentBlockBackgroundClass(row.studentId)">
                                    <div class="d-flex align-center ga-2 flex-wrap">
                                        <v-chip v-if="row.classLabel" size="x-small" variant="tonal" color="primary">
                                            {{ row.classLabel }}
                                        </v-chip>
                                        <div class="text-body-2 font-weight-medium">
                                            {{ row.studentLabel }}
                                        </div>
                                        <WorkEvaluationPdf :work="work_form" :student-id="row.studentId" />
                                        <WorkDispatchStatus :work="work_form" :student-id="row.studentId" show-result-time />
                                        <v-spacer />
                                        <v-chip
                                            size="x-small"
                                            :color="row.gradeValue ? 'success' : 'default'"
                                            :variant="row.gradeValue ? 'flat' : 'outlined'">
                                            {{ row.gradeValue || 'Keine Note' }}
                                        </v-chip>
                                    </div>
                                    <div class="d-flex flex-wrap align-start ga-3 mt-3">
                                        <v-text-field
                                            :model-value="row.pointsValue"
                                            label="Punkte"
                                            density="compact"
                                            hide-details
                                            inputmode="decimal"
                                            style="width: 160px; flex: 0 0 160px"
                                            @update:model-value="setStudentPoints(row.groupIndex, row.studentId, $event)" />
                                        <v-textarea
                                            :model-value="row.commentValue"
                                            label="Kommentar"
                                            density="compact"
                                            hide-details
                                            rows="2"
                                            auto-grow
                                            :maxlength="2048"
                                            style="min-width: 240px; flex: 1 1 240px"
                                            @update:model-value="setStudentComment(row.groupIndex, row.studentId, $event)" />
                                    </div>
                                </v-card>
                            </div>
                            <!-- Chip grading view -->
                            <div v-else class="mt-3 student-card-grid">
                                <v-card
                                    v-for="row in chipViewRows"
                                    :key="`chip-${row.groupIndex}-${row.studentId}`"
                                    variant="outlined"
                                    class="pa-2 student-card-block"
                                    :class="studentBlockBackgroundClass(row.studentId)">
                                    <div class="d-flex align-center ga-2 flex-wrap">
                                        <v-checkbox
                                            v-if="show_bulk_action"
                                            v-model="selected_student_ids"
                                            :value="row.studentId"
                                            density="compact"
                                            hide-details
                                            class="flex-grow-0 ma-0" />
                                        <v-chip v-if="row.classLabel" size="x-small" variant="tonal" color="primary">
                                            {{ row.classLabel }}
                                        </v-chip>
                                        <div class="text-body-2 font-weight-medium">
                                            {{ row.studentLabel }}
                                        </div>
                                        <WorkEvaluationPdf :work="work_form" :student-id="row.studentId" />
                                        <WorkDispatchStatus :work="work_form" :student-id="row.studentId" show-result-time />
                                        <v-spacer />
                                        <v-btn
                                            size="x-small"
                                            variant="tonal"
                                            :color="row.commentValue ? 'warning' : 'primary'"
                                            icon="mdi-pencil"
                                            @click="openCommentDialog(row.groupIndex, row.studentId)" />
                                    </div>
                                    <div class="d-flex flex-wrap ga-1 mt-2">
                                        <v-chip
                                            size="x-small"
                                            :variant="row.gradeValue ? 'outlined' : 'flat'"
                                            :color="row.gradeValue ? 'default' : 'success'"
                                            @click="setStudentGrade(row.groupIndex, row.studentId, '')">
                                            —
                                        </v-chip>
                                        <v-chip
                                            v-for="grade in gradeItemsForType"
                                            :key="`chip-grade-${row.groupIndex}-${row.studentId}-${grade.value}`"
                                            size="x-small"
                                            :variant="row.gradeValue === grade.value ? 'flat' : 'tonal'"
                                            :color="row.gradeValue === grade.value ? 'success' : 'default'"
                                            @click="setStudentGrade(row.groupIndex, row.studentId, grade.value)">
                                            {{ grade.value }}
                                        </v-chip>
                                    </div>
                                    <div v-if="row.commentPreview" class="text-caption text-medium-emphasis mt-1 student-comment-preview">
                                        {{ row.commentPreview }}
                                    </div>
                                </v-card>
                            </div>
                        </div>

                        <div v-if="work_form.id" class="d-flex flex-row flex-wrap align-center justify-space-between ga-2 mt-4">
                            <v-btn color="warning" flat tile @click="abortEdit" :disabled="is_saving || is_deleting_work || workChecking || workExerciseBusy">Abbruch</v-btn>
                            <div class="d-flex flex-wrap justify-end ga-2">
                                <v-btn v-if="work_form.id" data-testid="work-dialog-delete" color="error" variant="text"
                                    prepend-icon="mdi-delete" :disabled="assessmentLocked || is_saving || is_deleting_work || workChecking || workExerciseBusy || Boolean(completionSavingId)"
                                    @click="openDeleteWorkDialog(work_form)">Arbeit löschen</v-btn>
                                <v-btn color="primary" flat tile @click="saveWork(true)" :disabled="!canSaveWork" :loading="is_saving">Speichern</v-btn>
                                <v-btn color="success" flat tile @click="saveWork(false)" :disabled="!canSaveWork" prepend-icon="mdi-content-save">Ende</v-btn>
                            </div>
                        </div>
                    </div>
                    </div>
                </v-card-text>
            </v-form>
        </v-card>

        <WorkEvaluationImport ref="evaluationImport" @imported="evaluationImported" @deadline-updated="importDeadlineUpdated" />
        <WorkDropboxLink ref="moduleLink" :course-id="selected_course?.id" @linked="handshakeLinked" @portal-target-saved="workflowWorkSaved" />
        <v-dialog v-model="delete_work_dialog.open" persistent max-width="460">
            <v-card data-testid="work-delete-confirmation">
                <v-card-title class="text-subtitle-1 font-weight-bold">Arbeit löschen</v-card-title>
                <v-card-text>
                    Die Arbeit <strong>{{ delete_work_dialog.work?.title || delete_work_dialog.work?.type || 'Arbeit' }}</strong> und ihre verknüpften Einträge wirklich löschen?
                    <div class="mt-2 text-caption">Sind alle Zuordnungen sicher, werden Prüfungsordner in Dropbox und Online-MC-Tests mit ihren Ergebnissen ebenfalls gelöscht. Sind Zuordnungen unklar oder gemeinsam genutzt oder kann Dropbox vor Beginn nicht geprüft werden, wird die Arbeit gelöscht und die Prüfungsordner und MC-Tests bleiben erhalten.</div>
                    <WorkCheckProgress v-if="workDeleteProgress" :state="workDeleteProgress" deletion />
                </v-card-text>
                <v-card-actions class="flex-wrap justify-end ga-2">
                    <v-btn data-testid="work-delete-cancel" :disabled="is_deleting_work" variant="text" @click="closeDeleteWorkDialog">Abbrechen</v-btn>
                    <v-btn data-testid="work-delete-confirm" color="error" :loading="is_deleting_work" :disabled="is_deleting_work || Boolean(assessmentActivity(delete_work_dialog.work))"
                        variant="flat" @click="deleteWork(delete_work_dialog.work)">Endgültig löschen</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="comment_dialog_open" persistent max-width="620">
            <v-card>
                <v-card-title class="text-subtitle-1 d-flex align-center ga-2">
                    <v-icon size="18">mdi-pencil</v-icon>
                    Kommentar bearbeiten
                    <v-spacer />
                    <v-chip v-if="commentDialogStudentLabel" size="x-small" variant="tonal" color="primary">
                        {{ commentDialogStudentLabel }}
                    </v-chip>
                </v-card-title>
                <v-divider />
                <v-card-text>
                    <v-textarea
                        v-model="comment_dialog_value"
                        label="Kommentar"
                        rows="4"
                        auto-grow
                        :counter="2048"
                        :maxlength="2048" />
                </v-card-text>
                <v-divider />
                <v-card-actions>
                    <v-btn color="warning" variant="tonal" @click="closeCommentDialog">Abbruch</v-btn>
                    <v-spacer />
                    <v-btn color="success" variant="tonal" @click="saveCommentDialog">Speichern</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <WorkQueueProgress v-for="work in backgroundAssessmentWorks" :key="work.id" :work="work"
            :user-id="config?.user?.id" monitor-only />
    </ItsGridBox>
</template>

<script>
import { comparePersonNames } from '@/helpers/personNames'
import { teachingSemesterCount } from '@/helpers/teachingSemester'
import { mapWritableState } from 'pinia'
import { parseLocalDate, formatViennaDateTime, workDeadlineColor } from '@/helpers/date'
import { requiresWorkMaximumPlus, workMaximumPlusError } from '@/helpers/teachingWorkMaximum'
import { useAdminStore } from '@/stores/admin/AdminStore'
import { useCourseStore } from '@/stores/admin/teaching/CourseStore'
import { useCourseWorkStore } from '@/stores/admin/teaching/CourseWorkStore'
import { useTeachingStore } from '@/stores/admin/teaching/TeachingStore'
import { useNotificationStore } from '@/stores/spa/NotificationStore'
import ItsGridBox from '@/pages/components/ItsGridBox.vue'
import WorkEvaluationImport from './WorkEvaluationImport.vue'
import WorkImportActions from './WorkImportActions.vue'
import WorkExerciseExport from './WorkExerciseExport.vue'
import WorkCheckProgress from './WorkCheckProgress.vue'
import WorkDropboxLink from './WorkDropboxLink.vue'
import WorkTitleEditor from './WorkTitleEditor.vue'
import { canEditWorkTitle } from '@/helpers/workTitlePermission'
import WorkCreationModule from './WorkCreationModule.vue'
import { clearWorkCreation, pendingWorkCreation, workCreationRequest } from '@/helpers/workCreationReceipt'
import WorkEvaluationPdf from './WorkEvaluationPdf.vue'
import WorkGroupOverviewPdf from './WorkGroupOverviewPdf.vue'
import WorkDispatchLog from './WorkDispatchLog.vue'
import WorkDispatchStatus from './WorkDispatchStatus.vue'
import WorkCellStatus from './WorkCellStatus.vue'
import WorkAiExport from './WorkAiExport.vue'
import WorkFinalDeadline from './WorkFinalDeadline.vue'
import WorkContextCopy from './WorkContextCopy.vue'
import { assessmentActivityLabel, forgetAssessmentRun, workAssessmentActivity } from '@/helpers/workAssessmentRun'
import WorkQueueProgress from './WorkQueueProgress.vue'
import WorkWorkflowOverview from './WorkWorkflowOverview.vue'
import WorkSubmissionMethod from './WorkSubmissionMethod.vue'
import WorkGradeVisibility from './WorkGradeVisibility.vue'
import WorkCompletionToggle from './WorkCompletionToggle.vue'
import WorkCreationProgress from './WorkCreationProgress.vue'
import WorkSimulationBadge from './WorkSimulationBadge.vue'
import { manualWorkStatusLabel, workCompletedLabel, workHasProgress, workManualCompletionFields, workWorkflowProgress } from '@/helpers/workProgress'
import { workMarkedComplete } from '@/helpers/workCellStatus'
import { workAutomationEnabled, workUsesDropboxAssessment } from '@/helpers/workAutomation'
import { networkTestStatusLabel } from '@/pages/admin/teachingTools/networkTestDisplay'
import { loadWorkFolderOverview, workDropboxKey, workDropboxStates, workExerciseCheck } from '@/helpers/workDropbox'
import { isInitialWork, showWorkAssessedStatus, workConnectionLabel, workNeedsPreparation, workPreparationLabel } from '@/helpers/workOverview'

export default {
    components: { ItsGridBox, WorkAiExport, WorkEvaluationImport, WorkImportActions, WorkExerciseExport, WorkCheckProgress, WorkDropboxLink, WorkTitleEditor, WorkCreationModule, WorkEvaluationPdf, WorkGroupOverviewPdf, WorkDispatchLog, WorkDispatchStatus, WorkCellStatus, WorkFinalDeadline, WorkContextCopy, WorkWorkflowOverview, WorkSubmissionMethod, WorkGradeVisibility, WorkCompletionToggle, WorkQueueProgress, WorkCreationProgress, WorkSimulationBadge },
    props: { v4Layout: Boolean },

    async beforeMount() {
        this.adminStore = useAdminStore()
        this.courseStore = useCourseStore()
        this.courseWorkStore = useCourseWorkStore()
        this.teachingStore = useTeachingStore()
        if (!this.teachingStore.settings) {
            await this.teachingStore.loadSettings()
        }
        this.activeSemester = this.config?.user?.teaching_active_semester || 1
        await this.refreshWorks()
        this.openWorkFromRouteQuery()
    },

    unmounted() {
        clearInterval(this.deadlineClockInterval)
        this.courseWorkStore.clearWorks()
    },
    mounted() {
        this.deadlineClockInterval = setInterval(() => {
            this.deadlineNow = Date.now()
            this.courseWorkStore.refreshResultMailEvidence(this.selected_course?.id, this.deadlineNow)
        }, 15000)
    },

    data() {
        return {
            adminStore: null,
            courseStore: null,
            courseWorkStore: null,
            teachingStore: null,
            activeSemester: null,
            is_valid: false,
            delete_work_dialog: { open: false, work: null },
            is_deleting_work: false,
            workDeleteProgress: null,
            work_form: this.emptyWorkForm(),
            is_initializing_form: false,
            pending_group_work: null,
            group_work_switch_key: 0,
            pending_random_groups: false,
            pending_delete_group_index: null,
            pending_delete_all_groups: false,
            show_bulk_action: false,
            bulk_grade: null,
            bulk_comment: '',
            selected_student_ids: [],
            is_applying_bulk_action: false,
            students_sort_mode: 'last_name_first_name',
            details_editable: false,
            details_snapshot: null,
            creationReady: false,
            handshakePendingCreation: null,
            handshakeAwaitingLink: false,
            creatingWork: false,
            handshakeInlineStarted: false,
            handshakeNotice: '',
            group_dialog_open: false,
            group_dialog_index: null,
            group_dialog_add_students_open: false,
            show_points_grading_view: false,
            comment_dialog_open: false,
            comment_dialog_group_index: null,
            comment_dialog_student_id: null,
            comment_dialog_value: '',
            is_saving: false,
            workDeadlineConflict: null,
            workChecking: false,
            workExerciseBusy: false,
            workExerciseStatus: null,
            workflowSelectedDate: null,
            workflowProgressCheck: null,
            is_changing_group_work_mode: false,
            work_folder_errors: {},
            deadlineNow: Date.now(),
            deadlineClockInterval: null,
        }
    },

    computed: {
        workListRows() {
            return this.filteredCourseWorks.map(work => {
                const { workflowLabel, assessed, completed } = this.workListWorkflow(work)
                return { work, workflowLabel, completed, assessed,
                    positive: completed || workflowLabel === 'Versandbereit' }
            })
        },
        workEditorShowsWorkflow() {
            return Boolean(this.savedWorkForTitle) && !this.creatingWork && !this.handshakeAwaitingLink
                && (Boolean(this.savedWorkForTitle.network_test)
                    || (workAutomationEnabled(this.work_form) && workUsesDropboxAssessment(this.savedWorkForTitle)))
        },
        backgroundAssessmentWorks() {
            const workflowActive = ['edit_course_work', 'new_course_work'].includes(this.action) && this.workEditorShowsWorkflow
            const foregroundWorkId = workflowActive && !this.savedWorkForTitle.network_test ? this.savedWorkForTitle.id : null
            return (this.courseWorks ?? []).filter(work => work.id !== foregroundWorkId && this.assessmentActivity(work))
        },
        assessmentLocked() {
            return Boolean(this.assessmentActivity(this.savedWorkForTitle))
        },
        finalDeadlinePending() {
            const expected = this.work_form.expected_final_deadline
            return Boolean(expected) && ((this.normalizeDateString(this.work_form.finish_until_date) || null) !== expected.date
                || (this.work_form.finish_until_time || null) !== expected.time)
        },
        savedWorkForTitle() {
            return this.courseWorks.find(item => String(item.id) === String(this.work_form.id)
                && String(item.teaching_course_id) === String(this.selected_course?.id)) || null
        },
        workflowDates() {
            const work = this.savedWorkForTitle
            const commonDate = this.normalizeDateString(work?.date_for_all_groups)
            const dates = [...new Set((work?.groups || []).map(group => this.normalizeDateString(group.date) || commonDate).filter(Boolean))]
            if (!dates.length && commonDate) dates.push(commonDate)
            return dates.sort().map(date => ({ title: date.split('-').reverse().join('.'), value: date }))
        },
        workflowDate() {
            return this.workflowDates.some(date => date.value === this.workflowSelectedDate)
                ? this.workflowSelectedDate : this.workflowDates[0]?.value || ''
        },
        workflowAssessment() {
            const work = this.savedWorkForTitle
            if (!work) return null
            const userId = this.config?.user?.id
            const date = this.workflowDate
            const state = this.workExerciseStatus
            const current = state && state.userId === userId && String(state.workId) === String(work.id)
                && String(state.courseId) === String(work.teaching_course_id) && state.date === date ? state : null
            const checked = workExerciseCheck(workDropboxKey(userId, work), work, date)
            if (current && (current.status === 'checking' || !checked
                || (Date.parse(current.checkedAt) || 0) >= (Date.parse(checked.checkedAt) || 0))) return current
            if (!checked) return null
            const exercise = checked.data?.exercise
            return { userId, workId: work.id, courseId: work.teaching_course_id, date, status: checked.status, folder: checked.folder,
                preparation: exercise?.preparation, assignmentStatus: exercise?.assignment_status, emailPreparation: exercise?.email_preparation,
                emailDispatch: exercise?.email_dispatch, deletionPending: exercise?.deletion_pending, checkedAt: checked.checkedAt }
        },
        workflowLastCheck() {
            const assessment = this.workflowAssessment
            const key = workDropboxKey(this.config?.user?.id, this.savedWorkForTitle)
            const progress = key && this.workflowProgressCheck?.checkKey === key ? this.workflowProgressCheck : null
            const candidates = [assessment && { checkedAt: assessment.checkedAt, completed: assessment.status !== 'unknown' }, progress]
                .filter(check => Number.isFinite(Date.parse(check?.checkedAt)))
                .sort((first, second) => Date.parse(second.checkedAt) - Date.parse(first.checkedAt))
            if (!candidates.length) return ''
            const latest = candidates[0]
            return `${formatViennaDateTime(latest.checkedAt)}${latest.completed ? '' : ' (Prüfung nicht abgeschlossen)'}`
        },
        workFolderRequests() {
            return (this.filteredCourseWorks || []).map(work => ({
                work,
                key: workDropboxKey(this.config?.user?.id, work),
            }))
        },
        ...mapWritableState(useAdminStore, ['action', 'action_2', 'config']),
        ...mapWritableState(useCourseStore, ['selected_course', 'selected_course_student', 'show_students', 'show_infos', 'show_dates', 'show_works']),
        ...mapWritableState(useCourseWorkStore, ['courseWorks', 'selected_courseWork', 'completionSavingId']),
        ...mapWritableState(useTeachingStore, ['settings']),
        selectedCourseClasses() {
            if (!this.selected_course?.classes?.length) return ''
            if (typeof this.selected_course.classes === 'string') {
                return this.selected_course.classes.replace(/,/g, ', ')
            }
            return this.selected_course.classes.join(', ')
        },
        selectedCourseSchema() {
            const courseSchema = this.selected_course?.teacher_teaching_schema
            if (courseSchema?.id) {
                return courseSchema
            }

            const schemaId = this.selected_course?.teaching_schema_id
            return schemaId ? this.teachingStore?.schemaById(schemaId) : null
        },
        teachingWorks() {
            if (this.selected_course?.teaching_entry_area?.id) {
                return (this.selected_course.teaching_entry_area.entry_definitions || []).filter((entry) => entry.category === 'Benotung')
            }
            return this.selectedCourseSchema?.works || []
        },
        activeCourseStudents() {
            const list = this.selected_course?.students_info || []
            const seen = new Set()
            return list.filter((student) => {
                if (!student?.id) return false
                if (this.isStudentInactive(student)) return false
                const key = String(student.id)
                if (seen.has(key)) return false
                seen.add(key)
                return true
            })
        },
        hasStudents() {
            return this.activeCourseStudents.length > 0
        },
        semesterCount() {
            return teachingSemesterCount(this.selected_course, this.selectedCourseSchema)
        },
        sem2StartDate() {
            const raw = this.config?.selected_schoolyear?.sem_2_start || this.config?.user?.teaching_count_for_semester_2_date || null
            return this.normalizeDateString(raw) || null
        },
        filteredCourseWorks() {
            if (this.semesterCount === 1) return this.courseWorks || []
            const semester = this.activeSemester
            if (!semester || semester === 3) return this.courseWorks || []
            if (!this.sem2StartDate) return this.courseWorks || []
            return (this.courseWorks || []).filter((work) => {
                if (!work.date_for_all_groups) return true
                if (semester === 1) return work.date_for_all_groups < this.sem2StartDate
                if (semester === 2) return work.date_for_all_groups >= this.sem2StartDate
                return true
            })
        },
        workTypeItems() {
            return this.teachingWorks.map((work) => ({
                title: `${work.short_name} - ${work.name}`,
                value: work.short_name,
            }))
        },
        gradeItemsForType() {
            const selectedType = this.work_form.type
            if (!selectedType) return []
            const work = this.teachingWorks.find((w) => w.short_name === selectedType)
            const grades = work?.grades || []
            return grades.map((grade) => ({
                title: grade.name ? `${grade.grade} (${grade.name})` : grade.grade,
                value: grade.grade,
            }))
        },
        selectedTypeWork() {
            return this.workConfigForType(this.work_form.type)
        },
        hasSelectedWorkType() {
            return !!this.selectedTypeWork
        },
        workRequiresMaximumPlus() {
            return requiresWorkMaximumPlus(this.selected_course, this.work_form.type)
        },
        workMaximumError() {
            return requiresWorkMaximumPlus(this.selected_course, this.work_form.type) ? workMaximumPlusError(this.work_form.maximum_plus) : ''
        },
        canSaveWork() {
            return !this.assessmentLocked && !this.completionSavingId && !this.is_saving && !this.is_deleting_work
                && !this.workChecking && !this.workExerciseBusy && !this.handshakeAwaitingLink && !this.isEditingExistingDetails
                && this.hasSelectedWorkType && !this.workMaximumError
                && (Boolean(this.work_form.id) || this.creationReady)
        },
        canChangeGroupWorkMode() {
            return this.action === 'new_course_work' && !this.work_form.id
        },
        workModeLabel() {
            return this.work_form.is_group_work ? 'Gruppenarbeit' : 'Einzelarbeit'
        },
        workModeIcon() {
            return this.work_form.is_group_work ? 'mdi-account-group' : 'mdi-account'
        },
        workModeColor() {
            return this.work_form.is_group_work ? 'success' : 'primary'
        },
        selectedTypeSupportsPoints() {
            if (this.work_form.is_group_work) return false
            return this.workSupportsPoints(this.selectedTypeWork)
        },
        studentItems() {
            return this.activeCourseStudents
                .map((student) => ({
                    title: this.studentLabel(student),
                    value: student.id,
                    _class: (student.schoolclass || student.class || '').toString(),
                    _last: (student.last_name || '').toString(),
                    _first: (student.first_name || '').toString(),
                }))
                .sort((a, b) => this.compareStudentsBySelectedSort(a, b))
        },
        nextDates() {
            const dates = this.selected_course?.course_dates || []
            if (!dates.length) return []

            const today = new Date()
            today.setHours(0, 0, 0, 0)

            return dates
                .map((d) => ({
                    ...d,
                    _dateObj: parseLocalDate(d.date),
                }))
                .filter((d) => !isNaN(d._dateObj.getTime()) && d._dateObj >= today)
                .sort((a, b) => a._dateObj - b._dateObj)
                .slice(0, 3)
        },
        isEditingExistingDetails() {
            return this.action === 'edit_course_work' && this.details_editable
        },
        chipViewRows() {
            if (this.work_form.is_group_work) return []
            const byId = new Map(this.activeCourseStudents.map((student) => [String(student.id), student]))
            const rows = []

            ;(this.work_form.groups || []).forEach((group, groupIndex) => {
                this.sortedGroupStudentIds(group).forEach((studentId) => {
                    const student = byId.get(String(studentId))
                    if (!student) return
                    const gradeValue = this.getGroupStudentGrade(group, studentId)
                    const commentValue = this.getGroupStudentComment(group, studentId)
                    const commentPreview = (commentValue || '').toString().trim()
                    rows.push({
                        groupIndex,
                        studentId,
                        student,
                        classLabel: this.studentClassValue(student),
                        studentLabel: this.studentLabel(student),
                        gradeValue,
                        commentValue,
                        commentPreview,
                    })
                })
            })

            return rows.sort((a, b) => this.compareStudentsBySelectedSort(a.student, b.student))
        },
        pointsViewRows() {
            if (this.work_form.is_group_work || !this.selectedTypeSupportsPoints) return []
            const byId = new Map(this.activeCourseStudents.map((student) => [String(student.id), student]))
            const rows = []

            ;(this.work_form.groups || []).forEach((group, groupIndex) => {
                this.sortedGroupStudentIds(group).forEach((studentId) => {
                    const student = byId.get(String(studentId))
                    if (!student) return
                    rows.push({
                        groupIndex,
                        studentId,
                        student,
                        classLabel: this.studentClassValue(student),
                        studentLabel: this.studentLabel(student),
                        pointsValue: this.getGroupStudentPoints(group, studentId),
                        commentValue: this.getGroupStudentComment(group, studentId),
                        gradeValue: this.getGroupStudentGrade(group, studentId),
                    })
                })
            })

            return rows.sort((a, b) => this.compareStudentsBySelectedSort(a.student, b.student))
        },
        commentDialogStudentLabel() {
            if (this.comment_dialog_student_id == null) return ''
            return this.studentNameById(this.comment_dialog_student_id)
        },
        hasUnassignedStudents() {
            const allStudentIds = this.activeCourseStudents.map((s) => String(s.id))
            const assignedIds = new Set()
            ;(this.work_form.groups || []).forEach((group) => {
                ;(group.student_ids || []).forEach((id) => assignedIds.add(String(id)))
            })
            return allStudentIds.some((id) => !assignedIds.has(id))
        },
        assignedStudentsCount() {
            const allIds = new Set(this.activeCourseStudents.map((s) => String(s.id)))
            const assigned = new Set()
            ;(this.work_form.groups || []).forEach((group) => {
                ;(group.student_ids || []).forEach((id) => {
                    const key = String(id)
                    if (allIds.has(key)) assigned.add(key)
                })
            })
            return assigned.size
        },
        totalCourseStudentsCount() {
            return this.activeCourseStudents.length
        },
    },

    watch: {
        workFolderRequests: {
            immediate: true,
            handler(requests) {
                for (const { key, work } of requests) {
                    if (!key) continue
                    const date = !work.network_test && workNeedsPreparation(work, workDropboxStates.get(key)) ? work.date_for_all_groups || '' : null
                    loadWorkFolderOverview(key, work, date).then(() => {
                        delete this.work_folder_errors[key]
                    }).catch(() => {
                        this.work_folder_errors[key] = true
                    })
                }
            },
        },
        activeSemester(val) {
            if (val !== this.config?.user?.teaching_active_semester) {
                this.teachingStore.saveActiveSemester(val)
            }
        },
        'config.user.teaching_active_semester'(val) {
            if (val) this.activeSemester = val
        },
        selected_course: {
            async handler() {
                await this.refreshWorks()
                this.openWorkFromRouteQuery()
            },
            deep: true,
        },
        selected_courseWork: {
            handler(work) {
                if (!work?.id) return
                if (this.selected_course?.id && work.teaching_course_id !== this.selected_course.id) return
                if (this.action === 'edit_course_work' && this.work_form?.id === work.id) return
                this.editWork(work)
            },
            deep: false,
        },
        '$route.query.work'() {
            this.openWorkFromRouteQuery()
        },
        'work_form.date_for_all_groups'(val) {
            if (val && val instanceof Date) {
                this.work_form.date_for_all_groups = this.toDateString(val)
                return
            }
            // Don't update group dates during form initialization (e.g., when loading for edit)
            if (this.is_initializing_form) return
            const normalizedDate = this.normalizeDateString(val)
            if (normalizedDate && !this.normalizeDateString(this.work_form.finish_until_date)) {
                this.work_form.finish_until_date = normalizedDate
            }
            // Update all group dates when the main date changes
            if (val && this.work_form.groups?.length) {
                this.work_form.groups.forEach((group) => {
                    group.date = val
                })
            }
        },
        'work_form.finish_until_date'(val) {
            if (val && val instanceof Date) {
                this.work_form.finish_until_date = this.toDateString(val)
            }
        },
        'work_form.is_group_work'(val, oldVal) {
            if (this.is_initializing_form || this.is_changing_group_work_mode) return
            this.syncGroupWorkModeState(this.toBoolean(val), this.toBoolean(oldVal))
        },
        'work_form.type'() {
            if (!this.selectedTypeSupportsPoints) {
                this.show_points_grading_view = false
            }
        },
        students_sort_mode() {
            if (this.work_form?.is_group_work) return
            this.work_form.groups = this.sortGroupsByStudent(this.work_form.groups || [])
        },
    },

    methods: {
        assessmentActivity(work) {
            return workAssessmentActivity(this.config?.user?.id, work)
        },
        assessmentLabel(work) {
            return assessmentActivityLabel(this.assessmentActivity(work))
        },
        workDropboxKey,
        rememberWorkflowCheck(check) {
            const key = workDropboxKey(this.config?.user?.id, this.savedWorkForTitle)
            if (key && check?.checkKey === key) this.workflowProgressCheck = check
        },
        workflowWorkSaved(work, current = this.savedWorkForTitle) {
            if (!work?.id || String(work.id) !== String(current?.id) || String(work.teaching_course_id) !== String(current?.teaching_course_id)) return
            const index = this.courseWorks.indexOf(current)
            if (index >= 0) this.courseWorks.splice(index, 1, work)
            if (String(this.selected_courseWork?.id) === String(work.id)) this.selected_courseWork = work
            if (String(this.work_form.id) === String(work.id)) this.work_form.status = work.status
        },
        focusWorkSection(section) {
            const target = this.$refs[section]
            target?.focus({ preventScroll: true })
            target?.scrollIntoView?.({ block: 'start' })
        },
        applyFinalDeadline({ date, time }) {
            if (this.assessmentLocked) return
            if (this.is_saving) return
            this.work_form.finish_until_date = this.normalizeDateString(date) || null
            this.work_form.finish_until_time = time
        },
        canEditWorkTitle,
        workHasProgress,
        workAutomationEnabled,
        workUsesDropboxAssessment,
        formatImportDate: formatViennaDateTime,
        openLink(work, options = {}) {
            const savedWork = this.courseWorks.find(item => String(item.id) === String(work?.id))
            if (!savedWork || this.assessmentActivity(savedWork) || String(savedWork.teaching_course_id) !== String(this.selected_course?.id)) return
            if (options.portalDate) this.$refs.moduleLink.openLink(savedWork, null, false, false, options.portalDate)
            else this.$refs.moduleLink.openLink(savedWork)
        },
        openImport(work, quick = false, results = null) {
            if ((!work.network_test && !workAutomationEnabled(work)) || this.assessmentActivity(work)) return
            if (results) this.$refs.evaluationImport.openImport(work, false, results)
            else if (quick) this.$refs.evaluationImport.openImport(work, true)
            else this.$refs.evaluationImport.openImport(work)
        },
        async evaluationImported(work) {
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            this.workflowWorkSaved(work)
            await this.courseStore.loadCourseDetails(work.teaching_course_id, { force: true })
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            await this.refreshWorks()
            this.editWork(work)
            this.show_points_grading_view = true
        },
        async importDeadlineUpdated(work) {
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            await this.refreshWorks()
            if (String(work.teaching_course_id) !== String(this.selected_course?.id)) return
            if (String(this.work_form.id) === String(work.id)) this.editWork(work)
        },
        openGroupDialog(index) {
            this.group_dialog_index = index
            this.group_dialog_add_students_open = false
            this.group_dialog_open = true
        },
        closeGroupDialog() {
            this.group_dialog_open = false
            this.group_dialog_index = null
            this.group_dialog_add_students_open = false
        },
        toggleGroupStudentPicker() {
            this.group_dialog_add_students_open = !this.group_dialog_add_students_open
        },
        startDetailsEdit() {
            if (this.assessmentLocked) return
            this.details_snapshot = {
                title: this.work_form.title,
                date_for_all_groups: this.work_form.date_for_all_groups,
                finish_until_date: this.work_form.finish_until_date,
                finish_until_time: this.work_form.finish_until_time,
                description: this.work_form.description,
            }
            this.details_editable = true
        },
        workTitleSaved(work) {
            if (!work?.id || String(work.id) !== String(this.work_form.id)) return
            this.work_form.title = work.title
            if (this.details_snapshot) this.details_snapshot.title = work.title
            const index = this.courseWorks.findIndex(item => String(item.id) === String(work.id))
            if (index >= 0) this.courseWorks.splice(index, 1, work)
        },
        cancelDetailsEdit() {
            if (this.details_snapshot) {
                this.work_form.title = this.details_snapshot.title
                this.work_form.date_for_all_groups = this.details_snapshot.date_for_all_groups
                this.work_form.finish_until_date = this.details_snapshot.finish_until_date
                this.work_form.finish_until_time = this.details_snapshot.finish_until_time
                this.work_form.description = this.details_snapshot.description
            }
            this.details_snapshot = null
            this.details_editable = false
        },
        applyDetailsEdit() {
            this.details_snapshot = null
            this.details_editable = false
        },
        isStudentInactive(student) {
            return !!student?.canceled_at || !!student?.deleted_at
        },
        normalizeNumericInput(value) {
            const sanitized = String(value ?? '')
                .replace('.', ',')
                .replace(/\s+/g, '')

            let normalized = ''
            let hasDecimalSeparator = false

            for (let index = 0; index < sanitized.length; index += 1) {
                const char = sanitized[index]

                if (char >= '0' && char <= '9') {
                    normalized += char
                    continue
                }

                if (char === '-' && normalized === '') {
                    normalized += char
                    continue
                }

                if (char === ',' && !hasDecimalSeparator) {
                    normalized += char
                    hasDecimalSeparator = true
                }
            }

            return normalized
        },
        normalizePointsNumber(value) {
            const normalized = this.normalizeNumericInput(value)
            if (normalized === '' || normalized === '-') return null

            const parsed = parseFloat(normalized.replace(',', '.'))
            return Number.isNaN(parsed) ? null : parsed
        },
        displayPointsValue(value) {
            return this.normalizeNumericInput(value)
        },
        workConfigForType(type) {
            if (!type) return null
            return this.teachingWorks.find((work) => work.short_name === type) || null
        },
        workSupportsPoints(work) {
            if (!work) return false

            return Boolean((work.points_note_enabled && this.settings?.teaching_calculations_enabled !== false)
                || (work.has_properties && work.properties_mode === 'points'))
        },
        toBoolean(value) {
            if (typeof value === 'string') {
                return ['1', 'true', 'yes', 'on'].includes(value.trim().toLowerCase())
            }

            return Boolean(value)
        },
        gradeFromPointsForWork(work, points) {
            if (!this.workSupportsPoints(work) || points == null) return ''
            if (work.has_properties && work.properties_mode === 'points') return String(points)

            const table = Array.isArray(work.points_table) ? work.points_table : []
            const fallbackGrade = String(work.points_sonst_grade || '').trim()

            if (!table.length) {
                return fallbackGrade
            }

            const sorted = [...table].sort((left, right) => (right.min_points ?? 0) - (left.min_points ?? 0))
            const found = sorted.find((row) => points >= (row.min_points ?? 0))

            return String(found?.grade || fallbackGrade || '').trim()
        },
        effectiveGradeForType(type, rawGrade) {
            const direct = (rawGrade || '').toString().trim()
            if (direct) return direct

            const work = this.workConfigForType(type)
            const defaultGrade = (work?.default_grade || '').toString().trim()
            if (!defaultGrade) return ''

            const exists = (work?.grades || []).some((grade) => (grade?.grade || '').toString().trim().toUpperCase() === defaultGrade.toUpperCase())
            return exists ? defaultGrade : ''
        },
        getGroupStudentGrade(group, studentId) {
            if (!group || typeof group !== 'object') return ''
            const raw = group.grades?.[studentId] ?? group.grades?.[String(studentId)] ?? ''
            return this.effectiveGradeForType(this.work_form.type, raw)
        },
        getGroupStudentComment(group, studentId) {
            if (!group || typeof group !== 'object') return ''
            return group.comments?.[studentId] ?? group.comments?.[String(studentId)] ?? ''
        },
        getGroupStudentPoints(group, studentId) {
            if (!group || typeof group !== 'object') return ''
            const raw = group.points?.[studentId] ?? group.points?.[String(studentId)] ?? ''
            return this.displayPointsValue(raw)
        },
        setStudentGrade(groupIndex, studentId, value) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return
            if (!group.grades || typeof group.grades !== 'object') {
                group.grades = {}
            }
            group.grades[studentId] = value ?? ''
        },
        setGroupGrade(groupIndex, value) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return
            group.grade = value ?? ''
        },
        setStudentComment(groupIndex, studentId, value) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return
            if (!group.comments || typeof group.comments !== 'object') {
                group.comments = {}
            }
            group.comments[studentId] = (value || '').toString()
        },
        setStudentPoints(groupIndex, studentId, value) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return
            if (!group.points || typeof group.points !== 'object') {
                group.points = {}
            }
            if (!group.grades || typeof group.grades !== 'object') {
                group.grades = {}
            }

            const normalizedPoints = this.normalizeNumericInput(value)
            group.points[studentId] = normalizedPoints

            const numericPoints = this.normalizePointsNumber(normalizedPoints)
            group.grades[studentId] = this.gradeFromPointsForWork(this.selectedTypeWork, numericPoints)
        },
        openCommentDialog(groupIndex, studentId) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return
            this.comment_dialog_group_index = groupIndex
            this.comment_dialog_student_id = studentId
            this.comment_dialog_value = this.getGroupStudentComment(group, studentId)
            this.comment_dialog_open = true
        },
        closeCommentDialog() {
            this.comment_dialog_open = false
            this.comment_dialog_group_index = null
            this.comment_dialog_student_id = null
            this.comment_dialog_value = ''
        },
        saveCommentDialog() {
            const groupIndex = this.comment_dialog_group_index
            const studentId = this.comment_dialog_student_id
            if (groupIndex == null || studentId == null) {
                this.closeCommentDialog()
                return
            }
            const group = this.work_form.groups?.[groupIndex]
            if (!group) {
                this.closeCommentDialog()
                return
            }
            if (!group.comments || typeof group.comments !== 'object') {
                group.comments = {}
            }
            group.comments[studentId] = (this.comment_dialog_value || '').toString()
            this.closeCommentDialog()
        },
        serializeGroupPoints(group) {
            return (group.student_ids || [])
                .map((id) => {
                    const numericPoints = this.normalizePointsNumber(group.points?.[id] ?? group.points?.[String(id)] ?? '')

                    if (numericPoints == null) {
                        return null
                    }

                    return {
                        student_id: id,
                        points: numericPoints,
                    }
                })
                .filter(Boolean)
        },
        togglePointsGradingView() {
            if (!this.selectedTypeSupportsPoints) return

            this.show_bulk_action = false
            this.selected_student_ids = []
            this.show_points_grading_view = !this.show_points_grading_view
        },
        setGroupWork(value) {
            if (!this.canChangeGroupWorkMode) return

            const nextVal = this.toBoolean(value)
            const current = this.toBoolean(this.work_form.is_group_work)
            if (nextVal === current) return

            // Switching to group work: check for individual entries
            if (nextVal && !current && this.hasIndividualEntries()) {
                this.pending_group_work = nextVal
                this.group_work_switch_key++
                return
            }
            // Switching to individual work: check for group entries
            if (!nextVal && current && this.hasGroupEntries()) {
                this.pending_group_work = nextVal
                this.group_work_switch_key++
                return
            }
            this.applyGroupWorkMode(nextVal, current)
        },
        confirmGroupWorkChange() {
            if (this.pending_group_work === null) return
            const nextVal = this.toBoolean(this.pending_group_work)
            const current = this.toBoolean(this.work_form.is_group_work)
            this.pending_group_work = null
            this.applyGroupWorkMode(nextVal, current)
            this.group_work_switch_key++
        },
        cancelGroupWorkChange() {
            this.pending_group_work = null
            this.group_work_switch_key++
        },
        applyGroupWorkMode(value, oldValue = this.work_form.is_group_work) {
            const nextVal = this.toBoolean(value)
            const previousVal = this.toBoolean(oldValue)

            this.is_changing_group_work_mode = true
            this.work_form.is_group_work = nextVal
            this.syncGroupWorkModeState(nextVal, previousVal)
            const resetChangingFlag = () => {
                this.is_changing_group_work_mode = false
            }
            if (typeof this.$nextTick === 'function') {
                this.$nextTick(resetChangingFlag)
                return
            }
            resetChangingFlag()
        },
        syncGroupWorkModeState(isGroupWork, wasGroupWork) {
            if (!isGroupWork) {
                this.work_form.is_random_groups = false
                this.work_form.group_size = null
                this.work_form.groups = this.buildIndividualGroups()
                return
            }

            if (!wasGroupWork) {
                if (!this.work_form.group_size || this.work_form.group_size < 2) {
                    this.work_form.group_size = 2
                }
                if (this.work_form.is_random_groups) {
                    this.generateRandomGroups()
                    return
                }
                this.work_form.groups = []
            }
        },
        requestRandomGroups() {
            if (this.work_form.groups?.length) {
                this.pending_random_groups = true
                return
            }
            this.generateRandomGroups()
        },
        confirmRandomGroups() {
            this.pending_random_groups = false
            this.generateRandomGroups()
        },
        cancelRandomGroups() {
            this.pending_random_groups = false
        },
        hasGroupEntries() {
            const groups = this.work_form.groups || []
            if (!groups.length) return false
            return groups.some((group) => {
                const hasStudents = Array.isArray(group?.student_ids) && group.student_ids.length > 0
                const hasGrade = this.hasFilledStudentValues(group?.grades, 'grade')
                const hasComment = this.hasFilledStudentValues(group?.comments, 'comment')
                const hasPoints = this.hasFilledStudentValues(group?.points, 'points')
                const groupGrade = (group?.grade ?? '').toString().trim() !== ''
                const groupComment = (group?.comment ?? '').toString().trim() !== ''
                return hasStudents || hasGrade || hasComment || hasPoints || groupGrade || groupComment
            })
        },
        hasIndividualEntries() {
            const groups = this.work_form.groups || []
            return groups.some((group) => {
                const hasGrade = this.hasFilledStudentValues(group?.grades, 'grade')
                const hasComment = this.hasFilledStudentValues(group?.comments, 'comment')
                const hasPoints = this.hasFilledStudentValues(group?.points, 'points')
                const groupGrade = (group?.grade ?? '').toString().trim() !== ''
                const groupComment = (group?.comment ?? '').toString().trim() !== ''
                return hasGrade || hasComment || hasPoints || groupGrade || groupComment
            })
        },
        hasFilledStudentValues(values, key) {
            if (!values) return false

            if (Array.isArray(values)) {
                return values.some((item) => (item?.[key] ?? '').toString().trim() !== '')
            }

            if (typeof values === 'object') {
                return Object.values(values).some((value) => (value ?? '').toString().trim() !== '')
            }

            return false
        },
        emptyWorkForm() {
            return {
                maximum_plus: null,
                id: null,
                teaching_course_id: null,
                type: '',
                title: '',
                description: '',
                is_group_work: false,
                automation_enabled: true,
                submission_method: null,
                group_size: null,
                is_random_groups: false,
                date_for_all_groups: '',
                finish_until_date: '',
                finish_until_time: '',
                groups: [],
                status: [],
            }
        },
        async refreshWorks() {
            if (!this.selected_course?.id) {
                this.courseWorkStore.clearWorks()
                return
            }
            await this.courseWorkStore.index(this.selected_course.id)
        },
        openWorkFromRouteQuery() {
            const workId = this.$route?.query?.work
            if (!workId) return false

            const work = (this.courseWorks || []).find((courseWork) => String(courseWork.id) === String(workId))
            if (!work) return false
            if (this.selected_course?.id && work.teaching_course_id !== this.selected_course.id) return false

            this.selected_courseWork = work
            this.editWork(work)

            return true
        },
        newWork() {
            this.resetHandshakeDraft?.()
            this.is_initializing_form = true
            this.work_form = this.emptyWorkForm()
            this.work_form.automation_enabled = null
            this.work_form.teaching_course_id = this.selected_course?.id || null
            this.work_form.groups = this.buildIndividualGroups()
            this.pending_group_work = null
            this.pending_random_groups = false
            this.show_bulk_action = false
            this.bulk_grade = null
            this.bulk_comment = ''
            this.selected_student_ids = []
            this.show_points_grading_view = false
            this.closeCommentDialog()
            this.details_editable = false
            this.details_snapshot = null
            this.action = 'new_course_work'
            this.$nextTick(() => {
                this.is_initializing_form = false
            })
        },
        editWork(work) {
            this.is_initializing_form = true
            this.workDeadlineConflict = null
            this.workExerciseStatus = null
            this.workflowSelectedDate = null
            this.workflowProgressCheck = null
            const activeStudentIdSet = new Set(this.activeCourseStudents.map((student) => String(student.id)))
            this.work_form = {
                ...this.emptyWorkForm(),
                ...work,
                expected_final_deadline: { date: this.normalizeDateString(work.finish_until_date) || null, time: work.finish_until_time || null },
                automation_enabled: workAutomationEnabled(work),
            }
            this.work_form.is_group_work = this.toBoolean(this.work_form.is_group_work)
            this.work_form.is_random_groups = this.toBoolean(this.work_form.is_random_groups)
            // Clear the type if it is no longer a valid short_name in the current schema
            // (e.g. orphaned UUID from a deleted schema). Forces the user to pick a valid type.
            if (this.work_form.type && !this.teachingWorks.some((w) => w.short_name === this.work_form.type)) {
                this.work_form.type = ''
            }
            // Normalize the main date (server may return ISO format)
            this.work_form.date_for_all_groups = this.normalizeDateString(this.work_form.date_for_all_groups)
            this.work_form.finish_until_date = this.normalizeDateString(this.work_form.finish_until_date)
            this.work_form.groups = (this.work_form.groups || []).map((group) => {
                const gradesArray = Array.isArray(group.grades) ? group.grades : []
                const grades = gradesArray.reduce((acc, item) => {
                    if (item?.student_id) acc[item.student_id] = item.grade ?? ''
                    return acc
                }, {})
                const commentsArray = Array.isArray(group.comments) ? group.comments : []
                const comments = commentsArray.reduce((acc, item) => {
                    if (item?.student_id) acc[item.student_id] = item.comment ?? ''
                    return acc
                }, {})
                const pointsArray = Array.isArray(group.points) ? group.points : []
                const points = pointsArray.reduce((acc, item) => {
                    if (item?.student_id) acc[item.student_id] = this.displayPointsValue(item.points ?? '')
                    return acc
                }, {})
                const studentIds = Array.isArray(group?.student_ids)
                    ? group.student_ids.filter((id) => activeStudentIdSet.has(String(id)))
                    : []
                const filteredGrades = Object.fromEntries(
                    Object.entries(grades).filter(([id]) => activeStudentIdSet.has(String(id)))
                )
                const filteredComments = Object.fromEntries(
                    Object.entries(comments).filter(([id]) => activeStudentIdSet.has(String(id)))
                )
                const filteredPoints = Object.fromEntries(
                    Object.entries(points).filter(([id]) => activeStudentIdSet.has(String(id)))
                )
                return {
                    ...group,
                    student_ids: studentIds,
                    // Normalize group date (server may return ISO format)
                    date: this.normalizeDateString(group.date),
                    grades: filteredGrades,
                    comments: filteredComments,
                    points: filteredPoints,
                    use_individual_grades: Object.keys(filteredGrades).length > 0,
                }
            })
            // Ignore persisted empty groups (legacy/corrupt data) to avoid blank student rows in edit UI.
            this.work_form.groups = this.work_form.groups.filter((group) => Array.isArray(group?.student_ids) && group.student_ids.length > 0)
            if (!this.work_form.is_group_work) {
                this.work_form.groups = this.work_form.groups.map((group) => ({
                    ...group,
                    use_individual_grades: true,
                }))
                // Sort groups by student class, then last_name for non-group works
                this.work_form.groups = this.sortGroupsByStudent(this.work_form.groups)
            }
            this.pending_group_work = null
            this.pending_random_groups = false
            this.show_bulk_action = false
            this.bulk_grade = null
            this.bulk_comment = ''
            this.selected_student_ids = []
            this.show_points_grading_view = false
            this.closeCommentDialog()
            this.details_editable = false
            this.action = 'edit_course_work'
            this.$nextTick(() => {
                this.is_initializing_form = false
            })
        },
        closeWorks() {
            this.show_works = false
            this.selected_courseWork = null
            if (this.courseStore.previous_selected_student) {
                this.selected_course_student = this.courseStore.previous_selected_student
                this.show_students = true
                this.action_2 = 'course_student_view'
                if (this.courseStore.previous_show_infos !== null) {
                    this.show_infos = this.courseStore.previous_show_infos
                }
                if (this.courseStore.previous_show_dates !== null) {
                    this.show_dates = this.courseStore.previous_show_dates
                }
                this.courseStore.previous_selected_student = null
                this.courseStore.previous_show_infos = null
                this.courseStore.previous_show_dates = null
            }
        },
        abortEdit() {
            if (this.workChecking || this.workExerciseBusy) return
            this.resetHandshakeDraft?.()
            const shouldReturnToDatesPanel = this.shouldReturnToDatesPanel()

            this.action = ''
            this.selected_courseWork = null
            this.work_form = this.emptyWorkForm()
            this.pending_group_work = null
            this.pending_random_groups = false
            this.show_bulk_action = false
            this.bulk_grade = null
            this.bulk_comment = ''
            this.selected_student_ids = []
            this.show_points_grading_view = false
            this.closeCommentDialog()
            this.details_editable = false
            this.details_snapshot = null

            if (shouldReturnToDatesPanel) {
                this.returnToDatesPanel()
                return
            }

            this.clearWorkRouteQuery()

            // If we came from student detail, return to it
            if (this.courseStore.previous_selected_student) {
                this.selected_course_student = this.courseStore.previous_selected_student
                this.show_students = true
                this.show_works = false
                this.action_2 = 'course_student_view'

                // Restore the visibility status of Infos and Termine
                if (this.courseStore.previous_show_infos !== null) {
                    this.show_infos = this.courseStore.previous_show_infos
                }
                if (this.courseStore.previous_show_dates !== null) {
                    this.show_dates = this.courseStore.previous_show_dates
                }

                // Clear the saved state
                this.courseStore.previous_selected_student = null
                this.courseStore.previous_show_infos = null
                this.courseStore.previous_show_dates = null
            }
        },
        shouldReturnToDatesPanel() {
            return this.$route?.query?.return_panel === 'dates'
        },
        returnToDatesPanel() {
            this.show_dates = true
            this.show_works = false

            if (!this.$router) return

            const query = {
                ...this.$route.query,
                panel: 'dates',
            }
            delete query.work
            delete query.return_panel

            this.$router.replace({ query }).catch(() => {})
        },
        clearWorkRouteQuery() {
            if ((!this.$route?.query?.work && !this.$route?.query?.return_panel) || !this.$router) return

            const query = { ...this.$route.query }
            delete query.work
            delete query.return_panel
            this.$router.replace({ query }).catch(() => {})
        },
        async saveWork(stayOnPage = false) {
            if (this.assessmentLocked) return
            if (this.workChecking || this.workExerciseBusy) return
            if (!this.work_form.id && !this.creationReady) return
            const requiresMaximum = requiresWorkMaximumPlus(this.selected_course, this.work_form.type)
            if (requiresMaximum && workMaximumPlusError(this.work_form.maximum_plus)) return
            if (!this.hasSelectedWorkType) {
                useNotificationStore().notify({
                    message: 'Bitte zuerst einen Typ auswählen.',
                    type: 'warning',
                })
                return
            }

            // Prevent multiple saves while one is in progress
            if (this.is_saving || this.is_deleting_work) return
            this.is_saving = true
            this.creatingWork = !this.work_form.id

            try {
                if (!this.work_form.is_group_work) {
                    if (!this.work_form.groups?.length) {
                        this.work_form.groups = this.buildIndividualGroups()
                    }
                } else if (this.work_form.is_random_groups && !this.work_form.groups?.length) {
                    this.generateRandomGroups()
                }

                this.work_form.groups = (this.work_form.groups || []).map((group) => {
                    // Convert date to YYYY-MM-DD string format
                    const date = this.normalizeDateString(group.date)
                    if (!group.use_individual_grades) {
                        return { ...group, date: date || null, grades: [], points: [], comments: [] }
                    }
                    const grades = (group.student_ids || []).map((id) => ({
                        student_id: id,
                        grade: group.grades?.[id] ?? '',
                    }))
                    const comments = (group.student_ids || []).map((id) => ({
                        student_id: id,
                        comment: group.comments?.[id] ?? '',
                    }))
                    const points = this.serializeGroupPoints(group)
                    return { ...group, date: date || null, grade: '', comment: group.comment ?? '', grades, comments, points }
                })

                // Convert date_for_all_groups to YYYY-MM-DD string format
                const dateForAllGroups = this.normalizeDateString(this.work_form.date_for_all_groups)
                const finishUntilDate = this.normalizeDateString(this.work_form.finish_until_date)

                const payload = {
                    ...this.work_form,
                    type: this.work_form.type || null,
                    date_for_all_groups: dateForAllGroups || null,
                    finish_until_date: finishUntilDate || null,
                    finish_until_time: this.work_form.finish_until_time || null,
                    teaching_course_id: this.selected_course?.id || this.work_form.teaching_course_id,
                }
                if (this.work_form.id) delete payload.title
                const hasDeadlineDraft = this.finalDeadlinePending
                if (payload.id && payload.expected_final_deadline && !hasDeadlineDraft
                    && !this.savedWorkForTitle?.status?.final_deadline_sync_pending) {
                    delete payload.expected_final_deadline
                    delete payload.finish_until_date
                    delete payload.finish_until_time
                }

                let ok = false
                if (requiresMaximum) payload.maximum_plus = Number(this.work_form.maximum_plus)
                else delete payload.maximum_plus
                let savedWorkId = this.work_form.id
                let createdWork = null
                let openedCreatedWorkflow = false
                if (this.work_form.id) {
                    // Update existing work
                    const onDeadlineConflict = deadline => {
                        if (String(this.work_form.id) !== String(payload.id)) return
                        this.work_form.expected_final_deadline = deadline
                        this.workDeadlineConflict = deadline
                        if (!hasDeadlineDraft) {
                            this.work_form.finish_until_date = deadline.date
                            this.work_form.finish_until_time = deadline.time
                        }
                    }
                    ok = payload.expected_final_deadline
                        ? await this.courseWorkStore.update(payload, onDeadlineConflict)
                        : await this.courseWorkStore.update(payload)
                } else {
                    try {
                        this.handshakePendingCreation ||= JSON.parse(JSON.stringify({ ...payload, creation_request_id: workCreationRequest(this.config?.user?.id, payload.teaching_course_id) }))
                        const response = await axios.post('/api/admin/teaching/course_works', this.handshakePendingCreation)
                        createdWork = response.data?.data
                        if (!createdWork?.id) throw new Error('Die Arbeitskennung fehlt. Bitte denselben Anlageversuch erneut prüfen.')
                        clearWorkCreation(this.config?.user?.id, payload.teaching_course_id)
                        this.handshakePendingCreation = null
                    } catch (exception) {
                        if (exception.response?.status === 422) {
                            clearWorkCreation(this.config?.user?.id, payload.teaching_course_id)
                            this.handshakePendingCreation = null
                        }
                        this.handshakeNotice = exception.response?.status === 409
                            ? 'Ein früherer Anlageversuch mit anderen Angaben besteht bereits. Bitte die Arbeitenübersicht prüfen.'
                            : [401, 403, 404, 422].includes(exception.response?.status) ? exception.response.data?.message || 'Bitte die Angaben prüfen.'
                                : 'Die Anlage konnte nicht bestätigt werden. Erneut speichern prüft die ursprünglichen Angaben desselben Anlageversuchs.'
                        return
                    }
                    ok = true
                    savedWorkId = createdWork.id
                    this.work_form.id = savedWorkId
                    this.action = 'edit_course_work'
                    this.handshakeNotice = ''
                    if (!this.courseWorks.some(work => work.id === savedWorkId)) this.courseWorks.unshift(createdWork)
                    if (workAutomationEnabled(createdWork)) {
                        stayOnPage = true
                        this.editWork(createdWork)
                        openedCreatedWorkflow = true
                    }
                }

                if (ok) {
                    this.deadlineNow = Date.now()
                    await this.refreshWorks()
                    // If the saved work is hidden by semester filter, switch to 1+2 so it is immediately visible.
                    if (savedWorkId && this.semesterCount === 2 && !this.filteredCourseWorks.find((w) => w.id === savedWorkId)) {
                        this.activeSemester = 3
                    }
                    if (stayOnPage && !openedCreatedWorkflow) {
                        // Find the saved work and reload it for editing
                        const savedWork = this.courseWorks.find((w) => w.id === savedWorkId) || createdWork
                        if (savedWork) {
                            this.editWork(savedWork)
                        }
                    } else if (!stayOnPage) {
                        this.abortEdit()
                    }
                }
            } finally {
                this.creatingWork = false
                this.is_saving = false
            }
        },
        resetHandshakeDraft() {
            this.creationReady = false
            this.handshakePendingCreation = null
            this.handshakeAwaitingLink = false
            this.handshakeInlineStarted = false
            this.handshakeNotice = ''
        },
        async resumeHandshakeLink(savedWork = null) {
            const work = savedWork || this.courseWorks.find(item => String(item.id) === String(this.work_form.id)) || this.work_form
            if (!work?.id) return
            await this.$nextTick()
            this.handshakeInlineStarted = true
            await this.$refs.creationLink.openLink(work, null, true)
        },
        async recoverHandshakeCreation() {
            const userId = this.config?.user?.id
            const courseId = this.selected_course?.id
            const requestId = pendingWorkCreation(userId, courseId)
            if (!requestId || !await this.courseWorkStore.index(courseId)) return
            const work = this.courseWorks.find(item => item.status?.creation_receipt?.id === requestId
                && String(item.status.creation_receipt.user_id) === String(userId))
            if (!work) {
                this.handshakeNotice = 'Die Anlage ist noch nicht bestätigt. Bitte denselben Anlageversuch erneut speichern.'
                return
            }
            clearWorkCreation(userId, courseId)
            this.handshakePendingCreation = null
            this.editWork(work)
            this.handshakeAwaitingLink = work.status.creation_receipt.awaits_module_link === true
            this.handshakeNotice = this.handshakeAwaitingLink ? 'Die Arbeit wurde gefunden. Bitte die Lernmodul-Verknüpfung abschließen.' : ''
        },
        handshakeLinkSaved(work) {
            if (String(work?.id) === String(this.work_form.id)) this.handshakeNotice = 'Das Lernmodul ist verknüpft. Der Prüfungsordner ist noch nicht bestätigt.'
        },
        handshakeLinked(work) {
            if (String(work?.id) !== String(this.work_form.id)) return
            this.handshakeAwaitingLink = false
            this.handshakeInlineStarted = false
            this.handshakeNotice = ''
        },
        deferHandshakeLink(linked = false) {
            this.handshakeAwaitingLink = false
            this.handshakeInlineStarted = false
            this.handshakeNotice = linked ? 'Das Lernmodul ist verknüpft. Der Prüfungsordner ist noch nicht bestätigt.'
                : 'Die Arbeit ist gespeichert. Die Lernmodul-Verknüpfung ist noch nicht bestätigt.'
        },
        openDeleteWorkDialog(work) {
            if (!work?.id || this.assessmentActivity(work) || this.is_saving || this.is_deleting_work || this.workChecking || this.workExerciseBusy) return

            this.workDeleteProgress = null
            const savedWork = this.courseWorks.find(item => String(item.id) === String(work.id))
            if (!savedWork) return
            this.delete_work_dialog = { open: true, work: savedWork }
        },
        closeDeleteWorkDialog() {
            if (this.is_deleting_work) return
            this.delete_work_dialog = { open: false, work: null }
        },
        async deleteWork(work) {
            if (!work?.id || this.assessmentActivity(work) || this.is_saving || this.is_deleting_work) return
            this.is_deleting_work = true
            this.workDeleteProgress = { state: 'running', active: null, completed: [], skipped: [], steps: ['delete_check', 'delete_folders', 'delete_mc_files', 'delete_records'] }
            try {
                const ok = await this.courseWorkStore.destroy(work.id, progress => { this.workDeleteProgress = progress })
                if (!ok) {
                    if (this.workDeleteProgress?.state === 'running') this.workDeleteProgress = { ...this.workDeleteProgress, state: 'failed' }
                    return
                }
                forgetAssessmentRun(workDropboxKey(this.config?.user?.id, work))
                this.delete_work_dialog = { open: false, work: null }
                if (String(this.work_form.id) === String(work.id)) this.abortEdit()
                await this.refreshWorks()
            } finally {
                this.is_deleting_work = false
            }
        },
        buildIndividualGroups() {
            const students = this.activeCourseStudents
            return students.map((student) => ({
                student_ids: [student.id],
                date: this.work_form.date_for_all_groups || '',
                comment: '',
                grade: '',
                grades: { [student.id]: '' },
                comments: { [student.id]: '' },
                points: {},
                use_individual_grades: true,
            }))
        },
        addGroup() {
            if (!Array.isArray(this.work_form.groups)) this.work_form.groups = []
            const groupIndex = this.work_form.groups.length
            this.work_form.groups.push({
                student_ids: [],
                date: this.work_form.date_for_all_groups || '',
                comment: '',
                grade: '',
                grades: {},
                comments: {},
                points: {},
                use_individual_grades: false,
            })
            this.group_dialog_index = groupIndex
            this.group_dialog_add_students_open = true
            this.group_dialog_open = true
        },
        requestRemoveGroup(index) {
            this.pending_delete_group_index = index
        },
        cancelRemoveGroup() {
            this.pending_delete_group_index = null
        },
        confirmRemoveGroup() {
            const index = this.pending_delete_group_index
            this.pending_delete_group_index = null
            if (index === null) return
            this.removeGroup(index)
        },
        removeGroup(index) {
            if (!Array.isArray(this.work_form.groups)) return
            this.work_form.groups.splice(index, 1)
        },
        requestRemoveAllGroups() {
            this.pending_delete_all_groups = true
        },
        cancelRemoveAllGroups() {
            this.pending_delete_all_groups = false
        },
        confirmRemoveAllGroups() {
            this.pending_delete_all_groups = false
            this.work_form.groups = []
        },
        isGroupEmpty(group) {
            return !Array.isArray(group?.student_ids) || group.student_ids.length === 0
        },
        generateRandomGroups() {
            const allIds = this.activeCourseStudents.map((s) => String(s.id))
            if (!allIds.length) return

            const size = parseInt(this.work_form.group_size, 10)
            if (!size || size < 2) return

            const assigned = new Set()
            ;(this.work_form.groups || []).forEach((group) => {
                ;(group.student_ids || []).forEach((id) => assigned.add(String(id)))
            })
            const unassigned = allIds.filter((id) => !assigned.has(id))
            const studentIds = unassigned.length ? unassigned : allIds

            const shuffled = [...studentIds]
            for (let i = shuffled.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1))
                ;[shuffled[i], shuffled[j]] = [shuffled[j], shuffled[i]]
            }

            const newGroups = []
            for (let i = 0; i < shuffled.length; i += size) {
                newGroups.push(shuffled.slice(i, i + size))
            }

            if (newGroups.length > 1 && newGroups[newGroups.length - 1].length === 1) {
                const single = newGroups.pop()
                newGroups.forEach((group) => {
                    if (single.length === 0) return
                    if (group.length < size + 1) {
                        group.push(single.shift())
                    }
                })
                if (single.length) {
                    newGroups[newGroups.length - 1].push(...single)
                }
            }

            if (!Array.isArray(this.work_form.groups) || !unassigned.length) this.work_form.groups = []
            newGroups.forEach((ids) => {
                this.work_form.groups.push({
                    student_ids: ids,
                    date: this.work_form.date_for_all_groups || '',
                    comment: '',
                    grade: '',
                    grades: {},
                    comments: {},
                    points: {},
                    use_individual_grades: false,
                })
            })
        },
        studentLabel(student) {
            const cls = student.schoolclass ? `${student.schoolclass} ` : ''
            const name = `${student.last_name || ''}, ${student.first_name || ''}`.trim()
            return `${cls}${name}`.trim()
        },
        studentClassValue(student) {
            return (student?.schoolclass || student?.class || '').toString()
        },
        compareStudentsBySelectedSort(a, b) {
            return comparePersonNames(a, b)
        },
        availableStudentItems(groupIndex) {
            const groups = this.work_form.groups || []
            const taken = new Set()

            groups.forEach((group, idx) => {
                if (idx === groupIndex) return
                ;(group.student_ids || []).forEach((id) => taken.add(id))
            })

            return this.studentItems.filter((item) => {
                if (taken.has(item.value)) return false

                return !(groups[groupIndex]?.student_ids || []).some((id) => String(id) === String(item.value))
            })
        },
        updateGroupStudents(group, ids) {
            if (!group) return
            group.student_ids = Array.isArray(ids) ? ids : []
            group.student_ids = this.sortedGroupStudentIds(group)
        },
        addStudentToGroup(groupIndex, studentId) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return

            const availableIds = new Set(this.availableStudentItems(groupIndex).map((item) => String(item.value)))
            if (!availableIds.has(String(studentId))) return

            this.updateGroupStudents(group, [...(group.student_ids || []), studentId])
            if (!this.availableStudentItems(groupIndex).length) {
                this.group_dialog_add_students_open = false
            }
        },
        removeStudentFromGroup(groupIndex, studentId) {
            const group = this.work_form.groups?.[groupIndex]
            if (!group) return

            this.updateGroupStudents(
                group,
                (group.student_ids || []).filter((id) => String(id) !== String(studentId)),
            )
        },
        toggleBulkAction() {
            if (this.show_bulk_action) {
                this.show_bulk_action = false
                this.selected_student_ids = []
                return
            }
            this.show_points_grading_view = false
            this.show_bulk_action = true
        },
        studentNameById(studentId) {
            const student = this.activeCourseStudents.find((s) => String(s.id) === String(studentId))
            if (!student) return String(studentId || '')
            return this.studentLabel(student)
        },
        studentObjectById(studentId) {
            return this.activeCourseStudents.find((s) => String(s.id) === String(studentId)) || null
        },
        studentBlockBackgroundClass(studentId) {
            const value = String(studentId || '').trim()
            if (value === '') {
                return 'student-card-block--type-empty'
            }

            return 'student-card-block--student'
        },
        sharedGroupGradeValue(group) {
            return this.effectiveGradeForType(this.work_form.type, group?.grade)
        },
        sharedGroupGradeLabel(group) {
            return this.sharedGroupGradeValue(group) || 'Keine Note'
        },
        groupStudentGradeRows(group) {
            return this.sortedGroupStudentIds(group).map((studentId) => {
                const gradeValue = this.getGroupStudentGrade(group, studentId)
                const commentValue = this.getGroupStudentComment(group, studentId)

                return {
                    studentId,
                    studentLabel: this.studentNameById(studentId),
                    gradeValue,
                    gradeLabel: gradeValue || 'Keine Note',
                    commentValue,
                    commentPreview: (commentValue || '').toString().trim(),
                }
            })
        },
        workAssessedCount(work) {
            return this.workGradeDistribution(work).filter(item => item.grade !== 'Offen')
                .reduce((total, item) => total + item.count, 0)
        },
        workGradeDistribution(work) {
            const groups = Array.isArray(work?.groups) ? work.groups : []
            if (!groups.length) return []

            const activeStudentIds = new Set(this.activeCourseStudents.map((student) => String(student.id)))
            const counts = new Map()
            const addGrade = (grade) => {
                const normalized = (grade || '').toString().trim() || 'Offen'
                counts.set(normalized, (counts.get(normalized) || 0) + 1)
            }

            groups.forEach((group) => {
                const studentIds = Array.isArray(group?.student_ids)
                    ? group.student_ids.filter((studentId) => activeStudentIds.has(String(studentId)))
                    : []
                if (!studentIds.length) return

                const sharedGrade = this.effectiveGradeForType(work?.type, group?.grade)
                if (work?.is_group_work && sharedGrade) {
                    studentIds.forEach(() => addGrade(sharedGrade))
                    return
                }

                const gradesByStudent = this.workGroupGradesByStudent(work, group)
                if (gradesByStudent.size) {
                    studentIds.forEach((studentId) => {
                        addGrade(gradesByStudent.get(String(studentId)))
                    })
                    return
                }

                studentIds.forEach(() => addGrade(sharedGrade))
            })

            return Array.from(counts.entries())
                .map(([grade, count]) => ({
                    grade,
                    count,
                    color: grade === 'Offen' ? 'warning' : 'primary',
                }))
                .sort((left, right) => this.compareGradeDistributionItems(left.grade, right.grade))
        },
        workGroupGradesByStudent(work, group) {
            const gradesByStudent = new Map()
            const gradesArray = Array.isArray(group?.grades) ? group.grades : []

            if (gradesArray.length) {
                gradesArray.forEach((item) => {
                    if (!item?.student_id) return
                    gradesByStudent.set(String(item.student_id), this.effectiveGradeForType(work?.type, item.grade))
                })
                return gradesByStudent
            }

            const gradesObject = group?.grades && typeof group.grades === 'object' ? group.grades : {}
            Object.entries(gradesObject).forEach(([studentId, grade]) => {
                gradesByStudent.set(String(studentId), this.effectiveGradeForType(work?.type, grade))
            })

            return gradesByStudent
        },
        compareGradeDistributionItems(leftGrade, rightGrade) {
            if (leftGrade === 'Offen') return 1
            if (rightGrade === 'Offen') return -1

            const leftNumber = Number(leftGrade)
            const rightNumber = Number(rightGrade)
            if (Number.isFinite(leftNumber) && Number.isFinite(rightNumber)) {
                return leftNumber - rightNumber
            }

            return leftGrade.localeCompare(rightGrade, 'de', { numeric: true, sensitivity: 'base' })
        },
        workHasAllGrades(work) {
            const groups = Array.isArray(work?.groups) ? work.groups : []
            if (!groups.length) return false
            const nonEmptyGroups = groups.filter((group) => Array.isArray(group?.student_ids) && group.student_ids.length > 0)
            if (!nonEmptyGroups.length) return false

            const hasGrade = (value) => this.effectiveGradeForType(work?.type, value) !== ''

            // For group-work: complete when every group has either
            // 1) one shared grade, or
            // 2) individual grades for all students in that group.
            if (work?.is_group_work) {
                return nonEmptyGroups.every((group) => {
                    const ids = Array.isArray(group?.student_ids) ? group.student_ids : []
                    if (!ids.length) return false

                    const groupGrade = group?.grade
                    if (hasGrade(groupGrade)) return true

                    const gradesArray = Array.isArray(group?.grades) ? group.grades : []
                    if (gradesArray.length) {
                        const gradesByStudent = new Map()
                        gradesArray.forEach((item) => {
                            if (!item?.student_id) return
                            if (hasGrade(item.grade)) gradesByStudent.set(String(item.student_id), true)
                        })
                        return ids.every((id) => gradesByStudent.has(String(id)))
                    }

                    const gradesObj = group?.grades && typeof group.grades === 'object' && !Array.isArray(group.grades) ? group.grades : null
                    if (gradesObj) {
                        return ids.every((id) => hasGrade(gradesObj[id]) || hasGrade(gradesObj[String(id)]))
                    }

                    return false
                })
            }

            // For non-group work: all students that are part of this work need a grade.
            const students = [...new Set(nonEmptyGroups.flatMap((group) => (Array.isArray(group?.student_ids) ? group.student_ids : [])))]
            if (!students.length) return false

            const gradesByStudent = new Map()
            nonEmptyGroups.forEach((group) => {
                const ids = Array.isArray(group?.student_ids) ? group.student_ids : []
                const groupGrade = (group?.grade ?? '').toString().trim()
                const gradesArray = Array.isArray(group?.grades) ? group.grades : []

                if (gradesArray.length) {
                    gradesArray.forEach((item) => {
                        if (!item?.student_id) return
                        const val = this.effectiveGradeForType(work?.type, item.grade)
                        if (val !== '') {
                            gradesByStudent.set(String(item.student_id), val)
                        }
                    })
                    return
                }

                if (groupGrade !== '' && ids.length) {
                    ids.forEach((id) => gradesByStudent.set(String(id), groupGrade))
                }
            })

            return students.every((id) => gradesByStudent.has(String(id)))
        },
        groupSizeHint(group) {
            if (!this.work_form.is_group_work) return ''
            const size = parseInt(this.work_form.group_size, 10)
            if (!size || size < 2) return ''
            const count = Array.isArray(group?.student_ids) ? group.student_ids.length : 0
            if (count <= size) return ''
            return `Hinweis: Diese Gruppe hat ${count} Mitglieder (geplant: ${size}). Bitte prüfen.`
        },
        sortedGroupStudentIds(group) {
            const ids = Array.isArray(group?.student_ids) ? [...group.student_ids] : []
            const byId = new Map(this.activeCourseStudents.map((s) => [String(s.id), s]))
            const filteredIds = ids.filter((id) => byId.has(String(id)))

            return filteredIds.sort((a, b) => {
                const sa = byId.get(String(a))
                const sb = byId.get(String(b))
                return this.compareStudentsBySelectedSort(sa, sb)
            })
        },
        sortGroupsByStudent(groups) {
            if (!Array.isArray(groups)) return []
            const byId = new Map(this.activeCourseStudents.map((s) => [String(s.id), s]))

            return [...groups].sort((a, b) => {
                // For non-group works, each group has one student
                const studentIdA = a.student_ids?.[0]
                const studentIdB = b.student_ids?.[0]
                const sa = byId.get(String(studentIdA))
                const sb = byId.get(String(studentIdB))
                return this.compareStudentsBySelectedSort(sa, sb)
            })
        },
        selectDate(dateStr) {
            if (!dateStr) return
            this.work_form.date_for_all_groups = this.toDateString(dateStr)
        },
        formatDate(date) {
            if (!date) return ''
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
        },
        formatDateShort(date) {
            if (!date) return ''
            const parsed = parseLocalDate(date)
            if (Number.isNaN(parsed.getTime())) return ''
            return parsed.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })
        },
        formatDateWithWeekday(date) {
            if (!date) return ''
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return ''
            const weekday = d.toLocaleDateString('de-DE', { weekday: 'short' })
            const formatted = this.formatDate(d)
            return `${weekday} ${formatted}`
        },
        workDateColor(date) {
            const d = parseLocalDate(date)
            if (isNaN(d.getTime())) return 'primary'
            d.setHours(0, 0, 0, 0)
            const today = new Date()
            today.setHours(0, 0, 0, 0)
            return d <= today ? 'error' : 'primary'
        },
        workListDate(work) {
            const groups = Array.isArray(work?.groups) ? work.groups : []
            const commonDate = this.normalizeDateString(work?.date_for_all_groups)
            const groupDates = groups
                .map((group) => this.normalizeDateString(group?.date) || commonDate)
                .filter((date) => !!date)
                .filter((date) => {
                    const parsed = parseLocalDate(date)
                    return !isNaN(parsed.getTime())
                })
                .sort((a, b) => a.localeCompare(b))
            if (groupDates.length) return groupDates[0]
            return commonDate
        },
        workListDateColor(work) {
            const date = this.workListDate(work)
            if (!date) return 'primary'
            if (this.workHasAllGrades(work)) return 'primary'
            return this.workDateColor(date)
        },
        workHasUnassignedStudents(work) {
            if (!work?.is_group_work) return false

            const activeStudentIds = new Set(this.activeCourseStudents.map((student) => String(student.id)))
            if (!activeStudentIds.size) return false

            const assignedStudentIds = new Set()
            const groups = Array.isArray(work?.groups) ? work.groups : []
            groups.forEach((group) => {
                const studentIds = Array.isArray(group?.student_ids) ? group.student_ids : []
                studentIds.forEach((studentId) => {
                    const key = String(studentId)
                    if (activeStudentIds.has(key)) {
                        assignedStudentIds.add(key)
                    }
                })
            })

            return Array.from(activeStudentIds).some((studentId) => !assignedStudentIds.has(studentId))
        },
        workTypeLabel(type) {
            if (!type) return ''
            const found = this.teachingWorks.find((w) => w.short_name === type)
            if (!found) return 'Unbekannter Typ'
            return `${found.short_name} - ${found.name}`
        },
        workTypeModeLabel(work) {
            const typeLabel = work?.type ? this.workTypeLabel(work.type) : 'eine Arbeit'
            const modeLabel = work?.is_group_work ? 'Gruppenarbeit' : 'Einzelarbeit'

            return `${typeLabel} - ${modeLabel}`
        },
        workMaximumLabel(work) {
            const definition = this.teachingWorks.find((entry) => entry.short_name === work.type)
            if (definition?.properties_mode === 'points' && Number(definition.maximum_points) > 0) {
                return `Max. ${definition.maximum_points} P.`
            }
            if (definition?.properties_mode === 'plus' && Number(work.maximum_plus) > 0) {
                return `Max. ${work.maximum_plus} Plus`
            }
            return ''
        },
        workEntryBackgroundClass(work) {
            if (this.workIsInitial(work)) return 'work-row--initial'
            const type = String(work?.type || '').trim()
            if (type === '') {
                return 'work-row--type-empty'
            }

            let hash = 0
            for (const character of type) {
                hash = (hash + character.charCodeAt(0)) % 6
            }

            return `work-row--type-${hash + 1}`
        },
        workFolderState(work) {
            return workDropboxStates.get(workDropboxKey(this.config?.user?.id, work))
        },
        workStudentDistributionAvailable(work) {
            const state = this.workflowAssessment
            if (state?.initialCheckPending || ['unknown', 'checking', 'missing'].includes(state?.status)) return false
            if (state?.status === 'found') return state.assignmentStatus === 'ready' || state.preparation?.status === 'ready'
            const status = { ...work.status }
            Object.values(workManualCompletionFields).forEach(field => { delete status[field] })
            return workHasProgress({ ...work, status }) && !workNeedsPreparation(work, this.workFolderState(work))
        },
        workListWorkflow(work) {
            if (work.network_test) {
                const completed = workMarkedComplete(work)
                const workflowLabel = completed ? manualWorkStatusLabel(work) : networkTestStatusLabel(work.network_test, this.deadlineNow)
                return { workflowLabel, completed, assessed: false }
            }
            if (!workAutomationEnabled(work)) {
                return { workflowLabel: manualWorkStatusLabel(work), completed: workMarkedComplete(work), assessed: false }
            }
            const date = this.workListDate(work) || ''
            const checked = workExerciseCheck(workDropboxKey(this.config?.user?.id, work), work, date)
            const progress = workWorkflowProgress(work, date, this.deadlineNow, checked?.data?.exercise?.email_dispatch,
                this.selected_course?.students_info || [], checked?.data?.exercise)
            const { next } = progress
            const assessed = showWorkAssessedStatus(progress)
            if (next) {
                const workflowLabel = next.compactLabel || next.label
                return { workflowLabel, completed: workflowLabel === workCompletedLabel, assessed }
            }
            const prepared = checked?.status === 'found' && workNeedsPreparation(work, this.workFolderState(work))
            return { workflowLabel: prepared ? workPreparationLabel(checked) : '', completed: false, assessed }
        },
        workDeadlineColor,
        workIsInitial(work) {
            return isInitialWork(work, this.workFolderState(work)) || (workAutomationEnabled(work) && workHasProgress(work))
        },
        workConnectionLabel(work) {
            const key = workDropboxKey(this.config?.user?.id, work)
            return workConnectionLabel(this.workFolderState(work), !key || this.work_folder_errors[key])
        },
        toDateString(date) {
            const d = parseLocalDate(date)
            const year = d.getFullYear()
            const month = String(d.getMonth() + 1).padStart(2, '0')
            const day = String(d.getDate()).padStart(2, '0')
            return `${year}-${month}-${day}`
        },
        normalizeDateString(date) {
            if (!date) return ''
            // If it's a Date object, convert to string
            if (date instanceof Date) {
                return this.toDateString(date)
            }
            // If it's a string with ISO format (contains 'T'), extract just the date part
            if (typeof date === 'string' && date.includes('T')) {
                return date.split('T')[0]
            }
            // Otherwise return as-is (should be YYYY-MM-DD format already)
            return date
        },
        selectAllStudents() {
            const allIds = []
            ;(this.work_form.groups || []).forEach((group) => {
                ;(group.student_ids || []).forEach((id) => allIds.push(id))
            })
            this.selected_student_ids = allIds
        },
        deselectAllStudents() {
            this.selected_student_ids = []
        },
        async waitForBulkActionPaint() {
            await this.$nextTick?.()

            await new Promise((resolve) => {
                const requestFrame = typeof window !== 'undefined' ? window.requestAnimationFrame : null

                if (requestFrame) {
                    requestFrame(() => setTimeout(resolve, 0))

                    return
                }

                setTimeout(resolve, 0)
            })
        },
        async applyBulkAction() {
            if (this.is_applying_bulk_action || (!this.bulk_grade && !this.bulk_comment)) return

            this.is_applying_bulk_action = true

            try {
                await this.waitForBulkActionPaint()

                const targetIds = this.selected_student_ids.length > 0 ? new Set(this.selected_student_ids) : null
                ;(this.work_form.groups || []).forEach((group) => {
                    ;(group.student_ids || []).forEach((studentId) => {
                        if (targetIds && !targetIds.has(studentId)) return
                        if (this.bulk_grade) {
                            group.grades[studentId] = this.bulk_grade
                        }
                        if (this.bulk_comment) {
                            group.comments[studentId] = this.bulk_comment
                        }
                    })
                })
                // Reset bulk fields after applying
                this.bulk_grade = null
                this.bulk_comment = ''
                this.selected_student_ids = []
            } finally {
                this.is_applying_bulk_action = false
            }
        },
    },
}
</script>

<style scoped>
.work-status-checking :deep(.v-btn--disabled),
.work-status-checking :deep(.v-icon) {
    opacity: 1;
}

.work-status-checking :deep(.v-icon) {
    color: #526781 !important;
}

.work-card-status-row :deep(.v-icon) {
    flex: 1 1 0;
}

:deep(.its-grid-box__icon-wrap .mdi-brain) {
    color: rgb(var(--v-theme-primary));
}

.work-row {
    border: 1px solid transparent;
    border-radius: 8px;
    box-sizing: border-box;
    display: flex;
    flex-direction: column;
    gap: 5px;
    height: 100%;
    padding: 8px;
}

.work-row--type-empty {
    background-color: #ffffff !important;
    border-color: rgba(148, 163, 184, 0.18);
}

.work-row--initial {
    background-color: rgb(var(--v-theme-on-surface), 0.035);
    border-color: rgb(var(--v-theme-on-surface), 0.12);
}

.work-initial-type {
    font-size: 0.8125rem;
    line-height: 1.35;
}

.work-assessment-mode {
    height: auto;
    flex-wrap: wrap;
}

.work-assessment-mode :deep(.v-btn) {
    min-height: 44px;
    height: auto;
    text-transform: none;
    letter-spacing: normal;
}

.work-row--type-1 {
    background-color: #eef6ff !important;
    border-color: rgba(37, 99, 235, 0.16);
}

.work-row--type-2 {
    background-color: #f0fdf4 !important;
    border-color: rgba(22, 163, 74, 0.16);
}

.work-row--type-3 {
    background-color: #fff7ed !important;
    border-color: rgba(234, 88, 12, 0.16);
}

.work-row--type-4 {
    background-color: #f5f3ff !important;
    border-color: rgba(124, 58, 237, 0.16);
}

.work-row--type-5 {
    background-color: #fef2f2 !important;
    border-color: rgba(220, 38, 38, 0.14);
}

.work-row--type-6 {
    background-color: #ecfeff !important;
    border-color: rgba(8, 145, 178, 0.16);
}

.work-list-item {
    margin-bottom: 12px;
}

.work-list-item:last-child {
    margin-bottom: 0;
}

.work-list-grid {
    display: grid;
    gap: 12px;
}

.work-list-grid .work-list-item {
    align-self: stretch;
    display: flex;
    height: 100%;
    margin-bottom: 0;
}

.work-list-grid .work-list-item :deep(.v-list-item__content) {
    display: flex;
    height: 100%;
    width: 100%;
}

.work-date-chip {
    flex: 0 0 auto;
}

.work-meta-actions {
    align-items: center;
    display: flex;
    flex: 0 0 auto;
    flex-wrap: wrap;
    gap: 6px;
    max-width: 100%;
}

.work-unassigned-chip {
    align-items: center;
    display: inline-flex;
    font-weight: 800;
    justify-content: center;
    min-width: 22px;
}

.work-unassigned-chip :deep(.v-chip__content) {
    justify-content: center;
    width: 100%;
}

.work-meta-row {
    align-items: flex-start;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: space-between;
}

.work-title {
    min-width: 140px;
}

.work-type-first-line {
    min-width: 0;
    padding-left: 1px;
    line-height: 1.35;
}

.work-title-second-line {
    line-height: 1.35;
    font-weight: 650;
}

.work-description-line {
    line-height: 1.35;
    min-height: 1.35em;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.work-bottom-row {
    align-items: center;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: space-between;
    margin-top: auto;
}

.work-grade-distribution-placeholder {
    min-height: 24px;
}

.work-actions {
    flex: 1 1 auto;
    min-width: 0;
    justify-content: flex-start;
}

.work-import-actions :deep(.v-btn) {
    height: auto;
    max-width: 100%;
    min-height: 32px;
    min-width: 0;
    padding-block: 6px;
}

.work-import-actions :deep(.v-btn__content) {
    line-height: 1.2;
    overflow-wrap: anywhere;
    text-align: left;
    white-space: normal;
}

.course-works-v4 {
    max-width: 82rem;
}

.course-works-v4 .course-works-heading {
    min-width: 0;
    white-space: normal;
    overflow-wrap: anywhere;
}

.course-works-v4 .work-list-grid {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 24rem), 1fr));
    padding: 12px;
}

.course-works-v4 .work-list-item {
    padding: 0;
}

.course-works-v4 .work-row {
    gap: 8px;
    min-width: 0;
    padding: 12px;
}

.course-works-v4 .work-card-header {
    display: grid;
    gap: 5px;
}

.course-works-v4 .work-title-second-line {
    font-size: 1rem !important;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.course-works-v4 .work-bottom-row,
.course-works-v4 .work-initial-actions {
    padding-top: 8px;
    border-top: 1px solid rgb(var(--v-theme-on-surface), 0.14);
}

.course-works-v4 .work-initial-actions {
    flex-wrap: wrap;
    gap: 8px;
}

.course-works-v4 .work-bottom-row {
    align-items: flex-start;
    flex-direction: column;
}

.course-works-v4 .work-grade-distribution-placeholder {
    display: none;
}

.course-works-v4 .work-import-actions :deep(.v-btn:not(.v-btn--icon)) {
    min-height: 44px;
}

.course-works-v4 .work-card-visibility {
    min-width: 0;
}

@media (min-width: 900px) {
    .work-list-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 700px) {
    .work-title {
        flex-basis: 100%;
        min-width: 100%;
        margin-top: 2px;
        order: 2;
    }

    .work-actions {
        order: 1;
    }
}

.group-work-switch {
    flex: 0 0 auto;
    transform: scale(0.85);
    transform-origin: right center;
}

.group-work-switch :deep(.v-label) {
    font-size: 0.8rem;
}

.work-mode-chip {
    flex: 0 0 auto;
    font-weight: 700;
}

.random-groups-switch {
    flex: 0 0 auto;
    transform: scale(0.85);
    transform-origin: right center;
}

.random-groups-switch :deep(.v-label) {
    font-size: 0.8rem;
}

.details-readonly {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 10px;
    background: rgba(99, 102, 241, 0.06);
    border: 1px solid rgba(99, 102, 241, 0.18);
}

.details-readonly__row {
    display: grid;
    grid-template-columns: 110px 1fr;
    align-items: baseline;
    gap: 12px;
}

.details-readonly__row--block {
    grid-template-columns: 1fr;
    gap: 4px;
}

.details-readonly__label {
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: rgba(100, 116, 139, 0.95);
    font-weight: 600;
}

.details-readonly__value {
    font-size: 0.95rem;
    font-weight: 500;
    color: #1e293b;
    word-break: break-word;
}

.details-readonly__value--multiline {
    white-space: pre-wrap;
    font-weight: 400;
    line-height: 1.5;
}

.group-dialog-add-students {
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px dashed rgba(99, 102, 241, 0.35);
    background: rgba(99, 102, 241, 0.05);
}

.group-card-grid {
    display: grid;
    gap: 10px;
}

.group-card-block {
    background-color: #eef6ff !important;
    border-color: transparent !important;
    border-radius: 8px !important;
    min-width: 0;
    border-color: rgba(37, 99, 235, 0.16) !important;
}

.group-grade-overview {
    padding-top: 8px;
    border-top: 1px solid rgba(100, 116, 139, 0.14);
}

.group-grade-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.group-grade-row {
    padding: 6px 0;
}

.group-grade-row + .group-grade-row {
    border-top: 1px solid rgba(100, 116, 139, 0.1);
}

.group-grade-row__student {
    min-width: 140px;
}

.group-grade-row__comment {
    margin-top: 2px;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.student-card-grid {
    display: grid;
    gap: 10px;
}

.student-card-block {
    border-color: transparent !important;
    border-radius: 8px !important;
    min-width: 0;
}

.student-comment-preview {
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.student-card-block--type-empty {
    background-color: #ffffff !important;
    border-color: rgba(148, 163, 184, 0.18) !important;
}

.student-card-block--student {
    background-color: #eef6ff !important;
    border-color: rgba(37, 99, 235, 0.16) !important;
}

.student-card-block--type-1 {
    background-color: #eef6ff !important;
    border-color: rgba(37, 99, 235, 0.16) !important;
}

.student-card-block--type-2 {
    background-color: #f0fdf4 !important;
    border-color: rgba(22, 163, 74, 0.16) !important;
}

.student-card-block--type-3 {
    background-color: #fff7ed !important;
    border-color: rgba(234, 88, 12, 0.16) !important;
}

.student-card-block--type-4 {
    background-color: #f5f3ff !important;
    border-color: rgba(124, 58, 237, 0.16) !important;
}

.student-card-block--type-5 {
    background-color: #fef2f2 !important;
    border-color: rgba(220, 38, 38, 0.14) !important;
}

.student-card-block--type-6 {
    background-color: #ecfeff !important;
    border-color: rgba(8, 145, 178, 0.16) !important;
}

@media (min-width: 900px) {
    .group-card-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .student-card-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>

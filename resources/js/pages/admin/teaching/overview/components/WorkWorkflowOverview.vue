<template>
    <section class="work-workflow" aria-label="Ablauf der Arbeit">
        <WorkAssessmentSummary v-if="!work.network_test && !openingStatusPending" :work="work" :course="course" :date="date" :assessment="assessment" :assessment-run="confirmedRun"
            :compact="compactAssessment"
            :can-add-test="active && automation && linked && assessment?.status === 'found' && !assessment.deletionPending
                && !work.status?.student_distribution?.published_at"
            :disabled="mutationDisabled" @add-test="exercise?.openMcSelection()" />
        <header class="work-workflow__header">
            <h3>Ablauf der Arbeit</h3>
            <div v-if="active && !work.network_test" class="work-workflow__check" :data-primary="nextAction?.action === 'check'">
                <v-btn color="primary" variant="tonal" prepend-icon="mdi-refresh" min-height="44" :loading="checkingOverall"
                    :disabled="checkingOverall || (disabled && !activity)" @click="checkOverall">Gesamtstatus prüfen</v-btn>
            </div>
            <p v-if="!work.network_test && (overallCheckedAt || lastCheck) && !activity" data-testid="work-dialog-last-check">
                Zuletzt geprüft: {{ overallCheckedAt || lastCheck }}
            </p>
        </header>
        <template v-if="work.network_test">
            <div class="work-workflow__phases">
                <article v-for="phase in networkPhases" :key="phase.key" class="work-phase"
                    :class="{ 'work-phase--complete': phase.complete, 'work-phase--current': phase.next, 'work-phase--locked': phase.locked,
                        'work-phase--next': phase.next, 'work-phase--next-assessment': phase.next }">
                    <div class="work-phase__heading-row">
                        <h4 class="work-phase__heading work-phase__header">
                            <span class="work-phase__icon" :class="{ 'work-phase__icon--closed': phase.closed || phase.locked, 'text-success': phase.complete }">
                                <v-icon :icon="phase.closed || phase.locked ? 'mdi-lock' : phase.complete ? 'mdi-check-bold' : phaseIcons[phase.key]"
                                    size="19" aria-hidden="true" />
                            </span>
                            <span class="work-phase__caption">
                                <span class="work-phase__title" :class="{ 'text-success': phase.complete }">{{ phaseLabels[phase.key] }}</span>
                                <span v-if="phase.key === 'preparation'" class="work-phase__item-label work-phase__network-test-summary">
                                    <strong class="work-phase__folder-name work-phase__network-test-name" tabindex="0">
                                        {{ work.network_test.dropbox_folder?.name || work.network_test.title }}
                                        <v-tooltip activator="parent" location="bottom" open-on-focus :max-width="420"
                                            content-class="work-preparation-path-tooltip" :text="work.network_test.title" />
                                    </strong>
                                    <span v-if="work.network_test.points">· {{ networkTestPoints }} Punkte</span>
                                    <span v-if="work.network_test.room_plan_mode">
                                        · {{ work.network_test.room_plan_mode === 'random' ? 'Zufälliger Raumplan' : 'Fixer Raumplan' }}
                                    </span>
                                </span>
                                <span v-else-if="phase.next" class="work-phase__status text-orange-darken-2 font-weight-bold">Nächster Schritt</span>
                                <span v-else-if="phase.status" class="work-phase__status">{{ phase.status }}</span>
                                <span v-if="phase.key === 'submission' && networkReopeningFeedback" class="work-phase__status" role="status">
                                    {{ networkReopeningFeedback }}
                                </span>
                            </span>
                        </h4>
                        <div v-if="phase.key === 'preparation'" class="work-phase__heading-action work-phase__heading-action--preparation">
                            <NetworkTestOverview :key="work.network_test.id" :test="work.network_test"
                                :work="work" :work-id="work.id" :course-id="work.teaching_course_id" :date="date" />
                        </div>
                        <div v-else-if="phase.key === 'provision'" class="work-phase__heading-action align-self-center">
                            <NetworkTestTimingSettings :key="work.network_test.id" :test="work.network_test"
                                :work-id="work.id" :course-id="work.teaching_course_id"
                                :disabled="!active || mutationDisabled || phase.locked" @updated="emit('test-updated', $event)" />
                        </div>
                        <div v-else-if="phase.key === 'submission'" class="work-phase__heading-action align-self-center">
                            <NetworkTestReopening v-if="phase.closed" :key="work.network_test.id" :test-id="work.network_test.id"
                                :date="date || work.date_for_all_groups" :disabled="!active || mutationDisabled" @updated="updateNetworkReopening" />
                            <v-btn type="button" icon width="40" height="40" variant="text"
                                aria-label="Abgaben anzeigen" aria-haspopup="dialog" :disabled="phase.locked"
                                @click="!phase.locked && (networkReview = work.network_test)">
                                <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                                <v-tooltip activator="parent" location="top" open-on-focus text="Abgaben anzeigen" />
                            </v-btn>
                        </div>
                        <div v-else-if="phase.key === 'assessment'" class="work-phase__heading-action align-self-center">
                            <v-btn type="button" icon width="40" :height="phase.next ? 48 : 44" variant="text"
                                aria-label="Praxis auswerten" aria-haspopup="dialog" :disabled="phase.locked"
                                @click="!phase.locked && (networkPracticalReview = work.network_test)">
                                <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                                <v-tooltip activator="parent" location="top" open-on-focus text="Praxis auswerten" />
                            </v-btn>
                        </div>
                    </div>
                    <div v-if="phase.key === 'provision'" class="work-phase__body">
                        <WorkNetworkTest :key="work.network_test.id" :test="work.network_test" :now="now"
                            :active="active" :disabled="mutationDisabled || phase.locked" :preparation-locked="phase.locked"
                            @updated="emit('test-updated', $event)" />
                        <v-btn v-if="noticeReleased || hasPortalNotices" variant="text" min-height="44" prepend-icon="mdi-email-outline"
                            aria-haspopup="dialog" :disabled="!active || mutationDisabled" @click="assignmentMail?.open()">{{ noticeActionLabel }}</v-btn>
                        <v-btn v-if="hasPastTaskMail" variant="text" min-height="44" prepend-icon="mdi-history"
                            aria-haspopup="dialog" :disabled="!active" @click="assignmentMail?.open(true)">Frühere Aufgabenmails ansehen</v-btn>
                    </div>
                    <div v-else-if="(phase.key === 'assessment' && !phase.locked) || (phase.key === 'preparation' && work.network_test.dropbox_folder)"
                        class="work-phase__body">
                        <NetworkTestDropboxStatus v-if="phase.key === 'preparation'" :test="work.network_test"
                            :disabled="!active || mutationDisabled" show-steps @updated="emit('test-updated', $event)" />
                        <template v-else>
                            <div class="work-phase__actions work-phase__actions--network-assessment">
                                <v-btn type="button" variant="tonal" size="small" :min-height="phase.next ? 48 : 44"
                                    prepend-icon="mdi-file-import-outline" class="work-phase__network-import text-none"
                                    :disabled="!active || mutationDisabled || networkStatus !== 'ended'"
                                    @click="emit('import', work, Boolean(work.network_test.assessment_dropbox))">Beurteilungen importieren</v-btn>
                                <NetworkTestTextPrompt :key="work.network_test.id" :test-id="work.network_test.id"
                                    class="workflow-command workflow-command--tonal" :data-primary="phase.next" :recommended="phase.next"
                                    :disabled="!active || mutationDisabled || networkStatus !== 'ended'" />
                            </div>
                            <div class="work-phase__item work-phase__item--assessment">
                                <span v-if="networkImportedCount" class="text-body-2 text-success" role="status">
                                    {{ networkImportedCount }} {{ networkImportedCount === 1 ? 'Beurteilung übernommen' : 'Beurteilungen übernommen' }}
                                </span>
                                <div class="work-phase__actions work-phase__actions--assessment">
                                    <WorkEvaluationPdf :work="work" />
                                </div>
                            </div>
                        </template>
                    </div>
                </article>
                <section v-if="networkVisibilityAvailable" class="work-phase" aria-label="Sichtbarkeit">
                    <div class="work-phase__heading-row">
                        <h4 class="work-phase__heading work-phase__header">
                            <span class="work-phase__icon"><v-icon icon="mdi-eye-outline" size="19" aria-hidden="true" /></span>
                            <span class="work-phase__title">Sichtbarkeit</span>
                        </h4>
                    </div>
                    <div class="work-phase__body">
                        <WorkGradeVisibility mode="visibility" :work="work" :disabled="!active || mutationDisabled"
                            @saved="emit('saved', $event)" />
                        <div class="work-assessment-notice" role="group" aria-label="Ergebnis-E-Mail">
                            <p v-if="networkGradesVisible" aria-live="polite">{{ resultNotificationLabel }}</p>
                            <p v-else id="network-result-mail-availability">Zuerst die Bewertungen und Praxisergebnisse freigeben.</p>
                            <v-btn variant="tonal" min-height="44" prepend-icon="mdi-email-outline" aria-haspopup="dialog"
                                :aria-describedby="networkGradesVisible ? undefined : 'network-result-mail-availability'"
                                :disabled="!active || mutationDisabled || !networkGradesVisible"
                                @click.stop="networkResultMailOpen = true">Schüler:innen per E-Mail verständigen</v-btn>
                        </div>
                    </div>
                </section>
            </div>
            <WorkResultNotification v-if="networkResultMailOpen && networkVisibilityAvailable && networkGradesVisible"
                v-model="networkResultMailOpen" :work="work" :date="date" @saved="emit('saved', $event)" />
            <NetworkTestSubmissions v-model="networkReview" mode="roster" />
            <NetworkTestSubmissions v-model="networkPracticalReview" mode="practical" />
        </template>
        <WorkCheckProgress v-if="!work.network_test" :state="overallProgress" overall />
        <p v-if="!work.network_test && overallMessage" :role="overallError ? 'alert' : 'status'" class="work-workflow__result" :class="{ 'text-error': overallError }">
            {{ overallMessage }}
        </p>
        <v-alert v-if="!work.network_test && activity" role="status" type="info" variant="tonal" density="compact" class="mb-3" data-testid="assessment-background-status">
            {{ assessmentActivityLabel(activity) }}
        </v-alert>
        <WorkQueueProgress v-if="!work.network_test && active" ref="queueProgress" :work="work" :date="date" :user-id="admin.config?.user?.id"
            @assessment-completed="assessmentCompleted" @portal-completed="emit('saved', $event)" />
        <WorkDeliveryStatus v-if="!work.network_test" :work="work" :date="date" :state="assessment"
            :exercise-ready="exerciseReady" :workflow-progress="workflowProgress"
            :disabled="provisionDisabled" :workflow-assessment-locked="Boolean(phaseLockReason('assessment'))"
            @import="forwardImport" @saved="emit('saved', $event)" @portal-target="openPortalTarget">
            <template v-if="$slots['secondary-actions']" #notification-actions><slot name="secondary-actions" /></template>
            <template #workflow="{ stages, openStage, release, releasePrepared, releasePaused, releaseAvailable, openRelease, dispatch }">
                <div v-if="openingStatusPending" class="work-workflow__phases work-workflow__loading text-body-2" role="status">
                    Arbeitsstatus wird geladen …
                </div>
                <div v-show="!openingStatusPending" class="work-workflow__phases">
                    <article v-for="phase in phasesFor(stages, dispatch)"
                        :key="phase.key" class="work-phase"
                        :class="{ 'work-phase--current': phase.current && (phase.primary || phase.nextLabel === 'Abgeben'),
                            'work-phase--complete': phase.complete, 'work-phase--locked': phase.locked,
                            'work-phase--next': phase.next, 'work-phase--next-assessment': phase.nextLabel === 'Bewerten',
                            'work-phase--next-copy': phase.portalNext }">
                        <div class="work-phase__heading-row" :class="{ 'work-phase__heading-row--submission': phase.key === 'submission' }">
                            <h4 class="work-phase__heading work-phase__header">
                                <span class="work-phase__icon" :class="{ 'work-phase__icon--closed': phase.closed && !phase.locked,
                                    'text-success': phase.complete && !phase.closed && !phase.locked }">
                                    <v-icon :icon="phase.displayIcon" size="19" aria-hidden="true" />
                                </span>
                                <span class="work-phase__caption">
                                    <span class="work-phase__title" :class="{ 'text-success': phase.complete }">{{ phase.title }}</span>
                                    <span v-if="phase.key === 'assessment' && lastEvaluation" class="work-phase__status"
                                        data-testid="work-dialog-last-evaluation">{{ lastEvaluation }}</span>
                                    <span v-if="phase.key === 'provision' && !phase.locked" class="work-phase__status">{{ phase.status }}</span>
                                    <span v-if="phase.next" class="work-phase__status text-orange-darken-2 font-weight-bold">
                                        Nächster Schritt<span v-if="phase.nextLabel && phase.nextLabel !== phase.title && phase.primary !== 'copy-portal'"> · {{ phase.nextLabel }}</span>
                                    </span>
                                    <span v-if="phase.key === 'preparation' && confirmedPreparationFolder"
                                        :key="confirmedPreparationFolder.id + ':' + date" tabindex="0" class="work-phase__status work-phase__folder-name"
                                        @mouseenter="loadPreparationPath" @focus="loadPreparationPath">
                                        {{ confirmedPreparationFolder.name }}
                                        <v-tooltip activator="parent" location="bottom" open-on-focus :max-width="420" content-class="work-preparation-path-tooltip"
                                            :text="preparationPath || (preparationPathFailed ? 'Dropbox-Pfad konnte nicht geladen werden.' : 'Dropbox-Pfad wird geladen …')" />
                                    </span>
                                    <span v-else-if="phase.key !== 'provision' && phase.status && (!phase.locked || phase.closed)" class="work-phase__status">
                                        {{ phase.status }}
                                    </span>
                                    <span v-if="phase.locked" class="work-phase__status">{{ phase.lockReason }}</span>
                                    <span v-if="phase.key === 'preparation' && confirmedPreparationFolder && !phase.complete && phase.status !== 'Prüfungsordner bestätigt'"
                                        class="work-phase__status">{{ phase.status }}</span>
                                </span>
                            </h4>
                            <div v-if="phase.key === 'preparation' && (automation || linked)"
                                class="work-phase__heading-action work-phase__heading-action--preparation">
                                <WorkFolderStatus v-if="linked && !directExerciseFolder" :work="work" :date="date" icon-only :disabled="disabled" />
                                <WorkExerciseStatus :work="work" :course="course" :date="date" :state="assessment" action="manage"
                                    :direct-portal-folder="Boolean(directExerciseFolder)"
                                    :disabled="disabled || !linked" @deleted="exercise?.recheck()" />
                            </div>
                            <div v-else-if="phase.key === 'provision' && releaseEnded && !phase.locked" class="work-phase__heading-action">
                                <v-btn icon width="40" height="40" variant="text" aria-label="Freigabe ansehen" aria-haspopup="dialog"
                                    :disabled="mutationDisabled || !releaseAvailable" @click.stop="openProvisionDialog(openRelease)">
                                    <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                                    <v-tooltip activator="parent" location="top" open-on-focus text="Freigabe ansehen" />
                                </v-btn>
                            </div>
                            <div v-else-if="phase.key === 'submission' && !phase.locked" class="work-phase__heading-action work-phase__heading-action--submission"
                                :data-primary="phase.primary === 'submission'">
                                <div v-if="!portalTargetPending && !stages[0]?.simulation" class="workflow-command work-phase__copy-action"
                                    :data-primary="phase.primary === 'copy-portal'">
                                    <WorkPortalSubmissionCopy :work="work" :date="date"
                                        :closed="workflowProgress.portalSubmissionClosed" :recommended="phase.primary === 'copy-portal'" :disabled="mutationDisabled"
                                        @saved="emit('saved', $event)" />
                                </div>
                                <WorkSubmissionReopening v-if="portalClosureNotice" :work="work" :date="date" :now="now"
                                    :disabled="mutationDisabled" @saved="emit('saved', $event)" />
                                <WorkSubmissionMethod :work="work" :date="date" :portal-closure-notice="portalClosureNotice"
                                    :students="course?.students_info"
                                    :disabled="mutationDisabled" @saved="emit('saved', $event)" />
                            </div>
                            <div v-else-if="phase.key === 'assessment'" class="work-phase__heading-action">
                                <WorkEvaluationPdf :work="work" icon-only />
                                <div v-if="stages[1] && (!phase.locked || lastEvaluation)"
                                    class="workflow-command" :data-primary="phase.primary === 'manual'">
                                    <v-btn icon width="44" height="44" variant="text" :aria-label="assessmentActionLabel(stages[1])"
                                        aria-haspopup="dialog" :disabled="mutationDisabled || phase.locked" @click.stop="openStage(stages[1])">
                                        <v-icon icon="mdi-cog-outline" size="20" aria-hidden="true" />
                                        <v-tooltip activator="parent" location="top" open-on-focus :text="assessmentActionLabel(stages[1])" />
                                    </v-btn>
                                </div>
                            </div>
                        </div>
                        <div v-if="phase.key !== 'provision' || phase.provisionDetails.length || hasTaskLogs || hasPastTaskMail || hasPortalNotices || (!phase.locked && !releaseEnded)"
                            class="work-phase__body"
                            :class="{ 'work-phase__body--preparation': phase.key === 'preparation',
                                'work-phase__body--closed-portal': phase.key === 'submission' && workflowProgress.portalSubmissionClosed }">
                            <template v-if="phase.key === 'preparation'">
                                <div v-show="automation || linked" class="work-phase__item" role="group" :aria-label="directExerciseFolder ? 'Dropbox-Prüfungsordner' : 'Leistungsfeststellung'">
                                    <div class="work-phase__actions">
                                        <div class="workflow-command" :data-primary="phase.primary === 'link'">
                                            <WorkImportActions :work="work" :date="date" link-only :disabled="mutationDisabled" @link="emit('link', $event)" />
                                        </div>
                                        <div class="workflow-command" :data-primary="phase.primary === 'create'">
                                            <WorkExerciseStatus :work="work" :course="course" :date="date" :state="assessment" action="create"
                                                :can-create="automation && linked && !activity && !directExerciseFolder" :disabled="disabled || !linked"
                                                @create="exercise?.openDialog()" />
                                        </div>
                                        <div class="workflow-command workflow-command--check">
                                            <WorkExerciseExport :ref="trackExercise" :work="work" :course="course" :date="date" :active="active"
                                                :disabled="disabled" :check-progress="checkProgress" passive-status hide-folder-name hide-activator hide-mc-test hide-check-time hide-status-check
                                                @exercise-status="emit('exercise-status', $event)" @progress-checked="emit('progress-checked', $event)"
                                                @assessment-recheck="queueProgress?.restart()" @deadline-saved="emit('deadline-saved', $event)" @check-busy="emit('check-busy', $event)" @busy="emit('busy', $event)" />
                                        </div>
                                    </div>
                                </div>
                            </template>
                            <template v-else-if="phase.key === 'provision'">
                                <div class="work-phase__item" role="group" aria-label="Bereitstellung">
                                    <div v-if="phase.provisionDetails.length" class="work-phase__item-label work-phase__item-label--provision">
                                        <WorkDispatchStatus :provision-summary="phase.provisionDetails" />
                                    </div>
                                    <div v-if="!phase.locked && !releaseEnded" class="work-phase__actions">
                                        <div class="workflow-command" :data-primary="phase.primary === 'provision'">
                                            <v-btn v-if="showPortalAction(release, releasePrepared, releasePaused)" aria-haspopup="dialog"
                                                :prepend-icon="release ? 'mdi-pause' : releasePaused ? 'mdi-pencil-outline' : 'mdi-play'"
                                                :disabled="mutationDisabled || !releaseAvailable" @click="openProvisionDialog(openRelease)">
                                                {{ release ? 'Freigabe verwalten' : releasePaused ? 'Freigabe bearbeiten' : work.can_end_email_release ? 'Freigabe verwalten' : 'Jetzt freigeben' }}
                                            </v-btn>
                                            <WorkProvisionMethod :work="work" :date="date" :disabled="mutationDisabled" :portal-available="releaseAvailable"
                                                :hide-activator="showPortalAction(release, releasePrepared, releasePaused)"
                                                @saved="emit('saved', $event)" @portal="openProvisionDialog(openRelease)" />
                                        </div>
                                    </div>
                                    <div v-if="(noticeReleased && !phase.locked) || hasPortalNotices || hasPastTaskMail" class="work-phase__actions">
                                        <v-btn v-if="(noticeReleased && !phase.locked) || hasPortalNotices" variant="text" min-height="44" prepend-icon="mdi-email-outline"
                                            aria-haspopup="dialog" :disabled="!active || mutationDisabled" @click="assignmentMail?.open()">{{ noticeActionLabel }}</v-btn>
                                        <v-btn v-if="hasPastTaskMail" variant="text" min-height="44" prepend-icon="mdi-history"
                                            aria-haspopup="dialog" :disabled="!active" @click="assignmentMail?.open(true)">Frühere Aufgabenmails ansehen</v-btn>
                                    </div>
                                    <details v-if="hasTaskLogs" class="work-phase__details">
                                        <summary>Bereitstellungsbelege der Arbeit</summary>
                                        <div class="workflow-command"><WorkDispatchLog :work="work" :purposes="['tasks', 'provision']" /></div>
                                    </details>
                                </div>
                            </template>
                            <template v-else-if="phase.key === 'submission'">
                                <div class="work-phase__item" role="group" aria-label="Abgabe">
                                    <div class="work-phase__item-label">
                                        <template v-if="!workflowProgress.portalSubmissionClosed">
                                            <strong>Abgabe</strong>
                                            <span>{{ submissionStatus }}</span>
                                            <span v-if="portalSubmissionCount">{{ portalSubmissionCount }} Schüler:innen mit Portalabgabe</span>
                                            <span v-else-if="stages[0]?.count || stages[0]?.complete">{{ stepStatus(stages[0]) }}</span>
                                        </template>
                                        <span v-if="reopenedCount">Upload für {{ reopenedCount }} wieder geöffnet</span>
                                        <span v-if="workflowProgress.portalCopyPending && !releaseEnded">Die Bereitstellung muss vor dem Kopieren endgültig beendet sein.</span>
                                        <span v-else-if="phase.primary === 'link-portal-target'">Für diesen Termin fehlt der zugeordnete Dropbox-Prüfungsordner.</span>
                                        <span v-else-if="phase.primary === 'check-portal-target'">Der gespeicherte Prüfungsordner ist für diesen Termin noch nicht bestätigt.</span>
                                        <span v-if="lastCollection" data-testid="work-dialog-last-collection">Zuletzt eingesammelt: {{ lastCollection }}</span>
                                    </div>
                                    <div v-if="!phase.locked" class="work-phase__actions">
                                        <div class="workflow-command" :data-primary="phase.primary === 'collect'">
                                            <WorkSubmissionCollection v-if="!workflowProgress.submissionComplete && releaseEnded && !stages[0]?.simulation" :work="work" :date="date"
                                                :repeat="Boolean(lastCollection)" :disabled="mutationDisabled" hide-portal-action />
                                        </div>
                                        <div v-if="portalTargetPending" class="workflow-command" data-primary="true">
                                            <v-btn min-height="48" variant="tonal" prepend-icon="mdi-folder-link-outline"
                                                :disabled="mutationDisabled" @click.stop="openPortalTarget">{{ phase.nextLabel }}</v-btn>
                                        </div>
                                    </div>
                                </div>
                            </template>
                            <template v-else>
                                <div class="work-phase__item work-phase__item--assessment" role="group" aria-label="Bewertung">
                                    <div v-if="!phase.complete" class="work-phase__item-label">
                                        <strong>Bewertung</strong>
                                        <span data-testid="work-detail-progress">{{ assessmentProgress ?? stepStatus(stages[1]) }}</span>
                                    </div>
                                    <div class="work-phase__actions work-phase__actions--assessment">
                                        <div v-if="!phase.locked && automation" class="workflow-command workflow-command--tonal"
                                            :data-primary="phase.primary === 'grade'">
                                            <WorkGradingAction :work="work" :date="date" :repeat="stages[1]?.complete && !stages[1]?.manuallyCompleted"
                                                :recommended="phase.primary === 'grade'" :disabled="mutationDisabled || !canCopyGradingContext(stages)" copy-on-open />
                                        </div>
                                        <div v-if="!phase.locked && automation" class="workflow-command workflow-command--tonal">
                                            <v-btn :disabled="mutationDisabled" variant="tonal" size="small" prepend-icon="mdi-file-import-outline"
                                                @click.stop="forwardImport(work, false, { date, automatic: true })">Beurteilungen importieren</v-btn>
                                        </div>
                                    </div>
                                </div>
                                <div v-if="!phase.locked && stages[2] && !stages[2].blocked && !stages[2].complete"
                                    class="work-phase__actions work-phase__actions--assessment">
                                    <div class="workflow-command" :data-primary="phase.primary === 'publish'">
                                        <v-btn :disabled="mutationDisabled" variant="text" :prepend-icon="stages[2].icon"
                                            @click.stop="openStage(stages[2])">{{ stages[2].title }}</v-btn>
                                    </div>
                                </div>
                                <component :is="hasAssessedResults ? 'section' : 'details'"
                                    v-if="hasAssessedResults || !phase.locked"
                                    class="work-phase__details work-phase__details--results" aria-label="Sichtbarkeit der Bewertungen"
                                    :open="!hasAssessedResults && phase.primary === 'visibility' ? true : undefined">
                                    <summary v-if="!hasAssessedResults">Sichtbarkeit der Bewertungen</summary>
                                    <WorkGradeVisibility mode="visibility" :work="work" :disabled="mutationDisabled || phase.locked"
                                        @saved="emit('saved', $event)">
                                        <template #visible-actions>
                                            <div v-if="stages[3]" class="work-assessment-notice" role="group" aria-label="Verständigung">
                                                <p aria-live="polite" :class="stages[3].confirmed ? 'text-success font-weight-bold' : stages[3].postmarkFailed ? 'text-error' : stages[3].postmarkPending ? 'text-warning' : ''"><v-icon icon="mdi-bell-outline" size="18" aria-hidden="true" />
                                                    <span>{{ resultNotificationLabel }}</span>
                                                </p>
                                                <v-btn v-if="!stages[3].confirmed" variant="tonal" min-height="44" prepend-icon="mdi-bell-outline" aria-haspopup="dialog"
                                                    :disabled="mutationDisabled || phase.locked" @click.stop="openStage(stages[3])">Schüler:innen informieren</v-btn>
                                                <v-btn v-if="stages[3].confirmed && hasPostmarkEvidence" icon="mdi-refresh" variant="text" size="small"
                                                    aria-label="Versandstatus prüfen" title="Versandstatus prüfen" :loading="checkingPostmark" :disabled="checkingPostmark"
                                                    @click.stop="refreshPostmarkEvidence" />
                                            </div>
                                            <p v-if="postmarkCheckError" class="text-error text-caption" role="alert">{{ postmarkCheckError }}</p>
                                        </template>
                                    </WorkGradeVisibility>
                                </component>
                            </template>
                        </div>
                    </article>
                </div>
            </template>
        </WorkDeliveryStatus>
        <WorkAssignmentMail ref="assignmentMail" :work="work" :date="date" :disabled="mutationDisabled || provisionDisabled"
            :released="noticeReleased" @saved="emit('saved', $event)" />
        <footer class="work-workflow__footer">
            <div v-if="$slots['secondary-actions']" class="workflow-command"><slot name="secondary-actions" /></div>
        </footer>
    </section>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { folders, show } from '@/actions/App/Http/Controllers/Admin/Teaching/WorkDropboxController'
import { deliveryStatus, refreshPostmark } from '@/actions/App/Http/Controllers/Admin/Teaching/WorkResultNotificationController'
import { formatViennaDateTime } from '@/helpers/date'
import { assessmentActivityLabel, workAssessmentActivity } from '@/helpers/workAssessmentRun'
import { workAutomationEnabled } from '@/helpers/workAutomation'
import { workProvisionEvidence, workStudentDistribution } from '@/helpers/workDispatch'
import { workDropboxKey, workDropboxStates, workExerciseCheck } from '@/helpers/workDropbox'
import { confirmedExerciseFolder, workFolderNeedsRetry, workGradesVisible } from '@/helpers/workOverview'
import { currentResultMailDeliveries, networkWorkCompletedImports, workResultNotificationLabel, workWorkflowProgress } from '@/helpers/workProgress'
import { personalWorkAssessment } from '@/helpers/workSubmission'
import NetworkTestSubmissions from '@/pages/admin/teachingTools/NetworkTestSubmissions.vue'
import NetworkTestTextPrompt from '@/pages/admin/teachingTools/NetworkTestTextPrompt.vue'
import NetworkTestDropboxStatus from '@/pages/admin/teachingTools/NetworkTestDropboxStatus.vue'
import { networkPreparationBlocked as preparationBlocked, networkReviewLocked as reviewLocked, networkTestStatusAt } from '@/pages/admin/teachingTools/networkTestDisplay'
import NetworkTestOverview from '@/pages/admin/teachingTools/NetworkTestOverview.vue'
import NetworkTestTimingSettings from '@/pages/admin/teachingTools/NetworkTestTimingSettings.vue'
import NetworkTestReopening from '@/pages/admin/teachingTools/NetworkTestReopening.vue'
import { useAdminStore } from '@/stores/admin/AdminStore'
import WorkAssignmentMail from './WorkAssignmentMail.vue'
import WorkAssessmentSummary from './WorkAssessmentSummary.vue'
import WorkCheckProgress from './WorkCheckProgress.vue'
import WorkDeliveryStatus from './WorkDeliveryStatus.vue'
import WorkDispatchLog from './WorkDispatchLog.vue'
import WorkDispatchStatus from './WorkDispatchStatus.vue'
import WorkEvaluationPdf from './WorkEvaluationPdf.vue'
import WorkExerciseExport from './WorkExerciseExport.vue'
import WorkExerciseStatus from './WorkExerciseStatus.vue'
import WorkFolderStatus from './WorkFolderStatus.vue'
import WorkGradeVisibility from './WorkGradeVisibility.vue'
import WorkGradingAction from './WorkGradingAction.vue'
import WorkImportActions from './WorkImportActions.vue'
import WorkNetworkTest from './WorkNetworkTest.vue'
import WorkProvisionMethod from './WorkProvisionMethod.vue'
import WorkQueueProgress from './WorkQueueProgress.vue'
import WorkResultNotification from './WorkResultNotification.vue'
import WorkSubmissionMethod from './WorkSubmissionMethod.vue'
import WorkSubmissionCollection from './WorkSubmissionCollection.vue'
import WorkPortalSubmissionCopy from './WorkPortalSubmissionCopy.vue'
import WorkSubmissionReopening from './WorkSubmissionReopening.vue'
import { createWorkCheckStream, useWorkCheckProgress } from './workCheckProgress'

const props = defineProps({ work: { type: Object, required: true }, course: Object, date: { type: String, default: '' },
    now: Number, active: { type: Boolean, default: true }, disabled: Boolean, linkError: Boolean,
    assessment: Object, exerciseReady: Boolean, checkProgress: Boolean, assessmentCount: String, compactAssessment: Boolean,
    lastCollection: String, lastCheck: String })
const emit = defineEmits(['link', 'import', 'saved', 'exercise-status', 'progress-checked', 'deadline-saved', 'check-busy', 'busy', 'test-updated'])
const admin = useAdminStore()
const queueProgress = ref(null)
const activity = computed(() => workAssessmentActivity(admin.config?.user?.id, props.work))
const mutationDisabled = computed(() => props.disabled || Boolean(activity.value))
const networkReview = ref(null)
const networkReopeningFeedback = ref('')
const networkPracticalReview = ref(null)
const networkResultMailOpen = ref(false)
const assignmentMail = ref(null)
const confirmedRun = ref(null)
const checkingOverall = ref(false)
const overallCheckedAt = ref('')
const overallMessage = ref('')
const overallError = ref(false)
const { state: overallProgress, start: startOverallProgress, update: updateOverallProgress,
    finish: finishOverallProgress, reset: resetOverallProgress } = useWorkCheckProgress()
let overallRequest = null
let exercise = null

function trackExercise(component) {
    exercise = component
}

async function checkOverall() {
    if (!props.active || checkingOverall.value || (props.disabled && !activity.value)) return
    if (activity.value) {
        queueProgress.value?.restart()
        return
    }
    const progressId = crypto.randomUUID()
    const operation = startOverallProgress(props.work.id, progressId, [], true)
    const request = new AbortController()
    overallRequest = request
    const stream = createWorkCheckStream(progress => updateOverallProgress(operation, progress))
    stream.options.signal = request.signal
    checkingOverall.value = true
    overallMessage.value = ''
    overallError.value = false
    try {
        const data = await exercise?.checkOverall({ progressId, stream })
        if (request !== overallRequest) return
        const saved = data?.saved_work
        if (String(saved?.id) !== String(props.work.id) || String(saved?.teaching_course_id) !== String(props.work.teaching_course_id)) {
            throw new Error('Der Arbeitsstatus konnte nicht bestätigt werden.')
        }
        finishOverallProgress(operation, data.progress || null)
        emit('saved', saved)
        const checkedAt = Date.parse(data.workflow_checked_at)
        if (Number.isFinite(checkedAt)) {
            overallCheckedAt.value = new Intl.DateTimeFormat('de-AT', { timeZone: 'Europe/Vienna', dateStyle: 'short', timeStyle: 'short' }).format(checkedAt)
        }
        const portal = data.portal_reconciliation
        if (portal?.total) {
            overallMessage.value = [`${portal.confirmed} von ${portal.total} Portaldateien in Dropbox bestätigt`,
                portal.missing === 1 ? '1 fehlt' : portal.missing && `${portal.missing} fehlen`,
                portal.different === 1 ? '1 weicht ab' : portal.different && `${portal.different} weichen ab`,
                portal.unverifiable && `${portal.unverifiable} nicht prüfbar`].filter(Boolean).join(' · ') + '.'
        }
        const message = portal?.message || data.collection_error?.message
            || (data.exercise?.status === 'unknown' && data.exercise?.message)
        overallError.value = Boolean(message)
        if (message) overallMessage.value = [overallMessage.value, message].filter(Boolean).join(' ')
    } catch (failure) {
        if (request !== overallRequest) return
        finishOverallProgress(operation, { ...overallProgress.value, state: 'failed' }, true)
        overallError.value = true
        overallMessage.value = Object.values(failure.response?.data?.errors || {}).flat()[0]
            || failure.response?.data?.message || failure.message || 'Der Arbeitsstatus konnte nicht geprüft werden. Bitte erneut versuchen.'
    } finally {
        if (request === overallRequest) {
            overallRequest = null
            checkingOverall.value = false
        }
    }
}

function resetOverallCheck() {
    overallRequest?.abort()
    overallRequest = null
    resetOverallProgress()
    checkingOverall.value = false
    overallCheckedAt.value = ''
    overallMessage.value = ''
    overallError.value = false
}

watch([() => props.work.id, () => props.course?.id, () => props.date, () => props.active,
    () => admin.config?.user?.id], resetOverallCheck, { flush: 'sync' })
onBeforeUnmount(resetOverallCheck)

function openPortalTarget() {
    const date = workflowProgress.value.portalCopyDate
    if (!date || mutationDisabled.value || phaseLockReason('submission')) return
    emit('link', props.work, { portalDate: date })
}

function assessmentCompleted(run) {
    if (!run.date || !props.date || run.date === props.date) {
        confirmedRun.value = run
        exercise?.refreshStored()
    }
}

async function openProvisionDialog(open) {
    const workId = props.work.id
    const date = props.date
    await nextTick()
    if (props.work.id === workId && props.date === date && props.active && !provisionDisabled.value) open()
}

watch([() => props.work.id, () => props.date], () => { confirmedRun.value = null })

const key = computed(() => workDropboxKey(admin.config?.user?.id, props.work))
const binding = computed(() => workDropboxStates.get(key.value))
const checked = computed(() => workExerciseCheck(key.value, props.work, props.date))
const linked = computed(() => Boolean(binding.value?.module_link?.folder?.id || binding.value?.folder?.id))
const automation = computed(() => workAutomationEnabled(props.work))
const openingStatusPending = computed(() => {
    if (workflowProgress.value.portalCopyPending) return false
    if (!props.active || !automation.value || !key.value
        || String(props.course?.id) !== String(props.work.teaching_course_id)) return false
    return props.assessment ? props.assessment.initialCheckPending === true : !checked.value
})
const connectionStatus = computed(() => {
    if (!automation.value) return 'Manuelle Beurteilung'
    if (props.linkError || (!binding.value && props.assessment?.status === 'unknown')) return 'Verknüpfung konnte nicht geladen werden'
    return binding.value ? 'Kein Lernmodul verknüpft' : 'Verknüpfung wird geladen …'
})
const assessmentStatus = computed(() => {
    if (activity.value) return assessmentActivityLabel(activity.value)
    if (!linked.value) return connectionStatus.value
    if (props.assessment?.deletionPending) return 'Löschung noch nicht bestätigt'
    if (props.assessment?.status === 'missing' && confirmedExerciseFolder(checked.value)?.id) return 'Prüfungsordner bestätigt'
    return { found: 'Prüfungsordner bestätigt', missing: 'Noch nicht erstellt', unknown: 'Status nicht bestätigt',
        checking: 'Statusprüfung läuft …' }[props.assessment?.status] || 'Noch nicht geprüft'
})
const hasTaskLogs = computed(() => (props.work.status?.dispatch_logs ?? []).some(log => log.sha256
    && ['dispatch_import', 'provision_import'].includes(log.origin) && ['tasks', 'provision'].includes(log.purpose)))
const releaseEnded = computed(() => Boolean(props.work.status?.student_distribution?.ended_at))
const provisionChannel = computed(() => props.work.status?.provision_method?.channel)
const noticeReleased = computed(() => props.work.network_test
    ? networkTestStatusAt(props.work.network_test, props.now) === 'running' && !networkPreparationBlocked.value
    : !releaseEnded.value && Boolean(workStudentDistribution(props.work)))
const hasPortalNotices = computed(() => Object.keys(props.work.status?.assignment_mail?.notifications || {}).length > 0)
const hasPastTaskMail = computed(() => Object.keys(props.work.status?.assignment_mail?.batches || {}).length > 0)
const noticeActionLabel = computed(() => noticeReleased.value ? 'Schüler:innen per E-Mail informieren' : 'Portal-Benachrichtigungen ansehen')
const submissionChannel = computed(() => props.work.status?.submission_method?.channel)
const workflowProgress = computed(() => workWorkflowProgress(props.work, props.date, props.now,
    props.assessment?.emailDispatch || checked.value?.data?.exercise?.email_dispatch || {}, props.course?.students_info || [],
    props.assessment || checked.value?.data?.exercise))
const hasAssessedResults = computed(() => workflowProgress.value.assessed > 0)
const resultNotificationLabel = computed(() => workResultNotificationLabel(workflowProgress.value.scoped, {
    includeCourseNotice: !props.work.network_test,
}))
const hasPostmarkEvidence = computed(() => currentResultMailDeliveries(workflowProgress.value.scoped).some(row => row.origin === 'schooltool_postmark'))
const checkingPostmark = ref(false)
const postmarkCheckError = ref('')
let postmarkCheckVersion = 0

async function refreshPostmarkEvidence() {
    if (checkingPostmark.value) return
    const workId = props.work.id
    const courseId = props.work.teaching_course_id
    const version = ++postmarkCheckVersion
    const before = JSON.stringify(props.work.result_mail_deliveries)
    postmarkCheckError.value = ''
    checkingPostmark.value = true
    try {
        let response = await axios.post(refreshPostmark.url(workId), props.date ? { date: props.date } : {})
        for (const delay of [0, 1500, 3000, 5000]) {
            if (delay) {
                await new Promise(resolve => setTimeout(resolve, delay))
                if (version !== postmarkCheckVersion) return
                response = await axios.get(deliveryStatus.url(workId))
            }
            if (version !== postmarkCheckVersion) return
            const data = response.data?.data
            if (String(data?.work_id) !== String(workId) || String(data?.course_id) !== String(courseId) || !Array.isArray(data.result_mail_deliveries)) {
                throw new Error('Versandstatus gehört nicht zu dieser Arbeit.')
            }
            if (JSON.stringify(data.result_mail_deliveries) !== before) {
                emit('saved', { ...props.work, result_mail_deliveries: data.result_mail_deliveries })
                return
            }
        }
    } catch {
        if (version === postmarkCheckVersion) postmarkCheckError.value = 'Der Versandstatus konnte nicht geprüft werden.'
    } finally {
        if (version === postmarkCheckVersion) checkingPostmark.value = false
    }
}

watch([() => props.work.id, () => props.date, () => props.active], () => {
    postmarkCheckVersion++
    checkingPostmark.value = false
    postmarkCheckError.value = ''
})
onBeforeUnmount(() => { postmarkCheckVersion++ })
const directExerciseFolder = computed(() => {
    const state = binding.value
    const folder = state?.folder
    const proof = props.work.portal_copy_progress?.[workflowProgress.value.portalCopyDate]
    if (!automation.value || !state?.connected || !state.link_version || state.module_link || state.module_conflict
        || props.assessment?.deletionPending || props.assessment?.deletion_pending
        || proof?.linked !== true || !proof.folder_id || proof.folder_id !== folder?.id || !proof.candidates_id
        || !Number.isFinite(Date.parse(proof.observed_at)) || typeof folder.name !== 'string' || !folder.name.trim()) return null
    return folder
})
const confirmedPreparationFolder = computed(() => {
    if (activity.value || props.assessment?.deletionPending || props.assessment?.deletion_pending) return null
    if (directExerciseFolder.value) return directExerciseFolder.value
    if (!binding.value?.module_link?.folder?.id) return null
    const status = props.assessment?.status
    const folder = status === 'found' ? props.assessment.folder
        : !status || status === 'missing' ? confirmedExerciseFolder(checked.value) : null
    return folder?.id && typeof folder.name === 'string' && folder.name.trim() ? folder : null
})
const readPreparationPath = ref('')
const preparationPathFailed = ref(false)
const preparationPath = computed(() => {
    const savedPath = confirmedPreparationFolder.value?.path
    return isDropboxFolderPath(savedPath) ? savedPath : readPreparationPath.value
})
let preparationPathRequest = null

function isDropboxFolderPath(path) {
    return typeof path === 'string' && path.startsWith('/') && !/[\u0000-\u001f]/u.test(path)
}

async function loadPreparationPath() {
    const folder = confirmedPreparationFolder.value
    const version = binding.value?.link_version
    if (!props.active || !folder || preparationPath.value || preparationPathRequest) return
    if (!version) {
        preparationPathFailed.value = true
        return
    }
    const request = new AbortController()
    preparationPathRequest = request
    preparationPathFailed.value = false
    const direct = Boolean(directExerciseFolder.value)
    try {
        const { data } = await axios.get(direct ? show.url(props.work.id) : folders.url(props.work.id), {
            signal: request.signal, timeout: 45000, params: direct ? { include_folder_path: 1 }
                : { contents: 1, exercise: 1, ...(props.date ? { date: props.date } : {}) },
        })
        if (preparationPathRequest !== request) return
        const target = direct ? data.folder : data.root
        const validLink = !direct || (data.connected && !data.module_link && !data.module_conflict)
        if (validLink && data.link_version === version && target?.id === folder.id && isDropboxFolderPath(target.path)) {
            readPreparationPath.value = target.path
        } else {
            preparationPathFailed.value = true
        }
    } catch {
        if (preparationPathRequest === request) preparationPathFailed.value = true
    } finally {
        if (preparationPathRequest === request) preparationPathRequest = null
    }
}

function resetPreparationPath() {
    preparationPathRequest?.abort()
    preparationPathRequest = null
    readPreparationPath.value = ''
    preparationPathFailed.value = false
}

watch([key, () => props.date, () => props.active, () => binding.value?.link_version, () => confirmedPreparationFolder.value?.id],
    resetPreparationPath, { flush: 'sync' })
onBeforeUnmount(resetPreparationPath)
const assessmentProgress = computed(() => {
    const progress = workflowProgress.value
    return progress.scoped === props.work ? props.assessmentCount : `${progress.assessed} von ${progress.total} beurteilt`
})
const lastEvaluation = computed(() => {
    const work = workflowProgress.value.scoped
    const ids = [...new Set((work.groups || []).flatMap(group => group.student_ids || []).map(String))]
    const now = Date.now()
    const times = ids.map(id => personalWorkAssessment(work, id)).filter(record => record?.evaluation_state === 'complete')
        .map(record => record.evaluation_completed_at).filter(time => Number.isFinite(Date.parse(time)) && Date.parse(time) <= now)
        .sort((first, second) => Date.parse(second) - Date.parse(first))
    return times.length ? formatViennaDateTime(times[0]) : ''
})
const reopenedCount = computed(() => workflowProgress.value.reopenedCount)
const portalClosureNotice = computed(() => {
    const cutoff = workflowProgress.value.portalCutoff
    if (!cutoff) return ''
    const upload = reopenedCount.value ? 'Datei-Upload nur mit persönlicher Frist.' : 'Datei-Upload gesperrt.'
    return `${cutoff === 'deadline' ? 'Abgabefrist abgelaufen.' : 'Abgabe geschlossen.'} ${upload}`
})
const portalSubmissionCount = computed(() => {
    const scoped = workflowProgress.value.scoped
    const ids = new Set((scoped.groups || []).flatMap(group => group.student_ids || []).map(String))
    return new Set((scoped.status?.portal_submissions || []).filter(file => !file.withdrawn_at
        && (!scoped.groups?.length && !props.work.groups?.length || ids.has(String(file.student_id))))
        .map(file => file.student_id).filter(Boolean)).size
})
const submissionStatus = computed(() => {
    const method = props.work.status?.submission_method
    if (method?.channel === 'portal') return 'Abgabe im Schülerbereich'
    if (method?.channel === 'email') return method.email ? `Abgabe per E-Mail an ${method.email}` : 'Abgabe per E-Mail'
    return 'Abgabeweg noch nicht festgelegt'
})
function showPortalAction(release, releasePrepared, releasePaused) {
    const method = props.work.status?.submission_method
    const submissionChosen = method?.channel === 'portal'
        || (method?.channel === 'email' && typeof method.email === 'string' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(method.email))
    return Boolean(release || props.work.can_end_email_release
        || ((releasePrepared || releasePaused) && provisionChannel.value !== 'email' && submissionChosen))
}

const nextAction = computed(() => {
    if (activity.value) return { phase: 'preparation' }
    if (workflowProgress.value.completed) return null
    if (workflowProgress.value.next) return workflowProgress.value.next
    if (!automation.value) return { phase: 'assessment', label: 'Bewerten' }

    const distribution = props.work.status?.student_distribution
    const releasePrepared = distribution?.prepared_at && !distribution.published_at
    const releasePaused = distribution?.published_at && distribution.withdrawn_at
    const prepared = props.exerciseReady || props.work.local_task_copy
    if (!releaseEnded.value && !releasePrepared && !releasePaused && !workStudentDistribution(props.work)
        && !prepared) {
        if (!binding.value) return { phase: 'preparation' }
        if (!linked.value) return { phase: 'preparation', action: 'link' }
        if (props.assessment?.status === 'missing') {
            const retryFolder = workFolderNeedsRetry(binding.value, checked.value)
            return { phase: 'preparation', action: retryFolder ? 'link' : 'create' }
        }
        if (props.assessment?.status !== 'found') return { phase: 'preparation', action: 'check' }
    }

    return { phase: 'provision', action: 'provision' }
})
const phaseLabels = { preparation: 'Vorbereiten', provision: 'Bereitstellen', submission: 'Abgeben', assessment: 'Bewerten' }
const phaseIcons = {
    preparation: 'mdi-clipboard-text-outline', provision: 'mdi-send-outline',
    submission: 'mdi-inbox-arrow-down-outline', assessment: 'mdi-clipboard-check-outline',
}
const phaseOrder = Object.keys(phaseLabels)
const pointFormatter = new Intl.NumberFormat('de-AT')
const networkTestPoints = computed(() => pointFormatter.format(
    Object.values(props.work.network_test.points ?? {}).reduce((total, value) => total + Number(value), 0),
))
const networkStatus = computed(() => props.work.network_test?.status)
const networkPreparationBlocked = computed(() => preparationBlocked(props.work.network_test))
const networkReviewLocked = computed(() => reviewLocked(props.work.network_test))
const networkImportedCount = computed(() => networkWorkCompletedImports(props.work).size)
const networkVisibilityAvailable = computed(() => networkImportedCount.value > 0 && !networkReviewLocked.value)
const networkGradesVisible = computed(() => workGradesVisible(props.work))
watch([() => props.work.id, () => props.work.network_test?.id, () => props.date, () => props.active,
    networkVisibilityAvailable, networkGradesVisible], () => { networkResultMailOpen.value = false })
const networkPhases = computed(() => {
    const test = props.work.network_test
    const ended = networkStatus.value === 'ended'
    const markedComplete = props.work.status?.completion_override === true
    const assessmentComplete = networkImportedCount.value > 0 || markedComplete
    const duration = test.duration_minutes
    const provisionDetails = [
        'Schülerbereich',
        duration > 0 ? `${duration} ${duration === 1 ? 'Minute' : 'Minuten'}` : null,
        test.start_mode === 'manual' ? 'Manueller Start' : null,
    ]
    const preparationLock = 'Bis zum Abschluss der Vorbereitung gesperrt'
    const reviewLock = networkPreparationBlocked.value ? preparationLock : 'Bis zum Teststart gesperrt'
    const provisioned = !networkReviewLocked.value
    return [
        { key: 'preparation', complete: !test.dropbox_folder || test.dropbox_folder.status === 'ready' },
        {
            key: 'provision',
            status: networkPreparationBlocked.value ? preparationLock : provisionDetails.filter(Boolean).join(' · '),
            complete: provisioned,
            locked: networkPreparationBlocked.value,
        },
        { key: 'submission', status: networkReviewLocked.value ? reviewLock : ended ? 'Portalabgabe geschlossen' : 'Online-Abgabe in Schooltool',
            closed: ended && !networkReviewLocked.value, locked: networkReviewLocked.value },
        { key: 'assessment', status: networkReviewLocked.value ? reviewLock : markedComplete ? 'Manuell erledigt' : null,
            complete: assessmentComplete && !networkReviewLocked.value, next: ended && !assessmentComplete && !networkReviewLocked.value,
            locked: networkReviewLocked.value },
    ]
})

function updateNetworkReopening({ status, window, count = 1 }) {
    const singular = count === 1
    const label = singular ? 'Persönliche Freigabe' : `${count} persönliche Freigaben`
    networkReopeningFeedback.value = {
        waiting: singular ? label + ' wartet auf den manuellen Start.' : label + ' warten auf den manuellen Start.',
        scheduled: label + ' geplant für ' + formatViennaDateTime(window?.starts_at),
        running: window?.ends_at ? label + ' offen bis ' + formatViennaDateTime(window.ends_at) : label + ' gestartet.',
    }[status] ?? ''
}

watch(() => props.work.network_test?.id, () => {
    networkReopeningFeedback.value = ''
    networkReview.value = null
    networkPracticalReview.value = null
})

watch(networkReviewLocked, (locked) => {
    if (locked) {
        networkReview.value = null
        networkPracticalReview.value = null
    }
})

function phaseLockReason(phase) {
    const next = nextAction.value
    if (!next?.phase || phaseOrder.indexOf(phase) <= phaseOrder.indexOf(next.phase)) return ''
    if (activity.value) return 'Während der Erstellung gesperrt'
    if (next.action === 'create') return 'Zuerst Leistungsfeststellung erstellen'
    return 'Zuerst „' + phaseLabels[next.phase] + '“ abschließen'
}

const provisionDisabled = computed(() => mutationDisabled.value || Boolean(phaseLockReason('provision')))
const portalTargetPending = computed(() => releaseEnded.value
    && ['link-portal-target', 'check-portal-target'].includes(nextAction.value?.action))

function provisionOverview(dispatch) {
    const evidence = workProvisionEvidence(props.work, props.date, dispatch)
    const methodLabels = { portal: 'Im Schülerbereich', email: 'Per E-Mail', 'email-pending': 'Per E-Mail' }
    const recordedMethods = new Set()
    const provisionDetails = []
    for (const entry of evidence) {
        if (entry.key === 'choice') continue
        if (entry.key === 'direct_issue' || entry.key === 'download_release') {
            recordedMethods.add(entry.label)
            provisionDetails.push({ ...entry, label: entry.detail, detail: '' })
            continue
        }
        const method = methodLabels[entry.key]
        if (method && entry.label !== 'Bereitstellung im Schülerbereich entfernt') recordedMethods.add(method)
        if (entry.key === 'portal' && entry.label === 'Im Schülerbereich bereitgestellt') {
            if (entry.state && entry.state !== 'Freigabe beendet') provisionDetails.push({ ...entry, label: entry.state, state: '' })
        } else {
            provisionDetails.push(entry)
        }
    }
    const status = [...recordedMethods].join(' · ') || 'Im Schülerportal unter „Arbeiten“'
    return { status, provisionDetails }
}

function phasesFor(stages, dispatch) {
    const next = nextAction.value
    const progress = workflowProgress.value
    const assessmentComplete = progress.gradingComplete || progress.stages[1].manuallyCompleted
    const primary = next?.phase === 'assessment' && next.label === 'Bewerten'
        ? (automation.value && canCopyGradingContext(stages) ? 'grade' : 'manual') : next?.action
    const submissionSummary = submissionChannel.value === 'portal' ? 'Portalabgabe'
        : submissionChannel.value === 'email' ? 'Abgabe per E-Mail' : 'Abgabeweg offen'
    const count = portalSubmissionCount.value
    const submissionStatus = progress.portalSubmissionClosed ? `Portalabgabe geschlossen · ${count} ${count === 1 ? 'Abgabe' : 'Abgaben'}`
        : progress.reopenedCount ? `${submissionSummary} · Persönliche Frist aktiv` : submissionSummary
    const run = confirmedRun.value || props.work.assessment_run
    const completedRun = run?.state === 'completed' && (run.date ? run.date === props.date
        : progress.scoped === props.work)
    const assignmentConfirmed = props.exerciseReady || props.assessment?.preparation?.status === 'ready'
        || (binding.value?.module_link?.folder?.id && progress.portalCopyTargetConfirmed)
    const preparationEvidence = completedRun ? 'Leistungsfeststellung angelegt' : props.work.local_task_copy ? 'Aufgabenstellung vorhanden'
        : props.work.status?.email_preparation_completed === true ? 'E-Mail vorbereitet' : ''
    const folderOrAssignmentConfirmed = Boolean(directExerciseFolder.value || assignmentConfirmed)
    const prepared = !activity.value && (folderOrAssignmentConfirmed || Boolean(preparationEvidence) || progress.preparationProven)
    const preparationStatus = prepared
        ? (folderOrAssignmentConfirmed ? '' : preparationEvidence || 'Durch spätere Schritte belegt')
        : assessmentStatus.value

    return [
        { key: 'preparation', status: preparationStatus, complete: prepared },
        { key: 'provision', complete: progress.provisionComplete,
            ...provisionOverview(dispatch) },
        { key: 'submission',
            status: submissionStatus, closed: progress.portalSubmissionClosed,
            complete: !progress.portalCopyPending && (progress.submissionComplete || progress.portalSubmissionClosed) },
        { key: 'assessment', complete: assessmentComplete,
            status: assessmentComplete ? '' : assessmentProgress.value ?? stepStatus(stages[1]) },
    ].map(phase => {
        const lockReason = phaseLockReason(phase.key)
        const hasNextAction = phase.key === next?.phase
        const current = hasNextAction && (phase.key !== 'assessment' || !phase.complete)
        const displayIcon = lockReason ? 'mdi-lock-outline' : phase.closed ? 'mdi-lock' : phase.complete ? 'mdi-check-bold' : phaseIcons[phase.key]
        return { ...phase, title: phaseLabels[phase.key], lockReason, locked: Boolean(lockReason), displayIcon, current,
            next: current && Boolean(primary || next.label), primary: hasNextAction ? primary : null,
            portalNext: phase.key === 'submission' && current && progress.portalCopyPending, nextLabel: current ? next.label : null }
    })
}

function forwardImport(...args) {
    if (!mutationDisabled.value && !phaseLockReason('assessment')) emit('import', ...args)
}

function canCopyGradingContext(stages) {
    const { portalSubmissionClosed, submissionComplete } = workflowProgress.value
    const closedPortalReady = portalSubmissionClosed && props.exerciseReady && !props.assessment?.deletionPending
    return Boolean(stages[1] && (closedPortalReady
        || (!stages[1].blocked && (submissionComplete || props.lastCollection || portalSubmissionCount.value))))
}

function stepStatus(stage) {
    if (!stage) return 'Status unbekannt'
    if (stage.manuallyCompleted) return 'Manuell erledigt'
    if (stage.total) return `${stage.count} von ${stage.total} mit Nachweis${stage.simulation ? ' · Simulation' : ''}`
    return stage.complete ? 'Abgeschlossen' : 'Noch offen'
}

function assessmentActionLabel(stage) {
    return stage.complete ? 'Bewertung ansehen' : 'Bewertung verwalten'
}
</script>

<style scoped>
.work-workflow {
    --flow-divider: rgba(var(--v-border-color), .16);
    --flow-muted: rgba(var(--v-theme-on-surface), .72);
    --flow-accent: rgb(var(--v-theme-primary));
    min-inline-size: 0;
}
.work-workflow__header {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: .25rem .75rem;
    margin-block-end: .625rem;
}
.work-workflow__header h3 { font-size: 1rem; font-weight: 700; letter-spacing: -.012em; }
.work-workflow__header p { color: var(--flow-muted); font-size: .75rem; overflow-wrap: anywhere; }
.work-workflow__check { max-inline-size: 100%; }
.work-workflow__check :deep(.v-btn) { max-inline-size: 100%; height: auto; }
.work-workflow__check :deep(.v-btn__content) { min-inline-size: 0; white-space: normal; overflow-wrap: anywhere; }
.work-workflow__result { color: var(--flow-muted); font-size: .8rem; margin-block-end: .625rem; overflow-wrap: anywhere; }
.work-workflow__phases {
    border: 1px solid var(--flow-divider);
    border-radius: .875rem;
    min-inline-size: 0;
}
.work-workflow__loading {
    display: grid;
    place-items: center;
    min-block-size: 24rem;
    padding: 1rem;
    color: var(--flow-muted);
}
.work-phase + .work-phase { border-block-start: 1px solid var(--flow-divider); }
.work-phase__heading { margin: 0; }
.work-phase__heading-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    column-gap: .5rem;
    padding-inline: .875rem;
    border-radius: .75rem .75rem 0 0;
}
.work-phase__heading-action { display: flex; }
.work-phase__heading-action:empty { display: none; }
.work-phase__heading-action--preparation { align-self: center; }
.work-phase__heading-action > :deep(.v-btn) { color: var(--flow-accent); }
.work-phase__header {
    display: grid;
    grid-template-columns: 2.125rem minmax(0, 1fr);
    align-items: center;
    gap: .75rem;
    inline-size: 100%;
    min-block-size: 3.625rem;
    padding-block: .625rem;
    text-align: start;
    color: rgb(var(--v-theme-on-surface));
}
.work-phase--current .work-phase__heading-row { background: rgba(var(--v-theme-primary), .065); }
.work-phase__icon {
    display: grid;
    place-items: center;
    inline-size: 2.125rem;
    block-size: 2.125rem;
    border-radius: .625rem;
    background: rgba(var(--v-theme-on-surface), .055);
    color: var(--flow-muted);
}
.work-phase--current .work-phase__icon { background: var(--flow-current-accent, var(--flow-accent)); color: var(--flow-current-on-accent, rgb(var(--v-theme-on-primary))); }
.work-phase--complete:not(.work-phase--locked) .work-phase__icon { background: rgba(var(--v-theme-success), .12); }
.work-phase .work-phase__icon--closed { background: rgba(var(--v-theme-error), .12); color: rgb(var(--v-theme-error)); }
.work-phase--next .work-phase__heading-row { background: rgba(var(--v-theme-warning), .11); }
.work-phase--next { --flow-current-accent: rgb(var(--v-theme-warning)); --flow-current-on-accent: #201400; }
.work-phase--next-copy .work-phase__title { font-size: 1.0625rem; }
.work-phase__caption { display: grid; min-inline-size: 0; align-self: start; }
.work-phase__title { font-size: .9375rem; font-weight: 700; line-height: 1.25; }
.work-phase__status { color: var(--flow-muted); font-size: .773rem; font-weight: 500; line-height: 1.4; overflow-wrap: anywhere; }
.work-phase__folder-name { justify-self: start; max-inline-size: 100%; }
.work-phase__network-test-summary { font-weight: 500; }
.work-phase__network-test-name { min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
:global(.work-preparation-path-tooltip) { overflow-wrap: anywhere; white-space: normal; }
.work-phase__body { padding: .125rem .875rem .625rem; }
.work-phase__body--preparation:not(:has(button, [role="status"], [role="alert"])) { display: none; }
.work-phase__body--closed-portal:not(:has(button, .work-phase__item-label > *)) { display: none; }
.work-phase__item { min-inline-size: 0; padding-block: .625rem .25rem; }
.work-phase__item--assessment { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; }
.work-phase__item + .work-phase__item { border-block-start: 1px solid var(--flow-divider); }
.work-phase__item-label {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: .125rem .5rem;
    color: var(--flow-muted);
    font-size: .8125rem;
    overflow-wrap: anywhere;
}
.work-phase__item-label--provision { display: grid; gap: .25rem; }
.work-phase__item-label strong { color: rgb(var(--v-theme-on-surface)); font-weight: 650; }
.work-phase__actions, .work-workflow__footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0 .375rem;
    min-inline-size: 0;
}
.work-phase__actions { margin-block-start: .1875rem; }
.work-phase__actions--assessment { justify-content: flex-end; margin-inline-start: auto; }
.work-phase__actions--network-assessment { align-items: flex-start; justify-content: flex-end; gap: .375rem; margin-block-start: .375rem; }
.work-phase__network-import { min-inline-size: 0; max-inline-size: 100%; }
.work-phase__item--assessment .work-phase__actions { row-gap: .375rem; }
.workflow-command { display: inline-flex; min-inline-size: 0; max-inline-size: 100%; }
.workflow-command:empty { display: none; }
.workflow-command[data-primary="true"]:not(.workflow-command--tonal) { margin-inline-end: .125rem; }
.workflow-command--check > :deep(div) { max-inline-size: 100%; }
.workflow-command :deep(.v-btn) {
    min-block-size: 44px;
    min-inline-size: 0;
    max-inline-size: 100%;
    padding-inline: .5rem;
    border-radius: .5rem;
    color: var(--flow-accent) !important;
    box-shadow: none !important;
    text-transform: none;
    letter-spacing: normal;
    font-weight: 620;
    font-size: .8125rem;
    text-align: start;
}
.workflow-command:not(.workflow-command--tonal) :deep(.v-btn) { background: transparent !important; }
.workflow-command:not(.workflow-command--tonal) :deep(.v-btn__underlay),
.workflow-command[data-primary="true"] :deep(.v-btn__underlay) { opacity: 0; }
.workflow-command--tonal > :deep(.v-btn) { padding-inline: .75rem; }
.workflow-command :deep(.v-btn__content) { white-space: nowrap; }
.work-phase__actions--network-assessment :deep(.v-btn__content) { min-inline-size: 0; white-space: normal; overflow-wrap: anywhere; }
.workflow-command[data-primary="true"] > :deep(.v-btn),
.workflow-command[data-primary="true"] > :deep(.work-import-action > .v-btn),
.workflow-command[data-primary="true"] > :deep(.exercise-action .exercise-check-button),
.workflow-command[data-primary="true"] > :deep(.result-actions section > .v-btn:first-of-type),
.workflow-command[data-primary="true"] > :deep(.result-actions .notice-actions .v-btn:first-child) {
    padding-inline: .75rem;
    background: var(--flow-current-accent, var(--flow-accent)) !important;
    color: var(--flow-current-on-accent, rgb(var(--v-theme-on-primary))) !important;
}
.work-phase--next-copy .workflow-command[data-primary="true"] > :deep(.v-btn) {
    min-block-size: 48px;
    font-size: .9375rem;
}
.work-phase--next-copy .workflow-command[data-primary="true"] :deep(.v-btn__content) { white-space: normal; }
.work-phase__heading-row--submission { container-type: inline-size; }
.work-phase__heading-action--submission { align-items: center; }
.work-phase__copy-action { margin-inline-end: .375rem; }
@container (max-width: 30rem) {
    .work-phase__copy-action > :deep(.v-btn) { inline-size: 44px; }
    .work-phase__copy-action :deep(.v-btn__prepend) { margin-inline: 0; }
    .work-phase__copy-action :deep(.v-btn__content) { display: none; }
}
.work-phase__details { color: var(--flow-muted); font-size: .8125rem; }
.work-phase__details summary { display: list-item; align-content: center; min-block-size: 44px; cursor: pointer; }
.work-phase__details--results { border-block-start: 1px solid var(--flow-divider); margin-block-start: .25rem; padding-block-start: .625rem; }
.work-assessment-notice { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 12px; }
.work-assessment-notice p { display: flex; align-items: center; gap: 6px; min-inline-size: 0; font-size: .875rem; }
.work-assessment-notice p > span { min-inline-size: 0; overflow-wrap: anywhere; }
.work-assessment-notice :deep(.v-btn) { margin-inline-start: auto; min-inline-size: 0; max-inline-size: 100%; height: auto; }
.work-assessment-notice :deep(.v-btn__content) { min-inline-size: 0; white-space: normal; overflow-wrap: anywhere; }
.work-phase__folder-name:focus-visible, .work-phase__details summary:focus-visible,
.work-phase__heading-action :deep(.v-btn:focus-visible), .workflow-command :deep(.v-btn:focus-visible) {
    outline: 2px solid var(--flow-accent);
    outline-offset: -2px;
}
.work-workflow__footer { margin-block-start: .25rem; }
@media (max-width: 420px) {
    .work-phase__header { gap: .5rem; }
    .work-phase__heading-row { padding-inline: .625rem; }
    .work-phase__body { padding-inline: .625rem; }
    .workflow-command { flex-wrap: wrap; }
    .workflow-command :deep(.v-btn) { height: auto; padding-inline: .375rem; font-size: .79rem; }
    .workflow-command :deep(.v-btn__content) { min-inline-size: 0; white-space: normal; overflow-wrap: anywhere; }
}
</style>


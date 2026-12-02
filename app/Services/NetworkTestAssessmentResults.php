<?php

namespace App\Services;

use App\Models\NetworkTest;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Support\SchooltoolAssessmentJson;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class NetworkTestAssessmentResults
{
    public const EqualPartialHalfRule = 'equal_partial_half_v1';

    private const NonSubmissionReason = 'Innerhalb der Frist nicht abgegeben';

    private const Criteria = ['build' => 'Praxis', 'device' => 'Fragen zu Geräten', 'additional' => 'Weitere Fragen'];

    private const QuestionSections = ['device', 'additional'];

    public function __construct(
        private NetworkTestService $tests,
        private NetworkTextReviewPrompt $text,
        private TeachingDirectAssessment $folders,
        private DropboxWorkImport $dropbox,
        private NetworkTestDropboxFolders $networkFolders,
        private SchooltoolAssessmentJson $parser,
    ) {}

    public function export(NetworkTest $test, User $owner): array
    {
        $work = $test->teachingCourseWork;
        abort_unless($work, 422, 'Der Test ist mit keiner Schooltool-Arbeit verbunden.');
        $snapshot = $this->snapshot($test, $work);
        $target = $snapshot['target'];
        $artifactFoldersReady = $target !== null;
        if ($target === null && NetworkTestDropboxFolders::hasAssessmentBinding($test)) {
            try {
                ['folder' => $folder, 'artifact_folders_ready' => $artifactFoldersReady] =
                    $this->networkFolders->legacyExportTarget($test, $work, $this->dropbox->connection($owner));
                $target = ['id' => $folder['id'], 'path' => $folder['path_display'] ?? $folder['path_lower']];
            } catch (ValidationException|HttpExceptionInterface) {
                // Export may still be used with a local file package when the Dropbox target cannot be verified.
            }
        }
        $people = [];
        foreach ($snapshot['people'] as $id => $person) {
            $attempt = $person['attempt'];
            $people[] = [
                'person' => $person['label'],
                'participant_id' => $id,
                'identity' => $this->alias($person['label']),
                'candidate_folder_sha256' => $person['folder_hash'],
                'submission_state' => $person['state'],
                'submission_note' => $person['status'],
                'source_key' => $person['key'],
                'areas' => $attempt ? $this->text->attemptSections($test, $attempt, $owner)[0] : [],
                'scoreable_criteria' => $person['scoreable'],
                'practical' => $attempt && $test->points['build'] > 0 ? [
                    'room_plan' => $test->room_plan, 'room_plan_mode' => $test->room_plan_mode,
                    'room_layout' => $attempt->room_layout, 'room_plan_state' => $attempt->room_plan_state,
                ] : null,
            ];
        }

        return [
            'work_id' => $work->id, 'test_id' => $test->id, 'course_id' => $work->teaching_course_id,
            'target' => $target, 'artifact_folders_ready' => $artifactFoldersReady,
            'exercise_id' => $snapshot['exercise_id'], 'exercise' => $snapshot['exercise'],
            'rubric' => $snapshot['rubric'], 'maximum_minor' => array_sum(array_column($snapshot['rubric'], 'maximum_minor')),
            'question_scoring' => $snapshot['question_scoring'],
            'practical_maximum' => $test->points['build'], 'people' => $people,
        ];
    }

    public function confirmQuestionScoring(NetworkTest $test, User $owner, int $confirmedBy, string $rule, string $token): void
    {
        DB::transaction(function () use ($test, $owner, $confirmedBy, $rule, $token): void {
            $work = TeachingCourseWork::query()->lockForUpdate()->find($test->teaching_course_work_id);
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            abort_unless((int) $locked->owner_id === (int) $owner->id, 404);
            abort_unless($work, 422, 'Der Test ist mit keiner Schooltool-Arbeit verbunden.');
            $this->assertAssessmentTarget($locked, $work);

            $scoring = $this->questionScoring($locked, $work, $this->rubric($locked));
            $configuration = $this->questionScoringConfiguration($locked, $work, $scoring['areas']);
            abort_unless(in_array($scoring['status'], ['confirmation_required', 'confirmed'], true)
                && $scoring['rule'] === $rule && hash_equals($this->questionScoringToken($locked, $configuration), $token), 409,
                'Der Punkteschlüssel kann mit diesem Stand nicht bestätigt werden. Bitte öffne den Bewertungskontext erneut.');

            if ($scoring['status'] === 'confirmation_required') {
                $locked->forceFill(['question_scoring' => [
                    'rule' => $rule, 'configuration' => $configuration, 'confirmed_at' => now()->toISOString(),
                    'confirmed_by' => $confirmedBy,
                ]])->save();
            }
        }, 3);
    }

    /** @return array{people: array<string, array>, hash: string} */
    public function validatePackage(NetworkTest $test, TeachingCourseWork $work, array $package): array
    {
        $snapshot = $this->snapshot($test, $work, lock: true);
        $people = $snapshot['people'];
        $questionAreas = array_column($snapshot['question_scoring']['areas'], null, 'section');
        $decision = $package['teacher_absence_decision'] ?? null;
        $decisionAt = $decision ? $this->parser->instant($decision['decided_at'])->getTimestamp() : null;
        $gradedStudents = $decision ? $work->teachingCourseStudentEntries()
            ->where('teaching_course_id', $work->teaching_course_id)->get(['user_id', 'grade'])
            ->filter(fn ($entry): bool => $work->hasResultForEntry($entry))->pluck('user_id')->map(fn ($id): int => (int) $id)->all() : [];
        $this->parser->check($package['exercise_id'] === $snapshot['exercise_id']
            && $package['exercise'] == $snapshot['exercise'] && $package['rubric'] === $snapshot['rubric']
            && array_intersect(['submission_check', 'final_download'], array_keys($package)) === [],
            'Bewertungspaket gehört nicht zu dieser Netzwerktest-Arbeit oder verwendet ein anderes Raster.');
        $this->parser->check(count($package['records']) === count($people), 'Das Paket benötigt genau die zugeordneten Testteilnehmenden.');
        $legacyPackage = null;
        foreach ($package['records'] as $record) {
            $person = $people[$record['participant_id']] ?? null;
            $absence = $record['submission_state'] === 'not_received' && $record['evaluation_state'] === 'complete';
            $submissionNote = $absence ? self::NonSubmissionReason : ($person['status'] ?? null);
            $this->parser->check($person !== null && $record['identity'] == $this->alias($person['label'])
                && $record['submission_state'] === $person['state'] && $record['submission_note'] === $submissionNote
                && $record['adjustments'] === [] && ! isset($record['email_collected_at'])
                && ! array_key_exists('submission_sha256', $record)
                && ($person['state'] === 'received' || $record['evaluation_state'] === 'open' || $absence),
                'Teilnehmer, Abgabestatus oder Korrekturen widersprechen dem Netzwerktest.');
            if ($absence) {
                $this->parser->check(in_array($record['participant_id'], $decision['participant_ids'] ?? [], true)
                    && $decisionAt !== null && $person['absence_deadline'] !== null && $decisionAt > $person['absence_deadline']
                    && self::isNonSubmissionResult($record), 'Null Punkte bei Nichtabgabe benötigen eine nach Fristablauf bestätigte Nichtabgabe.');
                $prior = $this->completedImportReceipt($test, $work, $person['student_id']);
                $existingPoints = $work->resultDetailsForStudent($person['student_id'])['points'];
                $this->parser->check((! in_array($person['student_id'], $gradedStudents, true) && $existingPoints === null)
                    || (self::isNonSubmissionResult($prior['record'] ?? []) && $existingPoints === 0.0),
                    'Die Nullwertung würde ein anderes bereits gespeichertes Ergebnis überschreiben.');
            }
            $criteria = array_column($record['criteria'], 'earned_minor', 'criterion');
            $practice = $absence ? null : ($criteria[self::Criteria['build']] ?? null);
            $this->parser->check($practice === null || ($person['attempt']?->room_plan_state !== null
                && ($test->room_plan_mode !== 'random' || $person['attempt']->room_layout !== null)),
                'Praxispunkte benötigen einen vorhandenen auswertbaren Netzplan.');
            $fingerprint = $record['source_fingerprint'] ?? '';
            $currentSource = hash_equals($this->fingerprint($person['key'], $practice), $fingerprint);
            $legacySource = ! $currentSource && $person['legacy_key'] !== null
                && hash_equals($this->fingerprint($person['legacy_key'], $practice), $fingerprint);
            $this->parser->check($currentSource || $legacySource,
                'Abgabefassung oder Praxispunkte widersprechen dem kopierten Bewertungskontext.');
            $this->parser->check($legacyPackage === null || $legacyPackage === $legacySource,
                'Bewertungspaket mischt unterschiedliche Fassungen des Bewertungskontexts.');
            $legacyPackage = $legacySource;
            if ($absence) {
                continue;
            }
            $scoreable = $legacySource ? $person['legacy_scoreable'] : $person['scoreable'];
            foreach (self::QuestionSections as $section) {
                $label = self::Criteria[$section];
                $earned = $criteria[$label] ?? null;
                $this->parser->check($earned === null || $legacySource || $snapshot['question_scoring']['status'] === 'confirmed',
                    'Fragenpunkte benötigen einen zum Bewertungskontext passenden bestätigten Punkteschlüssel.');
                $this->parser->check($earned === null || in_array($label, $scoreable, true),
                    'Fragenpunkte sind nur für auswertbare Fragenbereiche zulässig.');
                if ($earned !== null && $snapshot['question_scoring']['status'] === 'confirmed') {
                    $area = $questionAreas[$section];
                    $this->parser->check($earned <= $person['answered_questions'][$section] * $area['full_minor']
                        && $earned % $area['partial_minor'] === 0,
                        'Die Fragenpunkte für „'.$label.'“ passen nicht zum bestätigten Punkteschlüssel oder zu den beantworteten Fragen.');
                }
            }
        }

        return ['people' => $people, 'hash' => hash('sha256', implode(':', array_column($people, 'key')))];
    }

    public static function isNonSubmissionResult(array $record): bool
    {
        return ($record['submission_state'] ?? null) === 'not_received'
            && ($record['evaluation_state'] ?? null) === 'complete'
            && ($record['total_minor'] ?? null) === 0
            && ($record['submission_note'] ?? null) === self::NonSubmissionReason;
    }

    /** @return array{practice_minor: ?int, question_minor: ?int, total_minor: int, non_submission?: true}|null */
    public function importedScores(NetworkTest $test, TeachingCourseWork $work, int $studentId): ?array
    {
        $receipt = $this->completedImportReceipt($test, $work, $studentId);
        if ($receipt === null) {
            return null;
        }

        $record = $receipt['record'];
        if (self::isNonSubmissionResult($record)) {
            return ['practice_minor' => null, 'question_minor' => null, 'total_minor' => 0, 'non_submission' => true];
        }
        $criteria = array_column($record['criteria'], 'earned_minor', 'criterion');
        $questions = array_intersect_key($criteria, array_flip([self::Criteria['device'], self::Criteria['additional']]));

        return ['practice_minor' => $criteria[self::Criteria['build']] ?? null,
            'question_minor' => $questions === [] ? null : array_sum($questions), 'total_minor' => $record['total_minor']];
    }

    public function completedImportReceipt(NetworkTest $test, TeachingCourseWork $work, int $studentId): ?array
    {
        $exerciseId = $this->exerciseId($test, $work);
        foreach (array_reverse($work->status['assessment_json_imports'] ?? []) as $receipt) {
            if ($receipt['exercise_id'] !== $exerciseId || (int) $receipt['student_id'] !== $studentId) {
                continue;
            }
            foreach ([$receipt, ...array_reverse($receipt['history'] ?? [])] as $version) {
                if ($version['record']['evaluation_state'] === 'complete') {
                    return $version;
                }
            }
        }

        return null;
    }

    private function snapshot(NetworkTest $test, TeachingCourseWork $work, bool $lock = false): array
    {
        $now = now()->timestamp;
        $this->assertAssessmentTarget($test, $work);
        $target = NetworkTestDropboxFolders::assessmentTarget($test);
        $exerciseId = $this->exerciseId($test, $work);
        $exercise = [
            'title' => $work->title, 'subject' => 'Netzwerke', 'group' => $work->teachingCourse->title,
            'date' => $work->date_for_all_groups?->toDateString() ?? $test->created_at->toDateString(),
            'checkpoint' => $exerciseId,
        ];
        $rubric = $this->rubric($test);
        $scoring = $this->questionScoring($test, $work, $rubric);
        $questionAreas = array_column($scoring['areas'], null, 'section');
        $students = $this->tests->participants($test, $work->teachingCourse)->sortBy([
            fn (User $left, User $right): int => strnatcasecmp((string) $left->last_name, (string) $right->last_name),
            fn (User $left, User $right): int => strnatcasecmp((string) $left->first_name, (string) $right->first_name),
            fn (User $left, User $right): int => $left->id <=> $right->id,
        ]);
        abort_if($students->isEmpty(), 422, 'Dem Test sind keine Teilnehmenden zugeordnet.');
        $attempts = $test->attempts()->whereIn('student_id', $students->keys())->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('student_id');
        $windows = $test->accessWindows()->whereIn('student_id', $students->keys())->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('student_id');
        $workDeadline = $work->finalDeadlineInstant()?->timestamp;
        $testDeadline = $test->effectiveEnd();
        $legacyScope = [$exerciseId, $exercise, $rubric, $target, $test->clock_version, $test->room_plan, $test->room_plan_mode,
            $test->question_pools, array_values($students->keys()->all()), app(DropboxModuleLinks::class)->current($work)?->getAttributes()];
        $scope = [...$legacyScope, ['question_scoring', $scoring['status'], $scoring['rule'], $scoring['areas']]];
        $allowLegacySource = $lock && $test->question_scoring === null;
        $people = [];
        foreach ($students as $student) {
            $stored = $attempts->get($student->id);
            $window = $stored ? null : $windows->get($student->id);
            $reopening = $stored?->reopeningStatusAt($now) ?? $window?->statusAt($now);
            $state = 'unresolved';
            $status = match ($reopening) {
                'waiting' => 'Wartet auf persönlichen Start',
                'scheduled' => 'Persönlicher Start geplant',
                'running' => 'Bearbeitung läuft',
                default => null,
            };
            $attempt = null;
            if ($status === null) {
                $completion = $stored?->reviewCompletion($test, $now);
                $attempt = isset($completion['completed_at']) ? $stored : null;
                $state = $attempt ? 'received' : 'not_received';
                $status = match ($completion['completion_reason'] ?? null) {
                    'submitted' => 'Abgegeben',
                    'timeout' => 'Mit Fristablauf abgeschlossen',
                    'stopped' => 'Mit Testende abgeschlossen',
                    default => $attempt ? 'Abgeschlossene Abgabe' : 'Keine Abgabe',
                };
            }
            $id = 'person-'.substr($this->sign([$exerciseId, $student->id]), 0, 32);
            $label = 'Person '.(count($people) + 1);
            $folder = $this->folders->personName(['first_name' => $student->first_name, 'last_name' => $student->last_name]);
            $folderHash = hash('sha256', $folder);
            $source = [$id, $label, $folderHash, $state, $status, $stored?->getAttributes(), $window?->getAttributes()];
            $key = $this->sign([$scope, ...$source]);
            $scoreable = [];
            $legacyScoreable = [];
            $answeredQuestions = [];
            if ($attempt) {
                foreach (self::QuestionSections as $section) {
                    if ($allowLegacySource && $this->text->hasScoreableArea($attempt, $section)) {
                        $legacyScoreable[] = self::Criteria[$section];
                    }
                    if ($scoring['status'] === 'confirmed' && ($questionAreas[$section]['full_minor'] ?? null) !== null) {
                        $answered = $this->text->scoreableAnswerCount($attempt, $section, $questionAreas[$section]['question_count']);
                        if ($answered > 0) {
                            $answeredQuestions[$section] = $answered;
                            $scoreable[] = self::Criteria[$section];
                        }
                    }
                }
            }
            $people[$id] = ['student_id' => (int) $student->id, 'label' => $label, 'state' => $state, 'status' => $status,
                'key' => $key, 'folder_hash' => $folderHash, 'attempt' => $attempt, 'scoreable' => $scoreable,
                'absence_deadline' => $state === 'not_received' && $stored === null && $workDeadline !== null && $testDeadline !== null
                    ? max($workDeadline, $testDeadline, $window?->ends_at ?? 0) : null,
                'answered_questions' => $answeredQuestions, 'legacy_scoreable' => $legacyScoreable,
                'legacy_key' => $allowLegacySource ? $this->sign([$legacyScope, ...$source]) : null];
        }

        return ['people' => $people, 'target' => $target, 'exercise_id' => $exerciseId, 'exercise' => $exercise,
            'rubric' => $rubric, 'question_scoring' => $scoring];
    }

    private function assertAssessmentTarget(NetworkTest $test, TeachingCourseWork $work): void
    {
        $test->assertWorkTestStarted();
        abort_unless((int) $test->teaching_course_work_id === (int) $work->id
            && (int) $test->teaching_course_id === (int) $work->teaching_course_id
            && (int) $test->owner_id === (int) $work->teachingCourse->user_id
            && $test->statusAt(now()->timestamp) === 'ended', 422, 'Die Bewertung benötigt einen beendeten, eindeutig verknüpften Netzwerktest.');
    }

    /** @return list<array{criterion: string, maximum_minor: int}> */
    private function rubric(NetworkTest $test): array
    {
        $rubric = [];
        try {
            foreach (self::Criteria as $section => $label) {
                $maximum = BigDecimal::of((string) ($test->points[$section] ?? 0))->multipliedBy(100)->toBigInteger()->toInt();
                if ($maximum > 0) {
                    $rubric[] = ['criterion' => $label, 'maximum_minor' => $maximum];
                }
            }
        } catch (MathException) {
            abort(422, 'Die Testmaxima müssen im Schooltool-Import als exakte Hundertstel darstellbar sein.');
        }
        abort_if($rubric === [], 422, 'Für diesen Netzwerktest sind keine bewertbaren Punkte hinterlegt.');

        return $rubric;
    }

    private function questionScoring(NetworkTest $test, TeachingCourseWork $work, array $rubric): array
    {
        $maxima = array_column($rubric, 'maximum_minor', 'criterion');
        $areas = [];
        foreach (self::QuestionSections as $section) {
            $criterion = self::Criteria[$section];
            if (! isset($maxima[$criterion])) {
                continue;
            }
            $maximum = $maxima[$criterion];
            $count = filter_var($test->question_counts[$section] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $full = $count > 0 && $maximum % $count === 0 ? intdiv($maximum, $count) : null;
            $exact = $full !== null && $full % 2 === 0;
            $areas[] = [
                'section' => $section, 'criterion' => $criterion, 'maximum_minor' => $maximum, 'question_count' => $count,
                'full_minor' => $exact ? $full : null, 'partial_minor' => $exact ? intdiv($full, 2) : null,
                ...($exact ? [] : ['reason' => $count === 0 ? 'Die konfigurierte Aufgabenanzahl fehlt.'
                    : 'Gleiche volle und halbe Aufgabenpunkte sind mit diesem Maximum nicht in exakten Hundertsteln darstellbar.']),
            ];
        }

        $saved = $test->question_scoring;
        $result = ['status' => 'not_applicable', 'rule' => null, 'areas' => $areas];
        $usable = array_filter($areas, fn (array $area): bool => $area['full_minor'] !== null);
        if ($usable === []) {
            return $areas === [] ? $result : array_replace($result, [
                'status' => 'unavailable', 'reason' => 'Für keinen Fragenbereich ist die gleiche Aufteilung mit halben Teilpunkten darstellbar.',
            ]);
        }
        $configuration = $this->questionScoringConfiguration($test, $work, $areas);
        if ($saved !== null && (($saved['rule'] ?? null) !== self::EqualPartialHalfRule
            || ($saved['configuration'] ?? null) !== $configuration)) {
            return array_replace($result, [
                'status' => 'unavailable', 'reason' => 'Der gespeicherte Punkteschlüssel passt nicht mehr zur Testkonfiguration.',
                'areas' => array_map(fn (array $area): array => array_replace($area, ['full_minor' => null, 'partial_minor' => null]), $areas),
            ]);
        }

        return [
            'status' => $saved === null ? 'confirmation_required' : 'confirmed',
            'rule' => self::EqualPartialHalfRule, 'areas' => $areas,
            ...($saved === null ? ['confirmation_token' => $this->questionScoringToken($test, $configuration)] : []),
        ];
    }

    private function questionScoringConfiguration(NetworkTest $test, TeachingCourseWork $work, array $areas): string
    {
        return SchooltoolAssessmentJson::digest([$this->exerciseId($test, $work), $areas, $test->question_pools]);
    }

    private function questionScoringToken(NetworkTest $test, string $configuration): string
    {
        return $this->sign([self::EqualPartialHalfRule, $configuration, $test->clock_version]);
    }

    private function alias(string $label): array
    {
        return ['first_name' => $label, 'last_name' => 'Netzwerktest', 'class_name' => '–', 'group_name' => '–', 'schooltool_person_id' => null];
    }

    private function exerciseId(NetworkTest $test, TeachingCourseWork $work): string
    {
        return "network-test:{$test->id}:{$work->id}:{$work->teaching_course_id}";
    }

    private function sign(array $value): string
    {
        return hash_hmac('sha256', SchooltoolAssessmentJson::digest($value), config('app.key'));
    }

    private function fingerprint(string $key, ?int $practice): string
    {
        return hash('sha256', $key.':'.($practice ?? 'open'));
    }
}

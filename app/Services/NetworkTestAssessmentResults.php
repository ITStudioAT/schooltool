<?php

namespace App\Services;

use App\Models\NetworkTest;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Support\SchooltoolAssessmentJson;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class NetworkTestAssessmentResults
{
    private const Criteria = ['build' => 'Praxis', 'device' => 'Fragen zu Geräten', 'additional' => 'Weitere Fragen'];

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
            'practical_maximum' => $test->points['build'], 'people' => $people,
        ];
    }

    /** @return array{people: array<string, array>, hash: string} */
    public function validatePackage(NetworkTest $test, TeachingCourseWork $work, array $package): array
    {
        $snapshot = $this->snapshot($test, $work, lock: true);
        $people = $snapshot['people'];
        $this->parser->check($package['exercise_id'] === $snapshot['exercise_id']
            && $package['exercise'] == $snapshot['exercise'] && $package['rubric'] === $snapshot['rubric']
            && array_intersect(['submission_check', 'final_download', 'teacher_absence_decision'], array_keys($package)) === [],
            'Bewertungspaket gehört nicht zu dieser Netzwerktest-Arbeit oder verwendet ein anderes Raster.');
        $this->parser->check(count($package['records']) === count($people), 'Das Paket benötigt genau die zugeordneten Testteilnehmenden.');
        foreach ($package['records'] as $record) {
            $person = $people[$record['participant_id']] ?? null;
            $this->parser->check($person !== null && $record['identity'] == $this->alias($person['label'])
                && $record['submission_state'] === $person['state'] && $record['submission_note'] === $person['status']
                && $record['adjustments'] === [] && ! isset($record['email_collected_at'])
                && ! array_key_exists('submission_sha256', $record)
                && ($person['state'] === 'received' || $record['evaluation_state'] === 'open'),
                'Teilnehmer, Abgabestatus oder Korrekturen widersprechen dem Netzwerktest.');
            $criteria = array_column($record['criteria'], 'earned_minor', 'criterion');
            $practice = $criteria[self::Criteria['build']] ?? null;
            $this->parser->check($practice === null || ($person['attempt']?->room_plan_state !== null
                && ($test->room_plan_mode !== 'random' || $person['attempt']->room_layout !== null)),
                'Praxispunkte benötigen einen vorhandenen auswertbaren Netzplan.');
            $this->parser->check(hash_equals($this->fingerprint($person['key'], $practice), $record['source_fingerprint'] ?? ''),
                'Abgabefassung oder Praxispunkte widersprechen dem kopierten Bewertungskontext.');
            foreach (['device', 'additional'] as $section) {
                $this->parser->check(($criteria[self::Criteria[$section]] ?? null) === null
                    || in_array(self::Criteria[$section], $person['scoreable'], true),
                    'Fragenpunkte sind nur für auswertbare Fragenbereiche zulässig.');
            }
        }

        return ['people' => $people, 'hash' => hash('sha256', implode(':', array_column($people, 'key')))];
    }

    /** @return array{practice_minor: ?int, question_minor: ?int, total_minor: int}|null */
    public function importedScores(NetworkTest $test, TeachingCourseWork $work, int $studentId): ?array
    {
        foreach (array_reverse($work->status['assessment_json_imports'] ?? []) as $receipt) {
            if ($receipt['exercise_id'] !== $this->exerciseId($test, $work) || (int) $receipt['student_id'] !== $studentId) {
                continue;
            }
            foreach ([$receipt, ...array_reverse($receipt['history'] ?? [])] as $version) {
                $record = $version['record'];
                if ($record['evaluation_state'] === 'complete') {
                    $criteria = array_column($record['criteria'], 'earned_minor', 'criterion');
                    $questions = array_intersect_key($criteria,
                        array_flip([self::Criteria['device'], self::Criteria['additional']]));

                    return ['practice_minor' => $criteria[self::Criteria['build']] ?? null,
                        'question_minor' => $questions === [] ? null : array_sum($questions), 'total_minor' => $record['total_minor']];
                }
            }
        }

        return null;
    }

    private function snapshot(NetworkTest $test, TeachingCourseWork $work, bool $lock = false): array
    {
        $test->assertWorkTestStarted();
        $now = now()->timestamp;
        abort_unless((int) $test->teaching_course_work_id === (int) $work->id
            && (int) $test->teaching_course_id === (int) $work->teaching_course_id
            && (int) $test->owner_id === (int) $work->teachingCourse->user_id
            && $test->statusAt($now) === 'ended', 422, 'Die Bewertung benötigt einen beendeten, eindeutig verknüpften Netzwerktest.');
        $target = NetworkTestDropboxFolders::assessmentTarget($test);
        $exerciseId = $this->exerciseId($test, $work);
        $exercise = [
            'title' => $work->title, 'subject' => 'Netzwerke', 'group' => $work->teachingCourse->title,
            'date' => $work->date_for_all_groups?->toDateString() ?? $test->created_at->toDateString(),
            'checkpoint' => $exerciseId,
        ];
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
        $students = $this->tests->participants($test, $work->teachingCourse)->sortBy([
            fn (User $left, User $right): int => strnatcasecmp((string) $left->last_name, (string) $right->last_name),
            fn (User $left, User $right): int => strnatcasecmp((string) $left->first_name, (string) $right->first_name),
            fn (User $left, User $right): int => $left->id <=> $right->id,
        ]);
        abort_if($students->isEmpty(), 422, 'Dem Test sind keine Teilnehmenden zugeordnet.');
        $attempts = $test->attempts()->whereIn('student_id', $students->keys())->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('student_id');
        $windows = $test->accessWindows()->whereIn('student_id', $students->keys())->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('student_id');
        $scope = [$exerciseId, $exercise, $rubric, $target, $test->clock_version, $test->room_plan, $test->room_plan_mode,
            $test->question_pools, array_values($students->keys()->all()), app(DropboxModuleLinks::class)->current($work)?->getAttributes()];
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
            $key = $this->sign([$scope, $id, $label, $folderHash, $state, $status, $stored?->getAttributes(), $window?->getAttributes()]);
            $scoreable = [];
            foreach (['device', 'additional'] as $section) {
                if ($attempt && $this->text->hasScoreableArea($attempt, $section)) {
                    $scoreable[] = self::Criteria[$section];
                }
            }
            $people[$id] = ['student_id' => (int) $student->id, 'label' => $label, 'state' => $state, 'status' => $status,
                'key' => $key, 'folder_hash' => $folderHash, 'attempt' => $attempt, 'scoreable' => $scoreable];
        }

        return ['people' => $people, 'target' => $target, 'exercise_id' => $exerciseId, 'exercise' => $exercise, 'rubric' => $rubric];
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

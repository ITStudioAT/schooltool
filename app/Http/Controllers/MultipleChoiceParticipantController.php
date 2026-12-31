<?php

namespace App\Http\Controllers;

use App\Jobs\FinalizeMultipleChoiceTest;
use App\Models\McAttempt;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\LicenceService;
use App\Services\MultipleChoice\McAttemptActivityService;
use App\Services\MultipleChoice\McTestService;
use App\Services\ParentStudentAccessService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\TeachingWorkStudentDistribution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class MultipleChoiceParticipantController extends Controller
{
    public function __construct(private McTestService $tests) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertAvailable();
        $student = $this->accountStudent();
        $this->assertLicensed($student);
        $attempts = McAttempt::query()->with('test')
            ->where('student_id', $student->id)
            ->whereHas('test', fn ($query) => $query->where('school_id', $student->school_id)->where('status', 'published'))
            ->latest('id')->get();

        $distribution = app(TeachingWorkStudentDistribution::class);

        return $this->respond(['attempts' => $attempts->filter(fn (McAttempt $attempt): bool => $distribution->mcAccessAllowed($attempt)
            && ((int) $attempt->test->schoolyear_id === (int) $student->schoolyear_id || $distribution->isVerifiedWorkTestForStudent($attempt, $student)))
            ->map(fn (McAttempt $attempt): array => $this->serialize($attempt, false))->values()->all()]);
    }

    public function access(Request $request): JsonResponse
    {
        $this->assertAvailable();
        $token = $this->token($request);
        abort_if($token === null, 404);
        $attempt = McAttempt::query()->where('access_token_hash', hash('sha256', $token))->firstOrFail();

        return $this->show($request, $attempt);
    }

    public function show(Request $request, McAttempt $attempt): JsonResponse
    {
        $preview = $this->authorizeAttempt($request, $attempt, allowOwnerPreview: true);
        if ($preview) {
            return $this->respond(['attempt' => [
                ...$this->serialize($attempt->load('test'), ownerPreview: true),
                'teacher_preview' => true,
                'student_name' => $attempt->student_name,
            ]]);
        }
        $this->tests->finalizeExpired((int) $attempt->test_id);
        $attempt = $this->tests->openAttempt($attempt->fresh());

        return $this->respond(['attempt' => $this->serialize($attempt->load('test'))]);
    }

    public function ready(Request $request, McAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $attempt = $this->tests->markReady($attempt);

        return $this->respond(['attempt' => $this->serialize($attempt->load('test'))]);
    }

    public function start(Request $request, McAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $attempt = $this->tests->startIndividual($attempt, $this->attemptVersion($request))->load('test');
        if ($attempt->completed_at === null) {
            FinalizeMultipleChoiceTest::dispatch((int) $attempt->test_id)->delay($attempt->effectiveDeadline())->afterCommit();
        }

        return $this->respond(['attempt' => $this->serialize($attempt)]);
    }

    public function activity(Request $request, McAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $data = $request->validate([
            'session' => ['required', 'uuid'],
            'events' => ['required', 'array', 'min:1', 'max:100'],
            'events.*.sequence' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            'events.*.at' => ['required', 'date'],
            'events.*.visible' => ['required', 'boolean'],
            'events.*.focused' => ['required', 'boolean'],
            'events.*.fullscreen' => ['required', 'boolean'],
        ]);
        app(McAttemptActivityService::class)->record($attempt, $data['session'], $data['events'], $this->attemptVersion($request));

        return $this->respond(['recorded' => true]);
    }

    public function save(Request $request, McAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $data = $request->validate(['answers' => ['required', 'array', 'max:1000'], 'answers.*' => ['array', 'max:100']]);
        $attempt = $this->tests->saveAnswers($attempt, $data['answers'], $this->attemptVersion($request));

        return $this->respond(['attempt' => $this->serialize($attempt->load('test'))]);
    }

    public function submit(Request $request, McAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $attempt = $this->tests->submit($attempt, $this->attemptVersion($request));

        return $this->respond(['attempt' => $this->serialize($attempt->load('test'))]);
    }

    private function assertAvailable(): void
    {
        abort_unless(Schema::hasTable('mc_attempts'), 503, 'Multiple Choice ist noch nicht aktiviert. Bitte wende dich an deine Lehrkraft.');
    }

    private function attemptVersion(Request $request): ?int
    {
        $version = $request->header('X-MC-Attempt-Version');
        abort_if($version !== null && ! preg_match('/\A\d{1,10}\z/', $version), 422);

        return $version === null ? null : (int) $version;
    }

    private function accountStudent(): User
    {
        $student = Auth::guard('web')->user();
        abort_unless($student instanceof User && app(ParentStudentAccessService::class)->isActiveStudentUser($student), 401, 'Bitte melde dich mit deinem Schülerkonto an.');
        abort_if(app(ParentStudentAccessService::class)->isParentViewer(), 403, 'Tests sind nur mit dem persönlichen Schülerzugang möglich.');

        return $student;
    }

    private function authorizeAttempt(Request $request, McAttempt $attempt, bool $allowOwnerPreview = false): bool
    {
        $this->assertAvailable();
        $attempt->loadMissing(['test', 'student']);
        $student = $attempt->student;
        abort_unless($student && app(ParentStudentAccessService::class)->isActiveStudentUser($student), 404);
        abort_unless($attempt->test && $attempt->test->status === 'published' && (int) $attempt->test->school_id === (int) $student->school_id, 404);

        $ownerPreview = false;
        $token = $this->token($request);
        if ($token !== null) {
            abort_unless(hash_equals((string) $attempt->access_token_hash, hash('sha256', $token)), 404);
            abort_if($attempt->test->access_links_disabled_at !== null, 403, 'Der persönliche Zugangslink wurde deaktiviert. Bitte verwende deine Schüleranmeldung oder wende dich an deine Lehrperson.');
            abort_unless($attempt->accessLinkIsCurrent(), 403, 'Der persönliche Zugangslink ist abgelaufen oder gesperrt. Bitte verwende deine Schüleranmeldung.');
            $account = Auth::guard('web')->user();
            abort_if(app(ParentStudentAccessService::class)->isParentViewer(), 403);
            abort_if(! $account && ($attempt->test->exam_mode || $attempt->test->deadlineWorks()->isNotEmpty()),
                401, 'Für diesen Test melde dich bitte mit deinem Schülerkonto an.');
            if ($account && (int) $account->id !== (int) $student->id) {
                $ownerPreview = $allowOwnerPreview
                    && (int) $account->id === (int) $attempt->test->owner_id
                    && (int) $account->school_id === (int) $attempt->test->school_id
                    && $this->userHasRole(['admin', 'teaching_admin', 'teacher'])
                    && app(LicenceService::class)->toolAccessStatusForUser($account, $account->selectedSchool, 'Lehrertool', ['admin', 'teaching_admin', 'teacher']) === 'active';
                abort_unless($ownerPreview, 403, 'Dieser Link gehört zu einem anderen Schülerkonto. Bitte melde das andere Konto zuerst ab.');
            }
        } else {
            $account = $this->accountStudent();
            abort_unless((int) $account->id === (int) $student->id && (int) $account->school_id === (int) $attempt->test->school_id, 404);
        }

        $this->assertLicensed($student);

        if (! $ownerPreview) {
            $blocked = app(TeachingWorkStudentDistribution::class)->mcAccessBlockStatus($attempt);
            abort_if($blocked === 404, 404);
            abort_if($blocked === 410, 410, 'Die Freigabe der zugehörigen Arbeit wurde endgültig beendet.');
            abort_if($blocked === 423, 423, 'Die Aufgabe ist vorbereitet und noch nicht freigegeben.');
        }

        return $ownerPreview;
    }

    private function assertLicensed(User $student): void
    {
        $school = $student->selectedSchool;
        $modules = app(SchoolToolModuleStatusService::class);
        abort_unless($modules->allowsUserAccess($modules->userStatusForModule('teaching', $school, Auth::guard('web')->user())), 403, 'Das Unterrichtstool ist derzeit nicht freigegeben.');
        abort_unless(app(LicenceService::class)->toolAccessStatusForUser($student, $school, 'Lehrertool', ['student']) === 'active', 403, 'Der Unterrichtszugang ist derzeit nicht freigegeben.');
    }

    private function token(Request $request): ?string
    {
        if (! $request->hasHeader('X-MC-Access')) {
            return null;
        }

        $token = (string) $request->header('X-MC-Access');
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 404);

        return $token;
    }

    /** @return array<string, mixed> */
    private function serialize(McAttempt $attempt, bool $includeQuestions = true, bool $ownerPreview = false): array
    {
        $test = $attempt->test;
        $pausedAt = collect([$test->paused_at, $attempt->individualPausedAt()])->filter()->sort()->first();
        $clock = $pausedAt ?? now();
        $individual = $attempt->startsIndividually($test);
        $released = $ownerPreview || ($individual ? $attempt->started_at !== null : ($test->starts_at !== null && $clock->greaterThanOrEqualTo($test->starts_at)));
        $status = $attempt->completed_at
            ? ($attempt->completion_reason === 'submitted' ? 'submitted' : 'timeout')
            : ($attempt->started_at ? 'in_progress' : ($attempt->ready_at ? 'ready' : 'not_started'));
        $fixed = $attempt->fixedWorkDeadline($test);
        $workDeadline = $test->workDeadline();
        $earlierDeadlineKind = $workDeadline !== null && $fixed?->lessThan($workDeadline)
            ? ($attempt->closes_at?->equalTo($fixed) ? 'personal' : 'test')
            : null;
        if ($attempt->completed_at === null && $attempt->started_at === null && $fixed?->isNowOrPast()) {
            $status = 'timeout';
            $released = $ownerPreview;
        }
        if (! $ownerPreview && $test->hasWorkDeadlineConflict() && $attempt->completed_at === null) {
            $released = false;
        }
        $account = Auth::guard('web')->user();
        $canReadCompletedAttempt = $ownerPreview || ($account && (int) $account->id === (int) $attempt->student_id);
        if ($attempt->completed_at && ! $canReadCompletedAttempt) {
            $released = false;
        }
        $questions = $released && $includeQuestions ? $attempt->questions : [];
        $result = null;
        if ($attempt->completed_at && $canReadCompletedAttempt && $test->results_released_at && ($ownerPreview || $this->workResultsVisible($attempt))) {
            $solutionsReleased = $test->solutions_released_at !== null;
            $result = ['score' => $attempt->score, 'percentage' => $attempt->percentage, 'correct_count' => $attempt->correct_count,
                'solutions_released' => $solutionsReleased];
            if ($includeQuestions) {
                $result['question_results'] = array_map(function (array $question) use ($attempt, $test, $solutionsReleased): array {
                    $selected = array_values($attempt->answers[$question['id']] ?? []);
                    $correct = array_values($question['correct_option_ids']);
                    sort($selected);
                    sort($correct);

                    $isCorrect = $selected === $correct;

                    return ['question_id' => $question['id'], 'correct' => $isCorrect,
                        'selected_option_ids' => $selected,
                        'points' => $attempt->started_at ? ($isCorrect ? (float) $test->total_points / $test->question_count : 0) : null,
                        ...($solutionsReleased ? ['correct_option_ids' => $correct] : [])];
                }, $attempt->questions);
            }
        }

        return [
            'id' => $attempt->id, 'test_id' => $test->id, 'title' => $test->title,
            'question_count' => $test->question_count, 'total_points' => $test->total_points,
            'duration_seconds' => $test->duration_seconds, 'lead_seconds' => $test->lead_seconds,
            'start_mode' => $individual ? 'individual' : 'common', 'attempt_version' => (int) ($attempt->control()['version'] ?? 0),
            'closes_at' => ($fixed ?? $attempt->closingDeadline($test))?->toIso8601String(),
            'work_deadline' => $workDeadline === null ? null : $test->deadlineWorks()->first()->finalDeadline(),
            'earlier_deadline_kind' => $earlierDeadlineKind,
            'starts_at' => ($individual ? $attempt->started_at : $test->starts_at)?->toIso8601String(), 'ends_at' => $attempt->effectiveDeadline($test)?->toIso8601String(),
            'exam_mode' => (bool) $test->exam_mode, 'paused_at' => $pausedAt?->toIso8601String(),
            'server_now' => now()->toIso8601String(), 'status' => $status,
            'ready_at' => $attempt->ready_at?->toIso8601String(), 'started_at' => $attempt->started_at?->toIso8601String(),
            'completed_at' => $attempt->completed_at?->toIso8601String(),
            'answers' => $released && $includeQuestions ? (object) ($attempt->answers ?? []) : (object) [],
            'questions' => array_map(fn (array $question): array => [
                'id' => $question['id'], 'prompt' => $question['prompt'], 'type' => $question['type'],
                'options' => array_map(fn (array $option): array => ['id' => $option['id'], 'text' => $option['text']], $question['options']),
            ], $questions),
            'result_requires_account' => $attempt->completed_at !== null && ! $canReadCompletedAttempt,
            'result' => $result,
        ];
    }

    /** @param array<string, mixed> $data */
    private function respond(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function workResultsVisible(McAttempt $attempt): bool
    {
        $test = $attempt->test;
        $works = TeachingCourseWork::query()->linkedToMultipleChoiceTest((int) $test->id)
            ->whereHas('teachingCourse', fn ($query) => $query->where('school_id', $test->school_id)
                ->where('schoolyear_id', $test->schoolyear_id)->where('user_id', $test->owner_id))
            ->whereNotNull('status->grade_visibility')->get(['id', 'status']);

        return $works->every(fn (TeachingCourseWork $work): bool => $work->gradesVisibleToStudents());
    }
}

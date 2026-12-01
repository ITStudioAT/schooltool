<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NetworkTest;
use App\Models\NetworkTestAttempt;
use App\Models\TeachingCourse;
use App\Models\TeachingWorkDropboxFolder;
use App\Models\User;
use App\Services\DropboxModuleLinks;
use App\Services\NetworkTestAssessmentResults;
use App\Services\NetworkTestDocuments;
use App\Services\NetworkTestDropboxFolders;
use App\Services\NetworkTestService;
use App\Services\NetworkTextReviewPrompt;
use App\Services\Teaching\TeachingToolsSchoolScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class NetworkTestController extends Controller
{
    public function __construct(private TeachingToolsSchoolScope $schoolScope) {}

    public function index(Request $request, NetworkTestService $tests): JsonResponse
    {
        $teacher = $this->teacher();
        $data = $request->validate([
            'pool_course_id' => ['sometimes', 'required', 'integer', 'min:1', 'prohibits:school_scope'],
            'school_id' => ['required_with:pool_course_id', 'integer', 'min:1'],
        ]);
        if (isset($data['pool_course_id'])) {
            [$owner, $course] = $this->targetCourse($teacher, (int) $data['pool_course_id'], (int) $data['school_id']);
            Gate::forUser($owner)->authorize('update', $course);

            return response()->json(['pool_sizes' => array_map('count', $tests->pools($owner))])
                ->header('Cache-Control', 'private, no-store');
        }

        $accounts = $this->schoolScope->selected($request, $teacher);
        $scoped = $request->has('school_scope');
        $courses = TeachingCourse::query()->where(function (Builder $query) use ($accounts): void {
            foreach ($accounts as $account) {
                $query->orWhere(fn (Builder $courseQuery) => $courseQuery->where([
                    'school_id' => $account->school_id, 'schoolyear_id' => $account->schoolyear_id, 'user_id' => $account->id,
                ]));
            }
        })->whereNotNull('schoolyear_id')->orderBy('title')->get($scoped
            ? ['id', 'title', 'classes', 'school_id'] : ['id', 'title', 'classes']);
        $now = now();
        $existing = NetworkTest::query()->whereIn('teaching_course_id', $courses->modelKeys())
            ->whereHas('teachingCourse', fn (Builder $query) => $query->whereColumn('teaching_courses.user_id', 'network_tests.owner_id'))
            ->latest('id')->get(['id', 'teaching_course_id', 'title', 'room_plan', 'room_plan_mode', 'teaching_course_work_id', 'question_counts', 'points',
                'start_mode', 'duration_minutes', 'starts_at', 'ends_at', 'paused_at', 'stopped_at', 'clock_version', 'dropbox_setup'])
            ->map(fn (NetworkTest $test): array => $tests->teacherSummary($test, $now->timestamp) + ['course_id' => $test->teaching_course_id]);

        return response()->json([
            'courses' => $courses,
            'room_plans' => $tests->roomPlans(),
            'pool_sizes' => $scoped ? null : array_map('count', $tests->pools($teacher)),
            'timezone' => config('app.timezone'),
            'server_time' => $now->toISOString(),
            'tests' => $existing,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, NetworkTestService $tests): JsonResponse
    {
        $teacher = $this->teacher();
        $data = $request->validate([
            'course_id' => ['required', 'integer', 'min:1'],
            'school_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);

        [$teacher, $course] = $this->targetCourse($teacher, (int) $data['course_id'], isset($data['school_id']) ? (int) $data['school_id'] : null);
        Gate::forUser($teacher)->authorize('update', $course);
        $test = $tests->create($teacher, $course, $request->all());

        return response()->json($tests->teacherSummary($test, now()->timestamp) + ['course_id' => $course->id], 201);
    }

    public function start(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return $this->stateResponse($tests->start($networkTest), $tests);
    }

    public function updateTiming(Request $request, NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return $this->stateResponse($tests->updateTiming($networkTest, $request->all()), $tests);
    }

    public function state(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return $this->stateResponse($networkTest, $tests);
    }

    public function overview(NetworkTest $networkTest, NetworkTestService $tests, NetworkTestDocuments $documents): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $course = $networkTest->teachingCourse()->with('school:id,long_name,short_name')->firstOrFail(['id', 'title', 'classes', 'school_id']);
        $roomPlans = array_column($tests->roomPlans(), 'title', 'id');
        $work = $networkTest->teachingCourseWork;

        return response()->json($tests->teacherSummary($networkTest, now()->timestamp) + [
            'course_id' => $course->id,
            'course_title' => $course->title,
            'course_classes' => $course->classes,
            'school_name' => $course->school?->long_name ?: $course->school?->short_name,
            'room_plan_title' => $roomPlans[$networkTest->room_plan] ?? null,
            'documents' => $documents->available($networkTest),
            'can_manage_connection' => $work !== null && (app(DropboxModuleLinks::class)->current($work) !== null
                || TeachingWorkDropboxFolder::query()->where('teaching_course_work_id', $work->id)->exists()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function document(NetworkTest $networkTest, string $document, NetworkTestDocuments $documents): Response
    {
        $this->authorizeTest($networkTest);
        [$bytes, $filename] = $documents->build($networkTest, $document);
        $disposition = $document === 'beurteilungsgrundlage' ? 'inline' : 'attachment';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function dropboxRoots(NetworkTest $networkTest, NetworkTestDropboxFolders $folders): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return response()->json(['roots' => $folders->options($networkTest)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function retryDropboxFolder(Request $request, NetworkTest $networkTest, NetworkTestService $tests, NetworkTestDropboxFolders $folders): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $data = $request->validate(['root_id' => ['nullable', 'string', 'max:255', 'regex:/\Aid:[A-Za-z0-9_-]+\z/']]);

        return $this->stateResponse($folders->retry($networkTest, $data['root_id'] ?? null), $tests);
    }

    public function pause(Request $request, NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        return $this->pauseResponse($request, $networkTest, $tests, true);
    }

    public function resume(Request $request, NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        return $this->pauseResponse($request, $networkTest, $tests, false);
    }

    public function stop(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return $this->stateResponse($tests->stop($networkTest), $tests);
    }

    private function pauseResponse(Request $request, NetworkTest $test, NetworkTestService $tests, bool $pause): JsonResponse
    {
        $this->authorizeTest($test);
        $data = $request->validate(['clock_version' => ['required', 'integer', 'min:0', 'max:4294967295']]);

        return $this->stateResponse($tests->setPaused($test, $pause, (int) $data['clock_version']), $tests);
    }

    private function stateResponse(NetworkTest $test, NetworkTestService $tests): JsonResponse
    {
        $now = now();

        return response()->json($tests->teacherSummary($test, $now->timestamp) + [
            'course_id' => $test->teaching_course_id, 'server_time' => $now->toISOString(),
            'timezone' => config('app.timezone'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function reopeningOptions(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return response()->json($tests->reopeningOptions($networkTest))->header('Cache-Control', 'private, no-store');
    }

    public function reopenParticipants(Request $request, NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return response()->json($tests->updateParticipantReopenings($networkTest, $request->all(), start: false))
            ->header('Cache-Control', 'private, no-store');
    }

    public function startParticipantReopenings(Request $request, NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return response()->json($tests->updateParticipantReopenings($networkTest, $request->all(), start: true))
            ->header('Cache-Control', 'private, no-store');
    }

    public function reopenAttempt(Request $request, NetworkTest $networkTest, int $attempt, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);

        return response()->json($tests->configureReopening($networkTest, $attempt, $request->all()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function startReopening(Request $request, NetworkTest $networkTest, int $attempt, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0', 'max:4294967295']]);

        return response()->json($tests->startReopening($networkTest, $attempt, (int) $data['revision']))
            ->header('Cache-Control', 'private, no-store');
    }

    private function participantName(User $student): string
    {
        return trim($student->last_name.' '.$student->first_name) ?: 'Name nicht hinterlegt';
    }

    public function participants(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        $students = $this->orderedParticipants($networkTest, $tests);
        $attempts = $networkTest->attempts()->whereIn('student_id', $students->keys())
            ->get(['id', 'student_id', 'completed_at', 'completion_reason', 'reopening', 'reopened_starts_at', 'reopened_ends_at'])->keyBy('student_id');
        $now = now()->timestamp;
        $ended = $networkTest->statusAt($now) === 'ended';
        $access = $ended ? $networkTest->accessWindows()->whereIn('student_id', $students->keys())->get()->keyBy('student_id') : collect();
        $work = $networkTest->teachingCourseWork;
        $results = app(NetworkTestAssessmentResults::class);
        $participants = $students->map(function (User $student) use ($attempts, $access, $ended, $networkTest, $now, $work, $results): array {
            $attempt = $attempts->get($student->id);
            $reopening = $attempt === null ? $access->get($student->id)?->statusAt($now) : $attempt->reopeningStatusAt($now);
            $completion = $attempt?->reviewCompletion($networkTest, $now);
            $status = match (true) {
                $reopening === 'waiting' => 'reopening_waiting',
                $reopening === 'scheduled' => 'reopening_scheduled',
                isset($completion['completed_at']) => $completion['completion_reason'],
                $attempt !== null => 'in_progress',
                default => $ended && $reopening !== 'running' ? 'missing' : 'not_started',
            };

            return [
                'id' => $student->id,
                'student_name' => $this->participantName($student),
                'status' => $status,
                'attempt_id' => isset($completion['completed_at']) ? $attempt->id : null,
                ...($work && ($assessment = $results->importedScores($networkTest, $work, $student->id)) ? ['assessment' => $assessment] : []),
            ];
        })->values();

        return response()->json($participants)->header('Cache-Control', 'private, no-store');
    }

    public function attempts(NetworkTest $networkTest): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        $now = now()->timestamp;
        $attempts = $this->viewableAttempts($networkTest)->with('student:id,first_name,last_name')->orderBy('id')->get()
            ->map(fn (NetworkTestAttempt $attempt): array => $attempt->reviewCompletion($networkTest, $now) + [
                'id' => $attempt->id,
                'student_name' => $this->participantName($attempt->student),
            ]);

        return response()->json($attempts)->header('Cache-Control', 'private, no-store');
    }

    public function attempt(NetworkTest $networkTest, int $attempt, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        $record = $this->viewableAttempts($networkTest)->findOrFail($attempt);

        $now = now()->timestamp;
        $individualWindow = match ($record->reopeningStatusAt($now)) {
            'waiting', 'scheduled' => $record->reopening['previous_window'],
            default => $record->reopeningWindow(),
        };

        return response()->json($tests->attemptData($networkTest, $record) + [
            'submission' => $record->reviewCompletion($networkTest, $now) + ['individual_window' => $individualWindow],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function practicalAttempt(NetworkTest $networkTest, int $attempt): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        $record = $this->viewableAttempts($networkTest)->findOrFail($attempt, [
            'room_plan_state', 'room_layout', 'completed_at', 'completion_reason', 'reopening', 'reopened_starts_at', 'reopened_ends_at',
        ]);

        return response()->json([
            'room_plan' => $networkTest->room_plan,
            'room_plan_mode' => $networkTest->room_plan_mode,
            'room_layout' => $record->room_layout,
            'room_plan_state' => $record->room_plan_state,
            'submission' => $record->reviewCompletion($networkTest, now()->timestamp),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function courseTextPrompt(Request $request, NetworkTest $networkTest, NetworkTestService $tests, NetworkTextReviewPrompt $prompt, NetworkTestAssessmentResults $results): JsonResponse
    {
        $owner = $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        if ($request->boolean('assessment')) {
            return response()->json($results->export($networkTest, $owner))->header('Cache-Control', 'private, no-store');
        }
        $students = $this->orderedParticipants($networkTest, $tests);
        $attempts = $this->viewableAttempts($networkTest)->whereIn('student_id', $students->keys())
            ->get(['student_id', 'questions', 'answers'])->keyBy('student_id');
        $hasAttempt = $networkTest->attempts()->whereIn('student_id', $students->keys())->pluck('student_id')->flip();
        $participants = $students->map(function (User $student) use ($attempts, $hasAttempt): array {
            $attempt = $attempts->get($student->id);
            $status = match (true) {
                $attempt !== null => 'Abgeschlossene Abgabe',
                $hasAttempt->has($student->id) => 'Keine abgeschlossene Abgabe',
                default => 'Kein Versuch vorhanden',
            };

            return [$this->participantName($student), $status, $attempt];
        });

        return response()->json($prompt->forParticipants($networkTest, $participants, $owner))->header('Cache-Control', 'private, no-store');
    }

    public function confirmQuestionScoring(Request $request, NetworkTest $networkTest, NetworkTestAssessmentResults $results): Response
    {
        $owner = $this->authorizeTest($networkTest);
        $data = $request->validate([
            'rule' => ['required', 'string', 'in:'.NetworkTestAssessmentResults::EqualPartialHalfRule],
            'confirmation_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $results->confirmQuestionScoring($networkTest, $owner, (int) $request->user()->id, $data['rule'], $data['confirmation_token']);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    /** @return Collection<int, User> */
    private function orderedParticipants(NetworkTest $test, NetworkTestService $tests): Collection
    {
        return $tests->participants($test, $test->teachingCourse)->sortBy([
            fn (User $left, User $right): int => strnatcasecmp((string) $left->last_name, (string) $right->last_name),
            fn (User $left, User $right): int => strnatcasecmp((string) $left->first_name, (string) $right->first_name),
        ]);
    }

    public function textPrompt(NetworkTest $networkTest, int $attempt, NetworkTextReviewPrompt $prompt): JsonResponse
    {
        $owner = $this->authorizeTest($networkTest);
        $networkTest->assertWorkTestStarted();
        $record = $this->viewableAttempts($networkTest)->findOrFail($attempt, ['questions', 'answers']);

        return response()->json($prompt->forAttempt($networkTest, $record, $owner))->header('Cache-Control', 'private, no-store');
    }

    private function viewableAttempts(NetworkTest $test): Builder
    {
        $query = $test->attempts()->getQuery();
        $now = now()->timestamp;
        if ($test->statusAt($now) !== 'ended') {
            $query->whereNotNull('completed_at');
        } else {
            $query->where(function (Builder $query) use ($now): void {
                $query->whereNull('reopening')->orWhereNotNull('completed_at')
                    ->orWhereNull('reopened_starts_at')->orWhere('reopened_starts_at', '>', $now)
                    ->orWhere('reopened_ends_at', '<=', $now);
            });
        }

        return $query;
    }

    private function authorizeTest(NetworkTest $test): User
    {
        $teacher = $this->teacher();
        $course = $test->teachingCourse()->where('user_id', $test->owner_id)->firstOrFail(['school_id', 'schoolyear_id']);
        $owner = $this->schoolScope->owner($teacher, (int) $course->school_id, (int) $test->owner_id);
        abort_unless($owner->schoolyear_id && (int) $course->schoolyear_id === (int) $owner->schoolyear_id, 404);

        return $owner;
    }

    /** @return array{User, TeachingCourse} */
    private function targetCourse(User $teacher, int $courseId, ?int $schoolId): array
    {
        if ($schoolId !== null) {
            $course = TeachingCourse::query()->where('school_id', $schoolId)->findOrFail($courseId);
            $teacher = $this->schoolScope->owner($teacher, $schoolId, (int) $course->user_id);
        }

        return [$teacher, $this->courses($teacher)->whereNotNull('schoolyear_id')->findOrFail($courseId)];
    }

    private function teacher(): User
    {
        $teacher = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($teacher && $teacher->is_active && $teacher->school_id && $teacher->schoolyear_id, 403);

        return $teacher;
    }

    /** @return Builder<TeachingCourse> */
    private function courses(User $teacher): Builder
    {
        return TeachingCourse::query()->where('school_id', $teacher->school_id)
            ->where('schoolyear_id', $teacher->schoolyear_id)->where('user_id', $teacher->id);
    }
}

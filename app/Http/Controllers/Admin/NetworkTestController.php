<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NetworkTest;
use App\Models\NetworkTestAttempt;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\NetworkTestService;
use App\Services\Teaching\TeachingToolsSchoolScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
            ->latest('id')->get(['id', 'teaching_course_id', 'title', 'room_plan', 'question_counts', 'points', 'start_mode', 'duration_minutes', 'starts_at', 'ends_at'])
            ->map(fn (NetworkTest $test): array => $tests->summary($test, $now->timestamp) + ['course_id' => $test->teaching_course_id]);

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
            'title' => ['required', 'string', 'max:120'],
            'room_plan' => ['required', 'integer', Rule::in(array_column($tests->roomPlans(), 'id'))],
            'question_counts' => ['required', 'array:device,additional'],
            'question_counts.device' => ['required', 'integer', 'min:0'],
            'question_counts.additional' => ['required', 'integer', 'min:0'],
            'points' => ['required', 'array:build,device,additional'],
            'points.build' => ['required', 'numeric', 'min:0', 'max:10000'],
            'points.device' => ['required', 'numeric', 'min:0', 'max:10000'],
            'points.additional' => ['required', 'numeric', 'min:0', 'max:10000'],
            'start_mode' => ['required', Rule::in(['manual', 'scheduled'])],
            'scheduled_start' => ['exclude_unless:start_mode,scheduled', 'required', 'date_format:Y-m-d\TH:i'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        [$teacher, $course] = $this->targetCourse($teacher, (int) $data['course_id'], isset($data['school_id']) ? (int) $data['school_id'] : null);
        Gate::forUser($teacher)->authorize('update', $course);
        $pools = $tests->pools($teacher);
        $counts = array_map('intval', $data['question_counts']);
        $points = array_map('floatval', $data['points']);
        $errors = [];
        foreach ($pools as $name => $pool) {
            if ($counts[$name] > count($pool)) {
                $errors["question_counts.$name"] = 'Für diesen Teil sind höchstens '.count($pool).' Fragen verfügbar.';
            }
            if ($counts[$name] === 0 && $points[$name] > 0) {
                $errors["points.$name"] = 'Wähle mindestens eine Frage, um Punkte für diesen Teil festzulegen.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $start = null;
        if ($data['start_mode'] === 'scheduled') {
            $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['scheduled_start'], config('app.timezone'));
            if ($start->format('Y-m-d\TH:i') !== $data['scheduled_start'] || $start->timestamp <= now()->timestamp) {
                throw ValidationException::withMessages(['scheduled_start' => 'Wähle einen gültigen Starttermin in der Zukunft.']);
            }
        }

        $test = NetworkTest::query()->create([
            'teaching_course_id' => $course->id, 'owner_id' => $teacher->id, 'title' => $data['title'],
            'room_plan' => $data['room_plan'], 'question_pools' => $pools, 'question_counts' => $counts, 'points' => $points,
            'start_mode' => $data['start_mode'], 'duration_minutes' => $data['duration_minutes'],
            'starts_at' => $start?->timestamp, 'ends_at' => $start === null ? null : $start->timestamp + 60 * $data['duration_minutes'],
        ]);

        return response()->json($tests->summary($test, now()->timestamp) + ['course_id' => $course->id], 201);
    }

    public function start(NetworkTest $networkTest, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $test = $tests->start($networkTest);
        $now = now();

        return response()->json($tests->summary($test, $now->timestamp) + [
            'course_id' => $test->teaching_course_id, 'server_time' => $now->toISOString(),
        ]);
    }

    public function attempts(NetworkTest $networkTest): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $attempts = $this->viewableAttempts($networkTest)->with('student:id,first_name,last_name')->orderBy('id')->get()
            ->map(fn (NetworkTestAttempt $attempt): array => [
                'id' => $attempt->id,
                'student_name' => trim($attempt->student->last_name.' '.$attempt->student->first_name),
                'completion_reason' => $attempt->completion_reason ?? 'timeout',
                'completed_at' => NetworkTest::displayTime($attempt->completed_at ?? $networkTest->ends_at),
            ]);

        return response()->json($attempts)->header('Cache-Control', 'private, no-store');
    }

    public function attempt(NetworkTest $networkTest, int $attempt, NetworkTestService $tests): JsonResponse
    {
        $this->authorizeTest($networkTest);
        $record = $this->viewableAttempts($networkTest)->findOrFail($attempt);

        return response()->json($tests->attemptData($networkTest, $record))->header('Cache-Control', 'private, no-store');
    }

    private function viewableAttempts(NetworkTest $test): Builder
    {
        $query = $test->attempts()->getQuery();
        if ($test->statusAt(now()->timestamp) !== 'ended') {
            $query->whereNotNull('completed_at');
        }

        return $query;
    }

    private function authorizeTest(NetworkTest $test): void
    {
        $teacher = $this->teacher();
        $course = $test->teachingCourse()->where('user_id', $test->owner_id)->firstOrFail(['school_id', 'schoolyear_id']);
        $owner = $this->schoolScope->owner($teacher, (int) $course->school_id, (int) $test->owner_id);
        abort_unless($owner->schoolyear_id && (int) $course->schoolyear_id === (int) $owner->schoolyear_id, 404);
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

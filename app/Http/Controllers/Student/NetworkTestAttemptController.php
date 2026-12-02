<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveNetworkTestAttemptRequest;
use App\Models\NetworkTest;
use App\Models\SchoolTool;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\NetworkTestService;
use App\Services\ParentStudentAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class NetworkTestAttemptController extends Controller
{
    public function __construct(private ParentStudentAccessService $access, private NetworkTestService $tests) {}

    public function index(int $courseId): JsonResponse
    {
        $student = $this->student();
        $course = $this->course($courseId, $student);
        $now = now();
        $attemptColumns = ['id', 'network_test_id', 'completed_at', 'completion_reason', 'reopening', 'reopened_starts_at', 'reopened_ends_at'];
        $tests = NetworkTest::query()->whereBelongsTo($course)
            ->where(fn (Builder $query) => $query->whereNull('work_student_ids')->orWhereJsonContains('work_student_ids', (int) $student->id))
            // A work can be removed while its test retains the assigned participants.
            ->where(fn (Builder $query) => $query->whereNotNull('teaching_course_work_id')->orWhereNull('work_student_ids')
                ->orWhereNotNull('starts_at')->orWhereNotNull('stopped_at')
                ->orWhereHas('attempts', fn (Builder $attempts) => $attempts->where('student_id', $student->id))
                ->orWhereHas('accessWindows', fn (Builder $windows) => $windows->where('student_id', $student->id)))
            ->select(['id', 'title', 'room_plan', 'room_plan_mode', 'teaching_course_work_id', 'question_counts', 'points',
                'start_mode', 'duration_minutes', 'starts_at', 'ends_at', 'paused_at', 'stopped_at', 'clock_version', 'dropbox_setup'])
            ->with('teachingCourseWork:id,title')
            ->with([
                'attempts' => fn ($attempts) => $attempts->where('student_id', $student->id)->select($attemptColumns),
                'accessWindows' => fn ($windows) => $windows->where('student_id', $student->id),
            ])
            ->latest('id')->get()
            ->map(function (NetworkTest $test): array {
                $attempt = $test->attempts->first();

                return $this->tests->studentState($test, $attempt, $test->accessWindows->first()) + [
                    'has_attempt' => $attempt !== null, 'has_completed_attempt' => $attempt?->completed_at !== null,
                    'work_title' => $test->teachingCourseWork?->title,
                ];
            });

        return $this->json(['tests' => $tests, 'server_time' => $now->toISOString()]);
    }

    public function open(int $courseId, NetworkTest $networkTest): JsonResponse
    {
        $student = $this->student();
        $this->authorizeTest($courseId, $networkTest, $student);

        return $this->json($this->withPracticalResultVisibility($networkTest, $this->tests->open($networkTest, $student)));
    }

    public function state(int $courseId, NetworkTest $networkTest): JsonResponse
    {
        $student = $this->student();
        $this->authorizeTest($courseId, $networkTest, $student);
        $attempt = $networkTest->attempts()->where('student_id', $student->id)
            ->first(['completed_at', 'completion_reason', 'reopening', 'reopened_starts_at', 'reopened_ends_at']);

        $access = $attempt === null ? $networkTest->accessWindows()->where('student_id', $student->id)->first() : null;

        return $this->json($this->withPracticalResultVisibility($networkTest, $this->tests->studentState($networkTest, $attempt, $access)));
    }

    public function update(SaveNetworkTestAttemptRequest $request, int $courseId, NetworkTest $networkTest): JsonResponse
    {
        return $this->persist($request, $courseId, $networkTest, false);
    }

    public function submit(SaveNetworkTestAttemptRequest $request, int $courseId, NetworkTest $networkTest): JsonResponse
    {
        return $this->persist($request, $courseId, $networkTest, true);
    }

    private function persist(SaveNetworkTestAttemptRequest $request, int $courseId, NetworkTest $test, bool $submit): JsonResponse
    {
        $student = $this->student();
        $this->authorizeTest($courseId, $test, $student);

        $state = $this->tests->save($test, $student, $request->validated(), $submit);

        return $this->json($this->withPracticalResultVisibility($test, $state));
    }

    private function withPracticalResultVisibility(NetworkTest $test, array $state): array
    {
        return $state + [
            'practical_result_visible' => ($state['completed_at'] ?? null) !== null && (
                $test->teaching_course_work_id === null
                || $test->teachingCourseWork()->first(['id', 'status'])?->gradesVisibleToStudents() === true
            ),
        ];
    }

    private function student(): User
    {
        $student = $this->access->authenticatedStudent();
        abort_unless($student, 403);

        return $student;
    }

    private function authorizeTest(int $courseId, NetworkTest $test, User $student): void
    {
        $course = $this->course($courseId, $student);
        abort_unless((int) $test->teaching_course_id === (int) $course->id, 404);
        abort_if($test->work_student_ids !== null && ! in_array((int) $student->id, $test->work_student_ids, true), 403);
    }

    private function course(int $courseId, User $student): TeachingCourse
    {
        $yearId = SchoolTool::query()->where('school_id', $student->school_id)->value('active_schoolyear_id') ?? $student->schoolyear_id;
        $course = TeachingCourse::query()->where('school_id', $student->school_id)->where('schoolyear_id', $yearId)->findOrFail($courseId);
        abort_unless($course->teachingCourseStudents()->whereNull('canceled_at')->forStudentAccount($student, $course->schoolyear_id)->exists(), 403);

        return $course;
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}

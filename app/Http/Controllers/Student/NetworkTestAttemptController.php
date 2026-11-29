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
        $attemptForStudent = fn (Builder $query): Builder => $query->where('student_id', $student->id);
        $tests = NetworkTest::query()->whereBelongsTo($course)
            ->select(['id', 'title', 'room_plan', 'question_counts', 'points', 'start_mode', 'duration_minutes', 'starts_at', 'ends_at'])
            ->withExists(['attempts as has_attempt' => $attemptForStudent])
            ->withExists(['attempts as has_completed_attempt' => fn (Builder $query): Builder => $attemptForStudent($query)->whereNotNull('completed_at')])
            ->latest('id')->get()
            ->map(fn (NetworkTest $test): array => $this->tests->summary($test, $now->timestamp) + [
                'has_attempt' => (bool) $test->has_attempt, 'has_completed_attempt' => (bool) $test->has_completed_attempt,
            ]);

        return $this->json(['tests' => $tests, 'server_time' => $now->toISOString()]);
    }

    public function open(int $courseId, NetworkTest $networkTest): JsonResponse
    {
        $student = $this->student();
        $this->authorizeTest($courseId, $networkTest, $student);

        return $this->json($this->tests->open($networkTest, $student));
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

        return $this->json($this->tests->save($test, $student, $request->validated(), $submit));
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

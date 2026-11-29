<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\TeachingWorkResultMail;
use App\Services\TeachingWorkResultPostmark;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkResultNotificationController extends Controller
{
    public function draft(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return $this->draftResponse($course_work, $actor, $mail, $date, $request->boolean('review') ? [] : null);
    }

    public function preview(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $input = $request->validate($this->messageRules('present'));

        return $this->draftResponse($course_work, $actor, $mail, $input['date'] ?? null, $input);
    }

    public function confirm(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $input = $request->validate([...$this->messageRules(), 'previous_id' => ['present', 'nullable', 'uuid'],
            'preview_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $mail->confirm($course_work, $actor, $input);

        return $this->draftResponse($course_work, $actor, $mail, $input['date'] ?? null, []);
    }

    public function prepare(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $input = $request->validate([...$this->messageRules(), 'previous_id' => ['nullable', 'uuid']]);
        $mail->prepare($course_work, $actor, $input);

        return $this->draftResponse($course_work, $actor, $mail, $input['date'] ?? null);
    }

    public function send(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $input = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'draft_id' => ['required', 'uuid']]);
        $mail->queue($course_work, $actor, $input['date'] ?? null, $input['draft_id']);

        return $this->draftResponse($course_work, $actor, $mail, $input['date'] ?? null, $request->boolean('review') ? [] : null);
    }

    public function reconcile(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $actor = $this->actor($course_work);
        $input = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'draft_id' => ['required', 'uuid']]);
        $mail->reconcile($course_work, $actor, $input['date'] ?? null, $input['draft_id']);

        return $this->draftResponse($course_work, $actor, $mail, $input['date'] ?? null, $request->boolean('review') ? [] : null);
    }

    public function deliveryStatus(TeachingCourseWork $course_work, TeachingWorkResultMail $mail): JsonResponse
    {
        $rows = $mail->deliveryEvidence($course_work, $this->actor($course_work));

        return $this->deliveryStatusResponse($course_work, $rows);
    }

    public function refreshPostmark(Request $request, TeachingCourseWork $course_work, TeachingWorkResultMail $mail, TeachingWorkResultPostmark $status): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;
        $rows = $mail->deliveryEvidence($course_work, $this->actor($course_work));
        $status->queueForWork($course_work, $date);

        return $this->deliveryStatusResponse($course_work, $rows);
    }

    private function deliveryStatusResponse(TeachingCourseWork $work, array $rows): JsonResponse
    {
        return response()->json(['data' => ['work_id' => $work->id, 'course_id' => $work->teaching_course_id, 'result_mail_deliveries' => $rows]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function messageRules(string $selection = 'required'): array
    {
        return ['date' => ['nullable', 'date_format:Y-m-d'], 'student_ids' => [$selection, 'array', 'list', 'max:100'],
            'student_ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'subject' => ['required', 'string', 'max:200'],
            'body' => ['present', 'nullable', 'string', 'max:3000']];
    }

    private function draftResponse(TeachingCourseWork $work, User $actor, TeachingWorkResultMail $mail, ?string $date, ?array $review = null): JsonResponse
    {
        return response()->json(['data' => $mail->view($work->fresh(), $actor, $date, $review),
            'work' => ['result_mail_deliveries' => TeachingWorkResultMail::evidence([$work->id])[$work->id] ?? []]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(TeachingCourseWork $work): User
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($actor && $work->teachingCourse, 403);
        $this->authorizeTeachingCourseAccess($work->teachingCourse, $actor);

        return $actor;
    }
}

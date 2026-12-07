<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\TeachingCourseWorkEntrySyncService;
use App\Services\TeachingWorkAssignmentMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkAssignmentMailController extends Controller
{
    public function __construct(private TeachingWorkAssignmentMail $mail) {}

    public function show(Request $request, TeachingCourseWork $course_work): JsonResponse
    {
        $actor = $this->actor($course_work);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'historical' => ['sometimes', 'boolean']]);
        $historical = $data['historical'] ?? false;
        $slot = $this->mail->slot($course_work, $data['date'] ?? null, $historical);

        return $this->result($course_work, $slot, $actor, $historical);
    }

    public function prepare(Request $request, TeachingCourseWork $course_work): JsonResponse
    {
        $actor = $this->actor($course_work);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'previous' => ['nullable', 'uuid'],
            'transport' => ['required', 'in:postmark,mailpit']]);
        $slot = $this->mail->slot($course_work, $data['date'] ?? null);
        $this->mail->prepare($course_work, $actor, $slot, $data['transport'], $data['previous'] ?? null);

        return $this->result($course_work->fresh(), $slot, $actor);
    }

    public function attachment(Request $request, TeachingCourseWork $course_work, string $batch, int $index): StreamedResponse
    {
        $this->actor($course_work);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $file = $this->mail->attachment($course_work, $this->mail->slot($course_work, $data['date'] ?? null, historical: true), $batch, $index);

        return response()->streamDownload(static function () use ($file): void {
            echo $file['bytes'];
        }, $file['name'], ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function act(Request $request, TeachingCourseWork $course_work): JsonResponse
    {
        $actor = $this->actor($course_work);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'batch_id' => ['required', 'uuid'],
            'action' => ['required', 'in:send,withdraw,restore,discard,reconcile'], 'confirmed' => ['required', 'accepted'],
            'historical' => ['sometimes', 'boolean']]);
        $historical = $data['historical'] ?? false;
        $slot = $this->mail->slot($course_work, $data['date'] ?? null, $historical);
        abort_if($historical && $data['action'] !== 'reconcile', 409, 'Frühere Aufgabenmails können nur noch eingesehen und abgeglichen werden.');
        match ($data['action']) {
            'send' => $this->mail->queue($course_work, $actor, $slot, $data['batch_id']),
            'reconcile' => $this->mail->reconcile($course_work, $slot, $data['batch_id'], $historical),
            default => $this->mail->undo($course_work, $slot, $data['batch_id'], $data['action']),
        };

        return $this->result($course_work->fresh(), $slot, $actor, $historical);
    }

    private function result(TeachingCourseWork $work, string $slot, User $actor, bool $historical = false): JsonResponse
    {
        return response()->json(['data' => app(TeachingCourseWorkEntrySyncService::class)->serializeWork($work),
            'preview' => $this->mail->preview($work, $slot, $actor, $historical), 'local' => app()->environment('local', 'testing')])
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(TeachingCourseWork $work): User
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($actor && $work->teachingCourse && (int) $work->teachingCourse->user_id === (int) $actor->id, 403);
        $this->authorizeTeachingCourseAccess($work->teachingCourse, $actor);

        return $actor;
    }
}

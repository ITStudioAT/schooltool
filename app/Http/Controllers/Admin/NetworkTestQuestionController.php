<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NetworkDeviceAnswerKey;
use App\Models\NetworkTestQuestion;
use App\Models\User;
use App\Services\Teaching\TeachingToolsSchoolScope;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class NetworkTestQuestionController extends Controller
{
    public function __construct(private TeachingToolsSchoolScope $schoolScope, private UserService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $teacher = $this->teacher();
        $device = $this->isDeviceSection($request);
        $accounts = $this->schoolScope->selected($request, $teacher);
        $schoolIds = $accounts->pluck('school_id')->unique()->values();
        $schoolId = $schoolIds->count() === 1 ? (int) $schoolIds->first() : null;
        if ($device && $schoolId !== null) {
            NetworkDeviceAnswerKey::initializeQuestionsForSchool($schoolId);
        }

        $query = NetworkTestQuestion::query()->orderBy('id');
        if ($device) {
            $query->whereIn('school_id', $schoolIds)->whereNull('user_id');
        } else {
            $this->schoolScope->constrain($query, $accounts, 'user_id');
        }
        $questions = $query->get();
        if ($request->has('school_scope')) {
            $questions->makeVisible('school_id');
        }
        $data = $device ? [
            'school_id' => $schoolId,
            'questions' => $questions,
            'manageable_school_ids' => $accounts->filter($this->canManageDeviceQuestions(...))
                ->pluck('school_id')->map(fn ($id): int => (int) $id)->unique()->values(),
        ] : $questions;
        if ($device && $schoolId === null) {
            $initialized = NetworkDeviceAnswerKey::query()->whereIn('school_id', $schoolIds)
                ->where('questions_initialized', true)->pluck('school_id');
            $data['uninitialized_school_ids'] = $schoolIds->diff($initialized)->values();
        }

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $teacher = $this->schoolScope->target($request, $this->teacher(), 'target_school_id');
        $device = $this->isDeviceSection($request);
        abort_if($device && ! $this->canManageDeviceQuestions($teacher), 403);
        $schoolId = (int) $teacher->school_id;
        $data = $this->validated($request);
        if ($device) {
            $context = $request->validate(['school_id' => ['required', 'integer']]);
            abort_unless((int) $context['school_id'] === $schoolId, 409);
            NetworkDeviceAnswerKey::initializeQuestionsForSchool($schoolId);
        }

        $question = DB::transaction(function () use ($data, $teacher, $device, $schoolId): NetworkTestQuestion {
            $question = NetworkTestQuestion::query()->create($data + [
                'user_id' => $device ? null : $teacher->id,
                'school_id' => $schoolId,
            ]);
            if ($device) {
                $this->accounts->recordSecurityEvent($teacher, 'network_device_question_created', $question->id, [], $this->questionVersion($question));
            }

            return $question;
        }, 3);
        if ($request->has('target_school_id')) {
            $question->makeVisible('school_id');
        }

        return response()->json($question, 201);
    }

    public function update(Request $request, int $question): JsonResponse
    {
        $teacher = $this->schoolScope->target($request, $this->teacher(), 'target_school_id');
        $device = $this->isDeviceSection($request);
        abort_if($device && ! $this->canManageDeviceQuestions($teacher), 403);
        $entry = DB::transaction(function () use ($request, $teacher, $device, $question): NetworkTestQuestion {
            $entry = $this->editableQuestion($request, $teacher, $device, $question);
            $before = $this->questionVersion($entry);
            $entry->fill($this->validated($request));
            $entry->revision++;
            $entry->save();
            if ($device) {
                $this->accounts->recordSecurityEvent($teacher, 'network_device_question_updated', $entry->id, $before, $this->questionVersion($entry));
            }

            return $entry;
        }, 3);

        return response()->json($request->has('target_school_id') ? $entry->makeVisible('school_id') : $entry);
    }

    public function destroy(Request $request, int $question): Response
    {
        $teacher = $this->schoolScope->target($request, $this->teacher(), 'target_school_id');
        $device = $this->isDeviceSection($request);
        abort_if($device && ! $this->canManageDeviceQuestions($teacher), 403);
        DB::transaction(function () use ($request, $teacher, $device, $question): void {
            $entry = $this->editableQuestion($request, $teacher, $device, $question);
            $entry->delete();
            if ($device) {
                $this->accounts->recordSecurityEvent($teacher, 'network_device_question_deleted', $entry->id, $this->questionVersion($entry), []);
            }
        }, 3);

        return response()->noContent();
    }

    private function isDeviceSection(Request $request): bool
    {
        return $request->routeIs('admin.teaching-tools.network-device-questions.*');
    }

    private function canManageDeviceQuestions(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin', 'teaching_admin']);
    }

    private function questionVersion(NetworkTestQuestion $question): array
    {
        return $question->only(['question', 'answer', 'revision']);
    }

    private function teacher(): User
    {
        $teacher = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($teacher && $teacher->is_active && $teacher->school_id, 403);

        return $teacher;
    }

    /** @return Builder<NetworkTestQuestion> */
    private function questions(User $teacher, bool $device): Builder
    {
        return NetworkTestQuestion::query()->forPool($teacher, $device);
    }

    private function editableQuestion(Request $request, User $teacher, bool $device, int $question): NetworkTestQuestion
    {
        $entry = $this->questions($teacher, $device)->lockForUpdate()->findOrFail($question);
        $data = $request->validate(['revision' => [$device ? 'required' : 'sometimes', 'integer', 'min:0', 'max:4294967294']]);
        if (isset($data['revision'])) {
            abort_unless((int) $data['revision'] === $entry->revision, 409);
        }

        return $entry;
    }

    /** @return array{question: string, answer: string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'answer' => ['required', 'string', 'max:4000'],
        ]);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeacherListStoreRequest;
use App\Http\Requests\Admin\TeacherListUpdateRequest;
use App\Http\Requests\Admin\TeachersListDeleteTeachers;
use App\Http\Resources\Admin\TeachersListResource;
use App\Jobs\ImportTeachersListJob;
use App\Models\Teacher;
use App\Services\FileUploadService;
use App\Services\ImpersonationSession;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeacherListService;
use App\Traits\PaginationTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class TeachersListController extends Controller
{
    use PaginationTrait;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $search_string = $request->get('search_string');
        $query = Teacher::where('school_id', $auth_user->school_id)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.school_id', 'teachers.school_id')
                    ->whereRaw('LOWER(TRIM(users.email)) = LOWER(TRIM(teachers.email))');
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('short');

        if (! empty($search_string)) {
            $query->where(function ($q) use ($search_string) {
                $q->where('short', 'like', "%{$search_string}%")
                    ->orWhere('last_name', 'like', "%{$search_string}%")
                    ->orWhere('first_name', 'like', "%{$search_string}%");
            });
        }

        $pagination = TeachersListResource::collection($query->paginate(config('spa.pagination')));

        return response()->json($this->makePagination($pagination), 200);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(TeacherListStoreRequest $request, TeacherListService $service)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $teacher = $service->create($auth_user->school_id, $validated);

        return response()->json(new TeachersListResource($teacher), 200);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    public function issueActivationCode(Request $request, Teacher $teacher, TeacherListService $service, ImpersonationSession $security): JsonResponse
    {
        $admin = $this->userHasRole(['admin']) ?: abort(403);
        abort_unless((int) $teacher->school_id === (int) $admin->school_id && $teacher->is_active, 404);
        abort_unless($request->user('web')?->is($admin) && $security->hasRecentMfa($request->session(), $admin),
            428, 'Melden Sie sich mit Ihrem Authenticator erneut an, um den Freigabecode auszustellen.');

        return response()->json(['activation_code' => $service->issueActivationCode($teacher, $admin)])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(TeacherListUpdateRequest $request, string $id, TeacherListService $service)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $teacher = $service->update($auth_user->school_id, $validated);

        return response()->json(new TeachersListResource($teacher), 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function upload(Request $request, FileUploadService $fileUploadService)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $id = $fileUploadService->upload($request, 'teachers');
        Cache::forget(ImportTeachersListJob::approvalCacheKey((int) $auth_user->school_id, (int) $auth_user->id));
        ImportTeachersListJob::markRunning((int) $auth_user->school_id, (int) $auth_user->id);

        return response($id, 200)->header('Content-Type', 'text/plain');
    }

    public function importStatus(): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return response()->json(ImportTeachersListJob::status(
            (int) $authUser->school_id,
            (int) $authUser->id,
        ));
    }

    public function uploadNext(Request $request, FileUploadService $fileUploadService)
    {

        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $result = $fileUploadService->uploadNext(
            $request,
            "app/private/{$auth_user->school_id}/excel",              // final target directory
            'teachers_list_'.$auth_user->id,
            profile: 'teachers',
        );

        // Partial chunk → just forward the 200 "OK" response
        if ($result instanceof Response) {
            return $result; // "OK" or final name wrapped in Response
        }

        ImportTeachersListJob::dispatch($auth_user, 'app/private/'.$auth_user->school_id.'/excel/'.$result);

        return response($result, 200)->header('Content-Type', 'text/plain');
    }

    public function confirmImport(Request $request, ProfileSecurityConfirmation $security): JsonResponse
    {
        $actor = $this->userHasRole(['admin']) ?: abort(403);
        $preview = $request->validate(['preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/']])['preview'];
        $key = ImportTeachersListJob::approvalCacheKey((int) $actor->school_id, (int) $actor->id);
        $queued = Cache::lock($key.':confirm', 30)->get(function () use ($request, $actor, $key, $preview, $security): bool {
            $approval = Cache::get($key);
            abort_unless(is_array($approval) && hash_equals($approval['preview'], $preview), 409, 'Laden Sie die Lehrerliste für eine aktuelle Vorschau erneut hoch.');
            $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::TEACHER_ROSTER_IMPORT,
                consume: true, context: ['preview' => $preview]);

            Cache::forget($key);
            ImportTeachersListJob::markRunning((int) $actor->school_id, (int) $actor->id);
            ImportTeachersListJob::dispatch($actor, $approval['path'], $preview);

            return true;
        });
        abort_unless($queued, 409, 'Die Bestätigung wird bereits verarbeitet.');

        return response()->json(['state' => 'running'], 202);
    }

    public function previewDeleteTeachers(TeachersListDeleteTeachers $request, TeacherListService $service): JsonResponse
    {
        $actor = $this->userHasRole(['admin']) ?: abort(403);

        return response()->json(['data' => $service->previewDeletion($actor, $request->validated('data'))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function deleteTeachers(TeachersListDeleteTeachers $request, TeacherListService $service): Response
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $service->deleteTeachers($request, $auth_user, $request->validated('data'), $request->validated('preview'));

        return response()->noContent();
    }
}

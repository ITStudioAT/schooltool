<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SchoolyearIndexPaginateRequest;
use App\Http\Requests\Admin\SchoolyearIndexRequest;
use App\Http\Requests\Admin\SchoolyearStoreRequest;
use App\Http\Requests\Admin\SchoolyearUpdateRequest;
use App\Http\Requests\Admin\SetActiveSchoolyearRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Http\Resources\Admin\SchoolyearResource;
use App\Models\ClassRepresentativeElection;
use App\Models\Import116;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\SchoolyearDeletionService;
use App\Services\SchoolyearService;
use App\Services\UserService;
use App\Support\SchoolyearDeletion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchoolyearController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(SchoolyearIndexRequest $request)
    {

        if (! $auth_user = $this->userHasRole(['super_admin', 'admin', 'register_admin', 'teacher', 'aba_teacher', 'studentstimetables_admin', 'studentstimetables_moderator'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $school_id = $auth_user->school_id;

        $schoolyears = Schoolyear::where('school_id', $school_id)->orderBy('name')->get();

        return response()->json(SchoolyearResource::collection($schoolyears), 200);
    }

    public function classes(Request $request): JsonResponse
    {
        $authUser = $request->user();

        if (! $authUser instanceof User || ! $authUser->hasAdminShellAccess()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate(['schoolyear_id' => ['required', 'integer']]);
        $schoolyear = Schoolyear::query()
            ->where('school_id', $authUser->school_id)
            ->findOrFail($validated['schoolyear_id']);

        $announcedClasses = ClassRepresentativeElection::query()
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $schoolyear->id)
            ->whereNotNull('announced_at')
            ->pluck('class_name')
            ->flip();

        $classes = Import116::query()
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $schoolyear->id)
            ->whereNotNull('exists_date')
            ->whereNotNull('class')
            ->where('class', '!=', '')
            ->select('class')
            ->selectRaw('COUNT(*) as student_count')
            ->groupBy('class')
            ->get()
            ->map(static function (Import116 $class): array {
                $name = trim($class->class);

                return [
                    'name' => preg_replace('/^([0-9]+[A-Z][A-Z0-9]*)-[A-Z]+$/i', '$1', $name) ?? $name,
                    'variant' => $name,
                    'student_count' => (int) $class->student_count,
                ];
            })
            ->filter(static fn (array $class): bool => $class['name'] !== '')
            ->groupBy('name')
            ->map(static fn ($variants, string $name): array => [
                'name' => $name,
                'variants' => $variants->pluck('variant')->sort(SORT_NATURAL)->values()->all(),
                'student_count' => $variants->sum('student_count'),
                'announced' => $announcedClasses->has($name),
            ])
            ->sortKeys(SORT_NATURAL)
            ->values();

        return response()->json(['data' => $classes]);
    }

    public function indexPaginate(SchoolyearIndexPaginateRequest $request)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'register_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $search_string = $validated['search_string'] ?? null;

        $query = Schoolyear::where('school_id', $auth_user->school_id);

        // Search filter
        if ($search_string) {
            $query->where(function ($q) use ($search_string) {
                $q->where('name', 'like', "%{$search_string}%");
            });
        }

        $schoolyears = $query->orderBy('name')->paginate(config('schooltool.pagination'));

        return response()->json([
            'data' => SchoolyearResource::collection($schoolyears),
            'meta' => new PaginateResource($schoolyears),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SchoolyearStoreRequest $request, UserService $userService)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        $this->validateSemesterBoundary($validated);
        $validated['school_id'] = $auth_user->school_id;

        $schoolyear = Schoolyear::create($validated);
        $userService->setNewSchoolyear($auth_user, $schoolyear);

        return response()->json(new SchoolyearResource($schoolyear), 200);
    }

    /**
     * Display the specified resource.
     */
    public function show(Schoolyear $schoolyear) {}

    /**
     * Update the specified resource in storage.
     */
    public function update(SchoolyearUpdateRequest $request, Schoolyear $schoolyear)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $this->assertSchoolyearBelongsToSchool($schoolyear, $auth_user->school_id);

        $validated = $request->validated();
        $schoolyear = DB::transaction(function () use ($auth_user, $schoolyear, $validated): Schoolyear {
            $current = Schoolyear::query()->where('school_id', $auth_user->school_id)->lockForUpdate()->findOrFail($schoolyear->id);
            $this->validateSemesterBoundary($validated, $current);
            $current->update($validated);

            return $current;
        }, 3);

        return response()->json(new SchoolyearResource($schoolyear), 200);
    }

    private function validateSemesterBoundary(array $attributes, ?Schoolyear $schoolyear = null): void
    {
        if (array_intersect_key($attributes, array_flip(['from', 'until', 'sem_2_start'])) === []) {
            return;
        }

        $dates = $attributes + ($schoolyear?->only(['from', 'until', 'sem_2_start']) ?? []);
        if (! isset($dates['sem_2_start'])) {
            return;
        }

        $semesterStart = Date::parse($dates['sem_2_start'])->toDateString();
        if ((isset($dates['from']) && $semesterStart <= Date::parse($dates['from'])->toDateString())
            || (isset($dates['until']) && $semesterStart > Date::parse($dates['until'])->toDateString())) {
            throw ValidationException::withMessages(['sem_2_start' => 'Der Beginn des 2. Semesters muss innerhalb des Schuljahres liegen.']);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Schoolyear $schoolyear, SchoolyearDeletionService $deletion)
    {
        $actor = $this->schoolyearDeletionActor($request);
        $this->assertSchoolyearBelongsToSchool($schoolyear, (int) $actor->school_id);
        $input = $request->validate(SchoolyearDeletion::rules(requiresPreview: true, isBatch: false));
        $context = SchoolyearDeletion::context($actor, $input + ['ids' => [$schoolyear->id]]);
        $deletion->remove($request, $actor, $context);

        return response()->noContent();
    }

    public function previewDeletion(Request $request, SchoolyearDeletionService $deletion): JsonResponse
    {
        $actor = $this->schoolyearDeletionActor($request);
        $context = SchoolyearDeletion::context($actor, $request->validate(SchoolyearDeletion::rules(requiresPreview: false)));

        return response()->json($deletion->preview($context))->header('Cache-Control', 'private, no-store');
    }

    public function destroySelection(Request $request, SchoolyearDeletionService $deletion)
    {
        $actor = $this->schoolyearDeletionActor($request);
        $context = SchoolyearDeletion::context($actor, $request->validate(SchoolyearDeletion::rules(requiresPreview: true)));
        $deletion->remove($request, $actor, $context);

        return response()->noContent();
    }

    // Set active schoolyear to user
    public function setActiveSchoolyear(SetActiveSchoolyearRequest $request, SchoolyearService $schoolyearService)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin', 'register_admin', 'teacher', 'aba_teacher', 'studentstimetables_admin', 'studentstimetables_moderator'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $schoolyear = $schoolyearService->setToUser($auth_user, $validated['schoolyear_id']);

        return response()->json(new SchoolyearResource($schoolyear), 200);
    }

    private function assertSchoolyearBelongsToSchool(Schoolyear $schoolyear, int $schoolId): void
    {
        if ((int) $schoolyear->school_id !== $schoolId) {
            abort(404);
        }
    }

    private function schoolyearDeletionActor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        SchoolyearDeletion::authorize($actor);

        return $actor;
    }
}

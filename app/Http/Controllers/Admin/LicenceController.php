<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LicenceDeleteLicencesRequest;
use App\Http\Requests\Admin\LicenceIndexRequest;
use App\Http\Requests\Admin\LicenceSaveModelRequest;
use App\Http\Requests\Admin\LicenceStoreRequest;
use App\Http\Requests\Admin\LicenceUpdateRequest;
use App\Http\Resources\Admin\LicenceResource;
use App\Http\Resources\Admin\PaginateResource;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\UserLicence;
use App\Services\LicenceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class LicenceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(LicenceIndexRequest $request, LicenceService $service): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $search_string = $validated['search_string'] ?? null;

        $licences = Licence::query()
            ->when($auth_user->hasRole('super_admin'), fn (Builder $query): Builder => $query
                ->with('moduleBinding')
                ->withCount('schools')
                ->withExists($this->usageRelations($service)))
            ->when($search_string, function ($query, $search_string) {
                $query->where(function ($q) use ($search_string) {
                    $q->where('long_name', 'like', "%{$search_string}%")
                        ->orWhere('name', 'like', "%{$search_string}%");
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(config('schooltool.pagination'));

        return response()->json([
            'data' => LicenceResource::collection($licences),
            'meta' => new PaginateResource($licences),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(LicenceStoreRequest $request, LicenceService $service): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $licenceType = $validated['licence_type'] ?? null;
        unset($validated['licence_type']);

        $licence = DB::transaction(function () use ($validated, $licenceType, $service): Licence {
            $licence = new Licence($validated);
            if ($licenceType !== null) {
                $service->setLicenceType($licence, $licenceType);
            } else {
                $licence->save();
            }

            return $licence;
        })->load('moduleBinding')->loadExists($this->usageRelations($service));

        return response()->json(new LicenceResource($licence), 200);
    }

    /**
     * Display the specified resource.
     */
    public function show(Licence $licence): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $schools = $licence->schools()
            ->select(['schools.id', 'schools.long_name'])
            ->withPivot(['id', 'valid_until'])
            ->withExists([
                'schoolUserLicences as has_user_licences' => fn (Builder $query): Builder => $query->where('licence_id', $licence->id),
            ])
            ->orderBy('schools.long_name')
            ->orderBy('schools.id')
            ->get()
            ->map(fn (School $school): array => [
                'id' => $school->id,
                'long_name' => $school->long_name,
                'school_licence_id' => $school->pivot->id,
                'valid_until' => $school->pivot->valid_until,
                'can_revoke' => ! $school->has_user_licences,
            ])
            ->values()
            ->all();

        return response()->json(['schools' => $schools], 200);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(LicenceUpdateRequest $request, Licence $licence, LicenceService $service): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $licenceType = $validated['licence_type'] ?? null;
        unset($validated['licence_type']);
        $licence = DB::transaction(function () use ($licence, $validated, $licenceType, $service): Licence {
            $lockedLicence = Licence::query()->lockForUpdate()->findOrFail($licence->id);
            $lockedLicence->fill($validated);
            if ($licenceType !== null && $lockedLicence->configuredLicenceType() !== $licenceType) {
                $service->setLicenceType($lockedLicence, $licenceType);
            } else {
                $lockedLicence->save();
            }

            return $lockedLicence;
        })->load('moduleBinding')->loadExists($this->usageRelations($service));

        return response()->json(new LicenceResource($licence), 200);
    }

    public function saveLicenceModel(LicenceSaveModelRequest $request, Licence $licence, LicenceService $service): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $licence = DB::transaction(fn (): Licence => $service->saveLicenceModel(
            Licence::query()->lockForUpdate()->findOrFail($licence->id),
            $validated['licence_model'],
        ));
        $licence->load('moduleBinding')->loadExists($this->usageRelations($service));

        return response()->json(new LicenceResource($licence), 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Licence $licence, LicenceService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (SchoolLicence::where('licence_id', $licence->id)->exists()) {
            abort(409, 'Die Lizenz ist noch einer oder mehreren Schulen zugeordnet und kann nicht gelöscht werden.');
        }

        abort_if($service->directLicenceTablesAvailable() && UserLicence::query()->where('licence_id', $licence->id)->exists(),
            409, 'Das Modul wird von einem Userlizenzmodell verwendet.');

        abort_if($licence->moduleBinding()->exists(), 409, 'Die Lizenz ist einem Modul zugeordnet.');

        $licence->delete();

        return response()->noContent();
    }

    public function loadLicences(LicenceService $service): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $licences = Licence::query()
            ->when($auth_user->hasRole('super_admin'), fn (Builder $query): Builder => $query->withExists($this->usageRelations($service)))
            ->orderBy('long_name')
            ->get();

        return response()->json(LicenceResource::collection($licences), 200);
    }

    public function deleteLicences(LicenceDeleteLicencesRequest $request, LicenceService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $service->deleteLicences($validated);

        return response()->noContent();
    }

    /** @return list<string> */
    private function usageRelations(LicenceService $service): array
    {
        $relations = ['schoolAssignments', 'schoolUserLicences', 'schools', 'moduleBinding'];

        if ($service->directLicenceTablesAvailable()) {
            $relations[] = 'directUserLicences';
            $relations[] = 'directUserGrants';
        }

        return $relations;
    }
}

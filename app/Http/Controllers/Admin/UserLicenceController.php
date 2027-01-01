<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\PaginateResource;
use App\Models\Licence;
use App\Models\School;
use App\Models\User;
use App\Models\UserLicence;
use App\Models\UserLicenceGrant;
use App\Services\LicenceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserLicenceController extends Controller
{
    public function index(LicenceService $service): JsonResponse
    {
        abort_unless($service->directLicenceTablesAvailable(), 503, 'Die eigenständige Lizenzvergabe ist noch nicht eingerichtet.');

        return response()->json([
            'models' => UserLicence::query()
                ->whereHas('licence', $this->userLicenceModules(...))
                ->with('licence:id,name')
                ->orderBy('name')->get()->map($this->modelPayload(...)),
            'modules' => $this->userLicenceModules(Licence::query())->orderBy('name')->get(['id', 'name']),
            'roles' => Role::query()->where('guard_name', 'web')->orderBy('name')->pluck('name'),
            'schools' => School::query()
                ->orderBy('long_name')
                ->get(['id', 'long_name', 'short_name'])
                ->map(fn (School $school): array => ['id' => $school->id, 'name' => $school->long_name ?: $school->short_name]),
        ]);
    }

    public function assignedUsers(LicenceService $service): JsonResponse
    {
        $users = User::query()
            ->where(function (Builder $query) use ($service): void {
                $query->whereHas('schoolUserLicences', fn (Builder $assignments): Builder => $assignments
                    ->where('assignment_type', Licence::TYPE_USER)
                    ->where('is_active', true)
                    ->whereColumn('school_user_licences.school_id', 'users.school_id'));

                if ($service->directLicenceTablesAvailable()) {
                    $query->orWhereExists(UserLicenceGrant::query()
                        ->selectRaw('1')
                        ->whereColumn('user_licence_grants.user_id', 'users.id')
                        ->whereColumn('user_licence_grants.school_id', 'users.school_id')
                        ->toBase());
                }
            })
            ->with('selectedSchool:id,long_name,short_name')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->paginate(config('schooltool.pagination'), ['id', 'school_id', 'first_name', 'last_name', 'email']);

        return response()->json([
            'data' => $users->getCollection()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->full_name,
                'school_name' => $user->selectedSchool?->long_name ?: $user->selectedSchool?->short_name,
            ]),
            'meta' => new PaginateResource($users),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'licence_id' => ['required', 'integer', Rule::exists('licences', 'id'), Rule::unique('user_licences', 'licence_id')],
            ...$this->modelRules(),
        ]);

        $model = DB::transaction(function () use ($validated): UserLicence {
            $licence = Licence::query()->lockForUpdate()->findOrFail($validated['licence_id']);
            $this->ensureUserLicenceAllowed($licence);
            $model = $licence->directUserLicences()->firstOrCreate(
                [],
                ['name' => $validated['name'], 'role_names' => $validated['role_names']],
            );
            abort_unless($model->wasRecentlyCreated, 409, 'Für dieses Modul gibt es bereits ein Userlizenzmodell.');

            return $model;
        });

        return response()->json($this->modelPayload($model->load('licence:id,name')), 201);
    }

    public function update(Request $request, UserLicence $userLicence): JsonResponse
    {
        $this->ensureUserLicenceAllowed($userLicence->licence);
        $userLicence->update($request->validate($this->modelRules()));

        return response()->json($this->modelPayload($userLicence->load('licence:id,name')));
    }

    public function users(Request $request, UserLicence $userLicence, School $school): JsonResponse
    {
        $this->ensureUserLicenceAllowed($userLicence->licence);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'include_eligible' => ['sometimes', 'boolean'],
        ]);
        $search = trim($validated['search'] ?? '');
        $includeEligible = $request->boolean('include_eligible');
        $schoolGrants = $userLicence->grants()->where('school_id', $school->id);
        $accountsWithGrant = (clone $schoolGrants)->select('user_id')->getQuery();
        $users = User::query()
            ->where('school_id', $school->id)
            ->with('roles')
            ->when($search === '', function (Builder $query) use ($accountsWithGrant, $includeEligible, $userLicence): void {
                $query->where(function (Builder $accounts) use ($accountsWithGrant, $includeEligible, $userLicence): void {
                    $accounts->whereIn('id', $accountsWithGrant);

                    if ($includeEligible) {
                        $accounts->orWhere(fn (Builder $eligible) => $eligible
                            ->where(fn (Builder $activity) => $activity->where('is_active', true)->orWhereNull('is_active'))
                            ->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', $userLicence->role_names)));
                    }
                });
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                foreach (preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
                    $query->where(function (Builder $matching) use ($term): void {
                        $matching->where('last_name', 'like', "%{$term}%")
                            ->orWhere('first_name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%");
                    });
                }
            })
            ->when($includeEligible, fn (Builder $query) => $query->orderByDesc(
                (clone $schoolGrants)->selectRaw('1')->whereColumn('user_id', 'users.id')->getQuery(),
            ))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->paginate(config('schooltool.pagination'), ['id', 'school_id', 'first_name', 'last_name', 'email', 'is_active']);
        $grants = $schoolGrants->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');

        return response()->json([
            'data' => $users->getCollection()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'eligible' => $this->isEligible($user, $userLicence),
                'grant' => $grants->get($user->id)?->only('valid_from', 'valid_until'),
            ]),
            'meta' => ['current_page' => $users->currentPage(), 'last_page' => $users->lastPage()],
        ]);
    }

    public function grant(Request $request, UserLicence $userLicence, School $school, User $user): Response
    {
        abort_unless((int) $user->school_id === (int) $school->id, 404);
        $dates = $request->validate($this->grantDateRules());

        DB::transaction(function () use ($user, $userLicence, $school, $dates): void {
            $licence = Licence::query()->lockForUpdate()->findOrFail($userLicence->licence_id);
            $this->ensureUserLicenceAllowed($licence);
            $model = UserLicence::query()->lockForUpdate()->findOrFail($userLicence->id);
            $account = User::query()->where('school_id', $school->id)->lockForUpdate()->findOrFail($user->id);
            abort_unless($this->isEligible($account, $model), 422, 'Dieses Konto hat keine berechtigte Rolle oder ist inaktiv.');

            $model->grants()->updateOrCreate(['school_id' => $school->id, 'user_id' => $account->id], $dates);
        });

        return response()->noContent();
    }

    public function grantSelected(Request $request, UserLicence $userLicence, School $school): JsonResponse
    {
        $validated = $request->validate([
            ...$this->grantDateRules(),
            'user_ids' => ['required', 'list', 'min:1', 'max:100'],
            'user_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $dates = ['valid_from' => $validated['valid_from'], 'valid_until' => $validated['valid_until']];

        $granted = DB::transaction(function () use ($userLicence, $school, $validated, $dates): int {
            $licence = Licence::query()->lockForUpdate()->findOrFail($userLicence->licence_id);
            $this->ensureUserLicenceAllowed($licence);
            $model = UserLicence::query()->lockForUpdate()->findOrFail($userLicence->id);
            $accounts = User::query()
                ->where('school_id', $school->id)
                ->whereKey($validated['user_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->with('roles')
                ->get();

            abort_unless(
                $accounts->count() === count($validated['user_ids'])
                && $accounts->every(fn (User $account): bool => $this->isEligible($account, $model)),
                422,
                'Mindestens ein ausgewähltes Konto gehört nicht mehr zur Schule, ist inaktiv oder hat keine berechtigte Rolle. Es wurde keine Lizenz vergeben.',
            );

            $granted = 0;
            foreach ($accounts as $account) {
                $grant = $model->grants()->firstOrCreate(['school_id' => $school->id, 'user_id' => $account->id], $dates);
                $granted += (int) $grant->wasRecentlyCreated;
            }

            return $granted;
        });

        return response()->json(['granted' => $granted]);
    }

    public function revoke(UserLicence $userLicence, School $school, User $user): Response
    {
        abort_unless((int) $user->school_id === (int) $school->id, 404);
        $userLicence->grants()->where('school_id', $school->id)->where('user_id', $user->id)->delete();

        return response()->noContent();
    }

    private function isEligible(User $user, UserLicence $model): bool
    {
        return ! $user->isExplicitlyInactive() && $user->hasAnyRole($model->role_names);
    }

    /** @param Builder<Licence> $query */
    private function userLicenceModules(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereNull('licence_model->licence_type')
                ->orWhere('licence_model->licence_type', '<>', Licence::TYPE_SCHOOL);
        });
    }

    private function ensureUserLicenceAllowed(Licence $licence): void
    {
        abort_if($licence->configuredLicenceType() === Licence::TYPE_SCHOOL, 409, 'Eine Schullizenz kann nicht an einzelne Benutzer vergeben werden.');
    }

    private function modelPayload(UserLicence $model): array
    {
        return [
            'id' => $model->id,
            'licence_id' => $model->licence_id,
            'module_name' => $model->licence->name,
            'name' => $model->name,
            'role_names' => $model->role_names,
        ];
    }

    private function modelRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'role_names' => ['required', 'array', 'min:1', 'max:100'],
            'role_names.*' => ['required', 'string', 'distinct', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ];
    }

    private function grantDateRules(): array
    {
        return [
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ];
    }
}

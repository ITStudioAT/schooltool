<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexUserWithRoleRequest;
use App\Http\Requests\Admin\SavePasswordRequest;
use App\Http\Requests\Admin\SavePasswordWithCodeRequest;
use App\Http\Requests\Admin\SaveUserRoleRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateProfileRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Admin\UpdateUserWithCodeRequest;
use App\Http\Resources\Admin\RoleResource;
use App\Http\Resources\Admin\UserWithRoleResource;
use App\Models\Role;
use App\Models\User;
use App\Services\AdminService;
use App\Services\UserService;
use App\Traits\PaginationTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class UserWithRoleController extends Controller
{
    use PaginationTrait;

    public function roles(Request $request)
    {

        if (! $auth_user = $this->userHasRole(['admin'])) {
            return response()->json(['roles' => []], 200);
            abort(403, 'Sie haben keine Berechtigung');
        }

        $roles = Role::whereNotIn('name', ['super_admin'])->orderBy('name')->get();
        $roleResource = RoleResource::collection($roles);
        $data = ['roles' => $roleResource];

        $roles = $roleResource->resolve();

        return response()->json($data, 200);
    }

    public function saveUserRoles(SaveUserRoleRequest $request, UserService $service)
    {

        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();

        $service->syncManagedRoles((int) $validated['id'], $validated['roles'] ?? [], $auth_user, $request);
    }

    public function index(IndexUserWithRoleRequest $request)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        $search_model = $validated['search_model'] ?? [];
        $query = User::with('roles')
            ->where('school_id', $auth_user->school_id)
            ->orderBy('last_name')
            ->orderBy('first_name');

        // search_string (optional)
        if (! empty($search_model['search_string'])) {
            $search = $search_model['search_string'];
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // is_active
        if (($search_model['role'] ?? null) === '__no_role__') {
            $query->whereDoesntHave('roles');
        } elseif (isset($search_model['role'])) {
            $query->role($search_model['role']);
        }

        $pagination = UserWithRoleResource::collection($query->paginate(config('spa.pagination')));

        return response()->json($this->makePagination($pagination), 200);
    }

    public function store(StoreUserRequest $request)
    {

        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $validated['school_id'] = $auth_user->school_id;
        $validated['password'] = null;

        $is_active = $validated['is_active'] ?? false;
        unset($validated['is_active'], $validated['is_confirmed'], $validated['is_verified']);

        $user = User::create($validated);

        $user->is_active = $is_active;
        $user->save();

        return response()->json(new UserWithRoleResource($user->load('roles')), 200);
    }

    public function show(User $user)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureUserBelongsToSchool($auth_user, $user);

        return response()->json(new UserWithRoleResource($user->load('roles')), 200);
    }

    public function update(UpdateUserRequest $request, User $user, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        Gate::forUser($auth_user)->authorize('update', [$user, $validated['email']]);
        unset($validated['is_confirmed'], $validated['is_verified']);

        $user = $service->updateManagedProfile($user, $validated, $auth_user, $request, updateAccountStatus: true);

        return response()->json(new UserWithRoleResource($user->load('roles')), 200);
    }

    public function destroy(Request $request, User $user, UserController $accounts, UserService $service)
    {
        return $accounts->destroy($request, $user, $service);
    }

    public function updateProfile(UpdateProfileRequest $request, User $user)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureUserBelongsToSchool($auth_user, $user);
        $validated = $request->validated();

        if ($user->email != $validated['email']) {
            // Neue E-Mail-Adresse, die muss natürlich zunächst bestätigt werden
            $adminService = new AdminService;
            $adminService->sendEmailValidationToken(1, $user, $validated['email']);

            return response()->json(['answer' => 'INPUT_CODE', 'email' => $user->email, 'email_new' => $validated['email']]);
        }

        $user->update($validated);

        return response()->json(new UserWithRoleResource($user->load('roles')), 200);
    }

    public function updateWithCode(UpdateUserWithCodeRequest $request)
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        if (! $user->consumeToken2Fa($validated['token_2fa'])) {
            abort(401, 'Der Code ist falsch oder abgelaufen');
        }
        $validated['email_verified_at'] = now();
        $user->update($validated);

        return response()->json(new UserWithRoleResource($user->load('roles')), 200);
    }

    public function savePassword(SavePasswordRequest $request)
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $adminService = new AdminService;

        $adminService->sendPasswordResetToken(1, $user, $user->email);

        $data = ['step' => 'PASSWORD_ENTER_TOKEN'];

        return response()->json($data, 200);
    }

    public function savePasswordWithCode(SavePasswordWithCodeRequest $request)
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        if (! $user->consumeToken2Fa($validated['token_2fa'])) {
            abort(401, 'Kennwort speichern funktioniert nicht. Code falsch oder Zeit abgelaufen.');
        }

        $user->setPassword($validated['password']);
    }

    private function ensureUserBelongsToSchool(User $authUser, User $user): void
    {
        if ((int) $authUser->school_id !== (int) $user->school_id) {
            abort(403, 'Der Benutzer gehört nicht zu Ihrer Schule.');
        }
    }
}

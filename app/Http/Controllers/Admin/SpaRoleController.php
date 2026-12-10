<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexRoleRequest;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Http\Resources\Admin\RoleResource;
use App\Models\Role;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use App\Traits\PaginationTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SpaRoleController extends Controller
{
    use PaginationTrait;

    public function __construct(private readonly ProfileSecurityConfirmation $security, private readonly UserService $accounts) {}

    public function index(IndexRoleRequest $request)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        $search_model = $validated['search_model'] ?? [];
        $query = Role::whereNotIn('name', ['super_admin'])->orderBy('name');

        // search_string (optional)
        if (! empty($search_model['search_string'])) {
            $search = $search_model['search_string'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $pagination = RoleResource::collection($query->paginate(config('spa.pagination')));

        return response()->json($this->makePagination($pagination), 200);
    }

    public function store(StoreRoleRequest $request)
    {

        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        abort_if(Role::isSystemName($validated['name']), 403, 'Dieser Rollenname ist für das System reserviert.');
        $isAdmin = (bool) ($validated['is_admin'] ?? false);
        $role = DB::transaction(function () use ($auth_user, $request, $validated, $isAdmin): Role {
            $this->security->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ROLE_CATALOG_CHANGE,
                consume: true, context: Role::catalogChangeContext('store', $validated['name'], $isAdmin));
            $role = Role::create(['name' => $validated['name'], 'is_admin' => $isAdmin, 'guard_name' => 'web']);
            $this->accounts->recordSecurityEvent($auth_user, 'role_created', $role->id, [], $this->roleState($role));

            return $role;
        });

        return response()->json(new RoleResource($role), 200);
    }

    public function show(Role $role)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return response()->json(new RoleResource($role), 200);
    }

    public function update(UpdateRoleRequest $request, Role $role)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        abort_unless((int) $validated['id'] === $role->id, 422, 'Die gewählte Rolle stimmt nicht überein.');
        $role = DB::transaction(function () use ($auth_user, $request, $role, $validated): Role {
            $role = Role::query()->lockForUpdate()->findOrFail($role->id);
            abort_if(Role::isSystemName($role->name) || Role::isSystemName($validated['name']),
                403, 'Systemrollen sind geschützt.');
            $before = $this->roleState($role);
            $isAdmin = (bool) ($validated['is_admin'] ?? $role->is_admin);
            $this->security->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ROLE_CATALOG_CHANGE,
                $role->id, consume: true, context: Role::catalogChangeContext('update', $validated['name'], $isAdmin));
            $role->update(['name' => $validated['name'], 'is_admin' => $isAdmin]);
            if ($before !== $this->roleState($role)) {
                $this->accounts->recordSecurityEvent($auth_user, 'role_changed', $role->id, $before, $this->roleState($role));
            }

            return $role;
        });

        return response()->json(new RoleResource($role), 200);
    }

    public function destroy(Request $request, Role $role)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->deleteRoles($request, $auth_user, [$role->id]);

        return response()->noContent();
    }

    public function destroyMultiple(Request $request)
    {
        if (! $auth_user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $input = Validator::make(['ids' => $request->all()], [
            'ids' => ['present', 'array', 'list', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
        ])->validate();
        if ($input['ids'] !== []) {
            $this->deleteRoles($request, $auth_user, $input['ids']);
        }

        return response()->noContent();
    }

    private function roleState(Role $role): array
    {
        return ['name' => $role->name, 'is_admin' => (bool) $role->is_admin];
    }

    private function deleteRoles(Request $request, User $actor, array $ids): void
    {
        $selection = UserService::accountSelection($ids);
        DB::transaction(function () use ($request, $actor, $selection): void {
            $roles = Role::query()->whereIn('id', $selection['ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($roles->count() === count($selection['ids']), 404);
            foreach ($roles as $role) {
                abort_if(Role::isSystemName($role->name) || $role->users()->exists(), 403, 'Diese Rolle kann nicht gelöscht werden.');
            }
            $this->security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::ROLE_CATALOG_CHANGE,
                consume: true, context: ['action' => 'delete'] + $selection);
            foreach ($roles as $role) {
                $before = $this->roleState($role);
                abort_unless($role->shouldDelete(), 403, 'Diese Rolle kann nicht gelöscht werden.');
                $this->accounts->recordSecurityEvent($actor, 'role_deleted', $role->id, $before, ['deleted' => true]);
            }
        });
    }
}

<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentsTimetables\AdminUserIndexRequest;
use App\Http\Requests\Admin\StudentsTimetables\AdminUserStoreRequest;
use App\Http\Requests\Admin\StudentsTimetables\AdminUserUpdateRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Http\Resources\Admin\TeacherResource;
use App\Models\Role;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AdminUserController extends Controller
{
    private const DEFAULT_ROLE_NAME = 'studentstimetables_admin';

    public function index(AdminUserIndexRequest $request): JsonResponse
    {
        $roleName = $this->roleName($request);
        $authUser = $this->authorizedUser();
        $validated = $request->validated();
        $searchString = $validated['search_string'] ?? null;

        $users = User::bySchoolAndRole($authUser->school_id, $roleName)
            ->with('roles')
            ->when($searchString, function ($query, string $searchString): void {
                $query->where(function ($query) use ($searchString): void {
                    $query->where('short', 'like', "%{$searchString}%")
                        ->orWhere('last_name', 'like', "%{$searchString}%")
                        ->orWhere('first_name', 'like', "%{$searchString}%")
                        ->orWhere('email', 'like', "%{$searchString}%");
                });
            })
            ->orderBy('short')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(config('schooltool.pagination'));

        return response()->json([
            'data' => $users->getCollection()->map(fn (User $user): array => (new TeacherResource($user))->resolve($request) + [
                'can_unlock' => ! $user->is_active && $this->canSetActive($authUser, $user, true),
                'can_change_login_email' => Gate::forUser($authUser)->allows('updateTimetableLoginEmail', $user),
            ]),
            'meta' => new PaginateResource($users),
        ]);
    }

    public function store(AdminUserStoreRequest $request, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $roleName = $this->roleName($request);
        $authUser = $this->authorizedUser();
        $validated = $request->validated();
        $this->assertUniqueUserFields($authUser->school_id, $validated);

        $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
            consume: true, context: ['action' => 'create', 'email' => $validated['email'], 'role' => $roleName]);
        $user = DB::transaction(function () use ($authUser, $validated, $roleName, $accounts): User {
            $user = User::create([
                'school_id' => $authUser->school_id,
                'short' => $this->normalizedShort($validated),
                'last_name' => $validated['last_name'],
                'first_name' => $validated['first_name'] ?? null,
                'email' => $validated['email'],
                'password' => null,
            ]);
            $user->confirmed_at = now();
            $user->is_active = 1;
            $user->save();

            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $user->assignRole($roleName);
            $accounts->recordAdministration($authUser, $user, ['created' => false]);

            return $user;
        });

        return response()->json(new TeacherResource($user->fresh()->load('roles')), 200);
    }

    public function update(AdminUserUpdateRequest $request, User $adminUser, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $roleName = $this->roleName($request);
        $authUser = $this->authorizedUser();
        $validated = $request->validated();

        if ((int) $validated['id'] !== $adminUser->id) {
            abort(422, 'Die Benutzerdaten passen nicht zur Anfrage.');
        }

        $this->assertManageableUser($authUser, $adminUser, $roleName);
        DB::transaction(function () use ($request, $authUser, $adminUser, $roleName, $validated, $security, $accounts): void {
            $users = User::query()->whereKey([$authUser->id, $adminUser->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $authUser = $users->get($authUser->id) ?? abort(403);
            $adminUser = $users->get($adminUser->id) ?? abort(404);
            abort_unless($authUser->hasAnyRole(['super_admin', 'admin', self::DEFAULT_ROLE_NAME]), 403);
            $this->assertManageableUser($authUser, $adminUser, $roleName);
            $gate = Gate::forUser($authUser);
            if ($adminUser->hasRole('super_admin')) {
                $gate->authorize('update', $adminUser);
            }
            $emailChanged = $adminUser->email !== $validated['email'];
            if ($emailChanged) {
                $gate->authorize('updateTimetableLoginEmail', $adminUser);
            }
            $this->assertUniqueUserFields($authUser->school_id, $validated, $adminUser);
            $before = $accounts->securityState($adminUser);
            if ($emailChanged) {
                $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                    $adminUser->id, consume: true, context: ['action' => 'email', 'email' => $validated['email']]);
            }
            $adminUser->update([
                'short' => $this->normalizedShort($validated),
                'last_name' => $validated['last_name'],
                'first_name' => $validated['first_name'] ?? null,
                'email' => $validated['email'],
            ]);
            if ($emailChanged) {
                $accounts->finishAdministration($authUser, $adminUser, $before, emailChanged: true);
            }
        });

        return response()->json(new TeacherResource($adminUser->fresh()->load('roles')), 200);
    }

    public function setActive(Request $request, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $roleName = $this->roleName($request);
        $authUser = $this->authorizedUser();
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],
        ]);
        $active = (bool) $validated['is_active'];
        $user = DB::transaction(function () use ($request, $validated, $authUser, $roleName, $active, $security, $accounts): User {
            $user = User::query()->where('school_id', $authUser->school_id)
                ->whereKey($validated['user_id'])->lockForUpdate()->firstOrFail();
            $this->assertManageableUser($authUser, $user, $roleName);

            abort_unless($this->canSetActive($authUser, $user, $active), 403, 'Der Status dieses Kontos ist geschützt.');

            $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                $user->id, consume: true, context: ['action' => 'managed-status', 'active' => $active, 'role' => $roleName]);

            if ($user->is_active === null || (bool) $user->is_active !== $active) {
                $before = $accounts->securityState($user);
                $user->forceFill(['is_active' => $active])->save();
                $accounts->finishAdministration($authUser, $user, $before, emailChanged: false);
            }

            return $user;
        });

        return response()->json(new TeacherResource($user->fresh()->load('roles')), 200);
    }

    private function authorizedUser(): User
    {
        if (! $authUser = $this->userHasRole(['super_admin', 'admin', self::DEFAULT_ROLE_NAME])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return $authUser;
    }

    private function canSetActive(User $actor, User $target, bool $active): bool
    {
        if ($target->hasRole('super_admin')) {
            return $active && $actor->hasRole('super_admin');
        }

        return ($active || $actor->isNot($target))
            && (! $target->requiresAuthenticator() || $actor->hasAnyRole(['admin', 'super_admin']));
    }

    private function assertManageableUser(User $authUser, User $user, string $roleName): void
    {
        if ($user->school_id !== $authUser->school_id || ! $user->hasRole($roleName)) {
            abort(403, 'Diese Änderung kann nicht durchgeführt werden.');
        }
    }

    private function roleName(Request $request): string
    {
        return (string) ($request->route('managedRole') ?: self::DEFAULT_ROLE_NAME);
    }

    private function assertUniqueUserFields(int $schoolId, array $data, ?User $ignoreUser = null): void
    {
        $short = $this->normalizedShort($data);
        if ($short !== null) {
            $shortExists = User::where('school_id', $schoolId)
                ->when($ignoreUser, fn ($query, User $user) => $query->whereNot('id', $user->id))
                ->where('short', $short)
                ->exists();

            if ($shortExists) {
                abort(409, 'Das Kurzzeichen wird bereits verwendet');
            }
        }

        $emailExists = User::where('school_id', $schoolId)
            ->when($ignoreUser, fn ($query, User $user) => $query->whereNot('id', $user->id))
            ->where('email', $data['email'])
            ->exists();

        if ($emailExists) {
            abort(409, 'Die E-Mail-Adresse wird bereits verwendet');
        }
    }

    private function normalizedShort(array $data): ?string
    {
        $short = trim((string) ($data['short'] ?? ''));

        return $short !== '' ? $short : null;
    }
}

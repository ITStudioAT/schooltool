<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RegisterUserDeleteRegisterUsersRequest;
use App\Http\Requests\Admin\RegisterUserIndexRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Http\Resources\Admin\RegisterUserResource;
use App\Models\User;
use App\Services\RegisterService;
use App\Services\RegisterUserService;
use Illuminate\Support\Facades\Gate;

class RegisterUserController extends Controller
{
    public function index(RegisterUserIndexRequest $request, RegisterService $registerService, RegisterUserService $accounts)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'register_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $currentPage = $validated['page'] ?? 1;
        $search_string = $validated['search_string'] ?? null;

        $register = $registerService->findViewableBy($auth_user, (int) $validated['register_id']);

        $users = $register->users()
            ->with([
                'registerDateBookings' => function ($query) use ($register) {
                    $query->where('register_id', $register->id);
                },
            ])
            ->when($search_string, function ($query, $search_string) {
                $query->where(function ($q) use ($search_string) {
                    $q->where('last_name', 'like', "%{$search_string}%")
                        ->orWhere('first_name', 'like', "%{$search_string}%")
                        ->orWhere('email', 'like', "%{$search_string}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(config('schooltool.pagination'));

        $count_all_register_users = User::query()
            ->where('school_id', $register->school_id)
            ->whereHas('roles', function ($q) {
                $q->where('name', 'register_user');
            })
            ->count();

        $count_users_in_register = $register->users()->distinct()->count('users.id');

        $count_deletable_users = $accounts->deletableUsers($register)->count();

        return response()->json([
            'count_all_register_users' => $count_all_register_users,
            'count_users_in_register' => $count_users_in_register,
            'count_deletable_users' => $count_deletable_users,
            'data' => RegisterUserResource::collection($users),
            'meta' => new PaginateResource($users),
        ]);
    }

    public function deleteRegisterUsers(RegisterUserDeleteRegisterUsersRequest $request, RegisterUserService $service, RegisterService $registers)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'register_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        $register = $registers->findViewableBy($auth_user, (int) $validated['register_id']);
        Gate::forUser($auth_user)->authorize('delete', $register);
        abort_unless((int) $register->school_id === (int) $auth_user->school_id, 404);

        $count = $service->deleteRegisterUsers($auth_user->school_id, $register->id);

        return response()->json([
            'count' => $count,
        ]);
    }
}

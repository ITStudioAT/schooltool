<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DeleteUserHopperAccountRequest;
use App\Http\Requests\Admin\StoreUserHopperAccountRequest;
use App\Http\Requests\Admin\SwitchUserHopperAccountRequest;
use App\Models\School;
use App\Models\User;
use App\Services\AdminService;
use App\Services\HopperAuthentication;
use App\Services\UserHopperService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UserHopperAccountController extends Controller
{
    public function index(Request $request, UserHopperService $service): JsonResponse
    {
        $authUser = $this->authorizedUser($request);

        return response()->json([
            'data' => $service->loadHopperAccounts($authUser),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function schools(Request $request, AdminService $admin): JsonResponse
    {
        $this->authorizedUser($request);

        return response()->json(['data' => $admin->loginSchools()]);
    }

    public function store(StoreUserHopperAccountRequest $request, HopperAuthentication $authentication): JsonResponse
    {
        $authUser = $this->authorizedUser($request);
        $validated = $request->validated();

        $schoolId = (int) $validated['school_id'];
        $schoolLabel = School::selectables()->whereKey($schoolId)->value('long_name');
        $login = $authentication->prepareLink($request, $authUser, $schoolId, trim($validated['email']), $schoolLabel);

        return response()->json($login, 202)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(DeleteUserHopperAccountRequest $request, UserHopperService $service): JsonResponse
    {
        $authUser = $this->authorizedUser($request);

        return response()->json([
            'data' => $service->removeHopperAccount($authUser, (int) $request->validated()['target_user_id']),
        ], 200);
    }

    public function switch(SwitchUserHopperAccountRequest $request, UserHopperService $service, HopperAuthentication $authentication): Response|JsonResponse
    {
        $authUser = $this->authorizedUser($request);

        $target = $service->linkedHopperTarget($authUser, (int) $request->validated()['target_user_id']);
        $login = $authentication->switch($request, $authUser, $target);
        if ($login !== null) {
            return response()->json($login, 202)->header('Cache-Control', 'private, no-store');
        }

        return response()->noContent();
    }

    private function authorizedUser(Request $request): User
    {
        $authUser = $request->user();
        if (! $authUser || ! $authUser->hasAdminShellAccess()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $freshUser = $authUser->fresh();

        return $freshUser instanceof User ? $freshUser->loadMissing('roles') : $authUser;
    }
}

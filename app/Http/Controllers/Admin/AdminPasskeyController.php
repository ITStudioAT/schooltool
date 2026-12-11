<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminPasskeys;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminPasskeyController extends Controller
{
    public function __construct(private AdminPasskeys $passkeys, private ProfileSecurityConfirmation $confirmation) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['keys' => $user->passkeys()->get(['id', 'name', 'last_used_at'])])->header('Cache-Control', 'private, no-store');
    }

    public function options(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->confirmation->assertConfirmed($request, $user, ProfileSecurityConfirmation::TWO_FACTOR);

        return response()->json(['options' => $this->passkeys->options($request, $user, 'register')])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'credential' => ['required', 'string', 'max:20000']]);
        $user = $this->user($request);
        $this->confirmation->assertConfirmed($request, $user, ProfileSecurityConfirmation::TWO_FACTOR, consume: true);
        DB::transaction(function () use ($request, $user, $data): void {
            $current = $this->lockedUser($user);
            abort_if($current->passkeys()->count() >= 10, 422, 'Dieses Konto hat bereits zehn Passkeys.');
            $this->passkeys->register($request, $current, $data['name'], $data['credential']);
            $this->revokeSessions($current);
        });

        return response()->json(['updated' => true], 201);
    }

    public function destroy(Request $request, int $passkey): JsonResponse
    {
        $user = $this->user($request);
        $this->confirmation->assertConfirmed($request, $user, ProfileSecurityConfirmation::TWO_FACTOR, consume: true);
        DB::transaction(function () use ($user, $passkey): void {
            $current = $this->lockedUser($user);
            abort_unless($current->passkeys()->whereKey($passkey)->delete() === 1, 404);
            $this->revokeSessions($current);
        });

        return response()->json(['updated' => true]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->passkeys->eligible($user), 403);
        $this->confirmation->ensureBrowserIdentity($request, $user);

        return $user;
    }

    private function lockedUser(User $user): User
    {
        $current = User::query()->lockForUpdate()->findOrFail($user->id);
        abort_unless($this->passkeys->eligible($current) && ! $current->isExplicitlyInactive()
            && $current->auth_session_version === $user->auth_session_version, 403);

        return $current;
    }

    private function revokeSessions(User $user): void
    {
        $user->forceFill(['auth_session_version' => (string) Str::uuid(), 'remember_token' => null])->save();
        $user->tokens()->delete();
    }
}

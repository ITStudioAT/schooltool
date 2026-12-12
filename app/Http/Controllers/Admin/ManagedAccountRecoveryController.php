<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ManagedAccountRecovery;
use App\Services\ManagedPasswordThrottleRecovery;
use App\Support\UserAdministrationSchool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ManagedAccountRecoveryController extends Controller
{
    public function issue(Request $request, string $account, ManagedAccountRecovery $recovery): JsonResponse
    {
        $actor = $request->user();
        $schoolId = UserAdministrationSchool::resolve($request, $actor);
        $data = $request->validate(['mode' => ['sometimes', 'in:password-throttle']]);
        if (($data['mode'] ?? null) === 'password-throttle') {
            $token = app(ManagedPasswordThrottleRecovery::class)->issue($request, $actor, $account, $schoolId);

            return response()->json(['token' => $token])->header('Cache-Control', 'private, no-store');
        }

        $recovery->issue($request, $actor, $account, $schoolId);

        return response()->json(['message' => 'Die E-Mail zur Wiederherstellung wurde angefordert.']);
    }

    public function show(string $account): Response
    {
        return $this->form($account);
    }

    public function finish(Request $request, string $account, ManagedAccountRecovery $recovery): Response
    {
        try {
            $data = $request->validate([
                'token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{48}\z/'],
                'authenticator_code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
                'password' => ['required', 'string', 'max:255', 'confirmed'],
            ]);
            $adminLogin = $recovery->finish($account, $data + ['password_confirmation' => $data['password']]);
        } catch (ValidationException $exception) {
            $token = $request->input('token');

            return $this->form($account, $exception->validator->errors()->first(),
                token: is_string($token) && preg_match('/\A[A-Za-z0-9]{48}\z/', $token) ? $token : null);
        }

        return $this->form($account, loginUrl: $adminLogin ? '/admin/login' : '/');
    }

    private function form(string $account, ?string $error = null, ?string $loginUrl = null, ?string $token = null): Response
    {
        return response()->view('admin.managed-account-recovery', compact('account', 'error', 'loginUrl', 'token'), $error ? 422 : 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}

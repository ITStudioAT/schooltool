<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ManagedAuthenticatorRecovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ManagedAuthenticatorRecoveryController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly ManagedAuthenticatorRecovery $recovery) {}

    public function issue(Request $request, string $account): JsonResponse
    {
        $this->recovery->issue($request, $request->user(), $account);

        return response()->json(['message' => 'Die E-Mail zur Authenticator-Neueinrichtung wurde angefordert.']);
    }

    public function show(Request $request, string $account): Response
    {
        return $this->form($request, $account);
    }

    public function start(Request $request, string $account): RedirectResponse|Response
    {
        abort_if(Auth::guard('web')->check(), 403);
        try {
            $input = $request->validate([
                'token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{48}\z/'],
                'password' => ['required', 'string', 'max:255'],
            ]);
            $this->recovery->start($request, $account, $input['token'], $input['password']);
        } catch (ValidationException $exception) {
            $token = $request->input('token');

            return $this->form($request, $account, error: $exception->validator->errors()->first(),
                token: is_string($token) && preg_match('/\A[A-Za-z0-9]{48}\z/', $token) ? $token : null);
        }

        return redirect(route('admin.authenticator-recovery.show', ['account' => $account], absolute: false), 303, self::HEADERS);
    }

    public function finish(Request $request, string $account): Response
    {
        abort_if(Auth::guard('web')->check(), 403);
        try {
            $input = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{6}\z/']]);
            $this->recovery->finish($request, $account, $input['code']);
        } catch (ValidationException $exception) {
            return $this->form($request, $account, error: $exception->validator->errors()->first());
        }

        return $this->form($request, $account, completed: true);
    }

    private function form(Request $request, string $account, ?string $error = null, ?string $token = null, bool $completed = false): Response
    {
        $signedIn = Auth::guard('web')->check();
        $setup = $signedIn || $completed ? null : $this->recovery->setup($request, $account);

        return response()->view('admin.managed-authenticator-recovery',
            compact('account', 'error', 'token', 'completed', 'signedIn', 'setup'), $error ? 422 : 200, self::HEADERS);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PersonalAuthenticatorAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class PersonalAuthenticatorController extends Controller
{
    private const CODE = ['string', 'regex:/\A[0-9]{6}\z/'];

    public function __construct(private readonly PersonalAuthenticatorAccounts $accounts) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->available()) {
            return $this->secureJson(['available' => false]);
        }

        return $this->secureJson(['available' => true] + $this->accounts->options($request, $request->user()));
    }

    public function store(Request $request): Response
    {
        abort_unless($this->available(), 503);
        $proof = $request->validate([
            'target_id' => ['required', 'integer', 'min:1'],
            'password' => ['required', 'string', 'max:255'],
            'target_password' => ['required', 'string', 'max:255'],
            'code' => ['required', ...self::CODE],
            'target_code' => ['required', ...self::CODE],
        ]);
        $this->accounts->connect($request, $request->user(), $proof);

        return response()->noContent();
    }

    public function beginSetup(Request $request): JsonResponse
    {
        abort_unless($this->available(), 503);
        $proof = $request->validate([
            'operation' => ['required', 'in:separate,replace'],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['required_without:recovery_code', 'prohibits:recovery_code', 'nullable', ...self::CODE],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:100'],
        ]);

        return $this->secureJson($this->accounts->beginSetup($request, $request->user(), $proof));
    }

    public function finishSetup(Request $request): Response
    {
        $proof = $request->validate(['code' => ['required', ...self::CODE]]);
        $this->accounts->finishSetup($request, $request->user(), $proof['code']);

        return response()->noContent();
    }

    public function cancelSetup(Request $request): Response
    {
        $this->accounts->cancelSetup($request, $request->user());

        return response()->noContent();
    }

    private function available(): bool
    {
        return Schema::hasColumn('users', 'shared_authenticator_id');
    }

    private function secureJson(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }
}

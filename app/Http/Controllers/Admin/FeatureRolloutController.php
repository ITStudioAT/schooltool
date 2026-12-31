<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveFeatureRolloutRequest;
use App\Services\FeatureRolloutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FeatureRolloutController extends Controller
{
    public function index(Request $request, FeatureRolloutService $rollouts): JsonResponse
    {
        abort_unless($rollouts->canManage($request->user()), 403);

        return response()->json([
            'features' => $rollouts->listing($request->user()),
            'schools' => $rollouts->schools(),
        ]);
    }

    public function pilotUsers(Request $request, FeatureRolloutService $rollouts): JsonResponse
    {
        abort_unless($rollouts->canManage($request->user()), 403);

        $validated = $request->validate([
            'school_id' => ['required', 'integer', 'min:1'],
            'feature' => ['sometimes', 'string', 'max:80'],
            'audience' => ['sometimes', 'required', 'string', Rule::in(FeatureRolloutService::AUDIENCES)],
            'search' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        return response()->json([
            'users' => $rollouts->searchPilotUsers((int) $validated['school_id'], $validated['search'], $validated['feature'] ?? 'elections', $validated['audience'] ?? null),
        ]);
    }

    public function update(SaveFeatureRolloutRequest $request, string $feature, FeatureRolloutService $rollouts): JsonResponse
    {
        $validated = $request->validated();

        return response()->json(['feature' => $rollouts->update(
            $feature,
            $validated['mode'],
            (int) $validated['revision'],
            array_map('intval', $validated['pilot_user_ids'] ?? []),
            $validated['audience'] ?? null,
            $validated['role_names'] ?? null,
            $request->user(),
        )]);
    }
}

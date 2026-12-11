<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SynchronizeCloudwaysSchoolRequest;
use App\Models\School;
use App\Models\User;
use App\Services\CloudwaysSchoolSynchronizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CloudwaysSchoolSynchronizationController extends Controller
{
    public function preview(
        Request $request,
        School $school,
        CloudwaysSchoolSynchronizationService $service,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json(['data' => $service->preview($school, $actor)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(
        SynchronizeCloudwaysSchoolRequest $request,
        School $school,
        CloudwaysSchoolSynchronizationService $service,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json([
            'message' => 'Die fehlenden Schulstrukturen wurden lokal ergänzt.',
            'data' => $service->synchronize($school, $actor, $request->validated('copy_plan')),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\Teaching\HolidayResource;
use App\Models\TeachingHoliday;
use App\Models\User;
use App\Services\HolidayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MyHolidayController extends Controller
{
    private const array REASON_RULES = ['nullable', 'string', 'max:255'];

    public function index(HolidayService $service)
    {
        if (! $auth_user = $this->userHasRole(['teacher', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $holidays = $service->listVisibleForTeacher($auth_user);

        return response()->json([
            'data' => HolidayResource::collection($holidays),
        ]);
    }

    public function store(Request $request, HolidayService $service)
    {
        if (! $auth_user = $this->userHasRole(['teacher', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'date_from' => 'required|date',
            'date_until' => 'nullable|date|after_or_equal:date_from',
            'reason' => self::REASON_RULES,
        ]);

        $result = $service->createOwnForUser($auth_user, $validated);

        return response()->json([
            'created' => $result['created'],
            'updated' => $result['updated'],
        ], 201);
    }

    public function update(Request $request, TeachingHoliday $my_holiday, HolidayService $service): JsonResponse
    {
        $this->authorizeOwnHoliday($my_holiday);
        $validated = $request->validate([
            'reason' => ['present', ...self::REASON_RULES],
        ]);

        $service->updateReason($my_holiday, $validated['reason']);

        return response()->json(['data' => new HolidayResource($my_holiday)]);
    }

    public function destroy(TeachingHoliday $my_holiday, HolidayService $service): JsonResponse
    {
        $authUser = $this->authorizeOwnHoliday($my_holiday);
        $service->deleteOwnForUser($authUser, $my_holiday);

        return response()->json(null, 204);
    }

    private function authorizeOwnHoliday(TeachingHoliday $holiday): User
    {
        if (! $auth_user = $this->userHasRole(['teacher', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (
            $holiday->school_id !== $auth_user->school_id
            || $holiday->schoolyear_id !== $auth_user->schoolyear_id
            || $holiday->scope !== 'teacher'
            || (int) $holiday->user_id !== (int) $auth_user->id
        ) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return $auth_user;
    }
}

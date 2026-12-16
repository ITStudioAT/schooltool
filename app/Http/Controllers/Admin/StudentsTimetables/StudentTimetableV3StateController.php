<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateStudentTimetableV3StateRequest;
use App\Models\User;
use App\Services\SchoolyearService;
use App\Services\StudentsTimetables\StudentTimetableV3StateService;
use App\Services\StudentsTimetables\StudentTimetableV4Availability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentTimetableV3StateController extends Controller
{
    private const MODERATOR_ROLES = ['super_admin', 'admin', 'studentstimetables_admin', 'studentstimetables_moderator'];

    public function show(Request $request, StudentTimetableV3StateService $service, StudentTimetableV4Availability $availability): JsonResponse
    {
        $authUser = $this->studentsTimetablesUser();
        $validated = $request->validate([
            'workspace_id' => ['required', 'uuid'],
        ]);

        $versionFour = $availability->enabled();
        $state = $service->stateForUser($authUser, $validated, $versionFour);

        return response()->json([
            'data' => [
                'state' => $state,
                ...($versionFour ? ['availability' => $availability->view($authUser, $state)] : []),
            ],
        ]);
    }

    public function update(
        UpdateStudentTimetableV3StateRequest $request,
        StudentTimetableV3StateService $service,
        StudentTimetableV4Availability $availability,
    ): JsonResponse {
        $authUser = $this->studentsTimetablesUser();

        $versionFour = $availability->enabled();
        abort_if(! $versionFour && $request->header('X-SEPP-Planning-Version') === '4', 409, 'Bitte laden Sie SEPP neu.');
        $state = $service->updateForUser($authUser, $request->validated('context'), $request->validated('state'), $versionFour);

        return response()->json([
            'message' => $versionFour ? 'V4-Arbeitsstand wurde gespeichert.' : 'V3-Arbeitsstand wurde gespeichert.',
            'data' => [
                'state' => $state,
                ...($versionFour ? ['availability' => $availability->view($authUser, $state)] : []),
            ],
        ]);
    }

    private function studentsTimetablesUser(): User
    {
        if (! $authUser = $this->userHasRole(self::MODERATOR_ROLES)) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        app(SchoolyearService::class)->ensureActualSchoolyearForUser($authUser);

        return $authUser;
    }
}

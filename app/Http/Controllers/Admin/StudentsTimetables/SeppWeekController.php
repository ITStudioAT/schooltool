<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SchoolToolModuleStatusService;
use App\Services\SchoolyearService;
use App\Services\StudentsTimetables\StudentTimetableV4WeekCycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SeppWeekController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->response($this->cycle($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $cycle = $this->cycle($request->user());
        $data = $request->validate([
            'schoolyear_id' => ['required', 'integer'],
            'monday' => ['required', 'date_format:Y-m-d'],
            'first_week' => ['required', Rule::in(['A', 'B'])],
        ]);

        abort_unless((int) $data['schoolyear_id'] === $cycle->schoolyear->id, 409, 'Das ausgewählte Schuljahr hat sich geändert. Bitte laden Sie die Einstellungen neu.');
        if (! $cycle->validMonday($data['monday'])) {
            throw ValidationException::withMessages([
                'monday' => 'Wählen Sie einen Montag in der ersten Schulwoche. Das Datum muss zum ausgewählten Schuljahr gehören.',
            ]);
        }

        $cycle->schoolyear->forceFill([
            'sepp_first_week_monday' => $data['monday'],
            'sepp_first_week' => $data['first_week'],
        ])->save();

        return $this->response(new StudentTimetableV4WeekCycle($cycle->schoolyear));
    }

    private function cycle(User $user): StudentTimetableV4WeekCycle
    {
        abort_unless(app(SchoolToolModuleStatusService::class)->versionFourFeatureEnabled('admin_design', $user), 404);
        $schoolyear = app(SchoolyearService::class)->ensureActualSchoolyearForUser($user);
        abort_if($schoolyear === null, 422, 'Bitte wählen Sie zuerst ein Schuljahr aus.');

        return new StudentTimetableV4WeekCycle($schoolyear);
    }

    private function response(StudentTimetableV4WeekCycle $cycle): JsonResponse
    {
        return response()->json(['data' => $cycle->settings()])->header('Cache-Control', 'private, no-store');
    }
}

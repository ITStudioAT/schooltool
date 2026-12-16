<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SchoolyearService;
use App\Services\StudentsTimetables\StudentTimetablesStudentOverviewService;
use App\Services\StudentsTimetables\StudentTimetableV3StudentInformationService;
use App\Services\StudentsTimetables\StudentTimetableV3TestReadinessService;
use App\Services\StudentsTimetables\StudentTimetableV4Availability;
use App\Services\StudentsTimetables\StudentTimetableV4WeekCycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentTimetableV3StudentInformationController extends Controller
{
    private const TEST_ROLES = ['super_admin', 'admin', 'studentstimetables_admin'];

    private const MODERATOR_ROLES = ['super_admin', 'admin', 'studentstimetables_admin', 'studentstimetables_moderator'];

    public function store(
        Request $request,
        StudentTimetableV3StudentInformationService $service,
        StudentTimetableV3TestReadinessService $readinessService,
        StudentTimetablesStudentOverviewService $studentOverviewService,
    ): JsonResponse {
        $authUser = $this->studentsTimetablesTestUser();
        $validated = $request->validate([
            'student_codes' => ['required', 'array', 'min:1', 'max:100'],
            'student_codes.*' => ['required', 'string', 'max:255', 'distinct:strict'],
        ]);
        $studentCodes = collect($validated['student_codes'])
            ->map(fn (string $studentCode): string => trim($studentCode))
            ->values();
        $readinessService->ensureReady($authUser, $studentOverviewService);
        $moduleSelectionGroupsByStudentCode = $service->moduleSelectionGroupsForStudents(
            $authUser,
            $studentCodes->all(),
        );

        return response()->json([
            'data' => $studentCodes
                ->map(fn (string $studentCode): array => [
                    'student_code' => $studentCode,
                    'module_selection_groups' => $moduleSelectionGroupsByStudentCode[$studentCode],
                ])
                ->values()
                ->all(),
        ]);
    }

    public function show(
        Request $request,
        StudentTimetableV3StudentInformationService $service,
        StudentTimetableV4Availability $availability,
    ): JsonResponse {
        $authUser = $this->studentsTimetablesUser();
        $validated = $request->validate([
            'student_code' => ['nullable', 'string', 'max:255'],
            'class_selection' => ['sometimes', 'boolean'],
            'selection' => ['nullable', 'array:religion,language,branch,arts_subject'],
            'selection.religion' => ['nullable', 'string', 'max:50'],
            'selection.language' => ['nullable', 'string', 'max:50'],
            'selection.branch' => ['nullable', 'string', 'max:50'],
            'selection.arts_subject' => ['nullable', 'string', 'max:50'],
        ]);

        $studentCode = $validated['student_code'] ?? null;
        $selection = (array) ($validated['selection'] ?? []);
        $versionFour = $availability->enabled();

        if ($request->boolean('class_selection')) {
            abort_unless($versionFour, 404);
            abort_if(! $studentCode, 422, 'Wählen Sie zuerst eine Schülerin oder einen Schüler aus.');

            return response()->json(['data' => $service->classSelectionForStudent($authUser, $studentCode, $selection)])
                ->header('Cache-Control', 'private, no-store');
        }

        $information = $service->informationForStudent(
            $authUser,
            $studentCode,
            $selection,
            ...($versionFour && $studentCode !== null ? ['separateTimetableTerms' => true] : []),
        );

        return response()->json(['data' => StudentTimetableV4WeekCycle::presentForUser($authUser, $information)]);
    }

    public function updateSchoolLevel(
        Request $request,
        StudentTimetableV3StudentInformationService $service,
        StudentTimetableV4Availability $availability,
    ): JsonResponse {
        $authUser = $this->studentsTimetablesUser();
        $validated = $request->validate([
            'student_code' => ['required', 'string', 'max:255'],
            'school_level' => ['required', 'string', 'max:255'],
            'selection' => ['nullable', 'array:religion,language,branch,arts_subject'],
            'selection.religion' => ['nullable', 'string', 'max:50'],
            'selection.language' => ['nullable', 'string', 'max:50'],
            'selection.branch' => ['nullable', 'string', 'max:50'],
            'selection.arts_subject' => ['nullable', 'string', 'max:50'],
        ]);

        $information = $service->updateSchoolLevelForStudent(
            $authUser,
            (string) $validated['student_code'],
            (string) $validated['school_level'],
            (array) ($validated['selection'] ?? []),
            ...($availability->enabled() ? ['separateTimetableTerms' => true] : []),
        );

        return response()->json(['data' => StudentTimetableV4WeekCycle::presentForUser($authUser, $information)]);
    }

    private function studentsTimetablesUser(): User
    {
        if (! $authUser = $this->userHasRole(self::MODERATOR_ROLES)) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        app(SchoolyearService::class)->ensureActualSchoolyearForUser($authUser);

        return $authUser;
    }

    private function studentsTimetablesTestUser(): User
    {
        if (! $authUser = $this->userHasRole(self::TEST_ROLES)) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        app(SchoolyearService::class)->ensureActualSchoolyearForUser($authUser);

        return $authUser;
    }
}

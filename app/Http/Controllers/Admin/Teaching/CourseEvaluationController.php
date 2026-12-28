<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Services\TeachingCourseEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CourseEvaluationController extends Controller
{
    public function show(Request $request, TeachingCourse $course, TeachingCourseEvaluationService $service): JsonResponse
    {
        $user = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($user, 403, 'Sie haben keine Berechtigung');
        $this->authorizeTeachingCourseAccess($course, $user);
        $validated = $request->validate([
            'semester' => ['sometimes', 'integer', 'in:1,2,3'],
            'simulation' => ['sometimes', 'boolean'],
            'without_assessment' => ['sometimes', 'string', 'max:100'],
        ]);

        $semester = $course->semesterCount() === 1 ? 1 : (int) ($validated['semester'] ?? 3);
        $simulation = $request->boolean('simulation');
        $withoutAssessment = $validated['without_assessment'] ?? null;
        if ($withoutAssessment !== null && ! $simulation) {
            throw ValidationException::withMessages(['without_assessment' => ['Die Auswertung ohne Bewertung ist nur im Simulationsmodus verfügbar.']]);
        }

        return response()->json(['data' => $service->report(
            $course,
            $semester,
            simulation: $simulation,
            withoutAssessment: $withoutAssessment,
            useConfiguredCalculation: ! $simulation,
        )]);
    }
}

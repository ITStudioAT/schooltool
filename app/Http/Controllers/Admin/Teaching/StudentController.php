<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    public function loadClassStudents(Request $request): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'schoolclass' => 'nullable|string|max:255',
            'schoolclasses' => 'nullable|array|max:100',
            'schoolclasses.*' => 'string|max:255',
        ]);

        $schoolclass = $validated['schoolclass'] ?? null;
        $schoolclasses = $validated['schoolclasses'] ?? null;

        $roster = Student::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id);

        $classes = (clone $roster)
            ->whereNotNull('schoolclass')
            ->where('schoolclass', '!=', '')
            ->distinct()
            ->orderBy('schoolclass')
            ->pluck('schoolclass');

        if ($schoolclasses) {
            $roster->whereIn('schoolclass', $schoolclasses);
        } elseif ($schoolclass) {
            $roster->where('schoolclass', $schoolclass);
        } elseif (! $auth_user->hasAnyRole(['admin', 'super_admin', 'teaching_admin'])) {
            return response()->json(['data' => [], 'classes' => $classes]);
        }

        $fields = ['id', 'first_name', 'last_name', 'schoolclass'];
        $students = $roster->orderBy('last_name')->orderBy('first_name')->get($fields)
            ->map(fn (Student $student): array => $student->only($fields));

        return response()->json([
            'data' => $students,
            'classes' => $classes,
        ]);
    }
}

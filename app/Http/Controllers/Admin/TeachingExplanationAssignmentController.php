<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDateMaterialAttachment;
use App\Models\User;
use App\Services\Teaching\TeachingExplanationCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TeachingExplanationAssignmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'catalog' => array_values(TeachingExplanationCatalog::all()),
            'courses' => $this->courses($this->teacher())->orderBy('title')->get(['id', 'title']),
            'guest_links_available' => Schema::hasTable('teaching_explanation_guest_links'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function dates(int $course): JsonResponse
    {
        $dates = $this->courses($this->teacher())->findOrFail($course)->teachingCourseDates()
            ->whereNotNull('date')->orderByDesc('date')->orderByDesc('id')->get(['id', 'date', 'hours']);

        return response()->json(['dates' => $dates])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $course): JsonResponse
    {
        $teacher = $this->teacher();
        $data = $request->validate([
            ...TeachingExplanationCatalog::selectionRules(),
            'date_id' => ['required', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($teacher, $course, $data): void {
            $date = $this->courses($teacher)->lockForUpdate()->findOrFail($course)->teachingCourseDates()
                ->whereNotNull('date')->lockForUpdate()->findOrFail($data['date_id']);
            $visibleKeys = $date->materials()->with('attachments')
                ->get()->flatMap->attachments->filter(fn (TeachingCourseDateMaterialAttachment $attachment): bool => $attachment->student_visible)
                ->pluck('explanation_key')->all();
            $keys = array_diff($data['keys'], $visibleKeys);
            if ($keys === []) {
                return;
            }

            $material = $date->materials()->create(['title' => 'Interaktive Erklärungen']);
            foreach ($keys as $key) {
                $material->attachments()->create([
                    'explanation_key' => $key,
                    'name' => TeachingExplanationCatalog::find($key)['title'],
                    'student_visible' => true,
                ]);
            }
        }, attempts: 3);

        return response()->json(['provided' => true])->header('Cache-Control', 'private, no-store');
    }

    private function teacher(): User
    {
        $teacher = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($teacher && $teacher->is_active && $teacher->school_id, 403);

        return $teacher;
    }

    private function courses(User $teacher): Builder
    {
        return TeachingCourse::query()->where('school_id', $teacher->school_id)->where('user_id', $teacher->id)
            ->where('schoolyear_id', $teacher->schoolyear_id);
    }
}

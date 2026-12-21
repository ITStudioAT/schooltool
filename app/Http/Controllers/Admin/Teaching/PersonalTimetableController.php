<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\Teaching\PersonalAppointmentResource;
use App\Http\Resources\Admin\Teaching\SchoolHourResource;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingPersonalAppointment;
use App\Models\User;
use App\Services\SchoolHourService;
use App\Services\Teaching\TeachingToolsSchoolScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PersonalTimetableController extends Controller
{
    public function index(Request $request, TeachingToolsSchoolScope $scope, SchoolHourService $schoolHours): JsonResponse
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $accounts = $scope->selected($request, $request->user());
        $missingConfirmations = $request->input('school_scope') === 'all'
            ? $scope->schoolsAwaitingConfirmation($request->user(), $accounts)
            : [];
        $appointmentsAvailable = Schema::hasTable('teaching_personal_appointments');

        return response()->json(['data' => $accounts->map(function (User $account) use ($dates, $schoolHours, $appointmentsAvailable): array {
            $courses = TeachingCourse::query()
                ->where('user_id', $account->id)
                ->where('school_id', $account->school_id)
                ->where('schoolyear_id', $account->schoolyear_id)
                ->whereHas('teachingCourseDates', fn ($query) => $query->whereBetween('date', [$dates['from'], $dates['until']]))
                ->with(['teachingCourseDates' => fn ($query) => $query
                    ->select('id', 'teaching_course_id', 'date', 'hours', 'status')
                    ->whereBetween('date', [$dates['from'], $dates['until']])])
                ->get(['id', 'title']);
            $appointments = $appointmentsAvailable ? TeachingPersonalAppointment::query()
                ->whereBelongsTo($account)
                ->where('school_id', $account->school_id)
                ->where('schoolyear_id', $account->schoolyear_id)
                ->where('date', '<=', $dates['until'])
                ->where(fn ($query) => $query->where('date', '>=', $dates['from'])->orWhere('repeat_until', '>=', $dates['from']))
                ->get() : collect();

            return [
                'school_id' => (int) $account->school_id,
                'school_name' => $account->selectedSchool?->short_name ?: $account->selectedSchool?->long_name,
                'hours' => $courses->isEmpty() ? [] : SchoolHourResource::collection($schoolHours->listForUser($account)),
                'appointments' => PersonalAppointmentResource::collection($appointments),
                'courses' => $courses->map(fn (TeachingCourse $course): array => [
                    'id' => (int) $course->id,
                    'title' => $course->title,
                    'course_dates' => $course->teachingCourseDates->map(fn (TeachingCourseDate $date): array => [
                        'id' => (int) $date->id,
                        'date' => $date->date->toDateString(),
                        'hours' => $date->hours,
                        'status' => $date->status,
                        'cancelled_hours' => $date->cancelledHours(),
                    ]),
                ]),
            ];
        })->values(), 'meta' => ['schools_awaiting_confirmation' => $missingConfirmations]]);
    }
}

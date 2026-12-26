<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\Teaching\PersonalAppointmentResource;
use App\Http\Resources\Admin\Teaching\SchoolHourResource;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingPersonalAppointment;
use App\Models\User;
use App\Services\HolidayService;
use App\Services\HopperAuthentication;
use App\Services\ImpersonationSession;
use App\Services\SchoolHourService;
use App\Services\Teaching\TeachingToolsSchoolScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class PersonalTimetableController extends Controller
{
    public function index(
        Request $request,
        TeachingToolsSchoolScope $scope,
        SchoolHourService $schoolHours,
        HolidayService $holidays,
        HopperAuthentication $authentication,
        ImpersonationSession $security,
    ): JsonResponse {
        $range = $request->input('range');
        $schoolyearOverview = $range === 'schoolyear_overview';
        $schoolyearRange = $schoolyearOverview || $range === 'schoolyear_lessons';
        $filters = $request->validate([
            'range' => ['sometimes', 'in:schoolyear_lessons,schoolyear_overview'],
            'from' => [Rule::requiredIf(! $schoolyearRange), Rule::prohibitedIf($schoolyearRange), 'date_format:Y-m-d'],
            'until' => [Rule::requiredIf(! $schoolyearRange), Rule::prohibitedIf($schoolyearRange), 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $active = $request->user();
        $missingConfirmations = [];
        if ($schoolyearRange) {
            $accounts = $scope->linkedTimetableAccounts($request, $active, $authentication, $security);
        } elseif ($request->input('school_scope') === 'all') {
            [$accounts, $missingConfirmations] = $scope->calendarTimetableAccounts($request, $active, $authentication, $security);
        } else {
            $accounts = $scope->selected($request, $active);
        }
        $appointmentsAvailable = ($schoolyearOverview || ! $schoolyearRange) && Schema::hasTable('teaching_personal_appointments');

        return response()->json(['data' => $accounts->map(function (User $account) use ($filters, $schoolyearOverview, $schoolyearRange, $schoolHours, $holidays, $appointmentsAvailable): array {
            $courseDateRange = fn ($query) => $query->when(! $schoolyearRange,
                fn ($query) => $query->whereBetween('date', [$filters['from'], $filters['until']]));
            $courses = TeachingCourse::query()
                ->where('user_id', $account->id)
                ->where('school_id', $account->school_id)
                ->where('schoolyear_id', $account->schoolyear_id)
                ->whereHas('teachingCourseDates', $courseDateRange)
                ->with(['teachingCourseDates' => fn ($query) => $courseDateRange($query)
                    ->select('id', 'teaching_course_id', 'date', 'hours', 'status')])
                ->get(['id', 'title']);
            $appointments = $appointmentsAvailable ? TeachingPersonalAppointment::query()
                ->whereBelongsTo($account)
                ->where('school_id', $account->school_id)
                ->where('schoolyear_id', $account->schoolyear_id)
                ->when($schoolyearOverview, fn ($query) => $query->whereIn('kind', TeachingPersonalAppointment::KINDS),
                    fn ($query) => $query->where('date', '<=', $filters['until'])
                        ->where(fn ($query) => $query->where('date', '>=', $filters['from'])->orWhere('repeat_until', '>=', $filters['from'])))
                ->get() : collect();

            return [
                'school_id' => (int) $account->school_id,
                ...($schoolyearOverview ? ['user_id' => (int) $account->id] : []),
                'school_name' => $account->selectedSchool?->short_name ?: $account->selectedSchool?->long_name,
                'hours' => $courses->isEmpty() ? [] : SchoolHourResource::collection($schoolHours->listForUser($account)),
                'appointments' => PersonalAppointmentResource::collection($appointments),
                ...($schoolyearOverview ? ['holiday_dates' => $holidays->listVisibleForTeacher($account)
                    ->map(fn ($holiday) => $holiday->date->toDateString())->unique()->values()] : []),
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
        })->values(), 'meta' => ['schools_awaiting_confirmation' => $missingConfirmations]])
            ->header('Cache-Control', 'private, no-store');
    }
}

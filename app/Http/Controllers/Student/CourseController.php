<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseBehaviourEntry;
use App\Models\TeachingCourseDate;
use App\Models\TeachingCourseDateMaterialAttachment;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseWork;
use App\Models\TeachingSchoolHour;
use App\Models\User;
use App\Services\ParentStudentAccessService;
use App\Services\Teaching\TeachingExplanationCatalog;
use App\Services\TeachingCourseDateService;
use App\Services\TeachingHolidaySyncService;
use App\Services\TeachingService;
use App\Support\TeachingCourseNotificationKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourseController extends Controller
{
    public function index(ParentStudentAccessService $parentAccess)
    {
        if (! $auth_user = $parentAccess->currentStudent()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        // Get active schoolyear from SchoolTool
        $schoolTool = SchoolTool::where('school_id', $auth_user->school_id)->first();
        $active_schoolyear_id = $schoolTool?->active_schoolyear_id ?? $auth_user->schoolyear_id;
        $today = now()->toDateString();
        $schoolHoursByHour = TeachingSchoolHour::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $active_schoolyear_id)
            ->get(['hour', 'from', 'until'])
            ->keyBy(fn (TeachingSchoolHour $schoolHour): int => (int) $schoolHour->hour);

        $courses = TeachingCourse::where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $active_schoolyear_id)
            ->whereHas('teachingCourseStudents', function ($query) use ($auth_user, $active_schoolyear_id) {
                $query->forStudentAccount($auth_user, $active_schoolyear_id)
                    ->whereNull('canceled_at');
            })
            ->with('user:id,first_name,last_name,short,email,teaching_show_behaviour')
            ->withCount([
                'teachingCourseStudents as active_students_count' => function ($query) {
                    $query->whereNull('canceled_at');
                },
            ])
            ->with([
                'teachingCourseStudents' => function ($query) use ($auth_user, $active_schoolyear_id) {
                    $query->forStudentAccount($auth_user, $active_schoolyear_id)->whereNull('canceled_at');
                },
                'teachingCourseDates' => function ($query) use ($today) {
                    $query->whereDate('date', '>=', $today)
                        ->orderBy('date')
                        ->select(['id', 'teaching_course_id', 'date', 'hours', 'status']);
                },
            ])
            ->get()
            ->map(function ($course) use ($schoolHoursByHour, $today) {
                $studentData = $course->teachingCourseStudents->first();
                $courseTimingMeta = $this->resolveCourseTimingMeta($course, $schoolHoursByHour, $today);
                $studentGradeColumns = $this->teachingStudentGradeColumnsForCourse($course);
                $showSemesterGrade = $studentGradeColumns['show_semester_grade'];
                $showBehaviourGrade = $studentGradeColumns['show_behaviour_grade']
                    && (bool) ($course->user?->teaching_show_behaviour ?? true);

                return [
                    'id' => $course->id,
                    'title' => $course->title,
                    'description' => $course->description,
                    'teaching_schema_id' => $course->teaching_schema_id,
                    'teacher' => $course->user ? ($course->user->short ?: ($course->user->first_name.' '.$course->user->last_name)) : '—',
                    'teacher_email' => $course->user?->email ?? null,
                    'classes' => $course->classes,
                    'students_count' => (int) ($course->active_students_count ?? 0),
                    'show_stars' => $studentGradeColumns['show_stars'],
                    'stars' => $studentGradeColumns['show_stars'] ? ($studentData?->stars ?? []) : [],
                    'sem_1_grade' => $showSemesterGrade ? $studentData?->sem_1_grade : null,
                    'sem_2_grade' => $showSemesterGrade ? $studentData?->sem_2_grade : null,
                    'sem_grade' => $showSemesterGrade ? $studentData?->sem_grade : null,
                    'behaviour_1_grade' => $showBehaviourGrade ? $studentData?->behaviour_1_grade : null,
                    'behaviour_2_grade' => $showBehaviourGrade ? $studentData?->behaviour_2_grade : null,
                    'behaviour_grade' => $showBehaviourGrade ? $studentData?->behaviour_grade : null,
                    'next_course_date' => $courseTimingMeta['next_course_date'],
                    'active_course_end_at' => $courseTimingMeta['active_course_end_at'],
                ];
            })
            ->values();

        return response()->json([
            'courses' => $courses,
        ], 200);
    }

    /**
     * @return array{
     *     next_course_date: array{date:string,hours:int[],time_label:string|null}|null,
     *     active_course_end_at: string|null
     * }
     */
    private function resolveCourseTimingMeta(TeachingCourse $course, Collection $schoolHoursByHour, string $today): array
    {
        $nowTimestamp = now()->timestamp;
        $activeEndTimestamp = null;
        $nearestStartTimestamp = null;
        $nextCourseDate = null;

        foreach ($course->teachingCourseDates as $courseDate) {
            $date = $courseDate->date?->format('Y-m-d');
            if (! $date || $date < $today) {
                continue;
            }

            $status = is_array($courseDate->status) ? $courseDate->status : [];
            if (in_array('free', $status, true)) {
                continue;
            }

            $hours = $this->sortedHoursForCourseDate($courseDate);
            $timing = $this->courseDateTiming($date, $hours, $schoolHoursByHour);
            if ($timing === null) {
                continue;
            }

            ['start' => $startTimestamp, 'end' => $endTimestamp, 'label' => $timeLabel] = $timing;

            if ($nowTimestamp >= $startTimestamp && $nowTimestamp < $endTimestamp) {
                if ($activeEndTimestamp === null || $endTimestamp < $activeEndTimestamp) {
                    $activeEndTimestamp = $endTimestamp;
                }
            }

            if ($startTimestamp > $nowTimestamp && ($nearestStartTimestamp === null || $startTimestamp < $nearestStartTimestamp)) {
                $nearestStartTimestamp = $startTimestamp;
                $nextCourseDate = [
                    'date' => $date,
                    'hours' => $hours,
                    'time_label' => $timeLabel,
                ];
            }
        }

        return [
            'next_course_date' => $nextCourseDate,
            'active_course_end_at' => $activeEndTimestamp !== null
                ? now()->setTimestamp($activeEndTimestamp)->toIso8601String()
                : null,
        ];
    }

    /**
     * @param  int[]  $hours
     * @return array{start: int, end: int, label: string}|null
     */
    private function courseDateTiming(string $date, array $hours, Collection $schoolHoursByHour): ?array
    {
        if ($hours === []) {
            return null;
        }

        $from = (string) ($schoolHoursByHour->get($hours[0])?->from ?? '');
        $until = (string) ($schoolHoursByHour->get($hours[count($hours) - 1])?->until ?? '');
        $start = $this->timestampFromDateAndTime($date, $from);
        $end = $this->timestampFromDateAndTime($date, $until);

        if ($start === null || $end === null || $end <= $start) {
            return null;
        }

        return [
            'start' => $start,
            'end' => $end,
            'label' => $this->formatTimeValue($from).' - '.$this->formatTimeValue($until),
        ];
    }

    /**
     * @return int[]
     */
    private function sortedHoursForCourseDate(TeachingCourseDate $courseDate): array
    {
        $hours = is_array($courseDate->hours) ? $courseDate->hours : [];

        return collect($hours)
            ->map(fn ($hour): int => (int) $hour)
            ->filter(fn (int $hour): bool => $hour > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function formatTimeValue(?string $value): ?string
    {
        $raw = trim((string) $value);

        return $raw !== '' ? substr($raw, 0, 5) : null;
    }

    private function timestampFromDateAndTime(string $date, string $timeValue): ?int
    {
        $normalizedTime = trim($timeValue);
        if ($normalizedTime === '') {
            return null;
        }

        $timestamp = strtotime("{$date} {$normalizedTime}");

        return $timestamp === false ? null : $timestamp;
    }

    public function show($courseId, ParentStudentAccessService $parentAccess)
    {
        if (! $auth_user = $parentAccess->currentStudent()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        // Get active schoolyear from SchoolTool
        $schoolTool = SchoolTool::where('school_id', $auth_user->school_id)->first();
        $active_schoolyear_id = $schoolTool?->active_schoolyear_id ?? $auth_user->schoolyear_id;
        $today = now()->toDateString();
        $schoolHoursByHour = TeachingSchoolHour::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $active_schoolyear_id)
            ->get(['hour', 'from', 'until'])
            ->keyBy(fn (TeachingSchoolHour $schoolHour): int => (int) $schoolHour->hour);

        // Get the course
        $course = TeachingCourse::with('user:id,first_name,last_name,short,email,teaching_notifications_by_schoolyear,teaching_behaviour_by_schoolyear,teaching_show_behaviour,teaching_count_for_semester_2_date,teaching_curricula_enabled')
            ->withCount([
                'teachingCourseStudents as active_students_count' => function ($query) {
                    $query->whereNull('canceled_at');
                },
            ])
            ->where('id', $courseId)
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $active_schoolyear_id)
            ->first();

        if (! $course) {
            abort(404, 'Fach nicht gefunden');
        }

        $studentData = $this->courseEnrollment($course, $auth_user);

        $showBehaviour = (bool) ($course->user?->teaching_show_behaviour ?? true);
        $studentGradeColumns = $this->teachingStudentGradeColumnsForCourse($course);
        $showSemesterGrade = $studentGradeColumns['show_semester_grade'];
        $showBehaviourGrade = $showBehaviour && $studentGradeColumns['show_behaviour_grade'];

        // Get behaviour entries (TeachingCourseBehaviourEntry where kind == 'behaviour')
        $behaviourEntries = $showBehaviour
            ? TeachingCourseBehaviourEntry::where('teaching_course_id', $course->id)
                ->where('user_id', $auth_user->id)
                ->where('kind', 'behaviour')
                ->orderBy('date', 'desc')
                ->orderBy('id', 'desc')
                ->get()
                ->map(function ($entry) {
                    return [
                        'id' => $entry->id,
                        'date' => $entry->date?->format('Y-m-d'),
                        'description' => $entry->description,
                        'type' => $entry->type,
                    ];
                })
            : collect();

        // Get course dates (TeachingCourseDate)
        $holidaySync = app(TeachingHolidaySyncService::class);
        $courseDateService = app(TeachingCourseDateService::class);
        $courseDateModels = $course->teachingCourseDates()
            ->with('materials.attachments')
            ->orderBy('date', 'asc')
            ->get();
        $courseDates = $courseDateModels
            ->map(function ($courseDate) use ($course, $holidaySync, $courseDateService, $schoolHoursByHour, $auth_user) {
                $date = $courseDate->date?->format('Y-m-d');
                $status = $courseDateService->stripAttendanceMetaFromStatus($courseDate->status);
                $timing = $date && ! in_array('free', $status, true)
                    ? $this->courseDateTiming($date, $this->sortedHoursForCourseDate($courseDate), $schoolHoursByHour)
                    : null;
                $freeReason = in_array('free', $status, true)
                    ? $holidaySync->resolveFreeReason(
                        (int) $course->school_id,
                        (int) $course->schoolyear_id,
                        (int) $course->user_id,
                        $date
                    )
                    : null;

                $adoptedMaterials = ($course->user?->teaching_curricula_enabled ?? true) ? $courseDate->materials->map(fn ($m) => [
                    'id' => $m->id,
                    'title' => $m->title,
                    'type' => $m->type,
                    'attachments' => $m->attachments->filter(fn ($a) => $a->student_visible)->map(fn ($a) => [
                        'id' => $a->id,
                        'explanation_key' => $a->explanation_key,
                        'name' => $this->attachmentNameWithStorageExtension($a->name, $a->file_path),
                        'mime_type' => $a->mime_type,
                        'size_bytes' => $a->size_bytes,
                        'preview_url' => $a->explanation_key
                            ? route('student-material-explanations.show', $a, false)
                            : '/api/homepage/student/course-date-materials/attachments/'.$a->id.'/preview',
                        'download_url' => $a->explanation_key ? null : '/api/homepage/student/course-date-materials/attachments/'.$a->id.'/download',
                    ])->values(),
                ]) : collect();

                return [
                    'id' => $courseDate->id,
                    'date' => $date,
                    'hours' => $courseDate->hours,
                    'starts_at' => $timing === null ? null : now()->setTimestamp($timing['start'])->toIso8601String(),
                    'ends_at' => $timing === null ? null : now()->setTimestamp($timing['end'])->toIso8601String(),
                    'content' => $courseDate->content,
                    'status' => $status,
                    'attendance_status' => $this->studentAttendanceStatus($courseDate, $auth_user, $courseDateService),
                    'free_reason' => $freeReason,
                    'adopted_materials' => $adoptedMaterials,
                ];
            });
        $courseWithTiming = clone $course;
        $courseWithTiming->setRelation('teachingCourseDates', $courseDateModels);
        $courseTimingMeta = $this->resolveCourseTimingMeta($courseWithTiming, $schoolHoursByHour, $today);

        $schoolyear = Schoolyear::find($course->schoolyear_id);

        $teachingSchema = null;
        if ($course->teaching_schema_id && $course->user) {
            $teachingService = new TeachingService;
            $teachingSchema = $teachingService->schemaById($course->user, (string) $course->teaching_schema_id, $course->schoolyear_id);
        }

        $isAuthenticatedStudent = $parentAccess->authenticatedStudent()?->is($auth_user) === true;
        $courseData = [
            'id' => $course->id,
            'title' => $course->title,
            'description' => $course->description,
            'teaching_schema_id' => $course->teaching_schema_id,
            'teaching_schema' => $teachingSchema,
            'semester_count' => $course->semesterCount($teachingSchema),
            'sem_2_start' => $schoolyear?->sem_2_start,
            'teacher_count_for_semester_2_date' => $course->user?->teaching_count_for_semester_2_date,
            'teacher' => $course->user ? ($course->user->short ?: ($course->user->first_name.' '.$course->user->last_name)) : '—',
            'teacher_email' => $course->user?->email ?? null,
            'teacher_teaching_notifications' => $this->teachingNotificationsForSchoolyear($course->user, $course->schoolyear_id),
            'teacher_teaching_behaviour' => $showBehaviour ? $this->teachingBehaviourForSchoolyear($course->user, $course->schoolyear_id) : [],
            'teacher_teaching_student_grade_columns' => $studentGradeColumns,
            'show_points_progress' => (bool) ($course->teaching_student_grade_columns['show_points_progress'] ?? false) && $course->calculationsEnabled(),
            'classes' => $course->classes,
            'students_count' => (int) ($course->active_students_count ?? 0),
            'show_stars' => $studentGradeColumns['show_stars'],
            'stars' => $studentGradeColumns['show_stars'] ? ($studentData->stars ?? []) : [],
            'sem_1_grade' => $showSemesterGrade ? $studentData->sem_1_grade : null,
            'sem_2_grade' => $showSemesterGrade ? $studentData->sem_2_grade : null,
            'sem_grade' => $showSemesterGrade ? $studentData->sem_grade : null,
            'behaviour_1_grade' => $showBehaviourGrade ? $studentData->behaviour_1_grade : null,
            'behaviour_2_grade' => $showBehaviourGrade ? $studentData->behaviour_2_grade : null,
            'behaviour_grade' => $showBehaviourGrade ? $studentData->behaviour_grade : null,
            'notifications' => $this->courseNotificationsWithReadState($course, $auth_user),
            'can_mark_notifications_read' => $isAuthenticatedStudent,
            'can_take_network_tests' => $isAuthenticatedStudent,
            'behaviour_entries' => $behaviourEntries,
            'show_behaviour' => $showBehaviour,
            'course_dates' => $courseDates,
            'next_course_date' => $courseTimingMeta['next_course_date'],
            'active_course_end_at' => $courseTimingMeta['active_course_end_at'],
        ];

        return response()->json([
            'course' => $courseData,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function markNotificationRead(int $courseId, string $notificationKey, ParentStudentAccessService $parentAccess): JsonResponse
    {
        $student = $parentAccess->authenticatedStudent();
        abort_unless($student, 403);
        $yearId = SchoolTool::where('school_id', $student->school_id)->value('active_schoolyear_id') ?? $student->schoolyear_id;
        $course = TeachingCourse::query()->where('school_id', $student->school_id)->where('schoolyear_id', $yearId)->findOrFail($courseId);
        $this->courseEnrollment($course, $student);
        abort_unless($this->courseNotifications($course, $student)
            ->contains(fn (array $notification): bool => $notification['read_key'] === $notificationKey), 404);

        $identity = ['teaching_course_id' => $course->id, 'user_id' => $student->id, 'notification_key' => $notificationKey];
        DB::table('teaching_course_notification_reads')->insertOrIgnore($identity + ['read_at' => now()->utc()]);
        $readAt = DB::table('teaching_course_notification_reads')->where($identity)->value('read_at');
        abort_unless($readAt, 404);

        return response()->json(['read_at' => CarbonImmutable::parse($readAt, 'UTC')->toISOString()])
            ->header('Cache-Control', 'private, no-store');
    }

    private function courseEnrollment(TeachingCourse $course, User $student): TeachingCourseStudent
    {
        $enrollment = $course->teachingCourseStudents()->forStudentAccount($student, $course->schoolyear_id)
            ->whereNull('canceled_at')->first();
        abort_unless($enrollment, 403, 'Sie sind nicht in diesem Fach eingeschrieben');

        return $enrollment;
    }

    private function courseNotificationsWithReadState(TeachingCourse $course, User $student): Collection
    {
        $notifications = $this->courseNotifications($course, $student);
        if ($notifications->isEmpty()) {
            return $notifications;
        }
        $readTimes = DB::table('teaching_course_notification_reads')->where('teaching_course_id', $course->id)
            ->where('user_id', $student->id)->whereIn('notification_key', $notifications->pluck('read_key'))
            ->pluck('read_at', 'notification_key');

        return $notifications->map(function (array $notification) use ($readTimes): array {
            $readAt = $readTimes->get($notification['read_key']);
            $notification['read_at'] = $readAt === null ? null : CarbonImmutable::parse($readAt, 'UTC')->toISOString();
            $notification['is_open'] = $notification['is_open'] && $readAt === null;

            return $notification;
        });
    }

    private function courseNotifications(TeachingCourse $course, User $student): Collection
    {
        return TeachingCourseBehaviourEntry::query()->where('teaching_course_id', $course->id)->where('user_id', $student->id)
            ->where('kind', 'notification')->orderByDesc('date')->orderByDesc('id')->get()
            ->map(fn (TeachingCourseBehaviourEntry $notification): array => [
                'id' => $notification->id,
                'read_key' => TeachingCourseNotificationKey::behaviour($notification->id),
                'date' => $notification->date?->format('Y-m-d'),
                'due_date' => $notification->due_date?->format('Y-m-d'),
                'done_date' => $notification->done_date?->format('Y-m-d'),
                'description' => $notification->description,
                'type' => $notification->type,
                'is_open' => ! $notification->done_date,
            ])->concat($this->workResultNotices($course, $student))->sortByDesc('date')->values();
    }

    private function workResultNotices(TeachingCourse $course, User $student): Collection
    {
        return $course->teachingCourseWorks()->whereJsonContains('status->grade_visibility->student_notice->student_ids', (int) $student->id)
            ->with(['teachingCourseStudentEntries' => fn ($entries) => $entries->where('user_id', $student->id)
                ->where('teaching_course_id', $course->id)->select('id', 'teaching_course_work_id', 'user_id', 'grade')])
            ->get(['id', 'title', 'groups', 'status'])
            ->filter(fn (TeachingCourseWork $work): bool => $work->gradesVisibleToStudents()
                && $work->teachingCourseStudentEntries->contains(fn ($entry): bool => $work->hasResultForEntry($entry)))
            ->map(fn (TeachingCourseWork $work): array => [
                'id' => 'work-result-'.$work->id,
                'read_key' => TeachingCourseNotificationKey::workResult($work->id, $work->status['grade_visibility']['student_notice']['changed_at']),
                'date' => CarbonImmutable::parse($work->status['grade_visibility']['student_notice']['changed_at'])->timezone('Europe/Vienna')->toDateString(),
                'type' => 'Bewertung',
                'description' => 'Deine Bewertung'.(filled($work->title) ? ' zu „'.$work->title.'“' : '').' ist unter „Leistungen“ verfügbar.',
                'due_date' => null,
                'done_date' => null,
                'is_open' => true,
            ]);
    }

    private function studentAttendanceStatus(
        TeachingCourseDate $courseDate,
        User $student,
        TeachingCourseDateService $courseDateService,
    ): ?string {
        $date = $courseDate->date?->format('Y-m-d');
        $status = is_array($courseDate->status) ? $courseDate->status : [];
        if (! $date || array_intersect(['free', 'entfaellt'], $status)) {
            return null;
        }

        $attendance = is_array($courseDate->attendance)
            ? $courseDate->attendance
            : $courseDateService->attendanceFromStatus($status);

        foreach (['s_'.$student->id, (string) $student->id] as $studentKey) {
            if (array_key_exists($studentKey, $attendance)) {
                return match ($courseDateService->normalizeAttendanceState($attendance[$studentKey])) {
                    true => 'present',
                    false => 'absent',
                    null => null,
                };
            }
        }

        $attendanceChecked = $courseDate->attendance_checked
            ?? $courseDateService->attendanceCheckedFromStatus($status);

        return $attendanceChecked ? 'present' : null;
    }

    public function explanation(Request $request, TeachingCourseDateMaterialAttachment $attachment, ParentStudentAccessService $parentAccess): JsonResponse|Response
    {
        $student = $parentAccess->currentStudent();
        abort_unless($student, 403, 'Sie haben keine Berechtigung');
        $this->authorizeStudentAttachmentAccess($attachment, $student);
        abort_unless(TeachingExplanationCatalog::find($attachment->explanation_key), 404);

        return ($request->expectsJson()
            ? response()->json([
                'explanation' => $attachment->explanation_key,
                'return_url' => '/student/course/'.$attachment->material->courseDate->teaching_course_id,
                ...TeachingExplanationCatalog::workspaceProps($attachment->explanation_key, (string) $request->user()?->getAuthIdentifier()),
            ])
            : response()->view('homepage'))->header('Cache-Control', 'private, no-store');
    }

    public function previewAdoptedAttachment(
        TeachingCourseDateMaterialAttachment $attachment,
        ParentStudentAccessService $parentAccess,
    ): StreamedResponse {
        if (! $auth_user = $parentAccess->currentStudent()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->authorizeStudentAttachmentAccess($attachment, $auth_user);

        return $this->serveAdoptedAttachment($attachment, 'inline');
    }

    public function downloadAdoptedAttachment(
        TeachingCourseDateMaterialAttachment $attachment,
        ParentStudentAccessService $parentAccess,
    ): StreamedResponse {
        if (! $auth_user = $parentAccess->currentStudent()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->authorizeStudentAttachmentAccess($attachment, $auth_user);

        return $this->serveAdoptedAttachment($attachment, 'attachment');
    }

    private function authorizeStudentAttachmentAccess(TeachingCourseDateMaterialAttachment $attachment, User $authUser): void
    {
        if (! $attachment->student_visible) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $attachment->loadMissing('material.courseDate.teachingCourse');
        $course = $attachment->material?->courseDate?->teachingCourse;
        if (! $course) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        abort_unless($course->user?->teaching_curricula_enabled ?? true, 403, 'Curricula sind ausgeschaltet.');

        $schoolTool = SchoolTool::where('school_id', $authUser->school_id)->first();
        $activeSchoolyearId = $schoolTool?->active_schoolyear_id ?? $authUser->schoolyear_id;

        if ((int) $course->school_id !== (int) $authUser->school_id || (int) $course->schoolyear_id !== (int) $activeSchoolyearId) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $isEnrolled = $course->teachingCourseStudents()
            ->where('user_id', $authUser->id)
            ->whereNull('canceled_at')
            ->exists();

        if (! $isEnrolled) {
            abort(403, 'Sie sind nicht in diesem Fach eingeschrieben');
        }
    }

    private function serveAdoptedAttachment(TeachingCourseDateMaterialAttachment $attachment, string $disposition): StreamedResponse
    {
        $path = trim((string) $attachment->file_path);
        if ($path === '') {
            abort(404, 'Datei nicht gefunden');
        }

        $candidates = array_values(array_unique(array_filter([
            (string) config('filesystems.default'),
            's3',
            'local',
        ])));

        $disk = null;
        foreach ($candidates as $diskName) {
            $candidate = Storage::disk($diskName);
            if ($candidate->exists($path)) {
                $disk = $candidate;
                break;
            }
        }

        if (! $disk) {
            abort(404, 'Datei nicht gefunden');
        }

        $name = $this->attachmentNameWithStorageExtension($attachment->name, $path);
        $mime = $attachment->mime_type ?: ($disk->mimeType($path) ?: 'application/octet-stream');

        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => $disk->size($path),
            'Content-Disposition' => $disposition.'; filename="'.addcslashes($name, '"').'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($disposition === 'inline' && $this->isActiveAttachmentContent($name, $mime)) {
            $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; base-uri 'none'; form-action 'none'";
        }

        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            abort(404, 'Datei nicht gefunden');
        }

        return response()->stream(
            static function () use ($stream): void {
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 8192);
                        if ($chunk === false) {
                            throw new RuntimeException('Die Datei konnte nicht vollständig gelesen werden.');
                        }

                        echo $chunk;
                    }
                } finally {
                    fclose($stream);
                }
            },
            200,
            $headers,
        );
    }

    private function isActiveAttachmentContent(string $name, string $mimeType): bool
    {
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $normalizedMimeType = strtolower(trim($mimeType));

        return in_array($extension, ['html', 'htm', 'xhtml', 'svg'], true)
            || in_array($normalizedMimeType, ['text/html', 'application/xhtml+xml', 'image/svg+xml'], true);
    }

    private function attachmentNameWithStorageExtension(?string $name, ?string $path): string
    {
        $relativePath = trim((string) $path);
        $displayName = trim((string) ($name ?: basename($relativePath)));
        $displayName = $displayName !== '' ? $displayName : 'Anhang';
        $displayExtension = strtolower((string) pathinfo($displayName, PATHINFO_EXTENSION));
        $pathExtension = strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION));

        if ($displayExtension === '' && preg_match('/^[a-z0-9]{1,10}$/', $pathExtension) === 1) {
            return $displayName.'.'.$pathExtension;
        }

        return $displayName;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function teachingBehaviourForSchoolyear(?User $user, ?int $schoolyearId): array
    {
        if (! $user) {
            return [];
        }

        $bySchoolyear = $user->teaching_behaviour_by_schoolyear;

        if ($schoolyearId !== null && is_array($bySchoolyear)) {
            $entries = $bySchoolyear[(string) $schoolyearId] ?? null;

            if (is_array($entries)) {
                return $entries;
            }
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function teachingNotificationsForSchoolyear(?User $user, ?int $schoolyearId): array
    {
        if (! $user) {
            return [];
        }

        $bySchoolyear = $user->teaching_notifications_by_schoolyear;

        if ($schoolyearId !== null && is_array($bySchoolyear)) {
            $entries = $bySchoolyear[(string) $schoolyearId] ?? null;

            if (is_array($entries)) {
                return $entries;
            }
        }

        return [];
    }

    /**
     * @return array{show_semester_grade: bool, show_behaviour_grade: bool, show_stars: bool}
     */
    private function teachingStudentGradeColumnsForCourse(TeachingCourse $course): array
    {
        $gradeVisibility = [
            'show_semester_grade' => (bool) ($course->teaching_student_grade_columns['show_semester_grade'] ?? true),
            'show_behaviour_grade' => (bool) ($course->teaching_student_grade_columns['show_behaviour_grade'] ?? true),
            'show_stars' => (bool) ($course->teaching_student_grade_columns['show_stars'] ?? true),
        ];

        return $gradeVisibility;
    }
}

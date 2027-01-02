<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\Teaching\CourseResource;
use App\Http\Resources\Admin\Teaching\CourseSummaryResource;
use App\Http\Resources\Admin\Teaching\StudentResource;
use App\Models\Import116;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseBehaviourEntry;
use App\Models\TeachingCourseDate;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCurriculum;
use App\Models\TeachingEntryArea;
use App\Models\User;
use App\Services\PdfTableGenerator;
use App\Services\TeachingClassHeadEmailService;
use App\Services\TeachingCourseDateService;
use App\Services\TeachingCourseService;
use App\Services\TeachingCourseStudentActivity;
use App\Services\TeachingCourseWorkEntrySyncService;
use App\Services\TeachingHolidaySyncService;
use App\Services\TeachingService;
use App\Services\TeachingStudentPerformancePdfService;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class TeachingCourseController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(TeachingClassHeadEmailService $classHeadEmailService): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $coursesQuery = $this->visibleCoursesQuery($auth_user)->with([
            'user:id,teaching_curricula_enabled',
            'teachingEntryArea:id,name,school_id,schoolyear_id,user_id,semester_count',
            'teachingCourseWorks:id,teaching_course_id,is_group_work,date_for_all_groups,groups',
            'teachingCourseDates' => fn ($query) => $query
                ->select([
                    'id',
                    'teaching_course_id',
                    'date',
                    'hours',
                    'content',
                    'status',
                    'attendance',
                    'attendance_checked',
                    'webuntis_topic_status',
                    'webuntis_topic_hashes',
                    'webuntis_attendance_status',
                    'webuntis_checked_at',
                    'webuntis_schedule_key',
                ])
                ->withExists('materials')
                ->orderBy('date')
                ->orderByRaw('JSON_EXTRACT(hours, "$[0]")'),
            'teachingCourseStudents' => fn ($query) => $query->select([
                'id',
                'teaching_course_id',
                'user_id',
                'import116_id',
                'canceled_at',
            ]),
            'teachingCourseStudents.import116:id,school_id,schoolyear_id,user_id',
        ])
            ->select([
                'id',
                'school_id',
                'schoolyear_id',
                'user_id',
                'title',
                'classes',
                'teaching_schema_id',
                'teaching_entry_area_id',
                'teaching_curriculum_id',
                'teaching_show_student_age',
                'teaching_show_student_last_login',
            ]);

        $courses = $coursesQuery
            ->orderBy('title')
            ->get();

        app(TeachingCourseDateService::class)->loadCurriculumAttachmentCounts(
            new EloquentCollection($courses->flatMap->teachingCourseDates->all()),
        );

        $authEntryAreas = $this->teachingEntryAreasForUser($auth_user, $auth_user->schoolyear_id, $auth_user->school_id);

        $classes = Import116::where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->distinct()
            ->orderBy('class')
            ->pluck('class');

        return response()->json([
            'data' => CourseSummaryResource::collection($courses),
            'classes' => $classes,
            'class_head_emails' => $classHeadEmailService->listForUser($auth_user),
            'class_head_teachers' => $classHeadEmailService->teacherOptionsForUser($auth_user),
            'entry_areas' => $authEntryAreas,
            'uses_entry_areas_for_grading_schema' => $this->usesEntryAreasForSchoolyear($auth_user->schoolyear_id),
        ]);
    }

    /** @return EloquentBuilder<TeachingCourse> */
    private function visibleCoursesQuery(User $user): EloquentBuilder
    {
        return TeachingCourse::query()
            ->where('school_id', $user->school_id)
            ->where('schoolyear_id', $user->schoolyear_id)
            ->when(
                ! $user->hasAnyRole(['admin', 'teaching_admin']),
                fn (EloquentBuilder $query) => $query->where('user_id', $user->id),
            );
    }

    public function studentPerformancesPdf(
        TeachingCourse $course,
        TeachingCourseStudent $course_student,
        TeachingStudentPerformancePdfService $service
    ): Responsable {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('view', $course);

        if ((int) $course_student->teaching_course_id !== (int) $course->id) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if ($course_student->canceled_at !== null) {
            abort(422, 'Diese:r Schüler:in ist im Kurs nicht aktiv.');
        }

        return $service->downloadCourse($course, $course_student, $auth_user->teaching_show_works !== false);
    }

    public function coursePerformancesPdf(
        Request $request,
        TeachingCourse $course,
        TeachingStudentPerformancePdfService $service
    ): Responsable {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('view', $course);

        $validated = $request->validate([
            'course_student_id' => ['nullable', 'integer'],
        ]);

        $courseStudent = null;
        if (! empty($validated['course_student_id'])) {
            $courseStudent = TeachingCourseStudent::query()->findOrFail($validated['course_student_id']);

            if ((int) $courseStudent->teaching_course_id !== (int) $course->id) {
                abort(403, 'Sie haben keine Berechtigung');
            }

            if ($courseStudent->canceled_at !== null) {
                abort(422, 'Diese:r Schüler:in ist im Kurs nicht aktiv.');
            }
        } elseif (! $course->teachingCourseStudents()->whereNull('canceled_at')->exists()) {
            abort(422, 'Keine Schüler:innen für den Druck vorhanden.');
        }

        return $service->downloadCourse($course, $courseStudent, $auth_user->teaching_show_works !== false);
    }

    public function allCoursePerformancesPdf(TeachingStudentPerformancePdfService $service): Responsable
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $courses = $this->visibleCoursesQuery($authUser)
            ->orderBy('title')
            ->orderBy('id')
            ->get()
            ->filter(fn (TeachingCourse $course): bool => Gate::allows('view', $course));

        return $service->downloadCourses($courses, $authUser->teaching_show_works !== false);
    }

    public function courseOverviewPdf(
        TeachingCourse $course,
        PdfTableGenerator $pdfTableGenerator,
        TeachingHolidaySyncService $teachingHolidaySyncService,
        TeachingCourseDateService $dateService,
    ): Responsable {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('view', $course);

        $schoolName = (string) $course->school()->value('long_name');
        $courseDates = $course->teachingCourseDates()
            ->whereNotNull('date')
            ->oldest('date')
            ->oldest('id')
            ->get();
        $courseStudents = TeachingCourseStudent::query()
            ->where('teaching_course_id', $course->id)
            ->whereNull('canceled_at')
            ->with(['user', 'import116.user'])
            ->get()
            ->filter(fn (TeachingCourseStudent $membership): bool => app(TeachingCourseStudentActivity::class)->active($membership, $course));
        $userIds = $courseStudents->pluck('user_id')->filter()->unique()->values();
        $importIds = $courseStudents->pluck('import116_id')->filter()->unique()->values();
        $studentsById = User::query()
            ->select(['id', 'first_name', 'last_name', 'schoolclass', 'email'])
            ->where('school_id', $course->school_id)
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');
        $importsById = Import116::query()
            ->select(['id', 'user_id', 'first_name', 'last_name', 'class', 'email'])
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->whereIn('id', $importIds)
            ->get()
            ->keyBy('id');
        $studentRows = $courseStudents
            ->map(function (TeachingCourseStudent $courseStudent) use ($studentsById, $importsById): array {
                $source = $this->courseStudentPayloadSource($courseStudent, $studentsById, $importsById);

                if ($source === 'user') {
                    $student = $studentsById->get((int) $courseStudent->user_id);

                    return [
                        'last_name' => trim((string) $student?->last_name),
                        'first_name' => trim((string) $student?->first_name),
                        'class' => trim((string) $student?->schoolclass),
                        'user_id' => $student?->id,
                        'attendance_id' => $student?->id,
                    ];
                }

                $student = $importsById->get((int) $courseStudent->import116_id);

                return [
                    'last_name' => trim((string) $student?->last_name),
                    'first_name' => trim((string) $student?->first_name),
                    'class' => trim((string) $student?->class),
                    'user_id' => $courseStudent->user_id,
                    'attendance_id' => $student?->id,
                ];
            })
            ->filter(fn (array $student): bool => $student['last_name'] !== '' || $student['first_name'] !== '')
            ->sortBy(
                fn (array $student): string => implode('|', [
                    $student['last_name'],
                    $student['first_name'],
                    $student['class'],
                ]),
                SORT_NATURAL | SORT_FLAG_CASE,
            )
            ->values()
            ->map(fn (array $student): array => [
                ...$student,
                'student' => [
                    trim("{$student['last_name']} {$student['class']}"),
                    $student['first_name'],
                ],
            ])
            ->all();
        $studentColumn = [
            'key' => 'student',
            'label' => 'Schüler:in',
            'width' => '37mm',
            'font_size' => 8,
            'cell_padding' => ['top' => 1.2, 'right' => 2.8, 'bottom' => 1.2, 'left' => 0],
        ];
        $dateColumnGroups = collect();
        $currentDateColumns = collect();
        $currentDateWidth = 0.0;
        $availableDateWidth = 230.0;
        $attendanceVisible = $authUser->teaching_show_attendance !== false;
        $attendanceByDate = [];
        $detailRows = [];

        foreach ($courseDates as $courseDate) {
            $isFreeDay = in_array('free', is_array($courseDate->status) ? $courseDate->status : [], true);
            $dateLabel = $courseDate->date->format('d.m.Y');
            $content = $this->courseOverviewPlainText($courseDate->content);
            if ($content !== '' && ! $isFreeDay) {
                $detailRows[] = ['date' => $dateLabel, 'student' => '', 'type' => 'Unterricht', 'result' => '', 'detail' => $content];
            }
            $columnWidth = $isFreeDay ? 10.0 : 23.0;
            $columnKey = "course_date_{$courseDate->id}";
            if ($attendanceVisible && ! $isFreeDay) {
                $attendanceByDate[$columnKey] = [
                    'marked' => $courseDate->attendance ?? $dateService->attendanceFromStatus($courseDate->status),
                    'checked' => $courseDate->attendance_checked ?? $dateService->attendanceCheckedFromStatus($courseDate->status),
                ];
            }

            if ($currentDateColumns->isNotEmpty() && $currentDateWidth + $columnWidth > $availableDateWidth) {
                $dateColumnGroups->push($currentDateColumns);
                $currentDateColumns = collect();
                $currentDateWidth = 0.0;
            }

            $column = [
                'key' => $columnKey,
                'label' => $courseDate->date?->format('d.m.') ?? '',
                'width' => "{$columnWidth}mm",
                'align' => 'center',
                'cell_padding' => [
                    'top' => 1.2,
                    'right' => 1.2,
                    'bottom' => 1.2,
                    'left' => 1.2,
                ],
            ];

            if ($isFreeDay) {
                $freeReason = $teachingHolidaySyncService->resolveFreeReason(
                    (int) $course->school_id,
                    (int) $course->schoolyear_id,
                    (int) $course->user_id,
                    $courseDate->date?->format('Y-m-d'),
                );
                $column['row_span_value'] = $freeReason ?: 'Frei';
                $column['row_span_rotation'] = -90;
                $column['row_span_font_size'] = 6;
                $column['cell_background'] = '#d9f0df';
                $column['header_font_size'] = 6;
                $column['header_padding'] = [
                    'top' => 1.4,
                    'right' => 0.2,
                    'bottom' => 1.4,
                    'left' => 0.2,
                ];
                $column['cell_padding'] = [
                    'top' => 0,
                    'right' => 0,
                    'bottom' => 0,
                    'left' => 0,
                ];
            }

            $currentDateColumns->push($column);
            $currentDateWidth += $columnWidth;
        }

        if ($currentDateColumns->isNotEmpty() || $dateColumnGroups->isEmpty()) {
            $dateColumnGroups->push($currentDateColumns);
        }

        $studentRowGroups = collect($studentRows)->chunk(14);

        if ($studentRowGroups->isEmpty()) {
            $studentRowGroups->push(collect());
        }

        $tablePages = $dateColumnGroups
            ->flatMap(function (Collection $dateColumns, int $pageIndex) use ($availableDateWidth, $studentColumn, $studentRowGroups, $attendanceByDate, $dateService): array {
                $dateColumns = $dateColumns->values();
                $usedDateWidth = $dateColumns->sum(
                    fn (array $column): float => (float) Str::before($column['width'], 'mm'),
                );
                $blankColumnNumber = 1;

                while ($usedDateWidth + 23.0 <= $availableDateWidth) {
                    $dateColumns->push([
                        'key' => "course_date_blank_{$pageIndex}_{$blankColumnNumber}",
                        'label' => '',
                        'width' => '23mm',
                        'align' => 'center',
                        'cell_padding' => [
                            'top' => 1.2,
                            'right' => 1.2,
                            'bottom' => 1.2,
                            'left' => 1.2,
                        ],
                    ]);
                    $usedDateWidth += 23.0;
                    $blankColumnNumber++;
                }

                $remainingDateWidth = $availableDateWidth - $usedDateWidth;

                if ($remainingDateWidth > 0.001) {
                    $dateColumns->push([
                        'key' => "course_date_spacer_{$pageIndex}",
                        'label' => '',
                        'width' => number_format($remainingDateWidth, 4, '.', '').'mm',
                        'is_spacer' => true,
                        'cell_padding' => [
                            'top' => 0,
                            'right' => 0,
                            'bottom' => 0,
                            'left' => 0,
                        ],
                    ]);
                }

                if ($dateColumns->isNotEmpty()) {
                    $lastColumnIndex = $dateColumns->count() - 1;
                    $lastColumn = $dateColumns->get($lastColumnIndex);
                    $lastColumn['cell_padding']['right'] = 0;
                    $dateColumns->put($lastColumnIndex, $lastColumn);
                }

                $emptyDateCells = $dateColumns
                    ->mapWithKeys(fn (array $column): array => [$column['key'] => ''])
                    ->all();

                return $studentRowGroups
                    ->map(function (Collection $studentRowGroup) use ($dateColumns, $studentColumn, $emptyDateCells, $attendanceByDate, $dateService): array {
                        $pageDateColumns = $dateColumns->map(function (array $column) use ($studentRowGroup): array {
                            if (! isset($column['row_span_value'])) {
                                return $column;
                            }

                            $reason = (string) $column['row_span_value'];
                            $fontSize = (float) ($column['row_span_font_size'] ?? 6);
                            $estimatedTextHeight = mb_strlen($reason) * $fontSize * 0.19;
                            $availableCellHeight = max(1, $studentRowGroup->count()) * 10.5;

                            if ($estimatedTextHeight > $availableCellHeight) {
                                $column['row_span_value'] = 'Frei';
                            }

                            return $column;
                        });

                        return [
                            'columns' => [$studentColumn, ...$pageDateColumns->all()],
                            'rows' => $studentRowGroup
                                ->map(function (array $studentRow) use ($emptyDateCells, $attendanceByDate, $dateService): array {
                                    $cells = $emptyDateCells;
                                    $studentId = $studentRow['attendance_id'];
                                    foreach (array_intersect_key($attendanceByDate, $cells) as $key => $attendance) {
                                        $present = array_key_exists($studentId, $attendance['marked'])
                                            ? $dateService->normalizeAttendanceState($attendance['marked'][$studentId])
                                            : ($attendance['checked'] ? true : null);
                                        $cells[$key] = match ($present) {
                                            true => 'Anwesend',
                                            false => 'Abwesend',
                                            null => '',
                                        };
                                    }

                                    return ['student' => $studentRow['student'], ...$cells];
                                })
                                ->values()
                                ->all(),
                        ];
                    })
                    ->all();
            })
            ->all();

        $details = collect($detailRows)
            ->concat($this->courseOverviewEntryDetails($course, $studentRows, $authUser->teaching_show_works !== false))
            ->sortBy(fn (array $row): string => substr($row['date'], 6).substr($row['date'], 3, 2).substr($row['date'], 0, 2).'|'.$row['student'])
            ->values()
            ->all();
        if ($details !== []) {
            $tablePages[] = [
                'columns' => [
                    ['key' => 'date', 'label' => 'Datum', 'width' => '25mm'],
                    ['key' => 'student', 'label' => 'Schüler:in', 'width' => '48mm'],
                    ['key' => 'type', 'label' => 'Eintrag', 'width' => '24mm'],
                    ['key' => 'result', 'label' => 'Bewertung', 'width' => '28mm'],
                    ['key' => 'detail', 'label' => 'Unterrichtsinhalt, Arbeit oder Anmerkung', 'width' => '142mm'],
                ],
                'rows' => $details,
            ];
        }

        return $pdfTableGenerator->generate([
            'title' => "Unterrichtsübersicht · {$course->title}",
            'subtitle' => $schoolName,
            'user_name' => $authUser->full_name,
            'print_date_time' => now()->format('d.m.Y · H:i'),
            'orientation' => 'landscape',
            'table_pages' => $tablePages,
            'empty_message' => 'Keine Schüler:innen im Kurs.',
            'title_page' => [
                'label' => $schoolName,
                'title' => $course->title,
                'subtitle' => 'Übersicht Unterricht',
                'standard_heading' => true,
            ],
        ])->name(Str::slug($course->title).'-kursuebersicht.pdf');
    }

    private function courseOverviewEntryDetails(TeachingCourse $course, array $studentRows, bool $worksVisible): Collection
    {
        $students = collect($studentRows)->whereNotNull('user_id')->keyBy('user_id');
        $entries = $course->teachingCourseStudentEntries()
            ->whereIn('user_id', $students->keys())
            ->when(
                $worksVisible,
                fn ($query) => $query->with(['teachingCourseWork' => fn ($works) => $works->where('teaching_course_id', $course->id)]),
                fn ($query) => $query->where(fn ($entries) => $entries->whereNull('source')->orWhere('source', '!=', 'course_work')),
            )
            ->get();
        $behaviour = TeachingCourseBehaviourEntry::query()
            ->where('teaching_course_id', $course->id)
            ->whereIn('user_id', $students->keys())
            ->get();

        return $entries->toBase()->concat($behaviour)->map(function (TeachingCourseStudentEntry|TeachingCourseBehaviourEntry $entry) use ($students, $worksVisible): array {
            $work = $worksVisible && $entry instanceof TeachingCourseStudentEntry ? $entry->teachingCourseWork : null;
            $student = $students->get($entry->user_id);
            $description = $entry instanceof TeachingCourseStudentEntry ? $entry->descriptionForPrint() : $entry->description;
            $result = $entry instanceof TeachingCourseStudentEntry
                ? (string) ($entry->grade ?? ($work ? 'Offen' : ''))
                : ($entry->kind === 'notification' ? ($entry->done_date ? 'Erledigt' : 'Offen') : '');

            return [
                'date' => $entry->date?->format('d.m.Y') ?? '',
                'student' => trim("{$student['last_name']}, {$student['first_name']}"),
                'type' => (string) $entry->type,
                'result' => $result,
                'detail' => array_values(array_filter([$work?->title, $this->courseOverviewPlainText($description)])),
            ];
        });
    }

    private function courseOverviewPlainText(?string $text): string
    {
        return trim(html_entity_decode(strip_tags(preg_replace('/<\/?(?:p|div|li|br)\b[^>]*>/i', ' ', $text ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function courseGradesPdf(
        Request $request,
        TeachingCourse $course,
        TeachingStudentPerformancePdfService $service
    ): Responsable {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('view', $course);

        $validated = $request->validate([
            'semesters' => ['required', 'string'],
        ]);

        $semesters = collect(explode(',', $validated['semesters']))
            ->map(fn (string $v): int => (int) trim($v))
            ->filter(fn (int $v): bool => in_array($v, [1, 2]))
            ->unique()
            ->values()
            ->all();

        if (empty($semesters)) {
            abort(422, 'Mindestens ein Semester muss ausgewählt werden.');
        }

        if (! $course->teachingCourseStudents()->whereNull('canceled_at')->exists()) {
            abort(422, 'Keine Schüler:innen für den Druck vorhanden.');
        }

        return $service->downloadGrades($course, $semesters);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(
        Request $request,
        TeachingCourseService $service,
        TeachingCourseWorkEntrySyncService $entrySyncService,
        TeachingClassHeadEmailService $classHeadEmailService
    ) {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $classes = Import116::where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->distinct()
            ->orderBy('class')
            ->pluck('class');
        $usesEntryAreasForGradingSchema = $this->usesEntryAreasForSchoolyear($auth_user->schoolyear_id);
        $teachingService = new TeachingService;

        if ($usesEntryAreasForGradingSchema) {
            $teachingService->ensureDefaultSchema($auth_user, $auth_user->schoolyear_id);
        }

        $schemaIds = $teachingService->schemaIdsForUser($auth_user, $auth_user->schoolyear_id);
        $entryAreaRule = $this->entryAreaRuleForUser($auth_user, $auth_user->schoolyear_id);
        $curriculumRule = Rule::exists(TeachingCurriculum::query()->getModel()->getTable(), 'id')
            ->where(fn (Builder $query) => $query
                ->where('school_id', $auth_user->school_id)
                ->where('user_id', $auth_user->id));
        $selectedClasses = array_values(array_filter(
            (array) $request->input('classes', []),
            fn (mixed $className): bool => is_string($className)
        ));

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'classes' => 'required|array|min:1',
            'classes.*' => ['required', 'string', Rule::in($classes)],
            'class_head_emails' => ['sometimes', 'array'],
            'class_head_emails.*.class_name' => ['required', 'string', 'max:255', 'distinct:strict', Rule::in($selectedClasses)],
            'class_head_emails.*.teacher_1_id' => ['nullable', 'integer', $this->classHeadTeacherRuleForSchool((int) $auth_user->school_id)],
            'class_head_emails.*.teacher_2_id' => ['nullable', 'integer', 'different:class_head_emails.*.teacher_1_id', $this->classHeadTeacherRuleForSchool((int) $auth_user->school_id)],
            'class_head_emails.*.email_1' => ['prohibited'],
            'class_head_emails.*.email_2' => ['prohibited'],
            ...$this->courseRosterRules((int) $auth_user->school_id, $auth_user->schoolyear_id),
            'teaching_schema_id' => [Rule::excludeIf($usesEntryAreasForGradingSchema), 'required', 'string', 'max:36', Rule::in($schemaIds)],
            'teaching_entry_area_id' => [Rule::excludeIf(! $usesEntryAreasForGradingSchema), 'required', 'integer', $entryAreaRule],
            'teaching_curriculum_id' => ['nullable', 'integer', $curriculumRule],
            'teaching_show_student_age' => ['sometimes', 'boolean'],
            'teaching_show_student_last_login' => ['sometimes', 'boolean'],
        ]);

        if (! empty($validated['teaching_curriculum_id'])) {
            abort_unless($auth_user->teaching_curricula_enabled ?? true, 403, 'Curricula sind ausgeschaltet.');
        }

        $sortedClasses = $validated['classes'];
        sort($sortedClasses);

        $studentsPayload = $this->courseRosterPayload($request, $validated, 'students');
        $studentsDeletedPayload = $this->courseRosterPayload($request, $validated, 'students_deleted');

        $course = DB::transaction(function () use (
            $auth_user,
            $validated,
            $sortedClasses,
            $schemaIds,
            $service,
            $studentsPayload,
            $studentsDeletedPayload,
            $entrySyncService,
            $classHeadEmailService
        ): TeachingCourse {
            $course = TeachingCourse::create([
                'school_id' => $auth_user->school_id,
                'schoolyear_id' => $auth_user->schoolyear_id,
                'user_id' => $auth_user->id,
                'title' => $validated['title'],
                'classes' => $sortedClasses,
                'teaching_schema_id' => $validated['teaching_schema_id'] ?? $schemaIds->first(),
                'teaching_entry_area_id' => $validated['teaching_entry_area_id'] ?? null,
                'teaching_curriculum_id' => $validated['teaching_curriculum_id'] ?? null,
                'teaching_show_student_age' => $validated['teaching_show_student_age'] ?? false,
                'teaching_show_student_last_login' => $validated['teaching_show_student_last_login'] ?? false,
            ]);

            if (array_key_exists('class_head_emails', $validated)) {
                $classHeadEmailService->syncForUser($auth_user, $validated['class_head_emails']);
            }

            $service->syncCourseStudents($course, $studentsPayload, $studentsDeletedPayload, $auth_user);
            $entrySyncService->syncNonGroupWorksForCourse($course);

            return $course;
        });

        return response()->json(new CourseResource($course), 201);
    }

    public function studentLoginDates(Request $request, TeachingCourse $course, TeachingCourseStudentActivity $activity, TeachingCourseService $service): JsonResponse
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($actor, 403, 'Sie haben keine Berechtigung');
        Gate::authorize('view', $course);
        $identityClasses = $actor->hasAnyRole(['admin', 'teaching_admin']) ? null : $service->officialClassHeadClasses($course, $actor);

        if ($request->hasAny(['table_birth_details', 'table_last_login', 'table_guardians'])) {
            $students = $this->tableStudentIdentityDetails($request, $course, $activity, $service, $identityClasses);

            return response()->json(['data' => ['course_id' => $course->id, 'students' => $students]])
                ->header('Cache-Control', 'private, no-store');
        }

        $logins = $course->teaching_show_student_last_login
            ? $course->teachingCourseStudentsWithTrashed()
                ->with(['user:id,school_id,import116_id,login_at', 'user.import116:id,school_id,schoolyear_id,user_id,class,exists_date',
                    'import116:id,school_id,schoolyear_id,user_id,class,exists_date',
                    'import116.user:id,school_id,import116_id,login_at'])
                ->get(['id', 'user_id', 'import116_id'])
                ->map(function (TeachingCourseStudent $student) use ($service, $course, $identityClasses, $activity): array {
                    $account = $activity->resolve($student, $course);
                    $import = $student->import116 ?? $student->user?->import116;
                    $loginAt = $account && (! $import?->user_id || (int) $import->user_id === (int) $account->id)
                        && $service->mayReadRosterIdentityDetails($course, $import, $identityClasses)
                        ? StudentResource::formatLoginAt($account->login_at) : null;

                    return ['course_student_id' => $student->id, 'login_at' => $loginAt];
                })->all()
            : [];

        return response()->json(['data' => ['course_id' => $course->id, 'logins' => $logins]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function tableStudentIdentityDetails(
        Request $request,
        TeachingCourse $course,
        TeachingCourseStudentActivity $activity,
        TeachingCourseService $service,
        ?array $identityClasses,
    ): array {
        $validated = $request->validate([
            'table_birth_details' => ['sometimes', 'boolean'],
            'table_last_login' => ['sometimes', 'boolean'],
            'table_guardians' => ['sometimes', 'boolean'],
            'course_student_id' => [Rule::requiredIf($request->boolean('table_guardians')), 'integer', 'min:1'],
        ]);
        $showBirth = (bool) ($validated['table_birth_details'] ?? false);
        $showLogin = (bool) ($validated['table_last_login'] ?? false);
        $showGuardians = (bool) ($validated['table_guardians'] ?? false);
        if (! $showBirth && ! $showLogin && ! $showGuardians) {
            return [];
        }

        $importColumns = 'id,school_id,schoolyear_id,user_id,class,exists_date';
        if ($showBirth) {
            $importColumns .= ',birth_date';
        }
        if ($showGuardians) {
            $importColumns .= ',mother_name,mother_email,mother_phone_1,mother_phone_2,father_name,father_email,father_phone_1,father_phone_2';
        }
        $userColumns = 'id,school_id,import116_id'.($showLogin ? ',login_at' : '');

        $memberships = $course->teachingCourseStudentsWithTrashed()
            ->with(["user:{$userColumns}", "user.import116:{$importColumns}", "import116:{$importColumns}", "import116.user:{$userColumns}"]);
        if (isset($validated['course_student_id'])) {
            $memberships->whereKey($validated['course_student_id']);
        }

        $rows = [];
        foreach ($memberships->get(['id', 'user_id', 'import116_id']) as $student) {
            $account = $activity->resolve($student, $course);
            $import = $student->import116 ?? $student->user?->import116;
            if (($student->import116_id && ! $student->import116)
                || ($student->user_id && (int) $account?->id !== (int) $student->user_id)
                || ($import && ((int) $import->school_id !== (int) $course->school_id
                    || (int) $import->schoolyear_id !== (int) $course->schoolyear_id
                    || ($import->user_id && (int) $import->user_id !== (int) $account?->id)))
                || ! $service->mayReadRosterIdentityDetails($course, $import, $identityClasses)) {
                continue;
            }

            $row = ['course_student_id' => $student->id];
            if ($showBirth) {
                $row['birth_date'] = $import?->birth_date?->format('Y-m-d');
                $row['age'] = $import?->birth_date?->age;
            }
            if ($showLogin) {
                $row['login_at'] = StudentResource::formatLoginAt($account?->login_at);
            }
            if ($showGuardians) {
                $row['guardians'] = $import?->exists_date ? $this->tableStudentGuardians($import) : [];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<array{name: string, email: string, phones: list<string>}> */
    private function tableStudentGuardians(Import116 $import): array
    {
        $contacts = [];
        foreach (['mother', 'father'] as $prefix) {
            $name = trim((string) $import->getAttribute("{$prefix}_name"));
            $email = trim((string) $import->getAttribute("{$prefix}_email"));
            $phones = array_values(array_unique(array_filter([
                trim((string) $import->getAttribute("{$prefix}_phone_1")),
                trim((string) $import->getAttribute("{$prefix}_phone_2")),
            ], static fn (string $phone): bool => $phone !== '')));
            if ($name !== '' || $email !== '' || $phones !== []) {
                $contacts[] = ['name' => $name, 'email' => $email, 'phones' => $phones];
            }
        }

        return $contacts;
    }

    /**
     * Display the specified resource.
     */
    public function show(
        Request $request,
        TeachingCourse $course,
        TeachingCourseService $service
    ): CourseResource {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('view', $course);

        $course->load([
            'user:id,first_name,last_name,short,email,teaching_behaviour_by_schoolyear,teaching_notifications_by_schoolyear,teaching_show_behaviour,teaching_curricula_enabled',
            'teachingCurriculum:id,school_id,schoolyear_id,user_id,title,description,semester_count',
            'teachingEntryArea:id,name,school_id,schoolyear_id,user_id,semester_count',
            'teachingEntryArea.entryDefinitions' => fn ($query) => $query
                ->orderBy('category')
                ->orderBy('short_name'),
            'teachingCourseDates' => fn ($query) => $query
                ->orderBy('date')
                ->orderByRaw('JSON_EXTRACT(hours, "$[0]")'),
            'teachingCourseDates.materials.attachments',
            'teachingCourseStudents',
            'teachingCourseStudentsWithTrashed',
        ]);

        $course->teachingCourseDates->each(
            fn (TeachingCourseDate $courseDate) => $courseDate->setRelation('teachingCourse', $course)
        );

        $courseStudents = $course->teachingCourseStudentsWithTrashed;
        $courseStudents->load(['user', 'import116.user']);
        $course->teachingCourseStudents->load(['user', 'import116.user']);
        $userIds = $courseStudents
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->values();
        $importIds = $courseStudents
            ->pluck('import116_id')
            ->filter()
            ->unique()
            ->values();

        $studentsById = $userIds->isEmpty()
            ? collect()
            : User::where('school_id', $course->school_id)->whereIn('id', $userIds)->get()->keyBy('id');
        $importsById = $importIds->isEmpty() && $userIds->isEmpty()
            ? collect()
            : Import116::query()
                ->where('school_id', $course->school_id)
                ->where('schoolyear_id', $course->schoolyear_id)
                ->where(fn ($query) => $query
                    ->whereIn('id', $importIds)
                    ->orWhereIn('user_id', $userIds))
                ->get()
                ->keyBy('id');
        $classImportsByUserId = $importsById
            ->filter(fn (Import116 $import): bool => filled($import->user_id))
            ->groupBy('user_id')
            ->filter(fn (Collection $imports): bool => $imports->count() === 1)
            ->map(fn (Collection $imports): Import116 => $imports->first());

        $removalReasons = $service->removalReasonsForCourses(collect([$course]))[(int) $course->id] ?? [];
        $courseActor = $this->teachingCourseActor($auth_user, $course);
        $identityClasses = $auth_user->hasAnyRole(['admin', 'teaching_admin']) ? null : $service->officialClassHeadClasses($course, $auth_user);
        $teachingService = new TeachingService;
        $schemaCache = [];
        $entryAreaCache = [];

        $activeStudents = [];
        foreach ($course->teachingCourseStudents as $courseStudent) {
            $payload = $this->serializeCourseStudent(
                $courseStudent,
                $course,
                $studentsById,
                $importsById,
                $classImportsByUserId,
                $request,
                $removalReasons,
                $identityClasses,
                (bool) $course->teaching_show_student_age,
                (bool) $course->teaching_show_student_last_login,
            );

            if ($payload) {
                $activeStudents[] = $payload;
            }
        }

        $deletedStudents = [];
        foreach ($course->teachingCourseStudentsWithTrashed as $courseStudent) {
            if (! $courseStudent->trashed()) {
                continue;
            }

            $payload = $this->serializeCourseStudent(
                $courseStudent,
                $course,
                $studentsById,
                $importsById,
                $classImportsByUserId,
                $request,
                $removalReasons,
                $identityClasses,
                (bool) $course->teaching_show_student_age,
                (bool) $course->teaching_show_student_last_login,
            );

            if ($payload) {
                $deletedStudents[] = $payload;
            }
        }

        $course->setAttribute('students', $activeStudents);
        $course->setAttribute('students_deleted', $deletedStudents);
        $course->setAttribute(
            'teacher_teaching_schema',
            $this->teachingSchemaForCourse($courseActor, $course, $teachingService, $schemaCache)
        );
        $course->setAttribute(
            'teacher_teaching_entry_areas',
            $this->teachingEntryAreasForCourse($courseActor, $course, $entryAreaCache)
        );
        $course->setAttribute(
            'teacher_teaching_behaviour',
            $this->teachingBehaviourForSchoolyear($courseActor, $course->schoolyear_id)
        );
        $course->setAttribute(
            'teacher_teaching_notifications',
            $this->teachingNotificationsForSchoolyear($courseActor, $course->schoolyear_id)
        );
        $course->setAttribute(
            'teacher_teaching_show_behaviour',
            (bool) ($courseActor->teaching_show_behaviour ?? true)
        );
        $course->setAttribute(
            'teaching_student_grade_columns',
            $this->teachingStudentGradeColumnsForCourse($course)
        );
        $course->setAttribute('details_loaded', true);

        return new CourseResource($course);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(
        Request $request,
        TeachingCourse $course,
        TeachingCourseService $service,
        TeachingCourseWorkEntrySyncService $entrySyncService,
        TeachingClassHeadEmailService $classHeadEmailService,
        TeachingCourseDateService $courseDateService
    ) {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('update', $course);

        $classes = Import116::where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->distinct()
            ->orderBy('class')
            ->pluck('class');
        $courseActor = $this->teachingCourseActor($auth_user, $course);
        $usesEntryAreasForGradingSchema = $this->usesEntryAreasForSchoolyear($course->schoolyear_id);
        $teachingService = new TeachingService;

        if ($usesEntryAreasForGradingSchema) {
            $teachingService->ensureDefaultSchema($courseActor, $course->schoolyear_id);
        }

        $schemaIds = $teachingService->schemaIdsForUser($courseActor, $course->schoolyear_id);
        $entryAreaRule = $this->entryAreaRuleForUser($courseActor, $course->schoolyear_id);
        $curriculumRule = Rule::exists(TeachingCurriculum::query()->getModel()->getTable(), 'id')
            ->where(fn (Builder $query) => $query
                ->where('school_id', $course->school_id)
                ->where('user_id', $courseActor->id));
        $selectedClasses = array_values(array_filter(
            (array) $request->input('classes', []),
            fn (mixed $className): bool => is_string($className)
        ));

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:4096',
            'classes' => 'required|array|min:1',
            'classes.*' => ['required', 'string', Rule::in($classes)],
            'class_head_emails' => ['sometimes', 'array'],
            'class_head_emails.*.class_name' => ['required', 'string', 'max:255', 'distinct:strict', Rule::in($selectedClasses)],
            'class_head_emails.*.teacher_1_id' => ['nullable', 'integer', $this->classHeadTeacherRuleForSchool((int) $course->school_id)],
            'class_head_emails.*.teacher_2_id' => ['nullable', 'integer', 'different:class_head_emails.*.teacher_1_id', $this->classHeadTeacherRuleForSchool((int) $course->school_id)],
            'class_head_emails.*.email_1' => ['prohibited'],
            'class_head_emails.*.email_2' => ['prohibited'],
            ...$this->courseRosterRules((int) $course->school_id, $course->schoolyear_id),
            'teaching_schema_id' => [Rule::excludeIf($usesEntryAreasForGradingSchema), 'required', 'string', 'max:36', Rule::in($schemaIds)],
            'teaching_entry_area_id' => [Rule::excludeIf(! $usesEntryAreasForGradingSchema), 'required', 'integer', $entryAreaRule],
            'teaching_curriculum_id' => ['nullable', 'integer', $curriculumRule],
            'teaching_show_student_age' => ['sometimes', 'boolean'],
            'teaching_show_student_last_login' => ['sometimes', 'boolean'],
        ]);

        $sortedClasses = $validated['classes'];
        sort($sortedClasses);

        $studentsPayload = $this->courseRosterPayload($request, $validated, 'students');
        $studentsDeletedPayload = $this->courseRosterPayload($request, $validated, 'students_deleted');

        $curriculumId = array_key_exists('teaching_curriculum_id', $validated)
            ? $validated['teaching_curriculum_id']
            : $course->teaching_curriculum_id;

        if ((int) $curriculumId !== (int) $course->teaching_curriculum_id) {
            abort_unless(($auth_user->teaching_curricula_enabled ?? true) && ($courseActor->teaching_curricula_enabled ?? true), 403, 'Curricula sind ausgeschaltet.');
        }

        DB::transaction(function () use (
            $course,
            $curriculumId,
            $courseDateService,
            $validated,
            $sortedClasses,
            $schemaIds,
            $auth_user,
            $classHeadEmailService,
            $service,
            $studentsPayload,
            $studentsDeletedPayload,
            $entrySyncService
        ): void {
            if ((int) $course->teaching_curriculum_id !== (int) $curriculumId) {
                $courseDateService->removeCurriculumAssignment($course);
            }

            $course->update([
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'classes' => $sortedClasses,
                'teaching_schema_id' => $validated['teaching_schema_id'] ?? $course->teaching_schema_id ?? $schemaIds->first(),
                'teaching_entry_area_id' => array_key_exists('teaching_entry_area_id', $validated)
                    ? $validated['teaching_entry_area_id']
                    : $course->teaching_entry_area_id,
                'teaching_curriculum_id' => $curriculumId,
                'teaching_show_student_age' => $validated['teaching_show_student_age'] ?? $course->teaching_show_student_age,
                'teaching_show_student_last_login' => $validated['teaching_show_student_last_login'] ?? $course->teaching_show_student_last_login,
            ]);

            if (array_key_exists('class_head_emails', $validated)) {
                $classHeadEmailService->syncForUser($auth_user, $validated['class_head_emails']);
            }

            $service->syncCourseStudents($course, $studentsPayload, $studentsDeletedPayload, $auth_user);
            $entrySyncService->syncNonGroupWorksForCourse($course);
        });

        return response()->json(new CourseResource($course));
    }

    public function updateStudentGrades(
        Request $request,
        TeachingCourse $course,
        TeachingCourseStudent $courseStudent,
    ): JsonResponse {
        Gate::authorize('update', $course);
        abort_unless((int) $courseStudent->teaching_course_id === (int) $course->id, 404);

        $courseActor = $this->teachingCourseActor($request->user(), $course);
        $schemaCache = [];
        $schema = $this->teachingSchemaForCourse($courseActor, $course, new TeachingService, $schemaCache);
        $twoSemesters = $course->semesterCount($schema) === 2;
        $fields = $twoSemesters ? ['sem_1_grade', 'sem_2_grade'] : ['sem_grade'];
        if ($courseActor->teaching_show_behaviour ?? true) {
            $fields = [...$fields, ...($twoSemesters ? ['behaviour_1_grade', 'behaviour_2_grade'] : ['behaviour_grade'])];
        }

        $rules = ['grades' => ['required', 'array:'.implode(',', $fields), 'min:1']];
        foreach ($fields as $field) {
            $rules["grades.{$field}"] = ['sometimes', 'nullable', 'string', 'max:50'];
        }

        $grades = $request->validate($rules)['grades'];
        $courseStudent->update($grades);

        return response()->json(['data' => $courseStudent->only(array_keys($grades))])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TeachingCourse $course)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        Gate::authorize('delete', $course);

        DB::transaction(function () use ($course): void {
            $lockedCourse = TeachingCourse::query()
                ->lockForUpdate()
                ->findOrFail($course->getKey());

            if ($lockedCourse->hasDependencies()) {
                abort(409, 'Der Kurs hat noch Abhängigkeiten und kann nicht gelöscht werden');
            }

            $lockedCourse->teachingCourseStudents()->onlyTrashed()->forceDelete();
            $lockedCourse->delete();
        });

        return response()->json(null, 204);
    }

    /**
     * @param  array<string, Collection<string, array<string, mixed>>>  $schemaCache
     * @return array<string, mixed>|null
     */
    private function teachingSchemaForCourse(
        User $courseActor,
        TeachingCourse $course,
        TeachingService $teachingService,
        array &$schemaCache
    ): ?array {
        $schemaId = trim((string) ($course->teaching_schema_id ?? ''));
        if ($schemaId === '') {
            return null;
        }

        $cacheKey = implode(':', [
            (string) $courseActor->id,
            (string) $course->schoolyear_id,
        ]);

        if (! array_key_exists($cacheKey, $schemaCache)) {
            $schemaCache[$cacheKey] = $teachingService
                ->schemasForUser($courseActor, $course->schoolyear_id)
                ->keyBy(fn (array $schema): string => (string) ($schema['id'] ?? ''));
        }

        $schema = $schemaCache[$cacheKey]->get($schemaId);

        return is_array($schema) ? Arr::only($schema, ['id', 'name', 'works', 'grading']) : null;
    }

    /**
     * @param  array<string, array<int, array{id: int, name: string}>>  $entryAreaCache
     * @return array<int, array{id: int, name: string}>
     */
    private function teachingEntryAreasForCourse(User $courseActor, TeachingCourse $course, array &$entryAreaCache): array
    {
        $cacheKey = implode(':', [
            (string) $courseActor->id,
            (string) $course->school_id,
            (string) $course->schoolyear_id,
        ]);

        if (! array_key_exists($cacheKey, $entryAreaCache)) {
            $entryAreaCache[$cacheKey] = $this->teachingEntryAreasForUser($courseActor, $course->schoolyear_id, $course->school_id);
        }

        return $entryAreaCache[$cacheKey];
    }

    /** @return array<int, array{id: int, name: string}> */
    private function teachingEntryAreasForUser(User $user, ?int $schoolyearId, ?int $schoolId): array
    {
        if (! $schoolyearId || ! $schoolId) {
            return [];
        }

        return TeachingEntryArea::query()
            ->whereBelongsTo($user)
            ->where('school_id', $schoolId)
            ->where('schoolyear_id', $schoolyearId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (TeachingEntryArea $entryArea): array => [
                'id' => (int) $entryArea->id,
                'name' => $entryArea->name,
            ])
            ->all();
    }

    private function entryAreaRuleForUser(User $user, ?int $schoolyearId): Exists
    {
        return Rule::exists((new TeachingEntryArea)->getTable(), 'id')
            ->where(fn (Builder $query) => $query
                ->where('school_id', $user->school_id)
                ->where('schoolyear_id', $schoolyearId)
                ->where('user_id', $user->id));
    }

    private function import116RuleForSchoolyear(int $schoolId, ?int $schoolyearId): Exists
    {
        return Rule::exists((new Import116)->getTable(), 'id')
            ->where(fn (Builder $query) => $query
                ->where('school_id', $schoolId)
                ->where('schoolyear_id', $schoolyearId));
    }

    private function courseRosterRules(int $schoolId, ?int $schoolyearId): array
    {
        $rules = [];

        foreach (['students', 'students_info', 'students_deleted', 'students_deleted_info'] as $key) {
            $rules[$key] = ['nullable', 'array'];
            $rules["{$key}.*.id"] = ['nullable', 'integer', 'min:1'];
            $rules["{$key}.*.user_id"] = ['nullable', 'integer', 'min:1'];
            $rules["{$key}.*.import116_id"] = ['nullable', 'integer', $this->import116RuleForSchoolyear($schoolId, $schoolyearId)];
            $rules["{$key}.*.comment"] = ['nullable', 'string', 'max:65535'];
            $rules["{$key}.*.special_information"] = ['prohibited'];
            $rules["{$key}.*.canceled_at"] = ['nullable', 'date'];
            $rules["{$key}.*.stars"] = ['nullable', 'array'];
            $rules["{$key}.*.stars.*.id"] = ['nullable', 'string', 'max:64'];
            $rules["{$key}.*.stars.*.value"] = ['nullable', 'integer', 'in:1'];
            $rules["{$key}.*.stars.*.comment"] = ['nullable', 'string', 'max:1024'];
            $rules["{$key}.*.stars.*.date"] = ['nullable', 'date'];

            foreach (['sem_1_grade', 'sem_2_grade', 'sem_grade', 'behaviour_1_grade', 'behaviour_2_grade', 'behaviour_grade'] as $grade) {
                $rules["{$key}.*.{$grade}"] = ['nullable', 'string', 'max:50'];
            }
        }

        return $rules;
    }

    private function courseRosterPayload(Request $request, array $validated, string $key): array
    {
        $detailKey = $key.'_info';
        $key = empty($request->input($detailKey)) ? $key : $detailKey;
        $payload = [];

        foreach ($request->input($key) ?? [] as $index => $row) {
            if (is_int($row) || (is_string($row) && ctype_digit($row))) {
                $payload[] = (int) $row;
            } else {
                $payload[] = $validated[$key][$index] ?? [];
            }
        }

        return $payload;
    }

    private function classHeadTeacherRuleForSchool(int $schoolId): Exists
    {
        return Rule::exists((new User)->getTable(), 'id')
            ->where(fn (Builder $query) => $query
                ->where('school_id', $schoolId)
                ->where('is_active', true)
                ->whereIn('id', User::teachers($schoolId)->select('id')));
    }

    private function usesEntryAreasForSchoolyear(?int $schoolyearId): bool
    {
        if (! $schoolyearId) {
            return false;
        }

        $schoolyear = Schoolyear::query()->find($schoolyearId, ['concerns', 'name', 'from']);

        if (! $schoolyear) {
            return false;
        }

        foreach ([$schoolyear->concerns, $schoolyear->name, $schoolyear->from] as $schoolyearLabel) {
            if (preg_match('/(?:19|20)\d{2}/', (string) $schoolyearLabel, $matches) === 1) {
                return (int) $matches[0] >= 2026;
            }
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function teachingBehaviourForSchoolyear(User $user, ?int $schoolyearId): array
    {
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
    private function teachingNotificationsForSchoolyear(User $user, ?int $schoolyearId): array
    {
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
     * @return array<string, bool>
     */
    private function teachingStudentGradeColumnsForCourse(TeachingCourse $course): array
    {
        $gradeVisibility = [
            'show_semester_grade' => (bool) ($course->teaching_student_grade_columns['show_semester_grade'] ?? true),
            'show_behaviour_grade' => (bool) ($course->teaching_student_grade_columns['show_behaviour_grade'] ?? true),
            'show_points_progress' => (bool) ($course->teaching_student_grade_columns['show_points_progress'] ?? false),
            'show_stars' => (bool) ($course->teaching_student_grade_columns['show_stars'] ?? true),
        ];

        return $gradeVisibility;
    }

    private function serializeCourseStudent(
        TeachingCourseStudent $courseStudent,
        TeachingCourse $course,
        Collection $studentsById,
        Collection $importsById,
        Collection $classImportsByUserId,
        Request $request,
        array $removalReasons = [],
        ?array $identityClasses = null,
        bool $showStudentAge = false,
        bool $showStudentLastLogin = false,
    ): ?array {
        if ($courseStudent->import116_id && ! $importsById->has((int) $courseStudent->import116_id)) {
            return null;
        }

        $source = $this->courseStudentPayloadSource($courseStudent, $studentsById, $importsById);
        $import = $courseStudent->import116_id
            ? $importsById->get((int) $courseStudent->import116_id)
            : null;

        if ($source === 'user') {
            $student = $studentsById->get((int) $courseStudent->user_id);
            if (! $student || (int) $student->school_id !== (int) $course->school_id) {
                return null;
            }

            $payload = (new StudentResource($student))->toArray($request);
        } else {
            if (! $import) {
                return null;
            }

            $payload = [
                'id' => $import->id,
                'first_name' => $import->first_name,
                'last_name' => $import->last_name,
                'email' => $import->email,
                'email_is_placeholder' => false,
                'schoolclass' => $import->class,
                'class' => $import->class,
            ];
        }

        $activityUser = app(TeachingCourseStudentActivity::class)->resolve($courseStudent, $course);
        $payload['is_active'] = $activityUser?->is_active === null ? null : (bool) $activityUser->is_active;
        if ($source === 'import') {
            $payload['resolved_user_id'] = $activityUser?->id;
        }

        $payload['sex'] = $payload['sex'] ?? $import?->sex;
        $classImport = $import ?? ($source === 'user' ? $classImportsByUserId->get((int) $courseStudent->user_id) : null);
        if ($classImport && trim((string) $classImport->class) !== '') {
            $payload['schoolclass'] = $classImport->class;
            $payload['class'] = $classImport->class;
        }

        $mayReadDetails = app(TeachingCourseService::class)->mayReadRosterIdentityDetails($course, $classImport, $identityClasses);
        if (! $mayReadDetails) {
            unset($payload['email'], $payload['phone']);
        }

        if ($showStudentAge && $mayReadDetails) {
            $payload['birth_date'] = $import?->birth_date?->format('Y-m-d');
            $payload['age'] = $import?->birth_date?->age;
        }

        if ($showStudentLastLogin && $mayReadDetails) {
            $payload['login_at'] = StudentResource::formatLoginAt($activityUser?->login_at);
        } else {
            unset($payload['login_at']);
        }

        $resolvedId = $source === 'user'
            ? (int) $courseStudent->user_id
            : (int) $courseStudent->import116_id;
        if (! $resolvedId) {
            return null;
        }

        $payload['id'] = $resolvedId;
        $payload['course_student_id'] = $courseStudent->id;
        $payload['user_id'] = $source === 'user' ? $courseStudent->user_id : null;
        $payload['import116_id'] = $courseStudent->import116_id;
        $payload['comment'] = $courseStudent->comment;
        $payload['has_special_information'] = $courseStudent->hasSpecialInformation();
        $payload['sem_1_grade'] = $courseStudent->sem_1_grade;
        $payload['sem_2_grade'] = $courseStudent->sem_2_grade;
        $payload['sem_grade'] = $courseStudent->sem_grade;
        $payload['behaviour_1_grade'] = $courseStudent->behaviour_1_grade;
        $payload['behaviour_2_grade'] = $courseStudent->behaviour_2_grade;
        $payload['behaviour_grade'] = $courseStudent->behaviour_grade;
        $payload['stars'] = $courseStudent->stars ?? [];
        $payload['canceled_at'] = $courseStudent->canceled_at?->toDateTimeString();

        $studentKey = $payload['user_id']
            ? 'u:'.$payload['user_id']
            : ($payload['import116_id'] ? 'i:'.$payload['import116_id'] : null);
        $removalReasonCode = $studentKey ? ($removalReasons[$studentKey] ?? null) : null;

        $payload['is_removable'] = $removalReasonCode === null;
        $payload['remove_block_reason'] = $this->translateRemovalReasonCode($removalReasonCode);

        return $payload;
    }

    private function courseStudentPayloadSource(
        TeachingCourseStudent $courseStudent,
        Collection $studentsById,
        Collection $importsById
    ): string {
        if (! $courseStudent->user_id) {
            return 'import';
        }

        if (! $courseStudent->import116_id) {
            return 'user';
        }

        $student = $studentsById->get((int) $courseStudent->user_id);
        $import = $importsById->get((int) $courseStudent->import116_id);

        if ($student && $import && ! $this->studentReferencesMatch($student, $import)) {
            return 'import';
        }

        return 'user';
    }

    private function studentReferencesMatch(User $student, Import116 $import): bool
    {
        if ((int) ($import->user_id ?? 0) === (int) $student->id) {
            return true;
        }

        $studentEmail = $this->normalizedStudentReferenceValue($student->email ?? null);
        $importEmail = $this->normalizedStudentReferenceValue($import->email ?? null);

        if ($studentEmail !== '' && $importEmail !== '') {
            return $studentEmail === $importEmail;
        }

        $studentFirstName = $this->normalizedStudentReferenceValue($student->first_name ?? null);
        $studentLastName = $this->normalizedStudentReferenceValue($student->last_name ?? null);
        $importFirstName = $this->normalizedStudentReferenceValue($import->first_name ?? null);
        $importLastName = $this->normalizedStudentReferenceValue($import->last_name ?? null);

        if ($studentFirstName === '' || $studentLastName === '' || $importFirstName === '' || $importLastName === '') {
            return false;
        }

        if ($studentFirstName !== $importFirstName || $studentLastName !== $importLastName) {
            return false;
        }

        $studentClass = $this->normalizedStudentReferenceValue($student->schoolclass ?? null);
        $importClass = $this->normalizedStudentReferenceValue($import->class ?? null);

        return $studentClass === '' || $importClass === '' || $studentClass === $importClass;
    }

    private function normalizedStudentReferenceValue(mixed $value): string
    {
        return Str::lower(trim((string) $value));
    }

    private function translateRemovalReasonCode(?string $reasonCode): ?string
    {
        if (! $reasonCode) {
            return null;
        }

        return match ($reasonCode) {
            'course_student_data' => 'Entfernen nicht möglich: Beim Schüler sind bereits Kursdaten erfasst.',
            'dependent_records' => 'Entfernen nicht möglich: Es gibt bereits abhängige Einträge in anderen Kurs-Tabellen.',
            default => 'Entfernen nicht möglich: Für diesen Schüler bestehen bereits Abhängigkeiten.',
        };
    }
}

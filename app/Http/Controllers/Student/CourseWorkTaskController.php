<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\SchoolTool;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryDefinition;
use App\Models\User;
use App\Services\ParentStudentAccessService;
use App\Services\PdfTableGenerator;
use App\Services\TeachingCourseStudentEntryService;
use App\Services\TeachingFileRollback;
use App\Services\TeachingWorkGroupRoster;
use App\Services\TeachingWorkMarkdownImport;
use App\Services\TeachingWorkPortalReopening;
use App\Services\TeachingWorkStudentDistribution;
use App\Services\TeachingWorkSubmissions;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\LaravelPdf\Facades\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CourseWorkTaskController extends Controller
{
    public function index(Request $request, int $courseId, ParentStudentAccessService $access, TeachingWorkStudentDistribution $distribution,
        TeachingCourseStudentEntryService $entryService, TeachingWorkMarkdownImport $importer, TeachingWorkGroupRoster $groupRoster): JsonResponse
    {
        $student = $access->currentStudent();
        abort_unless($student, 403);
        $course = $this->authorizedCourse($courseId, $student);
        $ownStudentView = $access->authenticatedStudent()?->is($student) === true;
        if ($request->query('view') === 'deadlines') {
            return $this->deadlineSnapshot($request, $course, $student, $distribution, $ownStudentView);
        }

        $works = $course->teachingCourseWorks()->orderByDesc('date_for_all_groups')->get();
        $entries = $course->teachingCourseStudentEntries()->where('user_id', $student->id)
            ->whereIn('teaching_course_work_id', $works->filter->gradesVisibleToStudents()->modelKeys())
            ->orderBy('date')->orderBy('id')->get(['id', 'teaching_course_id', 'teaching_course_work_id', 'user_id', 'type', 'grade'])
            ->keyBy('teaching_course_work_id');
        $definitions = $entries->isNotEmpty()
            ? $entryService->entryDefinitionsForCourse($course->user ?: $student, $course)->keyBy('short_name')
            : collect();
        $tasks = $works->map(function (TeachingCourseWork $work) use ($course, $student, $distribution, $entries, $definitions, $importer, $groupRoster, $ownStudentView): ?array {
            $task = $distribution->taskForStudent($work->setRelation('teachingCourse', $course), $student);
            if ($task === null) {
                return null;
            }
            if ($ownStudentView && $work->is_group_work) {
                $task['is_group_work'] = true;
                $task['group_overview_version'] = $this->groupOverviewVersion($work);
                $task['group_overview'] = $this->groupOverview($work, $student, $task['status'] ?? 'released', $groupRoster);
            }
            $entry = $entries->get($work->id);
            if (! $entry?->setRelation('teachingCourseWork', $work)->visibleInStudentResults()) {
                return $task;
            }
            $result = $this->taskResult($work, $entry, $definitions->get($entry->type), $task['grading_points'] ?? null, $importer);

            return $result === null ? $task : $task + ['result' => $result];
        })
            ->filter()->values();

        $response = response()->json(['tasks' => $tasks])->header('Cache-Control', 'private, no-store');
        if ($ownStudentView) {
            $response->header('X-Schooltool-Deadline-Channel', 'user.'.$student->id);
        }

        return $response;
    }

    public function groupsPdf(int $courseId, TeachingCourseWork $course_work, ParentStudentAccessService $access,
        TeachingWorkStudentDistribution $distribution, TeachingWorkGroupRoster $groupRoster, PdfTableGenerator $pdf): Responsable
    {
        $student = $access->authenticatedStudent();
        abort_unless($student && $course_work->is_group_work, 404);
        $course = $this->authorizedCourse($courseId, $student);
        abort_unless((int) $course_work->teaching_course_id === $courseId, 404);
        $task = $distribution->taskForStudent($course_work->setRelation('teachingCourse', $course), $student);
        abort_unless($task, 404);
        $group = $this->groupOverview($course_work, $student, $task['status'] ?? 'released', $groupRoster);
        abort_unless($group, 404);

        return $pdf->generate([
            'title' => trim((string) $course_work->title) ?: 'Gruppenarbeit',
            'subtitle' => 'Meine Gruppe · '.$course->title,
            'user_name' => $student->full_name,
            'print_date_time' => now('Europe/Vienna')->format('d.m.Y · H:i'),
            'metadata' => [
                'Art' => 'Gruppenarbeit',
                'Durchführung' => $group['date'] ? CarbonImmutable::parse($group['date'])->format('d.m.Y') : '—',
                'Endgültige Abgabefrist' => $course_work->finalDeadlineLabel() ?? '—',
            ],
            'columns' => [
                ['key' => 'group', 'label' => 'Gruppe', 'width' => '34%'],
                ['key' => 'members', 'label' => 'Gruppenmitglieder', 'width' => '66%'],
            ],
            'rows' => array_map(fn (array $members): array => ['group' => $group['name'], 'members' => $members],
                array_chunk($group['members'], 12)),
        ])->download((Str::slug((string) $course_work->title) ?: 'gruppenarbeit').'-meine-gruppe.pdf')
            ->headers(['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** @return array{name: string, date: ?string, members: list<string>}|null */
    private function groupOverview(TeachingCourseWork $work, User $student, string $status, TeachingWorkGroupRoster $groupRoster): ?array
    {
        if (! in_array($status, ['manual', 'released', 'email_delivery', 'ended'], true)) {
            return null;
        }

        ['active' => $names, 'source_ids' => $sourceIds] = $groupRoster->forCourse($work->teachingCourse);
        $studentKey = "user:{$student->id}";
        $overview = null;
        foreach ($work->groups ?? [] as $index => $group) {
            $members = $groupRoster->members($group, $sourceIds, $names);
            if (! isset($members[$studentKey])) {
                continue;
            }
            if ($overview !== null) {
                return null;
            }
            natcasesort($members);
            $overview = [
                'name' => trim((string) ($group['name'] ?? '')) ?: 'Gruppe '.($index + 1),
                'date' => $group['date'] ?? $work->date_for_all_groups?->format('Y-m-d'),
                'members' => array_values($members),
            ];
        }

        return $overview;
    }

    private function groupOverviewVersion(TeachingCourseWork $work): string
    {
        return hash('sha256', serialize(array_map(
            fn (array $group): array => array_intersect_key($group, ['name' => true, 'date' => true, 'student_ids' => true]),
            $work->groups ?? [],
        )));
    }

    /** @return array{points: ?float, maximum_points: ?float, grade: ?string, comment: ?string, evaluation_pdf: ?array{name: string, sha256: string}}|null */
    private function taskResult(TeachingCourseWork $work, TeachingCourseStudentEntry $entry, ?TeachingEntryDefinition $definition,
        ?float $maximumPoints, TeachingWorkMarkdownImport $importer): ?array
    {
        if ($definition && $definition->category !== 'Benotung') {
            return null;
        }

        ['comment' => $comment, 'points' => $earnedPoints, 'evaluation_pdf' => $pdf] = $work->resultDetailsForStudent((int) $entry->user_id);
        if ($pdf !== null && (! is_string($pdf['name']) || ! is_string($pdf['sha256'])
            || ! $importer->studentPdfAvailable($work, (int) $entry->user_id, $pdf['sha256']))) {
            $pdf = null;
        }
        $grade = filled($entry->grade) ? $entry->grade : null;
        $numericGrade = str_replace(',', '.', trim($grade ?? ''));
        $pointScale = ($definition?->properties_mode === 'points' || ($definition === null && $maximumPoints !== null))
            && is_numeric($numericGrade) && is_finite((float) $numericGrade);
        $points = $pointScale ? (float) $numericGrade : ($grade === null ? $earnedPoints : null);
        if ($grade === null && $points === null && blank($comment) && $pdf === null) {
            return null;
        }

        return ['points' => $points, 'maximum_points' => $pointScale ? $maximumPoints : null,
            'grade' => $pointScale ? null : $grade, 'comment' => $comment, 'evaluation_pdf' => $pdf];
    }

    private function deadlineSnapshot(Request $request, TeachingCourse $course, User $student, TeachingWorkStudentDistribution $distribution,
        bool $ownStudentView): JsonResponse
    {
        $works = $course->teachingCourseWorks()
            ->where(fn (Builder $query) => $query->whereJsonContains('status->student_distribution->student_ids', (int) $student->id)
                ->orWhereJsonContains('status->student_distribution->ended_email_student_ids', (int) $student->id)
                ->orWhereJsonContains('status->automation_enabled', false)
                ->orWhereRaw("JSON_CONTAINS(JSON_EXTRACT(status, '$.assignment_mail.batches.*.recipients[*].student_id'), ?)", [(string) (int) $student->id]))
            ->orderBy('id')
            ->select(['id', 'teaching_course_id', 'title', 'date_for_all_groups', 'finish_until_date', 'finish_until_time', 'groups', 'is_group_work'])
            ->selectRaw(<<<'SQL'
                (
                    COALESCE(JSON_LENGTH(NULLIF(JSON_EXTRACT(status, '$.multiple_choice_tests'), CAST('null' AS JSON))), 0) > 0
                    OR COALESCE(JSON_LENGTH(NULLIF(JSON_EXTRACT(status, '$.assignment_mail.batches'), CAST('null' AS JSON))), 0) > 0
                ) AS has_digital_assignment,
                JSON_OBJECT(
                    'automation_enabled', JSON_EXTRACT(status, '$.automation_enabled'),
                    'submission_method', JSON_EXTRACT(status, '$.submission_method'),
                    'portal_submissions', IF(is_group_work, JSON_EXTRACT(status, '$.portal_submissions'), NULL),
                    'portal_submission_reopenings', JSON_EXTRACT(status, '$.portal_submission_reopenings'),
                    'student_distribution', JSON_OBJECT(
                        'student_ids', JSON_EXTRACT(status, '$.student_distribution.student_ids'),
                        'ended_email_student_ids', JSON_EXTRACT(status, '$.student_distribution.ended_email_student_ids'),
                        'prepared_at', JSON_EXTRACT(status, '$.student_distribution.prepared_at'),
                        'published_at', JSON_EXTRACT(status, '$.student_distribution.published_at'),
                        'withdrawn_at', JSON_EXTRACT(status, '$.student_distribution.withdrawn_at'),
                        'deleted_at', JSON_EXTRACT(status, '$.student_distribution.deleted_at'),
                        'ended_at', JSON_EXTRACT(status, '$.student_distribution.ended_at')
                    )
                ) AS status
                SQL)
            ->selectRaw(<<<'SQL'
                (SELECT JSON_ARRAYAGG(recipient.accepted_at)
                 FROM JSON_TABLE(teaching_course_works.status, '$.assignment_mail.batches.*' COLUMNS (
                     transport VARCHAR(16) PATH '$.transport',
                     withdrawn_at VARCHAR(40) PATH '$.withdrawn_at',
                     NESTED PATH '$.recipients[*]' COLUMNS (
                         student_id BIGINT PATH '$.student_id', state VARCHAR(16) PATH '$.state', accepted_at VARCHAR(40) PATH '$.accepted_at'
                     )
                 )) AS recipient
                 WHERE recipient.transport = 'postmark' AND recipient.withdrawn_at IS NULL
                     AND recipient.student_id = ? AND recipient.state = 'accepted' AND recipient.accepted_at IS NOT NULL
                ) AS accepted_submission_times
                SQL, [$student->id])
            ->get();

        // Use the saved values, including changes made within the same timestamp second.
        $version = hash('sha256', serialize([$course->id, $student->id, $works->map->getAttributes()->all()]));
        $data = ['version' => $version];
        if ($request->query('version') !== $version) {
            $data['tasks'] = $works->map(function (TeachingCourseWork $work) use ($course, $student, $distribution, $ownStudentView): ?array {
                $task = $distribution->deadlineSummaryForStudent($work->setRelation('teachingCourse', $course), $student);
                if ($task !== null && $ownStudentView && $work->is_group_work) {
                    $task['group_overview_version'] = $this->groupOverviewVersion($work);
                }

                return $task;
            })->filter()->values();
        }

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function start(int $courseId, TeachingCourseWork $course_work, ParentStudentAccessService $access, TeachingWorkStudentDistribution $distribution): JsonResponse
    {
        $student = $access->authenticatedStudent();
        abort_unless($student && $access->currentStudent()?->is($student), 403);
        $course = $this->authorizedCourse($courseId, $student);
        DB::transaction(function () use ($course, $course_work, $student, $distribution): void {
            $work = $course->teachingCourseWorks()->lockForUpdate()->findOrFail($course_work->id);
            $work->assertStudentReleaseOpen();
            abort_unless($distribution->studentTaskStatus($work, $student) === 'released', 404);
            abort_if(TeachingWorkSubmissions::expired($work), 409, 'Die Abgabefrist ist abgelaufen.');
            $started = $work->status['portal_started_student_ids'] ?? [];
            if (! in_array((int) $student->id, $started, true)) {
                $work->update(['status' => [...$work->status, 'portal_started_student_ids' => [...$started, (int) $student->id]]]);
            }
        }, 3);

        return response()->json(['started' => true])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request, int $courseId, TeachingCourseWork $course_work, ParentStudentAccessService $access,
        TeachingWorkStudentDistribution $distribution, TeachingWorkSubmissions $submissions,
        TeachingWorkPortalReopening $reopening, TeachingFileRollback $fileRollback, ?string $fileId = null): JsonResponse
    {
        $student = $access->authenticatedStudent();
        abort_unless($student, 403);
        $course = $this->authorizedCourse($courseId, $student);
        abort_unless((int) $course_work->teaching_course_id === $courseId, 404);
        $prepared = null;
        if ($fileId === null) {
            $upload = $request->validate(['file' => ['required', 'file', 'max:'.TeachingWorkSubmissions::MAX_FILE_KIB]])['file'];
            $work = $course->teachingCourseWorks()->findOrFail($course_work->id);
            $work->setRelation('teachingCourse', $course);
            $this->assertPortalSubmissionOpen($work, $student, $distribution, $reopening);
            $prepared = $submissions->prepareUpload($work, $student, $upload);
        }

        $staged = $prepared['staged'] ?? null;
        $tracked = false;
        try {
            [$receipts, $adopted] = $fileRollback->transaction(function () use ($course, $course_work, $student, $distribution, $submissions, $reopening, $fileId, $prepared, $staged, $fileRollback, &$tracked): array {
                if ($staged !== null) {
                    $fileRollback->track($staged['disk'], $staged['path']);
                    $tracked = true;
                }
                $work = $course->teachingCourseWorks()->lockForUpdate()->findOrFail($course_work->id);
                $work->setRelation('teachingCourse', $course);
                $group = $this->assertPortalSubmissionOpen($work, $student, $distribution, $reopening, $fileId === null);
                $adopted = false;
                if ($prepared !== null) {
                    $adopted = $submissions->recordUpload($work, $student, $prepared, $group['key'] ?? null);
                } elseif ($fileId !== null) {
                    $submissions->withdraw($work, $student, $fileId);
                }

                return [TeachingWorkSubmissions::receipts($work, $student), $adopted];
            });
        } catch (Throwable $exception) {
            if ($staged !== null && ! $tracked) {
                TeachingWorkSubmissions::cleanupUncommittedFile($staged['disk'], $staged['path']);
            }
            throw $exception;
        }
        if ($staged !== null && ! $adopted) {
            TeachingWorkSubmissions::cleanupUncommittedFile($staged['disk'], $staged['path']);
        }

        return response()->json(['files' => $receipts])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{key:string,members:list<int>}|null */
    private function assertPortalSubmissionOpen(TeachingCourseWork $work, User $student,
        TeachingWorkStudentDistribution $distribution, TeachingWorkPortalReopening $reopening, bool $upload = true): ?array
    {
        $status = $distribution->studentTaskStatus($work, $student);
        abort_unless($status !== null, 404);
        $personal = $reopening->deadlineFor($work, $student, $status);
        if ($personal === null) {
            $work->assertStudentReleaseOpen();
            abort_unless(in_array($status, TeachingWorkSubmissions::OPEN_TASK_STATUSES, true), 409, 'Die Aufgabe ist derzeit nicht freigegeben.');
        }
        abort_unless((TeachingWorkSubmissions::method($work)['channel'] ?? null) === 'portal', 409, 'Für diese Aufgabe ist keine Abgabe im Schülerbereich vorgesehen.');
        abort_if($personal?->isPast() ?? TeachingWorkSubmissions::expired($work), 409, 'Die Abgabefrist ist abgelaufen.');
        if (! $work->is_group_work) {
            return null;
        }

        $group = $distribution->portalSubmissionGroups($work)[(int) $student->id] ?? null;
        abort_if($group === null, 409, 'Dir ist keine eindeutige Gruppe für diese Arbeit zugeordnet.');
        abort_unless($upload, 409, 'Eine Gruppenabgabe kann nur nach Rücksprache mit der Lehrkraft geändert werden.');
        $receipts = TeachingWorkSubmissions::groupReceipts($work, $group['members'], $group['key']);
        abort_if(TeachingWorkSubmissions::groupHasSubmitted($receipts)
            && ($personal === null || ! $reopening->allowsAnotherGroupSubmission($work, $student, $group['key'], $receipts)),
            409, 'Deine Gruppe hat bereits abgegeben.');

        return $group;
    }

    public function download(int $courseId, TeachingCourseWork $course_work, string $fileId, ParentStudentAccessService $access, TeachingWorkStudentDistribution $distribution): StreamedResponse
    {
        $student = $access->currentStudent();
        abort_unless($student, 403);
        $this->authorizedCourse($courseId, $student);
        abort_unless((int) $course_work->teaching_course_id === $courseId && $distribution->visibleTo($course_work, $student), 404);
        if ($fileId === 'deadline') {
            abort_if(empty($course_work->status['student_distribution']['file_ids']), 404);
            $pdf = base64_decode(Pdf::view('pdfs.teachingExercise', [
                'title' => $course_work->title,
                'label' => 'Fristenblatt',
                'course' => $course_work->teachingCourse->title,
                'html' => '',
                'deadlineLabel' => $course_work->finalDeadlineLabel() ?? 'Derzeit ist keine Abgabefrist festgelegt.',
            ])->format('a4')->base64(), true);
            abort_unless(is_string($pdf) && str_starts_with($pdf, '%PDF-'), 500);

            return response()->streamDownload(static function () use ($pdf): void {
                echo $pdf;
            }, 'Fristenblatt.pdf', ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        $file = collect($course_work->status['student_task_files'] ?? [])->firstWhere('id', $fileId);
        abort_unless($file && in_array($fileId, $course_work->status['student_distribution']['file_ids'] ?? [], true)
            && ($file['storage_disk'] ?? null) === 'local' && Storage::disk('local')->exists($file['file_path']), 404);

        $stream = Storage::disk('local')->readStream($file['file_path']);
        abort_unless(is_resource($stream), 404);

        return response()->streamDownload(function () use ($stream): void {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false) {
                        throw new RuntimeException('Das Aufgaben-PDF konnte nicht gelesen werden.');
                    }
                    echo $chunk;
                }
            } finally {
                fclose($stream);
            }
        }, $file['name'], ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function authorizedCourse(int $courseId, User $student): TeachingCourse
    {
        $yearId = SchoolTool::where('school_id', $student->school_id)->value('active_schoolyear_id') ?? $student->schoolyear_id;
        $course = TeachingCourse::query()->where('school_id', $student->school_id)->where('schoolyear_id', $yearId)->findOrFail($courseId);
        abort_unless($course->teachingCourseStudents()->whereNull('canceled_at')->forStudentAccount($student, $course->schoolyear_id)->exists(), 403);

        return $course;
    }
}

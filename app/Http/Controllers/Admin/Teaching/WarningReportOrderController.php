<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Services\TeachingCourseEvaluationService;
use App\Services\TeachingCourseStudentActivity;
use App\Services\TeachingCourseStudentEntryNotificationService;
use App\Services\TeachingCourseStudentEntryService;
use App\Services\TeachingStudentFiles;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

class WarningReportOrderController extends Controller
{
    public function preview(Request $request): JsonResponse
    {
        return $this->order($request, false);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->order($request, true);
    }

    private function order(Request $request, bool $save): JsonResponse
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($actor, 403);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'school_id' => ['required', 'integer'],
            'schoolyear_id' => ['required', 'integer'],
            'semester' => ['required', 'integer', 'in:1,2'],
            'date' => ['required', 'date_format:Y-m-d'],
            'cases' => ['required', 'array', 'min:1'],
            'cases.*' => ['required', 'array:course_id,membership_id,user_id'],
            'cases.*.course_id' => ['required', 'integer'],
            'cases.*.membership_id' => ['required', 'integer', 'distinct'],
            'cases.*.user_id' => ['required', 'integer'],
            'confirmation' => [$save ? 'required' : 'prohibited', 'string', 'size:64'],
        ]);
        abort_unless((int) $actor->school_id === (int) $data['school_id'] && (int) $actor->schoolyear_id === (int) $data['schoolyear_id'], 403);

        $result = DB::transaction(function () use ($data, $actor, $save): array {
            $cases = [];
            $newEntries = [];
            foreach (collect($data['cases'])->groupBy('course_id')->sortKeys(SORT_NUMERIC) as $courseId => $selected) {
                $course = TeachingCourse::query()->lockForUpdate()->findOrFail($courseId);
                Gate::authorize('update', $course);
                $this->authorizeTeachingCourseAccess($course, $actor);
                $definition = app(TeachingCourseStudentEntryService::class)->entryDefinitionsForCourse($this->teachingCourseActor($actor, $course), $course)->firstWhere('short_name', 'FW');
                abort_unless($definition?->sokratesEarlyWarning() === 'Frühwarnung: Mahnung', 422, 'Die Mahnung ist für diesen Kurs nicht eingerichtet.');
                $year = $course->schoolyear;
                abort_unless($year && $year->from && $year->until && $year->from <= $data['date'] && $year->until >= $data['date'], 422, 'Der Stichtag liegt außerhalb des Schuljahres.');
                $reports = null;
                $seen = [];
                $singleSemester = $course->semesterCount() === 1;
                $semester = $singleSemester ? 1 : (int) $data['semester'];
                $field = $singleSemester ? 'sem_grade' : "sem_{$semester}_grade";
                foreach ($selected->sortBy('membership_id', SORT_NUMERIC) as $case) {
                    $membership = $course->teachingCourseStudents()->whereNull('canceled_at')->lockForUpdate()->findOrFail($case['membership_id']);
                    $user = app(TeachingCourseStudentActivity::class)->resolve($membership, $course);
                    abort_unless($user && (int) $user->id === (int) $case['user_id'], 409, 'Die Schülerzuordnung hat sich geändert.');
                    $this->authorizeTeachingCourseStudent($course, $user);
                    abort_if(isset($seen[$user->id]), 422, 'Eine Person ist im selben Kurs mehrfach ausgewählt.');
                    $seen[$user->id] = true;
                    $entry = TeachingCourseStudentEntry::query()->where('teaching_course_id', $course->id)
                        ->where('user_id', $user->id)->where('type', 'FW')->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'course_work'))
                        ->lockForUpdate()->get();
                    $replay = $save && $entry->count() === 1 && ($entry->first()->status['warning_report_order'] ?? null) === $data['confirmation'];
                    abort_if($entry->isNotEmpty() && ! $replay, 409, 'Für einen ausgewählten Fall ist bereits eine Mahnung erfasst.');
                    if (! $replay) {
                        abort_unless($this->isNegative($course, $membership, $semester, $field, $reports), 409, 'Die negative Beurteilung ist nicht mehr bestätigt.');
                        $this->requireEmptyWarningFolder($course, $user->id);
                        $newEntries[] = ['user_id' => $user->id, 'teaching_course_id' => $course->id];
                    }
                    $contacts = app(TeachingCourseStudentEntryNotificationService::class);
                    $class = ($membership->import116 ?? $contacts->recipientImport($course, $user))?->class ?: $user->schoolclass;
                    abort_unless(filled($class) && filled($user->first_name) && filled($user->last_name) && filled($course->title), 422, 'Person, Klasse oder Kurs ist unvollständig.');
                    $cases[] = [
                        'student' => $user->only('first_name', 'last_name'), 'studentAccountId' => $user->id,
                        'course' => $course->only('id', 'school_id', 'title', 'classes'), 'membershipId' => $membership->id,
                        'studentClass' => $class, 'school' => $course->school->long_name, 'schoolyear' => $year->name,
                        'date' => $data['date'], 'warning' => 'Frühwarnung: Mahnung',
                        'recipients' => $contacts->eduflowRecipients($course, $user, $actor),
                    ];
                }
            }
            $signature = hash_hmac('sha256', json_encode([$actor->id, $data['request_id'], (int) $data['semester'], $cases], JSON_THROW_ON_ERROR), config('app.key'));
            if ($save) {
                abort_unless(hash_equals($signature, $data['confirmation']), 409, 'Die Vorschau hat sich geändert. Bitte neu prüfen.');
                foreach ($newEntries as $attributes) {
                    TeachingCourseStudentEntry::create([...$attributes, 'date' => $data['date'], 'type' => 'FW', 'source' => 'manual',
                        'status' => ['warning_report_order' => $signature]]);
                }
            }

            return ['cases' => $cases, 'confirmation' => $signature];
        }, 3);

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    private function isNegative(TeachingCourse $course, TeachingCourseStudent $membership, int $semester, string $field, ?Collection &$reports): bool
    {
        $entered = trim((string) $membership->{$field});
        if ($entered !== '') {
            return preg_match('/^5(?:[.,]0+)?$/D', $entered) || mb_strtolower($entered) === 'nicht genügend';
        }
        $reports ??= collect(app(TeachingCourseEvaluationService::class)->report($course, $semester)['students'])->keyBy('course_student_id');
        $evaluation = $reports->get($membership->id)['semesters'][0] ?? [];

        return ($evaluation['status'] ?? null) === 'complete' && is_numeric($evaluation['result']) && round($evaluation['result']) === 5.0;
    }

    private function requireEmptyWarningFolder(TeachingCourse $course, int $userId): void
    {
        $directory = TeachingStudentFiles::directWarningDirectory($course->school_id, $userId, $course->id, 'mahnungen');
        try {
            $files = Storage::disk(TeachingWorkSubmissions::OVH_DISK)->getDriver()->listContents($directory, false)->toArray();
        } catch (Throwable) {
            abort(503, 'Die Belegablage ist nicht prüfbar.');
        }
        foreach ($files as $file) {
            abort_if($file->isFile(), 409, 'Im Mahnungsordner liegt bereits eine Datei. Bitte den Fall prüfen.');
        }
    }
}

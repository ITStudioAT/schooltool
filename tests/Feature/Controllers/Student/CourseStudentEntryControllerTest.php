<?php

use App\Models\Import116;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentCategoryEvaluation;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\TeachingSchema;
use App\Models\User;
use App\Services\TeachingCourseEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('student evaluation PDF access requires its course school active year enrollment and work entry', function (string $case) {
    Storage::fake('local');
    $sha = str_repeat('a', 64);
    $path = "teaching/work_evaluations/{$this->school->id}/8/{$sha}.pdf";
    Storage::disk('local')->put($path, '%PDF-1.4 personal');
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'type' => 'TW', 'groups' => [], 'status' => ['evaluation_pdfs' => [
        ['student_id' => $this->student->id, 'name' => 'personal.pdf', 'sha256' => $sha, 'file_path' => $path, 'storage_disk' => 'local', 'origin' => 'evaluation_import'],
    ]]]);
    if ($case !== 'missing entry') {
        TeachingCourseStudentEntry::create(['teaching_course_id' => $this->course->id, 'teaching_course_work_id' => $work->id, 'user_id' => $this->student->id, 'type' => 'TW', 'source' => 'course_work']);
    }
    $courseId = $this->course->id;
    if ($case === 'wrong route course') {
        $courseId++;
    } elseif ($case === 'foreign school') {
        $this->course->update(['school_id' => School::factory()->create()->id]);
    } elseif ($case === 'inactive year') {
        $this->course->update(['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id]);
    } elseif ($case === 'canceled enrollment') {
        $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['canceled_at' => now()]);
    }
    $this->actingAs($this->student);
    $this->get("/api/homepage/student/courses/{$courseId}/works/{$work->id}/evaluations/{$sha}")->assertForbidden();
})->with(['missing entry', 'wrong route course', 'foreign school', 'inactive year', 'canceled enrollment']);

test('student work evaluation PDFs expose only the personal current report and deny overall foreign and obsolete PDFs', function () {
    Storage::fake('local');
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'type' => 'TW', 'title' => 'Übung', 'groups' => []]);
    TeachingCourseStudentEntry::create(['teaching_course_id' => $this->course->id, 'teaching_course_work_id' => $work->id, 'user_id' => $this->student->id, 'type' => 'TW', 'grade' => '4.5', 'source' => 'course_work']);
    $attachments = [];
    foreach ([null, $this->student->id, $this->peer->id] as $index => $studentId) {
        $content = '%PDF-1.4 report '.$index;
        $sha = hash('sha256', $content);
        $path = "teaching/work_evaluations/{$this->school->id}/{$work->id}/{$sha}.pdf";
        Storage::disk('local')->put($path, $content);
        $attachments[] = ['name' => "report-{$index}.pdf", 'sha256' => $sha, 'file_path' => $path, 'storage_disk' => 'local', 'student_id' => $studentId, 'origin' => 'evaluation_import'];
    }
    $work->update(['status' => ['evaluation_pdfs' => $attachments]]);
    $base = "/api/homepage/student/courses/{$this->course->id}/works/{$work->id}/evaluations/";
    $this->actingAs($this->student);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}/entries")->assertOk()
        ->assertJsonPath('entries.0.work.evaluation_pdf.sha256', $attachments[1]['sha256'])
        ->assertJsonMissing(['sha256' => $attachments[0]['sha256']])->assertJsonMissing(['sha256' => $attachments[2]['sha256']]);
    $response = $this->get($base.$attachments[1]['sha256'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toBe('%PDF-1.4 report 1');
    $this->get($base.$attachments[0]['sha256'])->assertNotFound();
    $this->get($base.$attachments[2]['sha256'])->assertNotFound();
    $current = $attachments[1];
    $current['sha256'] = hash('sha256', '%PDF-1.4 new report');
    $current['file_path'] = "teaching/work_evaluations/{$this->school->id}/{$work->id}/{$current['sha256']}.pdf";
    Storage::disk('local')->put($current['file_path'], '%PDF-1.4 new report');
    $work->update(['status' => ['evaluation_pdfs' => [$attachments[0], $current, $attachments[2]]]]);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}/entries")->assertOk()->assertJsonPath('entries.0.work.evaluation_pdf.sha256', $current['sha256']);
    $this->get($base.$current['sha256'])->assertOk();
    $this->get($base.$attachments[1]['sha256'])->assertNotFound();
    $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['canceled_at' => now()]);
    $this->get($base.$current['sha256'])->assertForbidden();
});

test('releasing and hiding work results controls grades personal PDFs and reversible course notices', function (): void {
    enableSchoolToolModuleForTests($this->school, 'teaching');
    Storage::fake('local');
    Http::preventStrayRequests();
    Mail::fake();
    $content = '%PDF-1.4 own evaluation';
    $sha = hash('sha256', $content);
    $filePath = "teaching/work_evaluations/{$this->school->id}/80/{$sha}.pdf";
    Storage::disk('local')->put($filePath, $content);
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'title' => 'Quartett', 'type' => 'TW',
        'groups' => [['student_ids' => [$this->student->id], 'comment' => 'Persönliche Rückmeldung']], 'status' => [
            'grade_visibility' => ['visible' => false], 'automation_enabled' => false,
            'evaluation_pdfs' => [['student_id' => $this->student->id, 'sha256' => $sha, 'name' => 'Persönlich.pdf',
                'origin' => 'evaluation_import', 'storage_disk' => 'local', 'file_path' => $filePath]],
        ]]);
    foreach ([$this->student, $this->peer] as $person) {
        TeachingCourseStudentEntry::create(['teaching_course_id' => $this->course->id, 'teaching_course_work_id' => $work->id,
            'user_id' => $person->id, 'type' => 'TW', 'grade' => $person->is($this->student) ? '0' : null, 'source' => 'course_work']);
    }
    $courseUrl = "/api/homepage/student/courses/{$this->course->id}";
    $pdfUrl = "{$courseUrl}/works/{$work->id}/evaluations/{$sha}";
    $workUrl = "/api/admin/teaching/course_works/{$work->id}";
    $publish = ['visible' => true, 'expected_changed_at' => null];
    $asUser = function (User $user) {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    };
    $asUser($this->student);
    $this->getJson($courseUrl.'/entries')->assertOk()->assertJsonCount(0, 'entries');
    $this->get($pdfUrl)->assertNotFound();
    $this->patchJson($workUrl.'/grade-visibility', $publish)->assertForbidden();
    $this->putJson($workUrl.'/grade-notice', ['publish' => true, 'expected_changed_at' => null, 'expected_notice_at' => null])->assertForbidden();
    $asUser($this->teacher);
    $this->putJson($workUrl.'/grade-notice', ['publish' => true, 'expected_changed_at' => null, 'expected_notice_at' => null])->assertConflict();
    $state = $this->patchJson($workUrl.'/grade-visibility', $publish)->assertOk()->assertJsonPath('data.status.grade_visibility.visible', true)->json('data.status.grade_visibility');
    $this->patchJson($workUrl.'/grade-visibility', $publish)->assertOk()->assertJsonPath('data.status.grade_visibility.changed_at', $state['changed_at']);
    $notice = ['publish' => true, 'expected_changed_at' => $state['changed_at'], 'expected_notice_at' => null];
    $noticeState = $this->putJson($workUrl.'/grade-notice', $notice)->assertOk()
        ->assertJsonPath('data.status.grade_visibility.student_notice.student_ids', [$this->student->id])->json('data.status.grade_visibility.student_notice');
    $this->putJson($workUrl.'/grade-notice', $notice)->assertOk()->assertJsonPath('data.status.grade_visibility.student_notice.changed_at', $noticeState['changed_at']);
    $asUser($this->student);
    $this->getJson($courseUrl.'/entries')->assertOk()->assertJsonPath('entries.0.grade', '0')
        ->assertJsonPath('entries.0.comment', 'Persönliche Rückmeldung')->assertJsonPath('entries.0.work.evaluation_pdf.sha256', $sha);
    $this->get($pdfUrl)->assertOk();
    $this->getJson($courseUrl)->assertOk()->assertJsonCount(1, 'course.notifications')->assertJsonPath('course.notifications.0.type', 'Bewertung');
    $asUser($this->peer)->getJson($courseUrl)->assertOk()->assertJsonCount(0, 'course.notifications');
    $asUser($this->teacher);
    $this->patchJson($workUrl.'/grade-visibility', ['visible' => false, 'expected_changed_at' => null])->assertConflict();
    $withdraw = ['publish' => false, 'expected_changed_at' => $state['changed_at'], 'expected_notice_at' => $noticeState['changed_at']];
    $noticeTime = $this->putJson($workUrl.'/grade-notice', $withdraw)->assertOk()->json('data.status.grade_visibility.student_notice.changed_at');
    $asUser($this->student)->get($pdfUrl)->assertOk();
    $this->getJson($courseUrl)->assertOk()->assertJsonCount(0, 'course.notifications');
    $asUser($this->teacher)->putJson($workUrl.'/grade-notice', array_replace($notice, ['expected_notice_at' => $noticeTime]))->assertOk();
    $this->patchJson($workUrl.'/grade-visibility', ['visible' => false, 'expected_changed_at' => $state['changed_at']])->assertOk();
    $asUser($this->student)->getJson($courseUrl.'/entries')->assertOk()->assertJsonCount(0, 'entries');
    $this->get($pdfUrl)->assertNotFound();
    $this->getJson($courseUrl)->assertOk()->assertJsonCount(0, 'course.notifications');
    expect($work->fresh()->teachingCourseStudentEntries()->where('user_id', $this->student->id)->value('grade'))->toBe('0');
    expect(Storage::disk('local')->get($filePath))->toBe($content);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

test('an enrolment through a verified import receives its own manual feedback even without a numeric grade', function (bool $pointsOnly): void {
    enableSchoolToolModuleForTests($this->school, 'teaching');
    $import = Import116::factory()->forSchool($this->school)->importedBy($this->teacher)
        ->create(['schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->student->id]);
    $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['user_id' => null, 'import116_id' => $import->id]);
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'title' => 'Rückmeldung', 'type' => 'TW',
        'groups' => [['student_ids' => [$this->student->id, $this->peer->id],
            'points' => $pointsOnly ? [['student_id' => $this->student->id, 'points' => 0]] : [],
            'comments' => $pointsOnly ? [] : [['student_id' => $this->student->id, 'comment' => 'Sauber gearbeitet.']],
        ]], 'status' => ['grade_visibility' => ['visible' => false]]]);
    foreach ([$this->student, $this->peer] as $person) {
        TeachingCourseStudentEntry::create(['teaching_course_id' => $this->course->id, 'teaching_course_work_id' => $work->id,
            'user_id' => $person->id, 'type' => 'TW', 'grade' => null, 'source' => 'course_work']);
    }
    $teacherUrl = "/api/admin/teaching/course_works/{$work->id}";
    $courseUrl = "/api/homepage/student/courses/{$this->course->id}";
    $changed = $this->actingAs($this->teacher, 'web')->patchJson($teacherUrl.'/grade-visibility', ['visible' => true, 'expected_changed_at' => null])
        ->assertOk()->json('data.status.grade_visibility.changed_at');
    $this->putJson($teacherUrl.'/grade-notice', ['publish' => true, 'expected_changed_at' => $changed, 'expected_notice_at' => null])
        ->assertOk()->assertJsonPath('data.status.grade_visibility.student_notice.student_ids', [$this->student->id]);
    Auth::forgetGuards();
    $this->actingAs($this->student, 'web')->getJson($courseUrl.'/entries')->assertOk()
        ->assertJsonPath('entries.0.comment', $pointsOnly ? null : 'Sauber gearbeitet.')
        ->assertJsonPath('entries.0.work.earned_points', $pointsOnly ? 0 : null);
    $this->getJson($courseUrl)->assertOk()->assertJsonPath('course.notifications.0.type', 'Bewertung');
    $this->actingAs($this->peer, 'web')->getJson($courseUrl.'/entries')->assertOk()
        ->assertJsonPath('entries.0.comment', null)->assertJsonPath('entries.0.work.earned_points', null);
})->with([false, true]);

beforeEach(function () {
    collect(['student', 'teacher', 'super_admin'])->each(function (string $role) {
        Role::firstOrCreate([
            'name' => $role,
            'guard_name' => 'web',
        ]);
    });

    $this->school = School::factory()->create();
    $teachingLicence = Licence::firstOrCreate(
        ['name' => 'Lehrertool'],
        ['long_name' => 'Lehrertool', 'is_selectable' => true]
    );
    $this->school->licences()->attach($teachingLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'active_schoolyear_id' => $this->schoolyear->id,
        'teaching_visible_user' => true,
    ]);

    $this->student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Anna',
        'last_name' => 'Alpha',
        'schoolclass' => '1A',
    ]);
    $this->student->assignRole('student');

    $this->peer = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Berta',
        'last_name' => 'Beta',
        'schoolclass' => '1A',
    ]);
    $this->peer->assignRole('student');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->teacher->assignRole('teacher');

    TeachingSchema::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'schema_id' => '10',
        'name' => 'Standard',
        'works' => [
            ['short_name' => 'TW', 'name' => 'Testarbeit'],
        ],
        'grading' => [],
    ]);

    $this->course = TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_schema_id' => '10',
        'students' => [
            ['id' => $this->student->id],
            ['id' => $this->peer->id],
        ],
    ]);
});

test('teacher disabling calculations hides student points progress without changing its course setting', function () {
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => true]]);
    $this->teacher->forceFill(['teaching_grade_columns_by_schoolyear' => ['calculations_enabled' => false]])->save();
    $this->actingAs($this->student);

    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.show_points_progress', false);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}/entries")->assertOk()->assertJsonPath('points_progress', null);
    expect($this->course->fresh()->teaching_student_grade_columns['show_points_progress'])->toBeTrue();

    $this->teacher->forceFill(['teaching_grade_columns_by_schoolyear' => ['calculations_enabled' => true]])->save();
    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.show_points_progress', true);
});

test('index returns entries with type labels and group members for enrolled student', function () {
    $work = TeachingCourseWork::query()->create([
        'teaching_course_id' => $this->course->id,
        'type' => 'TW',
        'title' => 'Kapitel 1',
        'description' => 'Gruppenarbeit',
        'is_group_work' => true,
        'group_size' => 2,
        'groups' => [
            [
                'student_ids' => [$this->student->id, $this->peer->id],
                'comments' => [
                    ['student_id' => $this->student->id, 'comment' => 'Meine Notiz'],
                ],
            ],
        ],
    ]);

    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'teaching_course_work_id' => $work->id,
        'date' => '2026-03-01',
        'type' => 'TW',
        'grade' => null,
        'status' => [],
        'source' => 'manual',
    ]);

    $response = $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries");

    $response->assertOk()
        ->assertJsonPath('type_labels.TW', 'Testarbeit')
        ->assertJsonPath('entries.0.type', 'TW')
        ->assertJsonPath('entries.0.category', 'Benotung')
        ->assertJsonPath('entries.0.is_required_entry', false)
        ->assertJsonPath('entries.0.comment', 'Meine Notiz')
        ->assertJsonPath('entries.0.work.is_group_work', true)
        ->assertJsonPath('entries.0.work.group_members.0', 'Berta Beta');
});

test('index returns 403 for non enrolled student', function () {
    $outsider = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $outsider->assignRole('student');

    $this->actingAs($outsider)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries")
        ->assertStatus(403);
});

test('index exposes the course definition points scale without deriving it from a label', function (string $mode, ?float $maximum) {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
    ]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id, 'short_name' => 'A5', 'name' => 'Auftrag - 5 PKT',
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => $mode, 'maximum_points' => $maximum,
    ]);
    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'A5', 'grade' => '3.40',
    ]);
    $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries")->assertOk()
        ->assertJsonPath('entries.0.grade', '3.40')
        ->assertJsonPath('entries.0.properties_mode', $mode)
        ->assertJsonPath('entries.0.maximum_points', $mode === 'points' ? $maximum : null);
})->with([['points', 12.5], ['points', null], ['fixed', null]]);

test('student points progress is opt in course scoped and projects only personal canonical point aggregates', function () {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27', 'from' => '2026-09-01', 'until' => '2027-07-01', 'sem_2_start' => '2027-02-08']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id];
    $outerGroup = '7e704aec-e04f-4d3d-a459-3ff3fa2ef088';
    $innerGroup = 'e53bde58-052d-4eb0-935b-f9a8c2a8c7f4';
    $area = TeachingEntryArea::factory()->create($scope + ['semester_count' => 2, 'grading_part_groups' => [
        ['id' => $outerGroup, 'name' => 'Notenmittel'],
        ['id' => $innerGroup, 'name' => 'Anpassung', 'parent_group_id' => $outerGroup],
    ]]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $part = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'name' => 'Basis', 'grading_group_id' => $innerGroup, 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'sum_percent', 'weight' => 1]);
    foreach (['A5' => 5, 'PP' => 15, 'TK' => 35] as $type => $maximum) {
        TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
            'teaching_entry_grading_part_id' => $part->id, 'short_name' => $type, 'category' => 'Benotung',
            'has_properties' => true, 'properties_mode' => 'points', 'maximum_points' => $maximum]);
    }
    $signs = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'name' => 'Mitarbeit', 'grading_group_id' => $innerGroup, 'allowed_entry_types' => 'signs', 'points_assessment_mode' => 'sign_adjust']);
    TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'teaching_entry_grading_part_id' => $signs->id, 'short_name' => 'MA', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $project = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'name' => 'Projekt', 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'grade_mean', 'weight' => 1]);
    TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'teaching_entry_grading_part_id' => $project->id, 'short_name' => 'TV', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'points', 'maximum_points' => 35]);
    foreach ([[$this->student->id, 'A5', '3.40', '2026-10-02'], [$this->student->id, 'A5', '4.35', '2026-10-16'],
        [$this->student->id, 'PP', '12.5', '2027-03-01'], [$this->student->id, 'TV', '7', '2026-10-02'], [$this->peer->id, 'A5', '1', '2026-10-02']] as [$studentId, $type, $grade, $date]) {
        $work = $type === 'A5' ? TeachingCourseWork::create([
            'teaching_course_id' => $this->course->id, 'type' => $type, 'groups' => [],
            'status' => ['grade_visibility' => ['visible' => true]],
        ]) : null;
        TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $studentId,
            'type' => $type, 'grade' => $grade, 'date' => $date,
            ...($work ? ['source' => 'course_work', 'teaching_course_work_id' => $work->id] : [])]);
    }
    $url = "/api/homepage/student/courses/{$this->course->id}/entries";
    $this->actingAs($this->student)->getJson($url)->assertOk()->assertJsonPath('points_progress', null);
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => true]]);
    $response = $this->getJson($url)->assertOk();
    $progress = $response->json('points_progress');
    $canonical = collect(app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'])->firstWhere('user_id', $this->student->id);
    expect($progress['course_id'])->toBe($this->course->id)->and($progress['parts'])->toHaveCount(2)
        ->and($progress['parts'][0]['name'])->toBe('Basis')
        ->and($progress['parts'][0]['sum'])->toEqual($canonical['semesters'][0]['parts'][0]['trace']['sum'])
        ->and($progress['parts'][0]['sum'])->toEqual(7.75)->and($progress['parts'][0]['maximum'])->toEqual(10)
        ->and($progress['parts'][1]['name'])->toBe('Basis')->and($progress['parts'][1]['sum'])->toEqual(12.5)->and($progress['parts'][1]['maximum'])->toEqual(15)
        ->and(array_keys($progress['parts'][0]))->toBe(['id', 'name', 'semester', 'status', 'sum', 'maximum', 'grade_boundaries']);
    expect($progress['parts'][0]['grade_boundaries'])->toEqual([50, 62.5, 75, 87.5]);
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => true, 'show_planned_maximum' => true]]);
    $this->getJson($url)->assertOk()->assertJsonPath('points_progress.parts.0.planned_maximum', 10);
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => true]]);
    $hiddenWork = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'type' => 'A5', 'groups' => [],
        'title' => 'Nicht veröffentlichter Auftrag', 'description' => 'Vertraulicher Aufgabentext',
        'status' => ['grade_visibility' => ['visible' => false]]]);
    TeachingCourseStudentEntry::create(['teaching_course_id' => $this->course->id, 'teaching_course_work_id' => $hiddenWork->id,
        'user_id' => $this->student->id, 'type' => 'A5', 'date' => '2026-10-17', 'grade' => '5', 'source' => 'course_work']);
    $this->getJson($url)->assertOk()->assertJsonPath('points_progress.parts.0.sum', 7.75)->assertJsonPath('points_progress.parts.0.maximum', 10);
    $released = $this->getJson($url)->assertOk()->assertJsonMissingPath('points_progress.parts.0.planned_maximum')->json();
    $tasksUrl = "/api/homepage/student/courses/{$this->course->id}/tasks";
    $tasks = $this->getJson($tasksUrl)->assertOk()->json();
    enableSchoolToolModuleForTests($this->school, 'teaching');
    $this->actingAs($this->teacher)->postJson('/api/admin/teaching/save_settings', [
        'teaching_course_id' => $this->course->id,
        'teaching_student_grade_columns' => ['show_planned_maximum' => true],
    ])->assertOk();
    $teacherReport = $this->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1")->assertOk();
    $teacherPart = collect($teacherReport->json('data.students'))->firstWhere('user_id', $this->student->id)['semesters'][0]['parts'][0];
    expect($teacherPart['trace']['maximum'])->toEqual(15);
    Auth::forgetGuards();
    $withPlan = $this->actingAs($this->student, 'web')->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.parts.0.planned_maximum', 15)
        ->assertJsonPath('points_progress.parts.0.maximum', 10)
        ->assertJsonPath('points_progress.parts.0.sum', 7.75)->json();
    foreach ($withPlan['points_progress']['parts'] as &$progressPart) {
        unset($progressPart['planned_maximum']);
    }
    unset($progressPart);
    expect($withPlan)->toBe($released);
    expect(collect($withPlan['entries'])->pluck('work.id'))->not->toContain($hiddenWork->id);
    expect(json_encode([$withPlan, $tasks], JSON_UNESCAPED_UNICODE))->not->toContain($hiddenWork->title, $hiddenWork->description);
    $this->getJson($tasksUrl)->assertOk()->assertExactJson($tasks);
    $teacherResults = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'];
    expect(collect($teacherResults)->firstWhere('user_id', $this->student->id)['semesters'][0]['parts'][0]['trace']['sum'])->toEqual(12.75);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.show_points_progress', true);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.semester_count', 2);
    $this->actingAs($this->peer)->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.parts.0.sum', 1)->assertJsonPath('points_progress.parts.0.maximum', 5)
        ->assertJsonPath('points_progress.parts.1.sum', null)->assertJsonPath('points_progress.parts.1.maximum', null);
    $area->update(['semester_count' => 1, 'semester_1_weight' => 100, 'semester_2_weight' => 0]);
    $this->actingAs($this->student)->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.semester_count', 1)->assertJsonCount(1, 'points_progress.parts')
        ->assertJsonPath('points_progress.parts.0.sum', 20.25)->assertJsonPath('points_progress.parts.0.maximum', 25);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.semester_count', 1);
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => false]]);
    $this->getJson($url)->assertOk()->assertJsonPath('points_progress', null);
    $this->getJson("/api/homepage/student/courses/{$this->course->id}")->assertOk()->assertJsonPath('course.show_points_progress', false);
    enableSchoolToolModuleForTests($this->school, 'teaching');
    $this->actingAs($this->teacher)->getJson("/api/admin/teaching/courses/{$this->course->id}")->assertOk()
        ->assertJsonPath('data.semester_count', 1)->assertJsonPath('data.teaching_entry_area.semester_count', 1);
    $this->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=2")->assertOk()
        ->assertJsonPath('data.semester', 1)->assertJsonPath('data.semester_count', 1);
});

test('student points progress exposes only personal corrected values and respects visibility', function () {
    $this->schoolyear->update(['from' => '2026-09-01', 'until' => '2027-07-01']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id];
    $area = TeachingEntryArea::factory()->create($scope + ['semester_count' => 1]);
    $this->course->update(['teaching_entry_area_id' => $area->id, 'teaching_student_grade_columns' => ['show_points_progress' => true]]);
    $base = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id, 'name' => 'Basis', 'points_assessment_mode' => 'sum_percent']);
    $signs = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id, 'name' => 'Mitarbeit', 'points_assessment_mode' => 'sign_points', 'sign_adjustment' => ['mode' => 'fixed', 'value' => '5']]);
    foreach ([['P', $base, 'points', 20], ['MA', $signs, 'plus_minus', null]] as [$type, $part, $mode, $maximum]) {
        TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id, 'teaching_entry_grading_part_id' => $part->id,
            'short_name' => $type, 'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => $mode, 'maximum_points' => $maximum]);
    }
    foreach ([[$this->student->id, 'P', '19'], [$this->student->id, 'MA', '+'], [$this->peer->id, 'P', '3'], [$this->peer->id, 'MA', '-']] as [$id, $type, $grade]) {
        TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $id, 'type' => $type, 'grade' => $grade, 'date' => '2026-10-01']);
    }
    $url = "/api/homepage/student/courses/{$this->course->id}/entries";
    $this->actingAs($this->student)->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.parts.0.sum', 20)->assertJsonPath('points_progress.parts.0.adjustment.original', 19)
        ->assertJsonPath('points_progress.parts.0.adjustment.change', 1)->assertJsonPath('points_progress.parts.0.adjustment.requested_change', 5);
    $this->actingAs($this->peer)->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.parts.0.sum', 0)->assertJsonPath('points_progress.parts.0.adjustment.original', 3)
        ->assertJsonPath('points_progress.parts.0.adjustment.change', -3);
    $signs->update(['sign_adjustment' => null]);
    $this->actingAs($this->student)->getJson($url)->assertOk()->assertJsonPath('points_progress.parts.0.status', 'incomplete')
        ->assertJsonPath('points_progress.parts.0.sum', null)->assertJsonMissingPath('points_progress.parts.0.adjustment');
    $this->course->update(['teaching_student_grade_columns' => ['show_points_progress' => false]]);
    $this->getJson($url)->assertOk()->assertJsonPath('points_progress', null);
});

test('student points progress preserves every independent point to grade basis without combining them', function () {
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id];
    $area = TeachingEntryArea::factory()->create($scope);
    $this->course->update(['teaching_entry_area_id' => $area->id, 'teaching_student_grade_columns' => ['show_points_progress' => true]]);
    foreach (['Grundlagen', 'Praxis', 'Projekt'] as $index => $name) {
        $part = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
            'name' => $name, 'allowed_entry_types' => 'points', 'points_assessment_mode' => $index === 2 ? 'overall' : 'sum_percent']);
        TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
            'teaching_entry_grading_part_id' => $part->id, 'short_name' => 'P'.$index, 'category' => 'Benotung',
            'has_properties' => true, 'properties_mode' => 'points', 'maximum_points' => 10]);
    }

    $this->actingAs($this->student)->getJson("/api/homepage/student/courses/{$this->course->id}/entries")
        ->assertOk()->assertJsonCount(3, 'points_progress.parts')
        ->assertJsonPath('points_progress.parts.0.name', 'Grundlagen')
        ->assertJsonPath('points_progress.parts.1.name', 'Praxis')
        ->assertJsonPath('points_progress.parts.2.name', 'Projekt')
        ->assertJsonPath('points_progress.parts.0.sum', null);
});

test('student points progress uses actual overall boundaries and omits invalid or labelled grade details', function () {
    $this->schoolyear->update(['from' => '2026-09-01', 'until' => '2027-07-01']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id];
    $area = TeachingEntryArea::factory()->create($scope);
    $part = TeachingEntryGradingPart::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'name' => 'Gesamtpunkte', 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'overall',
        'overall_points_grade_thresholds' => [1 => 38, 2 => 30, 3 => 18, 4 => 8]]);
    TeachingEntryDefinition::factory()->create($scope + ['teaching_entry_area_id' => $area->id,
        'teaching_entry_grading_part_id' => $part->id, 'short_name' => 'GP', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'points', 'maximum_points' => 40]);
    $this->course->update(['teaching_entry_area_id' => $area->id, 'teaching_student_grade_columns' => ['show_points_progress' => true]]);
    TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id,
        'type' => 'GP', 'grade' => '20', 'date' => '2026-10-01']);
    $url = "/api/homepage/student/courses/{$this->course->id}/entries";
    $this->actingAs($this->student)->getJson($url)->assertOk()
        ->assertJsonPath('points_progress.parts.0.grade_boundaries', [20, 45, 75, 95])
        ->assertJsonMissingPath('points_progress.parts.0.grade_thresholds');
    $part->update(['overall_points_grade_thresholds' => [1 => 38, 2 => 30, 3 => 18, 4 => 18]]);
    $this->getJson($url)->assertOk()->assertJsonPath('points_progress.parts.0.grade_boundaries', [])
        ->assertJsonPath('points_progress.parts.0.sum', null);
});

test('index classifies entry area definitions and respects behaviour visibility', function (bool $showBehaviour) {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $this->teacher->update(['teaching_show_behaviour' => $showBehaviour]);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
    ]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $definitions = [
        ['short_name' => 'D', 'name' => 'Disziplinarbogen', 'category' => 'Verhalten'],
        ['short_name' => 'E', 'name' => 'Ermahnung', 'category' => 'Verhalten'],
        ['short_name' => 'FW', 'name' => 'Mahnung', 'category' => 'Weitere'],
        ['short_name' => 'LA', 'name' => 'Leistungsabfall', 'category' => 'Weitere'],
        ['short_name' => 'MA', 'name' => 'Mitarbeit', 'category' => 'Benotung'],
    ];

    foreach ($definitions as $definition) {
        TeachingEntryDefinition::factory()->create($definition + [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id,
            'teaching_entry_area_id' => $area->id,
        ]);
        TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'date' => '2026-09-05',
            'type' => $definition['short_name'],
            'grade' => null,
            'description' => $definition['name'],
            'status' => [],
            'source' => 'manual',
        ]);
    }

    TeachingSchema::query()->where('user_id', $this->teacher->id)->update([
        'works' => collect($definitions)->map(fn (array $definition): array => [
            'short_name' => $definition['short_name'],
            'name' => 'Legacy name',
            'default_grade' => '4',
            'grades' => [['grade' => '4', 'name' => 'Genügend', 'value' => '4']],
        ])->all(),
        'grading' => ['categories' => [[
            'name' => 'Legacy category',
            'weight' => 100,
            'require_all_entries' => true,
            'works' => collect($definitions)->map(fn (array $definition): array => [
                'short_name' => $definition['short_name'],
                'factor' => 20,
            ])->all(),
        ]]],
    ]);

    $response = $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries")
        ->assertOk()
        ->assertJsonCount($showBehaviour ? 5 : 3, 'entries');
    $entries = collect($response->json('entries'))->keyBy('type');

    foreach ($definitions as $definition) {
        $type = $definition['short_name'];
        if (! $showBehaviour && $definition['category'] === 'Verhalten') {
            expect($entries->has($type))->toBeFalse();
            $response->assertJsonMissingPath("type_labels.{$type}");

            continue;
        }

        expect($entries[$type]['category'])->toBe($definition['category']);
        $response->assertJsonPath("type_labels.{$type}", $definition['name']);
        if ($definition['category'] !== 'Benotung') {
            expect($entries[$type]['grade'])->toBeNull()
                ->and($entries[$type]['is_required_entry'])->toBeFalse();
        }
    }
})->with([true, false]);

test('index ignores definitions outside the course entry area scope', function (string $scope) {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $scope === 'school' ? School::factory()->create()->id : $this->school->id,
        'schoolyear_id' => $scope === 'schoolyear' ? Schoolyear::factory()->create(['school_id' => $this->school->id])->id : $this->schoolyear->id,
        'user_id' => $scope === 'owner' ? $this->peer->id : $this->teacher->id,
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $area->school_id,
        'schoolyear_id' => $area->schoolyear_id,
        'user_id' => $area->user_id,
        'teaching_entry_area_id' => $area->id,
        'short_name' => 'TW',
        'name' => 'Foreign definition',
        'category' => 'Verhalten',
    ]);
    if ($scope === 'legacy schoolyear') {
        $this->schoolyear->update(['name' => '2025/26', 'concerns' => '2025/26']);
    }
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'TW',
        'date' => '2026-03-01',
        'status' => [],
        'source' => 'manual',
    ]);

    $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries")
        ->assertOk()
        ->assertJsonPath('entries.0.category', 'Benotung')
        ->assertJsonPath('type_labels.TW', 'Testarbeit');
})->with(['owner', 'school', 'schoolyear', 'legacy schoolyear']);

test('index uses default grade from schema when entry grade is empty', function () {
    TeachingSchema::query()
        ->where('user_id', $this->teacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->update([
            'works' => [
                [
                    'short_name' => 'TW',
                    'name' => 'Testarbeit',
                    'default_grade' => '4',
                    'grades' => [
                        ['grade' => '1', 'name' => 'Sehr gut', 'value' => '1'],
                        ['grade' => '2', 'name' => 'Gut', 'value' => '2'],
                        ['grade' => '3', 'name' => 'Befriedigend', 'value' => '3'],
                        ['grade' => '4', 'name' => 'Genügend', 'value' => '4'],
                        ['grade' => '5', 'name' => 'Nicht genügend', 'value' => '5'],
                    ],
                ],
            ],
        ]);

    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'date' => '2026-03-01',
        'type' => 'TW',
        'grade' => null,
        'status' => [],
        'source' => 'manual',
    ]);

    $response = $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries");

    $response->assertOk()
        ->assertJsonPath('entries.0.grade', '4');
});

test('index marks entry as required when type belongs to require-all category', function () {
    TeachingSchema::query()
        ->where('user_id', $this->teacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->update([
            'works' => [
                ['short_name' => 'TW', 'name' => 'Testarbeit'],
            ],
            'grading' => [
                'categories' => [
                    [
                        'name' => 'Mitarbeit',
                        'weight' => 100,
                        'require_all_entries' => true,
                        'works' => [
                            ['short_name' => 'TW', 'factor' => 100],
                        ],
                    ],
                ],
            ],
        ]);

    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'date' => '2026-03-01',
        'type' => 'TW',
        'grade' => null,
        'status' => [],
        'source' => 'manual',
    ]);

    $response = $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries");

    $response->assertOk()
        ->assertJsonPath('entries.0.type', 'TW')
        ->assertJsonPath('entries.0.is_required_entry', true);
});

test('index returns category evaluations for the enrolled student', function () {
    TeachingSchema::query()
        ->where('user_id', $this->teacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->update([
            'works' => [
                ['short_name' => 'TW', 'name' => 'Testarbeit'],
            ],
            'grading' => [
                'category_evaluation_values' => [
                    ['value' => 'Offen', 'color' => '#fb8c00'],
                    ['value' => 'Bestanden', 'color' => '#43a047'],
                ],
                'default_category_evaluation_value' => 'Offen',
                'categories' => [
                    [
                        'name' => 'Schriftlich',
                        'weight' => 100,
                        'category_evaluation_enabled' => true,
                        'works' => [
                            ['short_name' => 'TW', 'factor' => 100],
                        ],
                    ],
                ],
            ],
        ]);

    TeachingCourseStudentCategoryEvaluation::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'semester' => 2,
        'category_name' => 'Schriftlich',
        'value' => 'Bestanden',
    ]);

    TeachingCourseStudentCategoryEvaluation::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->peer->id,
        'semester' => 2,
        'category_name' => 'Schriftlich',
        'value' => 'Offen',
    ]);

    $response = $this->actingAs($this->student)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries");

    $response->assertOk()
        ->assertJsonPath('grading_categories.0.name', 'Schriftlich')
        ->assertJsonPath('grading_categories.0.category_evaluation_enabled', true)
        ->assertJsonPath('grading_categories.0.works.0', 'TW')
        ->assertJsonPath('category_evaluation_values.0.value', 'Offen')
        ->assertJsonPath('category_evaluation_values.0.color', '#fb8c00')
        ->assertJsonPath('category_evaluation_default_value', 'Offen')
        ->assertJsonPath('category_evaluations.0.semester', 2)
        ->assertJsonPath('category_evaluations.0.category_name', 'Schriftlich')
        ->assertJsonPath('category_evaluations.0.value', 'Bestanden')
        ->assertJsonCount(1, 'category_evaluations');
});

test('index returns 403 for non student role', function () {
    $this->actingAs($this->teacher)
        ->getJson("/api/homepage/student/courses/{$this->course->id}/entries")
        ->assertStatus(403);
});

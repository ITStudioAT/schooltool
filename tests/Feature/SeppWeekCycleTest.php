<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\StudentTimetableEntry;
use App\Models\StudentTimetablePublishedTimetable;
use App\Models\StudentTimetableSubjectRow;
use App\Models\TimetableImport;
use App\Models\User;
use App\Services\StudentsTimetables\StudentTimetableV4WeekCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('alternates from the first school week across the ISO year boundary', function (string $start, string $next) {
    $year = new Schoolyear(['from' => '2026-09-07', 'until' => '2027-07-04']);
    $year->forceFill(['sepp_first_week_monday' => '2026-09-07', 'sepp_first_week' => $start]);
    $cycle = new StudentTimetableV4WeekCycle($year);

    expect($cycle->weekOf('2026-09-07'))->toBe($start)
        ->and($cycle->weekOf('2026-09-14'))->toBe($next)
        ->and($cycle->weekOf('2026-12-28'))->toBe($start)
        ->and($cycle->weekOf('2027-01-04'))->toBe($next)
        ->and($cycle->weekOf('5.1.2027'))->toBe($next)
        ->and($cycle->weekOf('05.01.'))->toBeNull()
        ->and($cycle->weekOf('2027-01-11'))->toBe($start)
        ->and($cycle->weekOf('2027-03-29'))->toBe($next)
        ->and($cycle->weekForDates(['2026-12-31', '2027-01-14']))->toBe($start)
        ->and($cycle->weekForDates(['2026-12-28', '2027-01-04']))->toBeNull()
        ->and($cycle->weekForDates(['2026-12-28', '2027-02-29']))->toBeNull()
        ->and($cycle->weekForDates([]))->toBeNull()
        ->and($cycle->weekOf('2026-09-06'))->toBeNull()
        ->and($cycle->weekOf('2027-09-07'))->toBeNull();
})->with([['A', 'B'], ['B', 'A']]);

it('stores a validated assignment for the selected schoolyear and shares it with SEPP administrators', function () {
    [$actor, $year, $tool] = seppWeekActor();
    $peer = seppWeekUser($year);
    $otherYear = Schoolyear::factory()->create(['school_id' => $year->school_id, 'from' => '2027-09-06', 'until' => '2028-07-02']);
    [, $foreignYear] = seppWeekActor();
    $last = ['schoolyear_id' => $year->id, 'monday' => '2026-09-14', 'first_week' => 'B'];
    $path = '/api/admin/students-timetables/weeks';

    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($actor)->getJson($path)->assertOk()
        ->assertJsonPath('data.monday', '2026-09-07')
        ->assertJsonPath('data.sunday', '2026-09-13')
        ->assertJsonPath('data.first_week', null);
    $this->putJson($path, array_replace($last, ['first_week' => 'C']))->assertJsonValidationErrors('first_week');
    $this->putJson($path, array_replace($last, ['monday' => '2026-09-15']))->assertJsonValidationErrors('monday');
    $this->putJson($path, array_replace($last, ['monday' => '2027-09-06']))->assertJsonValidationErrors('monday');
    $this->putJson($path, array_replace($last, ['schoolyear_id' => $otherYear->id]))->assertConflict();
    $this->putJson($path, array_replace($last, ['schoolyear_id' => $foreignYear->id]))->assertConflict();
    $this->putJson($path, $last)->assertOk()->assertJsonPath('data.first_week', 'B');
    $this->actingAs($peer)->getJson($path)->assertOk()->assertJsonPath('data.monday', '2026-09-14')
        ->assertJsonPath('data.sunday', '2026-09-20')->assertJsonPath('data.first_week', 'B');
    $this->actingAs(seppWeekUser($year, 'studentstimetables_moderator'))->putJson($path, $last)->assertForbidden();
    $this->actingAs(seppWeekUser($otherYear))->getJson($path)->assertOk()->assertJsonPath('data.first_week', null);
    $this->actingAs(seppWeekUser($foreignYear))->getJson($path)->assertOk()->assertJsonPath('data.first_week', null);
    $this->assertDatabaseHas('schoolyears', ['id' => $year->id, 'sepp_first_week' => 'B']);
    $tool->update(['version_four_features' => ['admin_design' => false]]);
    $this->actingAs($actor->fresh())->getJson($path)->assertNotFound();
});

it('restricts reading and editing the V4 week settings to superadmins and TT admins', function (string $role, bool $allowed) {
    [, $year] = seppWeekActor();
    $user = seppWeekUser($year, $role);
    $path = '/api/admin/students-timetables/weeks';
    $assignment = ['schoolyear_id' => $year->id, 'monday' => '2026-09-07', 'first_week' => 'B'];

    $this->actingAs($user);
    $this->getJson($path)->assertStatus($allowed ? 200 : 403);
    $this->putJson($path, $assignment)->assertStatus($allowed ? 200 : 403);
    expect($year->refresh()->sepp_first_week)->toBe($allowed ? 'B' : null);
})->with([
    'Superadmin' => ['super_admin', true],
    'TT-Admin' => ['studentstimetables_admin', true],
    'allgemeiner Admin' => ['admin', false],
    'TT-Moderator' => ['studentstimetables_moderator', false],
    'Lehrkraft' => ['teacher', false],
]);

it('uses one assignment for imported courses, generated variants and print', function () {
    [$actor, $year, $tool] = seppWeekActor();
    $this->actingAs($actor);
    $path = '/api/admin/students-timetables/weeks';
    $import = TimetableImport::factory()->create(['school_id' => $year->school_id, 'schoolyear_id' => $year->id]);
    $datesA = ['2026-12-28', '2027-01-11', '2027-01-25'];
    $datesB = ['2027-01-05', '2027-01-19', '2027-02-02'];
    $lineNumber = 1;
    foreach (['D1' => $datesA, 'E1' => $datesB, 'M1' => ['2027-01-07', '2027-01-14', '2027-01-21']] as $subject => $dates) {
        foreach ($dates as $date) {
            StudentTimetableEntry::factory()->create([
                'school_id' => $year->school_id, 'schoolyear_id' => $year->id, 'timetable_import_id' => $import->id,
                'date' => $date, 'semester' => 1, 'period' => $subject === 'E1' ? '10' : '1',
                'subject' => $subject, 'module_code' => $subject,
                'course' => 'Demo', 'class_name' => '1A', 'line_number' => $lineNumber++,
            ]);
        }
    }

    $groupsPath = '/api/admin/students-timetables/course-groups';
    $groups = collect($this->getJson($groupsPath)->assertOk()->json('data'))->keyBy('module_code');
    expect($groups['E1']['recurrence_label'])->toBe('2-wöchig · Startwoche fehlt')
        ->and($groups['E1']['sepp_week_problem'])->toBe('start_week_missing')
        ->and($groups['M1']['recurrence_label'])->toBe('1-wöchig');

    StudentTimetableSubjectRow::query()->create([
        'school_id' => $year->school_id, 'schoolyear_id' => $year->id, 'semester' => 1,
        'json_code' => 'E1', 'json_subject' => 'E', 'name' => 'Englisch', 'branch' => 'common',
        'hours_per_week' => 1, 'is_active' => true, 'sort_order' => 1, 'source' => 'test',
    ]);
    $moduleGroups = $this->getJson('/api/admin/students-timetables/timetable-v3/student-information')
        ->assertOk()->json('data.module_selection_groups');
    $module = collect($moduleGroups)->pluck('modules')->flatten(1)->firstWhere('code', 'E1');
    expect($module['courses'][0]['display_schedule_labels'][0])->toContain('2-wöchig · Startwoche fehlt');

    $variantPath = '/api/admin/students-timetables/timetable-v3/timetable';
    $workspace = '406a58bd-60fb-4bfc-b565-36382eb97464';
    $generation = $this->putJson($variantPath, [
        'modules' => [$module['selection_key']],
        'parameters' => [
            'workspace_id' => $workspace,
            'planning_mode' => 'without_student',
            'selection' => ['religion' => 'ETH'],
            'selected_course_keys' => [$groups['E1']['key']],
        ],
        'options' => ['allow_saturday_lessons' => true],
    ])->assertOk();
    $slot = 'data.timetables.0.slots.2-10.courseGroup';
    $generation->assertJsonPath($slot.'.recurrence_label', '2-wöchig · Startwoche fehlt')
        ->assertJsonPath($slot.'.dates', $datesB);

    $print = seppWeekPrintPayload($datesA, $datesB);
    Pdf::fake();
    $this->postJson('/api/admin/students-timetables/overview/pdf', $print)->assertOk();
    Pdf::assertRespondedWithPdf(function ($pdf): bool {
        $html = str(strip_tags($pdf->getHtml()))->squish();

        return $html->contains('2-wöchig · Startwoche fehlt')
            && ! $html->contains(['2-wöchig · A-Woche', '2-wöchig · B-Woche']);
    });

    $this->putJson($path, ['schoolyear_id' => $year->id, 'monday' => '2026-09-07', 'first_week' => 'A'])->assertOk();
    $reopenedPlan = $variantPath.'?workspace_id='.$workspace.'&planning_mode=without_student';
    $this->getJson($reopenedPlan)->assertOk()
        ->assertJsonPath('data.fingerprint', $generation->json('data.fingerprint'))
        ->assertJsonPath($slot.'.recurrence_label', '2-wöchig · B-Woche')
        ->assertJsonPath($slot.'.dates', $datesB);

    $this->postJson('/api/admin/students-timetables/overview/pdf', $print)->assertOk();
    Pdf::assertRespondedWithPdf(function ($pdf): bool {
        $html = str(strip_tags($pdf->getHtml()))->squish();

        return $html->containsAll([
            '2-wöchig · A-Woche',
            '2-wöchig · B-Woche',
            '2-wöchig · A/B unklar',
            'Variantenbeispiel - A-Woche',
            'Variantenbeispiel - B-Woche',
        ]);
    });

    $this->putJson($path, ['schoolyear_id' => $year->id, 'monday' => '2026-09-07', 'first_week' => 'B'])->assertOk();
    $this->getJson($reopenedPlan)->assertOk()
        ->assertJsonPath('data.fingerprint', $generation->json('data.fingerprint'))
        ->assertJsonPath($slot.'.recurrence_label', '2-wöchig · A-Woche');

    $account = seppWeekUser($year, 'studentstimetables_user');
    $student = Import116::factory()->create([
        'school_id' => $year->school_id, 'schoolyear_id' => $year->id, 'email' => $account->email,
        'import_user_id' => $actor->id, 'exists_date' => now(),
    ]);
    $storedTimetable = StudentTimetablePublishedTimetable::query()->create([
        'school_id' => $year->school_id, 'schoolyear_id' => $year->id, 'published_by_user_id' => $actor->id,
        'student_code' => $student->student_code, 'student_label' => 'Beispielkurs', 'name' => '26DEM',
        'timetable' => $print, 'published_at' => now(),
    ]);
    $coursePath = 'timetable.semesters.0.weeks.0.hours.0.cells.1.courses.0';
    $weekLabel = '2-wöchig · A-Woche';
    $this->getJson('/api/admin/students-timetables/overview/student-timetable?student_code='.$student->student_code)
        ->assertOk()->assertJsonPath('data.'.$coursePath.'.recurrence_label', $weekLabel);
    $this->getJson('/api/admin/students-timetables/robot/student-overview?student_code='.$student->student_code)
        ->assertOk()->assertJsonPath('data.published_timetable.'.$coursePath.'.recurrence_label', $weekLabel);
    $this->actingAs($account)->getJson('/api/homepage/students-timetables/overview')
        ->assertOk()->assertJsonPath('data.published_timetable.'.$coursePath.'.recurrence_label', $weekLabel);
    $this->postJson('/api/homepage/students-timetables/overview/pdf', $print)->assertOk();
    Pdf::assertRespondedWithPdf(fn ($pdf): bool => str(strip_tags($pdf->getHtml()))->squish()->contains($weekLabel));
    expect($storedTimetable->fresh()->timetable)->toEqual($print);
    $this->assertDatabaseCount('student_timetable_entries', 9);

    $tool->update(['version_four_features' => ['admin_design' => false]]);
    $classic = collect($this->actingAs($actor)->getJson($groupsPath)->assertOk()->json('data'))->keyBy('module_code');
    expect($classic['D1']['recurrence_label'])->toBe('2-wöchig')
        ->and($classic['D1'])->not->toHaveKey('sepp_week');
});

/** @return array{User, Schoolyear, SchoolTool} */
function seppWeekActor(): array
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create([
        'school_id' => $school->id, 'name' => '2026/27', 'from' => '2026-09-07', 'until' => '2027-07-04', 'sem_2_start' => '2027-02-15',
    ]);
    $tool = SchoolTool::factory()->create([
        'school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'students_timetables_visible_admin' => true, 'students_timetables_visible_user' => true,
        'version_four_features' => ['admin_design' => true],
    ]);
    grantSchoolToolLicenceForTests($school, 'StudentsTimetables');

    return [seppWeekUser($year), $year, $tool];
}

function seppWeekUser(Schoolyear $year, string $role = 'studentstimetables_admin'): User
{
    Role::findOrCreate($role, 'web');
    $user = User::factory()->create(['school_id' => $year->school_id, 'schoolyear_id' => $year->id]);
    $user->assignRole($role);

    return $user;
}

function seppWeekPrintPayload(array $datesA, array $datesB): array
{
    return [
        'title' => 'Variantenbeispiel',
        'print_options' => ['single_weeks' => true, 'course_list' => true, 'course_overview' => true],
        'weekdays' => [['label' => 'Montag'], ['label' => 'Dienstag']],
        'semesters' => [[
            'label' => '1. Semester',
            'weeks' => [['hours' => [[
                'hour' => 10,
                'from' => '17:05',
                'until' => '17:50',
                'cells' => [
                    ['status' => 'filled', 'courses' => [
                        ['label' => 'D1', 'recurrence_interval' => 2, 'dates' => $datesA, 'details' => '2-wöchig B'],
                        ['label' => 'Unklar', 'recurrence_interval' => 2, 'dates' => ['2026-12-28', '2027-01-04']],
                    ]],
                    ['status' => 'filled', 'courses' => [
                        ['label' => 'E1', 'recurrence_interval' => 2, 'dates' => $datesB],
                    ]],
                ],
            ]]]],
        ]],
    ];
}

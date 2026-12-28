<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\TeachingSchema;
use App\Models\User;
use App\Services\TeachingCourseEvaluationService;
use App\Services\TeachingCourseWorkEntrySyncService;
use App\Support\TeachingSignAdjustment;
use Brick\Math\BigRational;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('unprocessed works leave existing performance semester and year calculations unchanged', function (bool $structured, bool $separateType, ?string $date) {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    if ($structured) {
        $this->area->update(['grading_level_weights' => [['part_id' => $this->part->id, 'weight' => 3]]]);
    }
    evaluationEntry($this, $definition, '4.1');
    evaluationEntry($this, $definition, '4.6', ['date' => '2027-03-01']);
    $baseline = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0];
    $workType = $separateType ? evaluationDefinition($this, ['short_name' => 'NX', 'properties_mode' => 'points', 'maximum_points' => 100, 'grading_part_weight' => 9]) : $definition;
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'type' => $workType->short_name,
        'groups' => [], 'status' => [], 'date_for_all_groups' => $date, 'finish_until_date' => $date, 'is_group_work' => false]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

    $response = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=3")->assertOk();
    $report = $response->json('data.students.0');
    foreach ($baseline['semesters'] as $index => $semester) {
        expect($report['semesters'][$index]['status'])->toBe('complete')
            ->and($report['semesters'][$index]['result_exact'])->toBe($semester['result_exact'])
            ->and($report['semesters'][$index]['parts'][0]['trace'])->toEqual($semester['parts'][0]['trace'])
            ->and(collect($report['semesters'][$index]['excluded_entries'])->firstWhere('work_id', $work->id)['issues'][0]['code'])->toBe('unprocessed_work');
    }
    expect($report['year'])->toEqual($baseline['year'])->and($this->roster->fresh()->sem_grade)->toBe('4')
        ->and($work->teachingCourseStudentEntries()->first()->grade)->toBeNull();
})->with([false, true])->with([false, true])->with(['2026-10-05', null]);

test('dispatch and preparation imports leave unassessed works out of semester and year calculations', function (array $status) {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationEntry($this, $definition, '4.1');
    evaluationEntry($this, $definition, '4.6', ['date' => '2027-03-01']);
    $baseline = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0];
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id,
        'type' => $definition->short_name,
        'groups' => [],
        'status' => $status,
        'date_for_all_groups' => '2026-10-15',
        'finish_until_date' => '2026-10-15',
        'is_group_work' => false,
    ]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

    $response = $this->actingAs($this->teacher, 'sanctum')
        ->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=3")
        ->assertOk();
    $report = $response->json('data.students.0');

    foreach ($baseline['semesters'] as $index => $semester) {
        expect($report['semesters'][$index]['status'])->toBe('complete')
            ->and($report['semesters'][$index]['result_exact'])->toBe($semester['result_exact'])
            ->and($report['semesters'][$index]['parts'][0]['trace'])->toEqual($semester['parts'][0]['trace'])
            ->and(collect($report['semesters'][$index]['excluded_entries'])->firstWhere('work_id', $work->id)['issues'][0]['code'])->toBe('unprocessed_work');
    }
    expect($report['year'])->toEqual($baseline['year']);
    expect($this->roster->fresh()->sem_grade)->toBe('4');
    expect($work->fresh()->status)->toEqual($status);
    expect($work->teachingCourseStudentEntries()->first()->grade)->toBeNull();
})->with([
    'dispatch log' => [['dispatch_logs' => [['purpose' => 'tasks']]]],
    'confirmed task dispatch' => [['dispatch_notifications' => [['purpose' => 'tasks']]]],
    'dispatch attempt' => [['dispatch_attempts' => [['purpose' => 'tasks']]]],
    'preparation import' => [['provision_events' => [['state' => 'prepared']], 'provision_imports' => [['state' => 'prepared']]]],
    'folder import timestamp' => [['folder_imported_at' => '2026-10-15T12:00:00Z']],
    'folder preparation and dispatch sources' => [[
        'folder_import_sources' => ['Schooltool-Vorbereitung.json' => str_repeat('a', 64), 'Versand/Aufgaben/Versandprotokoll.txt' => str_repeat('b', 64)],
    ]],
    'complete task dispatch import' => [[
        'folder_imported_at' => '2026-10-15T12:00:00Z',
        'folder_import_sources' => ['Versand/Aufgaben/Versandprotokoll.txt' => str_repeat('a', 64)],
        'dispatch_logs' => [['purpose' => 'tasks']],
        'dispatch_notifications' => [['purpose' => 'tasks']],
        'provision_events' => [['state' => 'prepared']],
    ]],
]);

test('open manual work counts recorded results without blocking calculations for students still awaiting a grade', function () {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationEntry($this, $definition, '4');
    $peer = User::factory()->create(['school_id' => $this->school->id]);
    TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $peer->id]);
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id,
        'type' => $definition->short_name,
        'date_for_all_groups' => '2026-11-19',
        'status' => ['automation_enabled' => false, 'completion_override' => false, 'submission_checks' => [['check' => []]]],
        'groups' => [['student_ids' => [$this->student->id, $peer->id]]],
    ]);
    $entry = ['source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-11-19'];
    evaluationEntry($this, $definition, null, $entry);
    evaluationEntry($this, $definition, '0', [...$entry, 'user_id' => $peer->id]);

    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 1);
    $students = collect($report['students'])->keyBy('user_id');
    $pending = $students[$this->student->id]['semesters'][0];
    $assessed = $students[$peer->id]['semesters'][0];

    expect($pending['status'])->toBe('complete')
        ->and($pending['result'])->toBe(2.0)
        ->and($pending['parts'][0]['trace']['sum'])->toBe(4.0)
        ->and($pending['parts'][0]['trace']['maximum'])->toBe(5.0)
        ->and($pending['excluded_entries'][0]['work_id'])->toBe($work->id);
    expect($assessed['status'])->toBe('complete')
        ->and($assessed['parts'][0]['trace']['sum'])->toBe(0.0)
        ->and($assessed['parts'][0]['trace']['maximum'])->toBe(5.0);
});

test('globally started works keep a missing individual result incomplete', function (array $status, array $groupValues, ?string $peerGrade) {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationEntry($this, $definition, '4.1');
    $peer = User::factory()->create(['school_id' => $this->school->id]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'type' => $definition->short_name,
        'status' => $status, 'groups' => [['student_ids' => [$this->student->id, $peer->id], ...$groupValues]], 'finish_until_date' => '2026-10-05']);
    evaluationEntry($this, $definition, null, ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    if ($peerGrade !== null) {
        evaluationEntry($this, $definition, $peerGrade, ['user_id' => $peer->id, 'source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    }

    $report = evaluationSemester($this);
    expect($report['status'])->toBe('incomplete')->and($report['result'])->toBeNull()
        ->and($report['parts'][0]['types'][0]['entries'])->toHaveCount(2)
        ->and($report['parts'][0]['types'][0]['entries'][1]['status'])->toBe('incomplete')
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([
    'peer assessment' => [[], [], '4'],
    'peer zero assessment' => [[], [], '0'],
    'dispatched work with peer assessment' => [['dispatch_logs' => [['purpose' => 'tasks']]], [], '4'],
    'invalid peer assessment' => [[], [], 'unbekannt'],
    'group grade' => [[], ['grade' => '2'], null],
    'individual grade' => [[], ['grades' => [['grade' => '2']]], null],
    'zero points' => [[], ['points' => [['points' => 0]]], null],
    'personal comment' => [[], ['comments' => [['comment' => 'Bewertung begonnen']]], null],
    'group comment' => [[], ['comment' => 'Bewertung begonnen'], null],
    'folder assessment import' => [['folder_imported_at' => '2026-10-05T12:00:00Z', 'evaluation_pdfs' => [['origin' => 'evaluation_import']]], [], null],
    'open JSON assessment import' => [['assessment_json_imports' => [['record' => ['evaluation_state' => 'open']]]], [], null],
    'submission check import' => [['submission_checks' => [['check' => []]]], [], null],
    'evaluation PDF import' => [['evaluation_pdfs' => [['origin' => 'evaluation_import']]], [], null],
]);

test('manual missing results and required empty parts still block after unprocessed works are omitted', function () {
    $this->part->update(['points_assessment_mode' => 'sum_percent', 'is_required' => true]);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'type' => $definition->short_name, 'groups' => [], 'status' => []]);
    evaluationEntry($this, $definition, null, ['source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => null]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    evaluationEntry($this, $definition, '4.1');
    expect(evaluationSemester($this)['status'])->toBe('complete');
    evaluationEntry($this, $definition, null);
    expect(evaluationSemester($this)['status'])->toBe('incomplete');
});

test('adjustment uses exact decimals caps and half-up only after the unrounded base', function (string $base, string $saldo, string $expectedRaw, int $expectedGrade) {
    $configuration = ['improvement_factor' => '0.25', 'max_improvement' => '0.5', 'deterioration_factor' => '0.25', 'max_deterioration' => '0.75'];
    $result = TeachingSignAdjustment::calculate(BigRational::of($base), BigRational::of($saldo), $configuration);
    expect($result['raw']->compareTo($expectedRaw))->toBe(0)->and($result['grade'])->toBe($expectedGrade);
})->with([
    ['2.5', '0', '2.5', 3], ['2.499999', '0', '2.499999', 2], ['2.5', '0.5', '2.375', 2],
    ['2.5', '-0.5', '2.625', 3], ['3.2', '99', '2.7', 3], ['3.2', '-99', '3.95', 4],
    ['1', '4', '0.5', 1], ['5', '-4', '5.75', 5],
]);

test('sign balance adjusts points before applying the points grading scale', function (string $points, string $signs, string $expected, int $grade) {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_points', 'sign_adjustment' => ['improvement_factor' => '5', 'deterioration_factor' => '5']]);
    $balance = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    evaluationEntry($this, $definition, $points);
    evaluationEntry($this, $balance, $signs);
    $report = evaluationSemester($this);
    $adjusted = collect($report['parts'])->firstWhere('id', $adjustment->id);
    $pointsPart = collect($report['parts'])->firstWhere('id', $this->part->id);
    expect($report['result'])->toBe($grade)->and($adjusted['trace']['adjusted_points_exact'])->toBe($expected)
        ->and($pointsPart['trace']['points_adjustment']['adjusted_exact'])->toBe($expected)
        ->and($pointsPart['trace']['points_adjustment']['original_exact'])->toBe($points)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([['12', '+', '17', 2], ['12', '-', '7', 5], ['19', '+', '20', 1], ['2', '-', '0', 5], ['12', '~', '29/2', 3], ['12', '0', '12', 4]]);

test('performance and grade printouts show the original points, bounded correction and calculated grade', function () {
    Pdf::fake();
    $this->area->update(['semester_count' => 1]);
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $points = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'name' => 'Mitarbeit', 'points_assessment_mode' => 'sign_points', 'sign_adjustment' => ['mode' => 'fixed', 'value' => '5']]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    $pointEntry = evaluationEntry($this, $points, '19');
    evaluationEntry($this, $signs, '+');
    $this->actingAs($this->teacher, 'sanctum');
    $this->get("/api/admin/teaching/courses/{$this->course->id}/performances_pdf")->assertOk();
    Pdf::assertRespondedWithPdf(fn ($pdf): bool => $pdf->contains('19 / 20 Punkte') && $pdf->contains('Mitarbeit: +1 Punkte')
        && $pdf->contains('berechnet +5, begrenzt') && $pdf->contains('20 / 20 Punkte') && $pdf->contains('Berechnete Semesternote'));
    $this->get("/api/admin/teaching/courses/{$this->course->id}/grades_pdf?semesters=1")->assertOk();
    Pdf::assertRespondedWithPdf(fn ($pdf): bool => $pdf->contains('19 / 20 Punkte') && $pdf->contains('Mitarbeit: +1 Punkte')
        && $pdf->contains('20 / 20 Punkte') && $pdf->contains('Berechnete Semesternote'));
    $pointEntry->update(['grade' => '12']);
    $adjustment->update(['points_assessment_mode' => 'sign_adjust', 'sign_adjustment' => [
        'improvement_factor' => '0.25', 'max_improvement' => '1', 'deterioration_factor' => '0.25', 'max_deterioration' => '1',
    ]]);
    $this->get("/api/admin/teaching/courses/{$this->course->id}/performances_pdf")->assertOk();
    Pdf::assertRespondedWithPdf(fn ($pdf): bool => $pdf->contains('Note 4') && $pdf->contains('Mitarbeit: -0,25 Notenwerte')
        && $pdf->contains('Note 3,75') && $pdf->contains('Berechnete Semesternote'));
    expect($this->roster->fresh()->sem_grade)->toBe('4');
});

test('symmetric point adjustments use either fixed points or a percentage of the maximum', function (string $mode, string $value, string $points, string $signs, string $expected) {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_points', 'sign_adjustment' => compact('mode', 'value')]);
    $balance = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    evaluationEntry($this, $definition, $points);
    evaluationEntry($this, $balance, $signs);
    $report = collect(evaluationSemester($this)['parts'])->firstWhere('id', $adjustment->id);
    expect($report['trace']['adjusted_points_exact'])->toBe($expected);
})->with([
    ['fixed', '5', '12', '+', '17'], ['fixed', '5', '12', '-', '7'],
    ['percentage', '10', '12', '+', '14'], ['percentage', '10', '12', '-', '10'],
    ['percentage', '10', '12', '~', '13'], ['percentage', '10', '19', '++', '20'],
    ['percentage', '10', '1', '-', '0'],
]);

test('point adjustment respects custom point thresholds and fails closed for an incompatible target', function () {
    $this->part->update(['allowed_entry_types' => 'points', 'points_assessment_mode' => 'overall', 'overall_points_grade_thresholds' => [1 => 19, 2 => 16, 3 => 14, 4 => 9]]);
    $points = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_points', 'sign_adjustment' => ['improvement_factor' => '5', 'deterioration_factor' => '5']]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    evaluationEntry($this, $points, '12');
    evaluationEntry($this, $signs, '+');
    expect(evaluationSemester($this)['result'])->toBe(2);
    $this->part->update(['points_assessment_mode' => 'individual']);
    expect(evaluationSemester($this)['result'])->toBeNull();
});

test('configured points basis remains calculable with an unused point type and empty optional adjustment', function () {
    $group = '00000000-0000-4000-8000-000000000004';
    $this->part->update(['points_assessment_mode' => 'sum_percent', 'grading_group_id' => $group]);
    $points = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationDefinition($this, ['short_name' => 'PU', 'properties_mode' => 'points', 'maximum_points' => 15]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'grading_group_id' => $group, 'is_required' => false, 'points_assessment_mode' => 'sign_adjust',
        'sign_adjustment' => ['improvement_factor' => '0.25', 'max_improvement' => '1.25', 'deterioration_factor' => '0.25', 'max_deterioration' => '1'],
    ]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    $this->area->update(['grading_part_groups' => [['id' => $group, 'name' => 'Basis']], 'grading_level_weights' => [['group_id' => $group, 'weight' => 2]]]);
    evaluationEntry($this, $points, '4.6');
    $report = evaluationSemester($this);
    $adjusted = collect($report['parts'])->firstWhere('id', $adjustment->id);
    expect($report['result'])->toBe(1)->and($adjusted['trace']['delta_exact'])->toBe('0')
        ->and($adjusted['types'][0]['entries'])->toBe([])->and($this->roster->fresh()->sem_grade)->toBe('4');
    $adjustment->update(['is_required' => true]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    $adjustment->update(['is_required' => false, 'sign_adjustment' => null]);
    expect(evaluationSemester($this)['result'])->toBe(1);
    evaluationEntry($this, $signs, '+');
    expect(evaluationSemester($this)['result'])->toBeNull();
    $adjustment->update(['sign_adjustment' => ['improvement_factor' => '0.25', 'max_improvement' => '1.25', 'deterioration_factor' => '0.25', 'max_deterioration' => '1']]);
    evaluationEntry($this, $signs, 'ungültig');
    expect(evaluationSemester($this)['result'])->toBeNull();
});

test('structured calculation omits empty optional grades regardless of saved mode and preserves year weights', function (bool $nested, string $mode, ?array $occurrences) {
    $this->part->update(['points_assessment_mode' => 'grade_each', 'is_required' => true]);
    $base = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
    $optional = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'points_assessment_mode' => $mode, 'is_required' => false]);
    $exam = evaluationDefinition($this, ['short_name' => 'PX', 'teaching_entry_grading_part_id' => $optional->id, 'standard_grade_occurrences' => $occurrences]);
    $group = '00000000-0000-4000-8000-000000000003';
    if ($nested) {
        $optional->update(['grading_group_id' => $group]);
    }
    $this->area->update(['semester_1_weight' => 40, 'semester_2_weight' => 60,
        'grading_part_groups' => $nested ? [['id' => $group, 'name' => 'Optionale Prüfungen', 'weights' => [['part_id' => $optional->id, 'weight' => 3]]]] : [],
        'grading_level_weights' => [['part_id' => $this->part->id, 'weight' => 2], [...($nested ? ['group_id' => $group] : ['part_id' => $optional->id]), 'weight' => 1]],
    ]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    evaluationEntry($this, $base, '1');
    expect(evaluationSemester($this)['result'])->toBe(1)->and(evaluationSemester($this)['result_exact'])->toBe('1');
    evaluationEntry($this, $base, '4', ['date' => '2027-03-01']);
    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0];
    expect($report['semesters'][1]['result'])->toBe(4)->and($report['year']['result'])->toBe(3)->and($report['year']['result_exact'])->toBe('14/5');
    $optional->update(['is_required' => true]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    $optional->update(['is_required' => false]);
    $invalid = evaluationEntry($this, $exam, 'ungültig');
    expect(evaluationSemester($this)['result'])->toBeNull();
    $invalid->update(['grade' => '5']);
    expect(evaluationSemester($this)['result'])->toBe(2)->and(evaluationSemester($this)['result_exact'])->toBe('7/3')
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([false, true])->with([
    'DGB configured single exam' => ['grade_each', ['mode' => 'single', 'count' => null]],
    'INF individual exam without count' => ['individual', null],
]);

test('optional exam never blocks a complete points and participation basis', function (string $mode, ?array $occurrences) {
    $group = '00000000-0000-4000-8000-000000000005';
    $this->area->update(['semester_count' => 1]);
    $this->part->update(['points_assessment_mode' => 'sum_percent', 'grading_group_id' => $group]);
    $points = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationDefinition($this, ['short_name' => 'PU', 'properties_mode' => 'points', 'maximum_points' => 15]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'grading_group_id' => $group, 'is_required' => false, 'points_assessment_mode' => 'sign_adjust',
        'sign_adjustment' => ['improvement_factor' => '0.25', 'max_improvement' => '1.25', 'deterioration_factor' => '0.25', 'max_deterioration' => '1'],
    ]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    $optional = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'is_required' => false, 'points_assessment_mode' => $mode, 'allowed_entry_types' => $mode === 'individual' ? 'all' : 'grades',
    ]);
    $exam = evaluationDefinition($this, ['short_name' => 'PX', 'teaching_entry_grading_part_id' => $optional->id, 'standard_grade_occurrences' => $occurrences]);
    $this->area->update(['grading_part_groups' => [['id' => $group, 'name' => 'Basisgruppe']],
        'grading_level_weights' => [['group_id' => $group, 'weight' => 2], ['part_id' => $optional->id, 'weight' => 1]],
    ]);
    evaluationEntry($this, $points, '3.5');
    evaluationEntry($this, $signs, '+');

    $report = evaluationSemester($this);

    expect($report['status'])->toBe('complete')->and($report['result_exact'])->toBe('11/4')->and($report['result'])->toBe(3);
    expect(collect($report['parts'])->firstWhere('id', $optional->id)['types'][0]['entries'])->toBeEmpty();
    $optional->update(['is_required' => true]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    $optional->update(['is_required' => false]);
    evaluationEntry($this, $exam, '5');
    expect(evaluationSemester($this)['result_exact'])->toBe('7/2')->and(evaluationSemester($this)['result'])->toBe(4);
    expect($this->roster->fresh()->sem_grade)->toBe('4');
})->with([
    'DGB configured single exam' => ['grade_each', ['mode' => 'single', 'count' => null]],
    'INF individual exam without count' => ['individual', null],
]);

test('empty optional parts do not require calculation rules in grouped or ordinary reports', function (string $mode, bool $grouped) {
    $base = evaluationDefinition($this);
    $optional = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'is_required' => false, 'points_assessment_mode' => $mode,
    ]);
    evaluationDefinition($this, ['short_name' => 'PX', 'teaching_entry_grading_part_id' => $optional->id]);
    if ($grouped) {
        $this->area->update(['grading_level_weights' => [['part_id' => $this->part->id, 'weight' => 2], ['part_id' => $optional->id, 'weight' => 1]]]);
    }
    evaluationEntry($this, $base, '3');

    $report = evaluationSemester($this);

    expect($report['status'])->toBe('complete')->and($report['result_exact'])->toBe('3');
    $optional->update(['is_required' => true]);
    expect(evaluationSemester($this)['result'])->toBeNull();
})->with(['individual', 'grade_each', 'grade_mean', 'overall', 'sign_grade'])->with([false, true]);

test('ordinary weighting renormalizes only existing shares after omitting an optional part', function (bool $mixedWeights) {
    $this->part->update(['fixed_percentage' => 20]);
    $first = evaluationDefinition($this);
    $secondPart = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'fixed_percentage' => $mixedWeights ? null : 50, 'weight' => 1,
    ]);
    $second = evaluationDefinition($this, ['short_name' => 'SA', 'teaching_entry_grading_part_id' => $secondPart->id]);
    TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'is_required' => false, 'fixed_percentage' => 30,
    ]);
    evaluationEntry($this, $first, '1');
    evaluationEntry($this, $second, '5');

    $report = evaluationSemester($this);

    expect($report['status'])->toBe('complete')->and($report['result_exact'])->toBe('27/7');
})->with([false, true]);

test('omits a completely absent optional points and adjustment group beside an existing exam', function () {
    $group = '00000000-0000-4000-8000-000000000006';
    $this->part->update(['grading_group_id' => $group, 'points_assessment_mode' => 'sum_percent', 'is_required' => false]);
    evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'grading_group_id' => $group, 'is_required' => false, 'points_assessment_mode' => 'sign_adjust', 'sign_adjustment' => null,
    ]);
    evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
    $examPart = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $exam = evaluationDefinition($this, ['short_name' => 'PX', 'teaching_entry_grading_part_id' => $examPart->id]);
    $this->area->update(['grading_part_groups' => [['id' => $group, 'name' => 'Basisgruppe']],
        'grading_level_weights' => [['group_id' => $group, 'weight' => 2], ['part_id' => $examPart->id, 'weight' => 1]],
    ]);
    evaluationEntry($this, $exam, '3');

    $report = evaluationSemester($this);

    expect($report['status'])->toBe('complete')->and($report['result_exact'])->toBe('3');
    expect($report['groups'][0]['status'])->toBe('empty');
    $this->part->update(['is_required' => true]);
    expect(evaluationSemester($this)['result'])->toBeNull();
});

test('evaluates saved nested relative weights and adjustment without mutating real student grades', function () {
    $inner = '00000000-0000-4000-8000-000000000001';
    $basis = '00000000-0000-4000-8000-000000000002';
    $this->part->update(['points_assessment_mode' => 'grade_each', 'grading_group_id' => $inner]);
    $first = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
    $secondPart = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'grading_group_id' => $inner, 'points_assessment_mode' => 'grade_each', 'is_required' => true]);
    $second = evaluationDefinition($this, ['short_name' => 'SA', 'teaching_entry_grading_part_id' => $secondPart->id, 'standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
    $adjustment = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'points_assessment_mode' => 'sign_adjust', 'sign_adjustment' => ['improvement_factor' => '0.25', 'max_improvement' => '1', 'deterioration_factor' => '0.5', 'max_deterioration' => '1']]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'teaching_entry_grading_part_id' => $adjustment->id, 'properties_mode' => 'plus_minus']);
    $this->area->update(['grading_part_groups' => [
        ['id' => $inner, 'name' => 'Innere Gruppe', 'parent_group_id' => $basis, 'weights' => [['teaching_entry_grading_part_id' => $this->part->id, 'weight' => 45], ['teaching_entry_grading_part_id' => $secondPart->id, 'weight' => 55]]],
        ['id' => $basis, 'name' => 'Basis', 'weights' => [['grading_group_id' => $inner, 'weight' => 1.5]]],
    ]]);
    evaluationEntry($this, $first, '3');
    evaluationEntry($this, $signs, '~');
    expect(evaluationSemester($this)['result'])->toBeNull();
    evaluationEntry($this, $second, '2');
    $report = evaluationSemester($this);
    $adjusted = collect($report['parts'])->firstWhere('id', $adjustment->id);
    expect($report['result'])->toBe(2)->and($report['result_exact'])->toBe('93/40')
        ->and($adjusted['trace']['base_exact'])->toBe('49/20')
        ->and($adjusted['trace']['balance_exact'])->toBe('1/2')
        ->and($adjusted['rounded_result'])->toBe(2)
        ->and(collect($report['groups'])->firstWhere('id', $basis)['result_exact'])->toBe('49/20')
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
    evaluationEntry($this, $first, '3', ['date' => '2027-03-01']);
    evaluationEntry($this, $second, '2', ['date' => '2027-03-01']);
    evaluationEntry($this, $signs, '--', ['date' => '2027-03-01']);
    $yearReport = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0]['year'];
    expect($yearReport['result'])->toBe(3)->and($yearReport['result_exact'])->toBe('507/160');
    $adjustment->update(['sign_adjustment' => null]);
    expect(evaluationSemester($this)['result'])->toBeNull();
    $adjustment->delete();
    $signs->delete();
    $this->area->update(['grading_part_groups' => [['id' => $inner, 'name' => 'Basis', 'weights' => [['teaching_entry_grading_part_id' => $this->part->id, 'weight' => 1.5], ['teaching_entry_grading_part_id' => $secondPart->id, 'weight' => 1.3]]]]]);
    $report = evaluationSemester($this);
    expect($report['result_exact'])->toBe('71/28')->and($report['result'])->toBe(3);
});

beforeEach(function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->year->forceFill(['from' => '2026-09-01', 'until' => '2027-08-31', 'sem_2_start' => '2027-02-01'])->save();
    $this->teacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $this->teacher->assignRole('teacher');
    $licence = Licence::firstOrCreate(['name' => 'Lehrertool'], ['long_name' => 'Lehrertool', 'is_selectable' => true]);
    $this->school->licences()->attach($licence->id, ['valid_until' => now()->addYear()->toDateString()]);
    SchoolTool::factory()->create(['school_id' => $this->school->id, 'active_schoolyear_id' => $this->year->id, 'teaching_visible_admin' => true]);
    $this->area = TeachingEntryArea::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'semester_count' => 2, 'semester_1_weight' => 25, 'semester_2_weight' => 75]);
    $this->course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $this->student = User::factory()->create(['school_id' => $this->school->id]);
    $this->roster = TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'sem_grade' => '4']);
    $this->part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
});

function evaluationDefinition($test, array $attributes = []): TeachingEntryDefinition
{
    return TeachingEntryDefinition::factory()->create([
        'school_id' => $test->school->id, 'schoolyear_id' => $test->year->id, 'user_id' => $test->teacher->id,
        'teaching_entry_area_id' => $test->area->id, 'teaching_entry_grading_part_id' => $test->part->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'], ...$attributes,
    ]);
}

function evaluationEntry($test, TeachingEntryDefinition $definition, ?string $grade, array $attributes = []): TeachingCourseStudentEntry
{
    return TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $test->course->id, 'user_id' => $test->student->id, 'type' => $definition->short_name, 'grade' => $grade, 'date' => '2026-10-01', ...$attributes]);
}

function evaluationSemester($test): array
{
    return app(TeachingCourseEvaluationService::class)->report($test->course->fresh(), 1)['students'][0]['semesters'][0];
}

test('keeps the selected plus minus part pending without a fallback points grade', function () {
    $this->part->update(['points_assessment_mode' => 'plus_minus']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    evaluationEntry($this, $definition, '4');
    $report = evaluationSemester($this);
    expect($report['parts'][0]['result'])->toBeNull()
        ->and($report['parts'][0]['status'])->toBe('incomplete')
        ->and($report['parts'][0]['trace']['method'])->toBe('plus_minus')
        ->and($report['parts'][0]['trace'])->not->toHaveKeys(['sum', 'maximum', 'percentage'])
        ->and($report['parts'][0]['issues'][0]['code'])->toBe('part_rule_undefined')
        ->and($report['result'])->toBeNull()
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

test('keeps either newly selected standard grade method pending without a fallback average', function (string $method) {
    $this->part->update(['points_assessment_mode' => $method]);
    $definition = evaluationDefinition($this);
    evaluationEntry($this, $definition, '1');
    evaluationEntry($this, $definition, '5');
    $report = evaluationSemester($this);
    $part = $report['parts'][0];
    expect($part['result'])->toBeNull()->and($part['status'])->toBe('incomplete')
        ->and($part['trace']['method'])->toBe($method)->and($part['trace'])->not->toHaveKeys(['sum', 'percentage', 'balance', 'maximum', 'weights'])
        ->and($part['types'][0]['result'])->toBeNull()->and($part['types'][0]['trace']['values'])->toBe([1, 5])
        ->and($report['result'])->toBeNull()->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with(['grade_each', 'grade_mean']);

test('counts signs across assigned types and semesters without deriving grades or weights', function (string $method, ?string $purpose) {
    $this->part->update(['points_assessment_mode' => $method]);
    $signs = evaluationDefinition($this, ['short_name' => 'MA', 'properties_mode' => 'plus_minus', 'grading_part_weight' => 9]);
    $neutral = evaluationDefinition($this, ['short_name' => 'TW', 'properties_mode' => 'free', 'fixed_properties' => ['+', '0'],
        'property_evaluations' => [['property' => '+', 'evaluation' => 99], ['property' => '0', 'evaluation' => 99]]]);
    $fixed = evaluationDefinition($this, ['short_name' => 'FX', 'properties_mode' => 'fixed', 'fixed_properties' => ['+', '−−−', '0']]);
    $plus = evaluationDefinition($this, ['short_name' => 'PS', 'properties_mode' => 'plus']);
    evaluationEntry($this, $signs, '++');
    evaluationEntry($this, $signs, '--');
    evaluationEntry($this, $neutral, '0');
    evaluationEntry($this, $neutral, '+');
    evaluationEntry($this, $fixed, '−−−');
    evaluationEntry($this, $plus, '++++');
    evaluationEntry($this, $signs, '-', ['date' => '2027-02-01']);
    evaluationEntry($this, $neutral, '0', ['date' => '2027-03-01']);
    evaluationEntry($this, $signs, '++++', ['date' => '2027-09-01']);
    $service = app(TeachingCourseEvaluationService::class);
    foreach ([1 => [2.0, 6], 2 => [-1.0, 2]] as $semester => [$balance, $count]) {
        $report = $service->report($this->course->fresh(), $semester)['students'][0]['semesters'][0];
        $part = $report['parts'][0];
        expect($part['trace']['balance'])->toBe($balance)->and($part['trace']['count'])->toBe($count)
            ->and($part['trace']['purpose'])->toBe($purpose)
            ->and($part['trace']['balance_status'])->toBe('complete')->and($part['trace'])->not->toHaveKeys(['percentage', 'maximum', 'weights', 'adjustments', 'delta'])
            ->and($part['result'])->toBeNull()->and($report['result'])->toBeNull();
        foreach ($part['types'] as $type) {
            expect($type['result'])->toBeNull()->and($type['trace'])->not->toHaveKeys(['grades', 'maximum', 'percentage']);
        }
    }
    $both = $service->report($this->course->fresh(), 3)['students'][0];
    expect(array_column(array_column(array_column($both['semesters'], 'parts'), 0), 'trace'))->toHaveCount(2)
        ->and($both['semesters'][0]['parts'][0]['trace']['balance'])->toBe(2.0)
        ->and($both['semesters'][1]['parts'][0]['trace']['balance'])->toBe(-1.0)
        ->and($both['year']['result'])->toBeNull()->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([['plus_minus', null], ['sign_grade', 'own_grade'], ['sign_adjust', 'adjust_grade']]);

test('distinguishes a recorded neutral zero from missing or unknown sign values', function (?string $value, ?float $balance, string $status) {
    $this->part->update(['points_assessment_mode' => 'plus_minus']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'free', 'fixed_properties' => ['+', '-', '0']]);
    evaluationEntry($this, $definition, $value);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['balance'])->toBe($balance)->and($part['trace']['balance_status'])->toBe($status)
        ->and($part['trace']['count'])->toBe($status === 'complete' ? 1 : 0)->and($part['result'])->toBeNull()
        ->and($part['types'][0]['entries'][0]['status'])->toBe($status === 'complete' ? 'included' : 'incomplete');
})->with([['0', 0.0, 'complete'], ['+++', 3.0, 'complete'], ['−−', -2.0, 'complete'], [null, null, 'incomplete'], ['', null, 'incomplete'], ['F', null, 'incomplete'], ['2', null, 'incomplete']]);

test('calculates own sign grades from strictly increasing signed thresholds', function (string $value, int $grade) {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [4 => -2, 3 => 0, 2 => 2, 1 => 4]]);
    $definition = evaluationDefinition($this, ['properties_mode' => 'free', 'fixed_properties' => ['+', '-', '0']]);
    evaluationEntry($this, $definition, $value);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBe((float) $grade)->and($part['status'])->toBe('complete')
        ->and($part['trace']['thresholds'])->toBe([1 => 4, 2 => 2, 3 => 0, 4 => -2])
        ->and($part['trace'])->not->toHaveKeys(['percentage', 'maximum']);
})->with([['---', 5], ['--', 4], ['-', 4], ['0', 3], ['+', 3], ['++', 2], ['+++', 2], ['++++', 1], ['+++++', 1]]);

test('keeps configured sign grades incomplete for missing or unknown values', function (?string $value) {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [4 => -2, 3 => 0, 2 => 2, 1 => 4]]);
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    evaluationEntry($this, $definition, '++');
    evaluationEntry($this, $definition, $value);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBeNull()->and($part['status'])->toBe('incomplete')->and($part['trace']['balance'])->toBeNull();
})->with([null, '', 'unknown']);

test('applies own sign grade thresholds separately to semester balances and uses net signs', function () {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [4 => -2, 3 => 0, 2 => 2, 1 => 4]]);
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    evaluationEntry($this, $definition, '++++');
    evaluationEntry($this, $definition, '--');
    evaluationEntry($this, $definition, '-', ['date' => '2027-03-01']);
    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0];
    expect($report['semesters'][0]['parts'][0]['result'])->toBe(2.0)
        ->and($report['semesters'][1]['parts'][0]['result'])->toBe(4.0)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

test('keeps fractional sign balances exact and compares them with integer grade thresholds', function (array $values, ?float $balance, ?float $grade) {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [4 => 0, 3 => 1, 2 => 2, 1 => 3]]);
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    foreach ($values as $value) {
        evaluationEntry($this, $definition, $value);
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['balance'])->toBe($balance)->and($part['result'])->toBe($grade)
        ->and($part['trace']['balance_status'])->toBe($balance === null ? 'incomplete' : 'complete');
})->with([[['~'], 0.5, 4.0], [['~', '~'], 1.0, 3.0], [['+', '~'], 1.5, 3.0], [['~', '-'], -0.5, 5.0],
    [['0'], 0.0, 4.0], [[null], null, null], [['~', null], null, null]]);

test('takes exactly one planned standard grade directly without discarding existing repeats', function (array $grades, ?float $result) {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
    foreach ($grades as $grade) {
        evaluationEntry($this, $definition, $grade);
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['method'])->toBe('single_grade')->and($part['result'])->toBe($result)
        ->and($part['types'][0]['entries'])->toHaveCount(count($grades));
    if ($result !== null) {
        expect($part['status'])->toBe('complete')->and($part['trace'])->not->toHaveKeys(['weights', 'percentage']);
    }
})->with([[['2'], 2.0], [[], null], [[null], null], [['2', '3'], null], [['2', null], null]]);

test('keeps multiple planned standard grades pending including separate single-note types', function (string $mode, ?int $count, bool $secondType) {
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => $mode, 'count' => $count]]);
    evaluationEntry($this, $definition, '2');
    if ($secondType) {
        $second = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
        evaluationEntry($this, $second, '3');
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBeNull()->and($part['trace']['method'])->toBe('grade_each')
        ->and($part['issues'][0]['code'])->toBe('part_rule_undefined');
})->with([['fixed', 2, false], ['fixed', 3, false], ['unlimited', null, false], ['single', null, true]]);

test('averages fixed-count standard grades separately per semester in chronological order', function (array $mean, float $expected) {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 2, 'mean' => $mean]]);
    $later = evaluationEntry($this, $definition, '3', ['date' => '2026-11-01']);
    $earlier = evaluationEntry($this, $definition, '1', ['date' => '2026-10-01']);
    evaluationEntry($this, $definition, '2', ['date' => '2027-03-01']);
    evaluationEntry($this, $definition, '4', ['date' => '2027-04-01']);
    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3)['students'][0];
    $part = $report['semesters'][0]['parts'][0];
    expect($part['result'])->toBe($expected)->and($part['status'])->toBe('complete')
        ->and($part['trace']['method'])->toBe('standard_grade_mean')
        ->and(array_column($part['trace']['work_slots'], 'entry_id'))->toBe([$earlier->id, $later->id])
        ->and($part['trace']['actual_count'])->toBe(2)
        ->and($report['semesters'][1]['parts'][0]['result'])->toBe($expected + 1)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([[['mode' => 'equal'], 2.0], [['mode' => 'weighted', 'weights' => [70, 30]], 1.6], [['mode' => 'weighted', 'weights' => [0, 100]], 3.0]]);

test('keeps fixed averages incomplete for missing unknown extra or ambiguous works', function (array $grades, bool $sameDate, string $issue) {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [70, 30]]]]);
    foreach ($grades as $index => $grade) {
        evaluationEntry($this, $definition, $grade, ['date' => $sameDate ? '2026-10-01' : '2026-10-'.sprintf('%02d', $index + 1)]);
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBeNull()->and($part['status'])->toBe('incomplete')
        ->and(array_column($part['issues'], 'code'))->toContain($issue)
        ->and($part['types'][0]['entries'])->toHaveCount(count($grades));
})->with([[['1'], false, 'standard_grade_count_incomplete'], [['1', null], false, 'standard_grade_count_incomplete'], [['1', 'unknown'], false, 'standard_grade_count_incomplete'], [['1', '3', '2'], false, 'standard_grade_count_incomplete'], [['1', '3'], true, 'standard_grade_order_ambiguous']]);

test('same-date work order does not affect equal weights and year-wide periods are not merged', function () {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [50, 50]]]]);
    evaluationEntry($this, $definition, '1');
    evaluationEntry($this, $definition, '3');
    expect(evaluationSemester($this)['parts'][0]['result'])->toBe(2.0);
    $this->area->update(['semester_count' => 1]);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBeNull()->and(array_column($part['issues'], 'code'))->toContain('standard_grade_semester_structure');
});

test('does not average invalid persisted weights or combine multiple standard types without a rule', function (bool $secondType) {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => $secondType ? [70, 30] : [70, 29]]]]);
    evaluationEntry($this, $definition, '1', ['date' => '2026-10-01']);
    evaluationEntry($this, $definition, '3', ['date' => '2026-11-01']);
    if ($secondType) {
        $other = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'single', 'count' => null]]);
        evaluationEntry($this, $other, '2');
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result'])->toBeNull()->and($part['status'])->toBe('incomplete')
        ->and(array_column($part['issues'], 'code'))->toContain($secondType ? 'part_rule_undefined' : 'standard_grade_weights_invalid');
})->with([false, true]);

test('keeps a nonterminating standard grade average exact without rounding', function () {
    $this->part->update(['points_assessment_mode' => 'grade_mean']);
    $definition = evaluationDefinition($this, ['standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 3, 'mean' => ['mode' => 'equal']]]);
    foreach (['1', '2', '5'] as $index => $grade) {
        evaluationEntry($this, $definition, $grade, ['date' => '2026-10-'.sprintf('%02d', $index + 1)]);
    }
    $part = evaluationSemester($this)['parts'][0];
    expect($part['result_exact'])->toBe('8/3')->and($part['result'])->toBe(8 / 3)->and($part['status'])->toBe('complete');
});

test('does not present a partial sign sum as a complete balance', function () {
    $this->part->update(['points_assessment_mode' => 'plus_minus']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    evaluationEntry($this, $definition, '++');
    evaluationEntry($this, $definition, null);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['values'])->toBe([2])->and($part['trace']['balance'])->toBeNull()
        ->and($part['trace']['balance_status'])->toBe('incomplete');
});

test('does not invent a zero balance for absent evaluations', function () {
    $this->part->update(['points_assessment_mode' => 'plus_minus']);
    evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['count'])->toBe(0)->and($part['trace']['balance'])->toBeNull()->and($part['trace']['balance_status'])->toBe('empty');
});

test('uses existing mirrored work exclusion for sign balances', function () {
    $this->part->update(['points_assessment_mode' => 'plus_minus']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'finish_until_date' => '2026-10-01']);
    foreach ([1, 2] as $repeat) {
        evaluationEntry($this, $definition, '++', ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    }
    $report = evaluationSemester($this);
    expect($report['parts'][0]['trace']['values'])->toBe([2])->and($report['parts'][0]['trace']['count'])->toBe(1)
        ->and($report['parts'][0]['trace']['balance'])->toBeNull()->and($report['excluded_entries'][0]['issues'][0]['code'])->toBe('duplicate_work');
});

test('reports exact unrounded grades with semester boundaries and no official grade writes', function () {
    $definition = evaluationDefinition($this);
    foreach (['1', '1', '2'] as $grade) {
        evaluationEntry($this, $definition, $grade);
    }
    evaluationEntry($this, $definition, '5', ['date' => '2027-02-01']);
    $response = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1")
        ->assertOk()->assertJsonPath('data.rounding', false)->assertJsonPath('data.students.0.semesters.0.result_exact', '4/3');
    expect($response->json('data.students.0.semesters.0.parts.0.types.0.entries'))->toHaveCount(3);
    expect($this->roster->fresh()->sem_grade)->toBe('4');
});

test('compares decimal deficit and point thresholds without floating point boundary errors', function (string $mode) {
    $definition = evaluationDefinition($this, ['properties_mode' => 'free', 'free_grading_mode' => $mode,
        'property_evaluations' => [['property' => 'a', 'evaluation' => 0.1], ['property' => 'b', 'evaluation' => 0.2], ['property' => 'max', 'evaluation' => 0.3]],
        'free_deficit_grade_thresholds' => [1 => 0.3, 2 => 0.4, 3 => 0.5, 4 => 0.6],
        'free_points_grade_thresholds' => [1 => 0.3, 2 => 0.2, 3 => 0.1, 4 => 0],
    ]);
    evaluationEntry($this, $definition, 'a');
    evaluationEntry($this, $definition, 'b');
    $report = evaluationSemester($this);
    expect($report['result'])->toBe(1.0)->and($report['parts'][0]['types'][0]['trace']['sum_exact'])->toBe('3/10');
})->with(['deficit_points', 'points']);

test('inherits point type weighting from parent regardless cached child choice', function () {
    $this->part->update(['allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual', 'individual_points_weighting_mode' => 'points']);
    $first = evaluationDefinition($this, ['short_name' => 'A', 'properties_mode' => 'points', 'maximum_points' => 10, 'points_grade_thresholds' => [1 => 9, 2 => 7, 3 => 5, 4 => 3], 'grading_part_weight' => 50, 'grading_part_assessment_mode' => 'other']);
    $second = evaluationDefinition($this, ['short_name' => 'B', 'properties_mode' => 'points', 'maximum_points' => 20, 'points_grade_thresholds' => [1 => 18, 2 => 14, 3 => 10, 4 => 6], 'grading_part_weight' => 1]);
    evaluationEntry($this, $first, '9');
    evaluationEntry($this, $second, '5');
    expect(evaluationSemester($this)['result_exact'])->toBe('11/3');
});

test('makes missing special mappings explicit and ignores intentionally ignored values', function () {
    $definition = evaluationDefinition($this, ['property_evaluations' => [['property' => 'F', 'evaluation' => 'ignored']]]);
    evaluationEntry($this, $definition, '2');
    evaluationEntry($this, $definition, 'F');
    expect(evaluationSemester($this)['result'])->toBe(2.0);
    evaluationEntry($this, $definition, 'NA');
    $report = evaluationSemester($this);
    expect($report['status'])->toBe('incomplete')->and($report['result'])->toBeNull();
    expect($report['parts'][0]['types'][0]['issues'][0]['code'])->toBe('unmapped_value');
});

test('does not count mirrored works twice and flags duplicate mirrors', function () {
    $definition = evaluationDefinition($this);
    $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'type' => $definition->short_name, 'groups' => [['student_ids' => [$this->student->id], 'grade' => '5']]]);
    evaluationEntry($this, $definition, '2', ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    expect(evaluationSemester($this)['result'])->toBe(2.0);
    evaluationEntry($this, $definition, '2', ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    $report = evaluationSemester($this);
    expect($report['parts'][0]['types'][0]['entries'])->toHaveCount(1)->and($report['issues'][0]['code'])->toBe('duplicate_work');
});

test('keeps undated entries unassigned and required empty parts incomplete', function () {
    $definition = evaluationDefinition($this);
    $this->part->update(['is_required' => true]);
    evaluationEntry($this, $definition, '2', ['date' => null]);
    $report = evaluationSemester($this);
    expect($report['result'])->toBeNull()->and($report['excluded_entries'])->toHaveCount(1)
        ->and($report['parts'][0]['issues'][0]['code'])->toBe('required_part_empty');
});

test('rejects foreign teachers and other schoolyears on evaluation endpoint', function () {
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $other->assignRole('teacher');
    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations";
    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();
    $this->teacher->update(['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id]);
    $this->actingAs($this->teacher->fresh(), 'sanctum')->getJson($url)->assertForbidden();
});

test('calculation switch blocks reports and preserves settings and entries when reenabled', function () {
    $definition = evaluationDefinition($this);
    $entry = evaluationEntry($this, $definition, '2');
    $this->teacher->forceFill(['teaching_grade_columns_by_schoolyear' => [
        $this->year->id => ['show_calculated_grade_by_course' => [$this->course->id => true]],
    ]])->save();
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations";
    $this->getJson('/api/admin/teaching/load_settings')->assertOk()->assertJsonPath('settings.teaching_calculations_enabled', true);
    $this->getJson($url)->assertOk();

    $this->postJson('/api/admin/teaching/save_settings', ['teaching_calculations_enabled' => false])
        ->assertOk()->assertJsonPath('settings.teaching_calculations_enabled', false);
    $this->getJson('/api/admin/teaching/load_settings')->assertOk()->assertJsonPath('settings.teaching_calculations_enabled', false);
    $this->getJson($url)->assertForbidden();
    expect($entry->fresh()->grade)->toBe('2')
        ->and(data_get($this->teacher->fresh()->teaching_grade_columns_by_schoolyear, "{$this->year->id}.show_calculated_grade_by_course.{$this->course->id}"))->toBeTrue();

    $this->postJson('/api/admin/teaching/save_settings', ['teaching_calculations_enabled' => true])
        ->assertOk()->assertJsonPath('settings.teaching_calculations_enabled', true);
    $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.semesters.0.result', 2);
});

test('switches course grades for the owner without changing assigned grades or the simulation baseline', function () {
    $points = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 100]);
    $exam = evaluationDefinition($this, [
        'name' => 'Prüfung', 'short_name' => 'PR', 'teaching_entry_grading_part_id' => null,
    ]);
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $this->area->update([
        'semester_count' => 1,
        'exclude_unassigned_from_grade' => true,
        'partial_note_drafts' => [
            ['id' => 'points', 'name' => 'Aufträge', 'mode' => 'at_50', 'entry_definition_ids' => [$points->id]],
            ['id' => 'exam', 'name' => 'Abschluss', 'mode' => 'direct_grade', 'entry_definition_ids' => [$exam->id], 'weight' => 99],
        ],
    ]);
    $this->roster->update(['sem_grade' => '2']);
    evaluationEntry($this, $points, '25');
    $examEntry = evaluationEntry($this, $exam, '1');
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations";

    $this->getJson('/api/admin/teaching/load_settings')->assertOk()->assertJsonPath('settings.teaching_grade_calculation_mode', 'legacy');
    $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.year.result', 5);
    $this->postJson('/api/admin/teaching/save_settings', ['teaching_grade_calculation_mode' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors('teaching_grade_calculation_mode');
    $this->postJson('/api/admin/teaching/save_settings', ['teaching_grade_calculation_mode' => 'proposed'])
        ->assertOk()->assertJsonPath('settings.teaching_grade_calculation_mode', 'proposed');
    $this->getJson('/api/admin/teaching/load_settings')->assertOk()->assertJsonPath('settings.teaching_grade_calculation_mode', 'proposed');

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.calculation_mode', 'proposed')
        ->assertJsonPath('data.students.0.semesters.0.result', 3)
        ->assertJsonPath('data.students.0.year.result', 3)
        ->assertJsonPath('data.students.0.year.result_exact', null);
    $this->getJson("$url?simulation=1")->assertOk()
        ->assertJsonMissingPath('data.calculation_mode')
        ->assertJsonPath('data.students.0.year.result', 5);
    expect($this->roster->fresh()->sem_grade)->toBe('2')
        ->and($examEntry->fresh()->grade)->toBe('1');

    $this->area->update(['partial_note_drafts' => []]);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.students.0.year.status', 'incomplete')
        ->assertJsonPath('data.students.0.year.result', null);
    $this->postJson('/api/admin/teaching/save_settings', ['teaching_grade_calculation_mode' => 'legacy'])
        ->assertOk()->assertJsonPath('settings.teaching_grade_calculation_mode', 'legacy');
    $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.year.result', 5);
});

test('uses authoritative area semester weights and work completion date', function () {
    $definition = evaluationDefinition($this);
    evaluationEntry($this, $definition, '1');
    $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'type' => $definition->short_name, 'finish_until_date' => '2027-02-01']);
    evaluationEntry($this, $definition, '5', ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    $schema = TeachingSchema::query()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id, 'schema_id' => 'old', 'name' => 'Alt', 'grading' => ['semester_count' => 1, 'semester_1_weight' => 100, 'semester_2_weight' => 0]]);
    $this->course->update(['teaching_schema_id' => 'old']);
    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 3);
    expect($report['semester_count'])->toBe(2)->and($report['students'][0]['semesters'][0]['result'])->toBe(1.0)
        ->and($report['students'][0]['semesters'][1]['result'])->toBe(5.0)->and($report['students'][0]['year']['result'])->toBe(4.0);
});

test('reports invalid semester bounds even without entries', function () {
    $this->year->forceFill(['sem_2_start' => '2028-02-01'])->save();
    expect(evaluationSemester($this)['issues'][0]['code'])->toBe('invalid_period');
});

test('uses owner semester boundary fallback', function () {
    $this->year->forceFill(['sem_2_start' => null])->save();
    $this->teacher->forceFill(['teaching_count_for_semester_2_date' => '2027-02-01'])->save();
    $definition = evaluationDefinition($this);
    evaluationEntry($this, $definition, '2');
    expect(evaluationSemester($this)['result'])->toBe(2.0);
});

test('does not silently weight an unsupported other assessment', function () {
    $definition = evaluationDefinition($this, ['grading_part_assessment_mode' => 'other']);
    evaluationEntry($this, $definition, '2');
    $report = evaluationSemester($this);
    expect($report['result'])->toBeNull()->and($report['parts'][0]['issues'][0]['code'])->toBe('other_rule_missing');
});

test('calculates custom plus counts using the configured summation flag', function (bool $sum, string $expected) {
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus', 'sum_plus_evaluations' => $sum, 'maximum_plus_grade_thresholds' => [1 => 8, 2 => 6, 3 => 4, 4 => 2]]);
    evaluationEntry($this, $definition, '++++');
    evaluationEntry($this, $definition, '++++');
    expect(evaluationSemester($this)['result_exact'])->toBe($expected);
})->with([[true, '1'], [false, '3']]);

test('calculates standard plus percentage using work maximum and reports missing manual maximum', function () {
    $definition = evaluationDefinition($this, ['properties_mode' => 'plus', 'allows_maximum_plus' => true, 'maximum_plus_grading_mode' => 'standard_percentage']);
    $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'type' => $definition->short_name, 'maximum_plus' => 8]);
    evaluationEntry($this, $definition, '+++++++', ['source' => 'course_work', 'teaching_course_work_id' => $work->id]);
    expect(evaluationSemester($this)['result'])->toBe(1.0);
    evaluationEntry($this, $definition, '+');
    $report = evaluationSemester($this);
    expect($report['result'])->toBeNull()->and($report['parts'][0]['types'][0]['issues'][0]['code'])->toBe('missing_plus_maximum');
});

test('discloses rounding disabled and unresolved adjustment target', function () {
    $base = evaluationDefinition($this, ['short_name' => 'A']);
    $sign = evaluationDefinition($this, ['short_name' => 'B', 'properties_mode' => 'plus_minus', 'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'balance_rounding']);
    evaluationEntry($this, $base, '2');
    evaluationEntry($this, $sign, '+++');
    $report = evaluationSemester($this);
    expect($report['result'])->toBe(2.0)->and($report['parts'][0]['issues'][0]['code'])->toBe('rounding_disabled');
    $sign->update(['grading_part_other_assessment_mode' => 'balance_adjustment', 'grading_part_plus_adjustment' => 0.1, 'grading_part_minus_adjustment' => 0.2]);
    $report = evaluationSemester($this);
    expect($report['result'])->toBeNull()->and($report['parts'][0]['trace']['adjustments'][0]['delta'])->toBe(-0.3)
        ->and($report['parts'][0]['trace']['adjustments'][0]['applied'])->toBeFalse();
});

test('calculates fixed percentage grades from summed points at exact boundaries', function (string $points, float $grade) {
    $this->part->update(['allowed_entry_types' => 'points', 'points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 100,
        'points_grade_thresholds' => null]);
    evaluationEntry($this, $definition, $points);

    $report = evaluationSemester($this);

    expect($report['parts'][0]['result'])->toBe($grade)
        ->and($report['parts'][0]['trace']['method'])->toBe('sum_percent')
        ->and($report['parts'][0]['trace']['maximum'])->toBe(100.0)
        ->and($report['parts'][0]['issues'])->toBeEmpty();
})->with([
    ['0', 5.0], ['49.999', 5.0], ['50', 4.0], ['62.499', 4.0], ['62.5', 3.0],
    ['74.999', 3.0], ['75', 2.0], ['87.499', 2.0], ['87.5', 1.0], ['100', 1.0],
]);

test('sums repeated points against their own maxima and leaves unrecorded types and other parts alone', function () {
    $this->part->update(['allowed_entry_types' => 'all', 'points_assessment_mode' => 'sum_percent']);
    $first = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 4, 'points_grade_thresholds' => null]);
    $second = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 8, 'points_grade_thresholds' => null]);
    evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 100]);
    $otherType = evaluationDefinition($this, ['properties_mode' => 'plus_minus']);
    evaluationEntry($this, $first, '3');
    evaluationEntry($this, $first, '1');
    evaluationEntry($this, $second, '6');
    evaluationEntry($this, $otherType, '+');

    $report = evaluationSemester($this);

    expect($report['parts'][0]['result'])->toBe(3.0)
        ->and($report['parts'][0]['trace']['sum'])->toBe(10.0)
        ->and($report['parts'][0]['trace']['maximum'])->toBe(16.0)
        ->and($report['parts'][0]['trace']['percentage'])->toBe(62.5)
        ->and($report['parts'][0]['issues'])->toBeEmpty()
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

test('leaves an empty point sum ungraded and rejects invalid point values', function () {
    $this->part->update(['allowed_entry_types' => 'points', 'points_assessment_mode' => 'sum_percent']);
    $definition = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 5]);
    expect(evaluationSemester($this)['parts'][0]['result'])->toBeNull();

    evaluationEntry($this, $definition, '6');

    $report = evaluationSemester($this);
    expect($report['parts'][0]['result'])->toBeNull()->and($report['parts'][0]['issues'])->not->toBeEmpty();
});

test('calculates overall exact decimal point sums but blocks repeated type ambiguity', function () {
    $this->part->update(['allowed_entry_types' => 'points', 'points_assessment_mode' => 'overall']);
    $first = evaluationDefinition($this, ['short_name' => 'A', 'properties_mode' => 'points', 'maximum_points' => 0.2]);
    $second = evaluationDefinition($this, ['short_name' => 'B', 'properties_mode' => 'points', 'maximum_points' => 0.3]);
    $this->part->update(['overall_points_grade_thresholds' => [1 => 0.3, 2 => 0.2, 3 => 0.1, 4 => 0]]);
    evaluationEntry($this, $first, '0.1');
    evaluationEntry($this, $second, '0.2');
    expect(evaluationSemester($this)['result'])->toBe(1.0);
    evaluationEntry($this, $first, '0.1');
    $report = evaluationSemester($this);
    expect($report['result'])->toBeNull()->and($report['parts'][0]['issues'][0]['code'])->toBe('repeated_overall_type');
});

test('sign balance uses sign value for old signs and custom decimal scale levels', function () {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [1 => 2, 2 => 1, 3 => 0, 4 => -4]]);
    $definition = evaluationDefinition($this, [
        'properties_mode' => 'plus_minus',
        'fixed_properties' => ['+', '-', 'P'],
        'property_evaluations' => [['property' => 'P', 'evaluation' => 0.25]],
    ]);
    foreach (['++', '~', '−', 'P'] as $value) {
        evaluationEntry($this, $definition, $value);
    }

    $report = evaluationSemester($this);
    $part = $report['parts'][0];
    $type = $part['types'][0];

    expect($type['status'])->toBe('complete')
        ->and($type['trace']['values'])->toEqual([2, 0.5, -1, 0.25])
        ->and($type['trace']['sum_exact'])->toBe('7/4')
        ->and($type['trace']['rule_label'])->not->toContain('Jedes Plus zählt +1')->not->toContain('~ zählt +0,5')
        ->and($part['status'])->toBe('complete')
        ->and($part['trace']['balance_status'])->toBe('complete')
        ->and($part['trace']['balance'])->toBe(1.75)
        ->and($part['trace']['balance_exact'])->toBe('7/4')
        ->and($part['trace']['rule_label'])->not->toContain('Jedes Plus zählt +1')->not->toContain('~ zählt +0,5')
        ->and($part['result'])->toBe(2.0);
});

test('plus minus outside sign balance keeps stored special code mappings and configured levels', function () {
    $this->part->update(['points_assessment_mode' => 'individual']);
    $definition = evaluationDefinition($this, [
        'properties_mode' => 'plus_minus',
        'fixed_properties' => ['+', '-', 'P'],
        'property_evaluations' => [
            ['property' => 'P', 'evaluation' => 0.25],
            ['property' => 'NA', 'evaluation' => 'ignored'],
            ['property' => 'VL', 'evaluation' => -0.5],
        ],
        'grading_part_assessment_mode' => 'other',
        'grading_part_other_assessment_mode' => 'balance_rounding',
    ]);
    foreach (['P', 'NA', 'VL'] as $value) {
        evaluationEntry($this, $definition, $value);
    }

    $type = evaluationSemester($this)['parts'][0]['types'][0];
    expect($type['status'])->toBe('complete')
        ->and($type['issues'])->toBe([])
        ->and(array_column($type['entries'], 'status'))->toBe(['included', 'ignored', 'included'])
        ->and($type['entries'][1]['numeric_value'])->toBeNull()
        ->and($type['trace']['values'])->toEqual([0.25, -0.5])
        ->and($type['trace']['sum_exact'])->toBe('-1/4');
});

test('legacy plus minus outside sign balance keeps previous zero and tilde handling', function () {
    $this->part->update(['points_assessment_mode' => 'individual']);
    $definition = evaluationDefinition($this, [
        'properties_mode' => 'plus_minus',
        'fixed_properties' => [],
        'property_evaluations' => [],
        'grading_part_assessment_mode' => 'other',
        'grading_part_other_assessment_mode' => 'balance_rounding',
    ]);
    foreach (['0', '~', '++'] as $value) {
        evaluationEntry($this, $definition, $value);
    }

    $type = evaluationSemester($this)['parts'][0]['types'][0];
    expect(array_column($type['entries'], 'status'))->toBe(['incomplete', 'incomplete', 'included'])
        ->and($type['entries'][0]['issues'][0]['code'])->toBe('unmapped_value')
        ->and($type['entries'][1]['issues'][0]['code'])->toBe('unmapped_value')
        ->and($type['trace']['values'])->toEqual([2]);
});

test('only plus and legacy plus minus keep compatible balance values in sign parts', function () {
    $this->part->update(['points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [1 => 6, 2 => 5, 3 => 0, 4 => -4]]);
    $plusOnly = evaluationDefinition($this, [
        'short_name' => 'PS', 'properties_mode' => 'plus', 'fixed_properties' => ['+'],
    ]);
    $legacyPlusMinus = evaluationDefinition($this, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);
    evaluationEntry($this, $plusOnly, '+++');
    evaluationEntry($this, $legacyPlusMinus, '++');
    evaluationEntry($this, $legacyPlusMinus, '~');

    $part = evaluationSemester($this)['parts'][0];
    expect($part['trace']['balance'])->toBe(5.5)
        ->and($part['trace']['balance_exact'])->toBe('11/2')
        ->and($part['result'])->toBe(2.0);
});

test('without opt-in unassigned graded types still block the grade and return diagnosis', function () {
    expect($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse();
    $selected = evaluationDefinition($this, ['short_name' => 'SA', 'name' => 'Schularbeit']);
    evaluationEntry($this, $selected, '2');
    $unassigned = evaluationDefinition($this, ['short_name' => 'UA', 'name' => 'Nicht zugeordnet', 'teaching_entry_grading_part_id' => null]);
    evaluationEntry($this, $unassigned, '5', ['date' => '2026-10-05']);

    $report = evaluationSemester($this);

    expect($report['status'])->toBe('incomplete')
        ->and($report['result'])->toBeNull()
        ->and(collect($report['issues'])->pluck('code'))->toContain('unassigned_type')
        ->and($report['unassigned_types'])->toHaveCount(1)
        ->and($report['unassigned_types'][0]['id'])->toBe($unassigned->id)
        ->and($report['unassigned_types'][0]['entries'])->toHaveCount(1);
});

test('directly activated leistungsart yields the school grade despite unselected leistungsart data', function () {
    $this->area->update(['semester_count' => 1, 'semester_1_weight' => 100, 'semester_2_weight' => 0]);
    $this->part->delete();

    $selected = evaluationDefinition($this, [
        'short_name' => 'SA', 'name' => 'Ausgewählte Schularbeit', 'teaching_entry_grading_part_id' => null,
    ]);
    $notSelected = evaluationDefinition($this, [
        'short_name' => 'NS', 'name' => 'Nicht ausgewählte Leistungsart', 'teaching_entry_grading_part_id' => null,
    ]);
    evaluationEntry($this, $selected, '2', ['date' => '2026-10-05']);
    evaluationEntry($this, $selected, '1', ['date' => '2026-10-20']);
    evaluationEntry($this, $notSelected, '5', ['date' => '2026-10-10']);
    evaluationEntry($this, $notSelected, '5', ['date' => '2026-10-12']);

    $before = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 1)['students'][0]['semesters'][0];
    expect($before['status'])->toBe('incomplete')
        ->and($before['result'])->toBeNull()
        ->and(collect($before['issues'])->pluck('code'))->toContain('unassigned_type');

    $created = $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'direct_entry_definition_id' => $selected->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.is_direct_grading', true)
        ->assertJsonPath('data.allowed_entry_types', 'grades')
        ->assertJsonPath('entry_area.exclude_unassigned_from_grade', true);
    $partId = $created->json('data.id');

    expect($selected->fresh()->teaching_entry_grading_part_id)->toBe($partId)
        ->and($notSelected->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeTrue();

    $report = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 1)['students'][0];
    $semester = $report['semesters'][0];

    expect($semester['status'])->toBe('complete')
        ->and($semester['result_exact'])->toBe('3/2')
        ->and($semester['result'])->toBe(1.5)
        ->and($semester['issues'])->toBe([])
        ->and($report['year']['result_exact'])->toBe('3/2')
        ->and(collect($semester['unassigned_types'])->pluck('id')->all())->toBe([$notSelected->id])
        ->and($semester['unassigned_types'][0]['entries'])->toHaveCount(2)
        ->and(collect($semester['unassigned_types'][0]['entries'])->pluck('raw_value')->all())->toBe(['5', '5'])
        ->and(collect($semester['parts'])->flatMap(fn (array $part): array => array_column($part['types'], 'id'))->all())->toBe([$selected->id]);

    $response = $this->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1")
        ->assertOk()
        ->assertJsonPath('data.students.0.semesters.0.status', 'complete')
        ->assertJsonPath('data.students.0.semesters.0.result', 1.5);
    expect(collect($response->json('data.students.0.semesters.0.issues'))->pluck('code'))->not->toContain('unassigned_type');
});

test('opt-in survives removing the direct part and never blocks unassigned types afterwards', function () {
    $this->area->update(['semester_count' => 1, 'semester_1_weight' => 100, 'semester_2_weight' => 0]);
    $this->part->delete();

    $selected = evaluationDefinition($this, [
        'short_name' => 'SA', 'teaching_entry_grading_part_id' => null,
    ]);
    $other = evaluationDefinition($this, [
        'short_name' => 'OB', 'teaching_entry_grading_part_id' => null,
    ]);
    evaluationEntry($this, $selected, '1', ['date' => '2026-10-05']);
    evaluationEntry($this, $other, '5', ['date' => '2026-10-06']);

    $this->actingAs($this->teacher, 'sanctum');
    $partId = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id,
        'direct_entry_definition_id' => $selected->id,
    ])->assertCreated()->json('data.id');

    $graded = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 1)['students'][0]['semesters'][0];
    expect($graded['result'])->toBe(1.0)
        ->and(collect($graded['issues'])->pluck('code'))->not->toContain('unassigned_type');

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$partId}")->assertNoContent();

    expect($this->area->fresh()->exclude_unassigned_from_grade)->toBeTrue()
        ->and($selected->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($selected->fresh()->exists)->toBeTrue()
        ->and($this->roster->fresh()->sem_grade)->toBe('4');

    $after = app(TeachingCourseEvaluationService::class)->report($this->course->fresh(), 1)['students'][0]['semesters'][0];
    expect(collect($after['issues'])->pluck('code'))->not->toContain('unassigned_type')
        ->and($after['status'])->toBe('empty')
        ->and(collect($after['unassigned_types'])->pluck('id')->sort()->values()->all())->toBe(collect([$selected->id, $other->id])->sort()->values()->all());
});

function groupPointsPart($test, ?string $groupId, array $attributes = []): TeachingEntryGradingPart
{
    return TeachingEntryGradingPart::factory()->create([
        'school_id' => $test->school->id, 'schoolyear_id' => $test->year->id, 'user_id' => $test->teacher->id,
        'teaching_entry_area_id' => $test->area->id, 'grading_group_id' => $groupId,
        'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual', ...$attributes,
    ]);
}

test('sums unequal point types as raw points at exact preset boundaries for at and over 50', function (array $rule, string $aPoints, string $bPoints, float $expectedSum, float $expectedPercentage, int $expectedGrade) {
    $groupId = '00000000-0000-4000-8000-000000000101';
    $this->part->update(['grading_group_id' => $groupId, 'is_required' => true, 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual']);
    $partB = groupPointsPart($this, $groupId, ['is_required' => true]);
    $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20, 'points_grade_thresholds' => [1 => 18, 2 => 15, 3 => 12, 4 => 10]]);
    $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 60, 'points_grade_thresholds' => [1 => 54, 2 => 45, 3 => 36, 4 => 30]]);
    evaluationEntry($this, $typeA, $aPoints);
    evaluationEntry($this, $typeB, $bPoints);
    $this->area->update([
        'grading_part_groups' => [[...$rule, 'id' => $groupId, 'name' => 'Punktegruppe', 'weights' => [['part_id' => $this->part->id, 'weight' => 1], ['part_id' => $partB->id, 'weight' => 1]]]],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 2]],
    ]);

    $semester = evaluationSemester($this);
    $group = collect($semester['groups'])->firstWhere('id', $groupId);

    expect($group['status'])->toBe('complete')
        ->and($group['result'])->toBe((float) $expectedGrade)
        ->and($group['result_exact'])->toBe((string) $expectedGrade)
        ->and($group['trace']['method'])->toBe('group_points_sum')
        ->and($group['trace']['sum'])->toBe($expectedSum)
        ->and($group['trace']['maximum'])->toBe(80.0)
        ->and($group['trace']['percentage'])->toBe($expectedPercentage)
        ->and($group['trace'])->not->toHaveKey('weights')
        ->and($semester['status'])->toBe('complete')
        ->and($semester['result'])->toBe($expectedGrade)
        ->and($semester['result_exact'])->toBe((string) $expectedGrade)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
})->with([
    'at 50 exact 50 is grade 4' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'at_50'], '10', '30', 40.0, 50.0, 4],
    'at 50 below 50 is grade 5' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'at_50'], '9.9', '30', 39.9, 49.875, 5],
    'at 50 above 50 is grade 4' => [['preset_pass_threshold' => 'at_50'], '10.1', '30', 40.1, 50.125, 4],
    'at 50 exact 62.5 is grade 3' => [['preset_pass_threshold' => 'at_50'], '10', '40', 50.0, 62.5, 3],
    'at 50 below 62.5 is grade 4' => [['preset_pass_threshold' => 'at_50'], '9.9', '40', 49.9, 62.375, 4],
    'at 50 exact 75 is grade 2' => [['preset_pass_threshold' => 'at_50'], '10', '50', 60.0, 75.0, 2],
    'at 50 below 75 is grade 3' => [['preset_pass_threshold' => 'at_50'], '9.9', '50', 59.9, 74.875, 3],
    'at 50 exact 87.5 is grade 1' => [['preset_pass_threshold' => 'at_50'], '10', '60', 70.0, 87.5, 1],
    'at 50 below 87.5 is grade 2' => [['preset_pass_threshold' => 'at_50'], '9.9', '60', 69.9, 87.375, 2],
    'over 50 exact 50 is grade 5' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'over_50'], '10', '30', 40.0, 50.0, 5],
    'over 50 with missing calculation_type exact 50 is grade 5' => [['preset_pass_threshold' => 'over_50'], '10', '30', 40.0, 50.0, 5],
    'over 50 just above 50 is grade 4' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'over_50'], '10.1', '30', 40.1, 50.125, 4],
    'over 50 exact 62.5 is grade 3' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'over_50'], '10', '40', 50.0, 62.5, 3],
    'over 50 exact 87.5 is grade 1' => [['calculation_type' => 'preset', 'preset_pass_threshold' => 'over_50'], '10', '60', 70.0, 87.5, 1],
    'unequal raw sums beat equal child grades' => [['preset_pass_threshold' => 'at_50'], '18', '12', 30.0, 37.5, 5],
]);

test('pools raw points per repetition without individual thresholds or inner weights and keeps weights stored', function () {
    $groupId = '00000000-0000-4000-8000-000000000102';
    $this->part->update(['grading_group_id' => $groupId, 'is_required' => true, 'points_assessment_mode' => 'individual']);
    $partB = groupPointsPart($this, $groupId, ['is_required' => true]);
    $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 10, 'points_grade_thresholds' => [1 => 9, 2 => 7, 3 => 5, 4 => 2]]);
    $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 30, 'points_grade_thresholds' => [1 => 28, 2 => 26, 3 => 24, 4 => 22]]);
    $innerWeights = [['part_id' => $this->part->id, 'weight' => 99], ['part_id' => $partB->id, 'weight' => 1]];
    $this->area->update([
        'grading_part_groups' => [['id' => $groupId, 'name' => 'Punkte', 'preset_pass_threshold' => 'at_50', 'weights' => $innerWeights]],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 1]],
    ]);
    evaluationEntry($this, $typeA, '9');
    evaluationEntry($this, $typeB, '21');

    $first = evaluationSemester($this);
    $group = collect($first['groups'])->firstWhere('id', $groupId);
    // Child grades are 1 and 5; weighted inner average would be 26/25. Raw points are 30 of 40 = 75 % -> grade 2.
    expect($group['result_exact'])->toBe('2')->and($group['trace']['sum_exact'])->toBe('30')->and($group['trace']['maximum_exact'])->toBe('40');

    evaluationEntry($this, $typeA, '0', ['date' => '2026-10-15']);
    $repeated = evaluationSemester($this);
    $group = collect($repeated['groups'])->firstWhere('id', $groupId);
    // Second repetition of type A adds its 10 maximum points again: 30 of 50 = 60 % -> grade 4.
    expect($group['result_exact'])->toBe('4')
        ->and($group['trace']['sum_exact'])->toBe('30')
        ->and($group['trace']['maximum_exact'])->toBe('50')
        ->and($group['trace']['count'])->toBe(3)
        ->and($group['trace']['percentage'])->toBe(60.0);

    $typeA->update(['points_grade_thresholds' => null]);
    $typeB->update(['points_grade_thresholds' => null]);
    $withoutIndividualThresholds = evaluationSemester($this);
    $group = collect($withoutIndividualThresholds['groups'])->firstWhere('id', $groupId);
    expect(collect($withoutIndividualThresholds['parts'])->every(fn (array $part): bool => $part['status'] === 'incomplete'))->toBeTrue()
        ->and($group['status'])->toBe('complete')
        ->and($group['result_exact'])->toBe('4')
        ->and($withoutIndividualThresholds['status'])->toBe('complete')
        ->and($withoutIndividualThresholds['result'])->toBe(4)
        ->and($withoutIndividualThresholds['result_exact'])->toBe('4')
        ->and($this->area->fresh()->grading_part_groups[0]['weights'])->toEqual($innerWeights)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

test('applies inclusive custom group thresholds exactly and ignores stored preset threshold in custom mode', function (array $thresholds, string $aPoints, string $bPoints, float $expectedPercentage, int $expectedGrade) {
    $groupId = '00000000-0000-4000-8000-000000000103';
    $this->part->update(['grading_group_id' => $groupId, 'is_required' => true, 'points_assessment_mode' => 'sum_percent', 'allowed_entry_types' => 'points']);
    $partB = groupPointsPart($this, $groupId, ['is_required' => true, 'points_assessment_mode' => 'sum_percent']);
    $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 100, 'points_grade_thresholds' => null]);
    $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 300, 'points_grade_thresholds' => null]);
    evaluationEntry($this, $typeA, $aPoints);
    evaluationEntry($this, $typeB, $bPoints);
    $this->area->update([
        'grading_part_groups' => [[
            'id' => $groupId, 'name' => 'Eigene Grenzen', 'calculation_type' => 'custom',
            'custom_grade_thresholds' => $thresholds, 'preset_pass_threshold' => 'over_50',
        ]],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 1]],
    ]);

    $semester = evaluationSemester($this);
    $group = collect($semester['groups'])->firstWhere('id', $groupId);

    expect($group['status'])->toBe('complete')
        ->and($group['result'])->toBe((float) $expectedGrade)
        ->and($group['result_exact'])->toBe((string) $expectedGrade)
        ->and($group['trace']['method'])->toBe('group_points_sum')
        ->and($group['trace']['calculation_type'])->toBe('custom')
        ->and($group['trace']['maximum'])->toBe(400.0)
        ->and($group['trace']['percentage'])->toBe($expectedPercentage)
        ->and($semester['result_exact'])->toBe((string) $expectedGrade);
})->with([
    'exact custom lower bound 50.5 inclusive' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '2', '200', 50.5, 4],
    'just below custom lower bound 50.5' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '1', '200', 50.25, 5],
    'exact custom 64 grade 3' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '56', '200', 64.0, 3],
    'below custom 64 upper end of grade 4 exclusive' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '55', '200', 63.75, 4],
    'exact custom 81.25 grade 2' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '25', '300', 81.25, 2],
    'below custom 81.25' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '24', '300', 81.0, 3],
    'exact custom 92.5 grade 1' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '70', '300', 92.5, 1],
    'below custom 92.5' => [['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5], '69', '300', 92.25, 2],
    'custom threshold 4 of 50 beats stored over_50 preset' => [['1' => 87.5, '2' => 75, '3' => 62.5, '4' => 50], '0', '200', 50.0, 4],
    'custom grade 1 at 100 percent only exact 100' => [['1' => 100, '2' => 80, '3' => 60, '4' => 50], '100', '300', 100.0, 1],
    'custom grade 1 at 100 percent below 100 is grade 2' => [['1' => 100, '2' => 80, '3' => 60, '4' => 50], '99', '300', 99.75, 2],
    'float threshold 50.00000000000001 stays distinct from 50 at exact 50 percent' => [['1' => 90, '2' => 75, '3' => 62.5, '4' => 50.00000000000001], '0', '200', 50.0, 5],
    'float threshold 50.0 includes exact 50 percent' => [['1' => 90, '2' => 75, '3' => 62.5, '4' => 50.0], '0', '200', 50.0, 4],
    'adjacent float thresholds 50.00000000000001 and 50 remain valid and ordered' => [['1' => 90, '2' => 75, '3' => 50.00000000000001, '4' => 50], '0', '200', 50.0, 4],
]);

test('uses exact raw point strings instead of float values at 50 and over 50 boundaries', function () {
    $groupId = '00000000-0000-4000-8000-000000000104';
    $this->part->update(['grading_group_id' => $groupId, 'is_required' => true, 'points_assessment_mode' => 'sum_percent', 'allowed_entry_types' => 'points']);
    $type = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20, 'points_grade_thresholds' => null]);
    $this->area->update([
        'grading_part_groups' => [['id' => $groupId, 'name' => 'Punkte', 'preset_pass_threshold' => 'at_50']],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 1]],
    ]);
    evaluationEntry($this, $type, '9.999999999999999999');

    $at50 = evaluationSemester($this);
    $group = collect($at50['groups'])->firstWhere('id', $groupId);
    expect($at50['parts'][0]['trace']['sum_exact'])->toBe('10')
        ->and($group['trace']['sum_exact'])->toBe('9999999999999999999/1000000000000000000')
        ->and($group['result_exact'])->toBe('5');

    $entry = TeachingCourseStudentEntry::query()->firstOrFail();
    $entry->update(['grade' => '10.000000000000000001']);
    $this->area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Punkte', 'preset_pass_threshold' => 'over_50']]]);
    $over50 = evaluationSemester($this);
    $group = collect($over50['groups'])->firstWhere('id', $groupId);
    expect($over50['parts'][0]['trace']['sum_exact'])->toBe('10')
        ->and($group['trace']['sum_exact'])->toBe('10000000000000000001/1000000000000000000')
        ->and($group['result_exact'])->toBe('4');

    foreach ([['1e-100000', 'included'], ['1e100000', 'incomplete']] as [$unboundedExponent, $modelRowStatus]) {
        $entry->update(['grade' => $unboundedExponent]);
        $bounded = evaluationSemester($this);
        $group = collect($bounded['groups'])->firstWhere('id', $groupId);
        expect($bounded['parts'][0]['types'][0]['entries'][0]['status'])->toBe($modelRowStatus)
            ->and($group['status'])->toBe('incomplete')
            ->and($group['result'])->toBeNull()
            ->and(array_column($group['issues'], 'code'))->toContain('group_points_invalid_value');
    }
});

test('pools nested subgroup raw points without double counting and weights group grade outward', function () {
    $p = '00000000-0000-4000-8000-000000000111';
    $s = '00000000-0000-4000-8000-000000000112';
    $d = '00000000-0000-4000-8000-000000000113';
    $partA = groupPointsPart($this, $p, ['is_required' => true, 'points_assessment_mode' => 'sum_percent']);
    $partB = groupPointsPart($this, $s, ['is_required' => true, 'points_assessment_mode' => 'sum_percent']);
    $partC = groupPointsPart($this, $d, ['is_required' => true, 'points_assessment_mode' => 'sum_percent']);
    $this->part->update(['grading_group_id' => null, 'is_required' => true]);

    $typeA = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partA->id, 'properties_mode' => 'points', 'maximum_points' => 10, 'points_grade_thresholds' => null]);
    $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 20, 'points_grade_thresholds' => null]);
    $typeC = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partC->id, 'properties_mode' => 'points', 'maximum_points' => 60, 'points_grade_thresholds' => null]);
    $exam = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $this->part->id]);

    evaluationEntry($this, $typeA, '1');
    evaluationEntry($this, $typeA, '1', ['date' => '2026-10-08']);
    evaluationEntry($this, $typeB, '2');
    evaluationEntry($this, $typeC, '54');
    evaluationEntry($this, $exam, '2');

    $parentInnerWeights = [['part_id' => $partA->id, 'weight' => 50]];
    $this->area->update([
        'grading_part_groups' => [
            ['id' => $p, 'name' => 'Eltern', 'preset_pass_threshold' => 'at_50', 'weights' => $parentInnerWeights],
            ['id' => $s, 'name' => 'Zwischen (ohne Regel)', 'parent_group_id' => $p, 'weights' => [['group_id' => $d, 'weight' => 1], ['part_id' => $partB->id, 'weight' => 1]]],
            ['id' => $d, 'name' => 'Tiefe (eigene Regel)', 'parent_group_id' => $s, 'calculation_type' => 'preset', 'preset_pass_threshold' => 'over_50'],
        ],
        'grading_level_weights' => [['group_id' => $p, 'weight' => 3], ['part_id' => $this->part->id, 'weight' => 1]],
    ]);

    $semester = evaluationSemester($this);
    $groups = collect($semester['groups'])->keyBy('id');

    // P pools 1+1 (max 20) + 2 (max 20) + 54 (max 60) = 58/100 = 58 % -> grade 4; ignores child grades and inner weights.
    expect($groups[$p]['result_exact'])->toBe('4')
        ->and($groups[$p]['trace']['method'])->toBe('group_points_sum')
        ->and($groups[$p]['trace']['sum_exact'])->toBe('58')
        ->and($groups[$p]['trace']['maximum_exact'])->toBe('100')
        ->and($groups[$p]['trace']['count'])->toBe(4)
        ->and($groups[$p]['trace']['percentage'])->toBe(58.0)
        // D has its own rule and computes its own group grade (54/60 = 90 % -> 1), unused by P.
        ->and($groups[$d]['result_exact'])->toBe('1')
        ->and($groups[$d]['trace']['method'])->toBe('group_points_sum')
        ->and($groups[$d]['trace']['preset_pass_threshold'])->toBe('over_50')
        // Unconfigured S keeps weighted_children from partB (5) and D (1).
        ->and($groups[$s]['result_exact'])->toBe('3')
        ->and($groups[$s]['trace']['method'])->toBe('weighted_children')
        ->and($semester['result_exact'])->toBe('7/2')
        ->and($semester['result'])->toBe(4)
        ->and($semester['status'])->toBe('complete')
        ->and(collect($this->area->fresh()->grading_part_groups)->firstWhere('id', $p)['weights'])->toEqual($parentInnerWeights);
});

test('keeps groups without matching active pure-point rule on unchanged legacy calculation and adjustments', function (string $scenario) {
    $g = '00000000-0000-4000-8000-000000000121';
    $s = '00000000-0000-4000-8000-000000000122';
    $group = ['id' => $g, 'name' => 'Gruppe', 'preset_pass_threshold' => 'at_50', 'calculation_type' => 'preset'];
    $groups = [];
    $expectedMethod = 'weighted_children';
    $expectedResultExact = '3';

    if (in_array($scenario, ['legacy_preset_no_threshold', 'legacy_null_threshold', 'custom_equal_thresholds', 'custom_missing_thresholds', 'custom_threshold_above_100', 'custom_bool_threshold_inert', 'custom_list_threshold_inert'], true)) {
        $this->part->update(['grading_group_id' => $g, 'points_assessment_mode' => 'sum_percent']);
        $partB = groupPointsPart($this, $g, ['points_assessment_mode' => 'sum_percent']);
        $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 10]);
        $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 20]);
        evaluationEntry($this, $typeA, '10');
        evaluationEntry($this, $typeB, '5');
        $group['weights'] = [['part_id' => $this->part->id, 'weight' => 1], ['part_id' => $partB->id, 'weight' => 1]];
        if ($scenario === 'legacy_preset_no_threshold') {
            unset($group['preset_pass_threshold']);
        } elseif ($scenario === 'legacy_null_threshold') {
            $group['preset_pass_threshold'] = null;
        } elseif ($scenario === 'custom_equal_thresholds') {
            $group['calculation_type'] = 'custom';
            $group['custom_grade_thresholds'] = [1 => 80, 2 => 80, 3 => 60, 4 => 50];
        } elseif ($scenario === 'custom_missing_thresholds') {
            $group['calculation_type'] = 'custom';
        } elseif ($scenario === 'custom_bool_threshold_inert') {
            $group['calculation_type'] = 'custom';
            $group['custom_grade_thresholds'] = [1 => 90, 2 => 80, 3 => 60, 4 => true];
        } elseif ($scenario === 'custom_list_threshold_inert') {
            $group['calculation_type'] = 'custom';
            $group['custom_grade_thresholds'] = [1 => 90, 2 => 80, 3 => [60], 4 => 50];
        } else {
            $group['calculation_type'] = 'custom';
            $group['custom_grade_thresholds'] = [1 => 100.5, 2 => 80, 3 => 60, 4 => 50];
        }
        $groups = [$group];
    } elseif ($scenario === 'mixed_point_and_grade_lf') {
        $this->part->update(['grading_group_id' => $g, 'points_assessment_mode' => 'sum_percent']);
        $gradePart = groupPointsPart($this, $g, ['allowed_entry_types' => 'all', 'points_assessment_mode' => 'individual']);
        $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
        $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $gradePart->id]);
        evaluationEntry($this, $typeA, '18');
        evaluationEntry($this, $typeB, '2');
        $group['weights'] = [['part_id' => $this->part->id, 'weight' => 1], ['part_id' => $gradePart->id, 'weight' => 1]];
        $groups = [$group];
        $expectedResultExact = '3/2';
    } elseif ($scenario === 'sign_adjust_direct_in_group') {
        $this->part->update(['grading_group_id' => $g, 'points_assessment_mode' => 'sum_percent']);
        $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
        $adjustment = groupPointsPart($this, $g, ['allowed_entry_types' => 'all', 'points_assessment_mode' => 'sign_adjust',
            'sign_adjustment' => ['improvement_factor' => '0.25', 'max_improvement' => '1', 'deterioration_factor' => '0.5', 'max_deterioration' => '1']]);
        $signs = evaluationDefinition($this, ['properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
        evaluationEntry($this, $typeA, '12');
        evaluationEntry($this, $signs, '+');
        $groups = [$group];
        $expectedMethod = 'sign_adjust';
        $expectedResultExact = null;
    } elseif (in_array($scenario, ['sign_adjust_in_child_subgroup', 'sign_points_in_child_subgroup'], true)) {
        $isPoints = $scenario === 'sign_points_in_child_subgroup';
        $this->part->update(['grading_group_id' => $g, 'points_assessment_mode' => 'sum_percent']);
        $partB = groupPointsPart($this, $s, ['points_assessment_mode' => 'sum_percent']);
        $adjustment = groupPointsPart($this, $s, ['allowed_entry_types' => 'all', 'points_assessment_mode' => $isPoints ? 'sign_points' : 'sign_adjust',
            'sign_adjustment' => $isPoints
                ? ['improvement_factor' => '5', 'deterioration_factor' => '5']
                : ['improvement_factor' => '0.25', 'max_improvement' => '1', 'deterioration_factor' => '0.5', 'max_deterioration' => '1']]);
        $typeA = evaluationDefinition($this, ['properties_mode' => 'points', 'maximum_points' => 20]);
        $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 20]);
        $signs = evaluationDefinition($this, ['properties_mode' => 'plus_minus', 'teaching_entry_grading_part_id' => $adjustment->id]);
        evaluationEntry($this, $typeA, '12');
        evaluationEntry($this, $typeB, '16');
        evaluationEntry($this, $signs, '+');
        $group['weights'] = [['part_id' => $this->part->id, 'weight' => 1], ['group_id' => $s, 'weight' => 1]];
        $groups = [$group, ['id' => $s, 'name' => 'Kindgruppe', 'parent_group_id' => $g]];
        $expectedResultExact = null;
    }

    $this->area->update([
        'grading_part_groups' => $groups,
        'grading_level_weights' => [['group_id' => $g, 'weight' => 1]],
    ]);
    $withRule = evaluationSemester($this);

    $plainGroups = array_map(function (array $row): array {
        unset($row['calculation_type'], $row['preset_pass_threshold'], $row['custom_grade_thresholds']);

        return $row;
    }, $groups);
    $this->area->update(['grading_part_groups' => $plainGroups]);
    $baseline = evaluationSemester($this);

    $groupReport = collect($withRule['groups'])->firstWhere('id', $g);
    expect($withRule)->toEqual($baseline)
        ->and($groupReport['trace']['method'])->toBe($expectedMethod)
        ->and($withRule['status'])->toBe('complete');
    if ($expectedResultExact !== null) {
        expect($groupReport['result_exact'])->toBe($expectedResultExact);
    } else {
        expect($groupReport['result_exact'])->not->toBeNull();
    }
})->with([
    'legacy preset without threshold' => ['legacy_preset_no_threshold'],
    'legacy null threshold' => ['legacy_null_threshold'],
    'custom equal thresholds falls back to legacy not preset' => ['custom_equal_thresholds'],
    'custom missing thresholds' => ['custom_missing_thresholds'],
    'custom threshold above 100' => ['custom_threshold_above_100'],
    'custom bool threshold stays inert' => ['custom_bool_threshold_inert'],
    'custom list threshold stays inert without TypeError' => ['custom_list_threshold_inert'],
    'mixed point and grade LF with preset threshold' => ['mixed_point_and_grade_lf'],
    'direct sign_adjust keeps adjustment' => ['sign_adjust_direct_in_group'],
    'sign_adjust in child subgroup disables group point sum' => ['sign_adjust_in_child_subgroup'],
    'sign_points in child subgroup disables group point sum' => ['sign_points_in_child_subgroup'],
]);

test('handles optional, ignored, excluded, missing required, invalid value and invalid maximum rows in active point groups', function () {
    $groupId = '00000000-0000-4000-8000-000000000131';
    $this->part->update(['grading_group_id' => $groupId, 'is_required' => true, 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual']);
    $partB = groupPointsPart($this, $groupId, ['is_required' => false]);
    $typeA = evaluationDefinition($this, [
        'properties_mode' => 'points', 'maximum_points' => 10, 'points_grade_thresholds' => null,
        'property_evaluations' => [['property' => 'NA', 'evaluation' => 'ignored']],
    ]);
    $typeB = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 30, 'points_grade_thresholds' => null]);
    $this->area->update([
        'grading_part_groups' => [['id' => $groupId, 'name' => 'Punkte', 'preset_pass_threshold' => 'at_50']],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 1]],
    ]);
    evaluationEntry($this, $typeA, '8');
    evaluationEntry($this, $typeA, 'NA', ['date' => '2026-10-03']);
    evaluationEntry($this, $typeA, '10', ['date' => '2027-03-01']);

    $readGroup = fn (): array => collect(evaluationSemester($this)['groups'])->firstWhere('id', $groupId);

    $step1 = $readGroup();
    expect($step1['status'])->toBe('complete')
        ->and($step1['result_exact'])->toBe('2')
        ->and($step1['trace']['sum_exact'])->toBe('8')
        ->and($step1['trace']['maximum_exact'])->toBe('10')
        ->and($step1['trace']['count'])->toBe(1);
    expect(collect(evaluationSemester($this)['excluded_entries'])->pluck('raw_value')->all())->toBe(['10']);

    $entryB = evaluationEntry($this, $typeB, '15');
    $step2 = $readGroup();
    expect($step2['result_exact'])->toBe('4')
        ->and($step2['trace']['sum_exact'])->toBe('23')
        ->and($step2['trace']['maximum_exact'])->toBe('40');

    $typeB->update(['maximum_points' => 0]);
    $step3 = $readGroup();
    expect($step3['status'])->toBe('incomplete')->and($step3['result'])->toBeNull()
        ->and(array_column($step3['issues'], 'code'))->toContain('group_points_invalid_maximum')
        ->and(evaluationSemester($this)['result'])->toBeNull();

    $typeB->update(['maximum_points' => 30]);
    $entryB->update(['grade' => 'unbekannt']);
    $step4 = $readGroup();
    expect($step4['status'])->toBe('incomplete')->and($step4['result'])->toBeNull()
        ->and(array_column($step4['issues'], 'code'))->toContain('group_points_invalid_value')
        ->and(array_column($step4['issues'], 'code'))->not->toContain('group_points_invalid_maximum');

    // Non-numeric special value mapped to a numeric evaluation is still not a raw point, even when row status is included.
    $typeB->update(['property_evaluations' => [['property' => 'VL', 'evaluation' => 5]]]);
    $entryB->update(['grade' => 'VL']);
    $step5Report = evaluationSemester($this);
    $partBReport = collect($step5Report['parts'])->firstWhere('id', $partB->id);
    $step5 = collect($step5Report['groups'])->firstWhere('id', $groupId);
    expect($partBReport['types'][0]['entries'][0]['status'])->toBe('included')
        ->and($partBReport['types'][0]['entries'][0]['numeric_value'])->toBe(5)
        ->and($step5['status'])->toBe('incomplete')
        ->and($step5['result'])->toBeNull()
        ->and(array_column($step5['issues'], 'code'))->toContain('group_points_invalid_value');

    $typeB->update(['property_evaluations' => []]);
    $entryB->update(['grade' => '15']);
    $partC = groupPointsPart($this, $groupId, ['is_required' => true]);
    $typeC = evaluationDefinition($this, [
        'teaching_entry_grading_part_id' => $partC->id, 'properties_mode' => 'points', 'maximum_points' => 5, 'points_grade_thresholds' => null,
        'property_evaluations' => [['property' => 'NA', 'evaluation' => 'ignored']],
    ]);
    $missingRequired = $readGroup();
    expect($missingRequired['status'])->toBe('incomplete')
        ->and(array_column($missingRequired['issues'], 'code'))->toContain('group_points_required_part_missing');

    evaluationEntry($this, $typeC, 'NA');
    expect($readGroup()['status'])->toBe('incomplete');

    evaluationEntry($this, $typeC, '3');
    $completeAgain = $readGroup();
    expect($completeAgain['status'])->toBe('complete')
        ->and($completeAgain['result_exact'])->toBe('4')
        ->and($completeAgain['trace']['sum_exact'])->toBe('26')
        ->and($completeAgain['trace']['maximum_exact'])->toBe('45');
});

test('omits a completely empty optional active point group beside a root exam grade', function () {
    $groupId = '00000000-0000-4000-8000-000000000132';
    $partA = groupPointsPart($this, $groupId, ['is_required' => false]);
    $partB = groupPointsPart($this, $groupId, ['is_required' => false]);
    evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partA->id, 'properties_mode' => 'points', 'maximum_points' => 10]);
    evaluationDefinition($this, ['teaching_entry_grading_part_id' => $partB->id, 'properties_mode' => 'points', 'maximum_points' => 20]);
    $exam = evaluationDefinition($this, ['teaching_entry_grading_part_id' => $this->part->id]);
    evaluationEntry($this, $exam, '2');
    $this->area->update([
        'grading_part_groups' => [['id' => $groupId, 'name' => 'Leere optionale Punkte', 'preset_pass_threshold' => 'at_50']],
        'grading_level_weights' => [['group_id' => $groupId, 'weight' => 2], ['part_id' => $this->part->id, 'weight' => 1]],
    ]);

    $semester = evaluationSemester($this);
    $group = collect($semester['groups'])->firstWhere('id', $groupId);
    expect($group['status'])->toBe('empty')
        ->and($group['result'])->toBeNull()
        ->and($group['trace']['method'])->toBe('group_points_sum')
        ->and($group['trace']['maximum'])->toBe(0.0)
        ->and($semester['status'])->toBe('complete')
        ->and($semester['result'])->toBe(2)
        ->and($semester['result_exact'])->toBe('2');
});

test('simulation opt-in adds assessment options and omits a concrete work with mirrors from the same loaded report', function () {
    $workType = evaluationDefinition($this, ['short_name' => 'WA', 'name' => 'Schularbeit']);
    $manualType = evaluationDefinition($this, ['short_name' => 'MU', 'name' => 'Mündlich']);
    $workA = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'WA', 'title' => 'Lineare Gleichungen',
        'date_for_all_groups' => '2026-10-01', 'finish_until_date' => '2026-10-01', 'is_group_work' => false, 'status' => [],
    ]);
    $workB = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'WA', 'title' => 'Bruchrechnen',
        'date_for_all_groups' => '2026-10-05', 'finish_until_date' => '2026-10-05', 'is_group_work' => false, 'status' => [],
    ]);
    $workAttributes = fn (TeachingCourseWork $work): array => [
        'source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => $work->finish_until_date->toDateString(),
    ];
    evaluationEntry($this, $workType, '5', $workAttributes($workA));
    evaluationEntry($this, $workType, '5', $workAttributes($workA));
    evaluationEntry($this, $workType, '2', $workAttributes($workB));
    evaluationEntry($this, $manualType, '1', ['date' => '2026-10-03']);

    $laterWork = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'WA', 'title' => 'Semesterarbeit Juni',
        'date_for_all_groups' => '2027-06-10', 'finish_until_date' => '2027-06-10', 'is_group_work' => false, 'status' => [],
    ]);
    evaluationEntry($this, $workType, '3', [
        'source' => 'course_work', 'teaching_course_work_id' => $laterWork->id, 'date' => '2027-06-10',
    ]);

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1";
    $normal = $this->actingAs($this->teacher, 'sanctum')->getJson($url)->assertOk()->json('data');
    expect($normal)->not->toHaveKeys(['assessment_options', 'without_assessment'])
        ->and($normal['students'][0]['semesters'][0]['issues'])->not->toBeEmpty();

    $baselineCount = TeachingCourseStudentEntry::query()->count();
    $simulation = $this->getJson($url.'&simulation=1')->assertOk()->json('data');

    expect($simulation['students'])->toEqual($normal['students'])
        ->and($simulation['assessment_options'])->toContain(['value' => 'work:'.$workA->id, 'label' => 'Lineare Gleichungen'])
        ->and($simulation['assessment_options'])->toContain(['value' => 'work:'.$workB->id, 'label' => 'Bruchrechnen'])
        ->and($simulation['assessment_options'])->toContain(['value' => 'type:'.$workType->id, 'label' => 'Leistungsart: Schularbeit (alle Einträge)'])
        ->and($simulation['assessment_options'])->toContain(['value' => 'type:'.$manualType->id, 'label' => 'Leistungsart: Mündlich (alle Einträge)'])
        ->and(array_column($simulation['assessment_options'], 'value'))->not->toContain('work:'.$laterWork->id);

    $filtered = $this->getJson($url.'&simulation=1&without_assessment='.urlencode('work:'.$workA->id))->assertOk()->json('data');

    expect($filtered['students'])->toEqual($normal['students'])
        ->and($filtered['without_assessment']['value'])->toBe('work:'.$workA->id);
    $simulatedSemester = $filtered['without_assessment']['students'][0]['semesters'][0];
    $simulatedWorkType = collect($simulatedSemester['parts'][0]['types'])->firstWhere('id', $workType->id);
    $baselineWorkType = collect($normal['students'][0]['semesters'][0]['parts'][0]['types'])->firstWhere('id', $workType->id);
    $manualTypeReport = collect($simulatedSemester['parts'][0]['types'])->firstWhere('id', $manualType->id);

    expect(array_column($baselineWorkType['entries'], 'work_id'))->toEqualCanonicalizing([$workA->id, $workB->id])
        ->and(array_column($simulatedWorkType['entries'], 'work_id'))->toBe([$workB->id])
        ->and($manualTypeReport['entries'])->toHaveCount(1)
        ->and(collect($simulatedSemester['excluded_entries'])->where('work_id', $workA->id))->toBeEmpty()
        ->and(collect($simulatedSemester['issues'])->where('code', 'duplicate_work'))->toBeEmpty()
        ->and($simulatedSemester['result_exact'])->not->toBe($normal['students'][0]['semesters'][0]['result_exact'])
        ->and(TeachingCourseStudentEntry::query()->count())->toBe($baselineCount)
        ->and(TeachingCourseStudentEntry::query()->where('teaching_course_work_id', $workA->id)->where('grade', '5')->count())->toBe(2)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

test('simulation omits all entries of a scoped manual performance type while keeping other types and students', function () {
    $manual = evaluationDefinition($this, ['short_name' => 'MB', 'name' => 'Mitarbeit']);
    $written = evaluationDefinition($this, ['short_name' => 'SB', 'name' => 'Schularbeit']);
    evaluationEntry($this, $manual, '5', ['date' => '2026-10-01']);
    evaluationEntry($this, $manual, '4', ['date' => '2026-10-08']);
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'SB', 'title' => 'Schularbeit 1',
        'date_for_all_groups' => '2026-10-10', 'finish_until_date' => '2026-10-10', 'is_group_work' => false, 'status' => [],
    ]);
    evaluationEntry($this, $written, '2', [
        'source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-10-10',
    ]);

    $peer = User::factory()->create(['school_id' => $this->school->id]);
    TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $peer->id]);
    evaluationEntry($this, $manual, '3', ['user_id' => $peer->id, 'date' => '2026-10-02']);

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&simulation=1&without_assessment=".urlencode('type:'.$manual->id);
    $data = $this->actingAs($this->teacher, 'sanctum')->getJson($url)->assertOk()->json('data');

    expect($data['assessment_options'])->toContain(['value' => 'type:'.$manual->id, 'label' => 'Leistungsart: Mitarbeit (alle Einträge)'])
        ->and($data['without_assessment']['value'])->toBe('type:'.$manual->id)
        ->and($data['without_assessment']['students'])->toHaveCount(2)
        ->and($data['students'][0]['semesters'][0]['parts'][0]['types'][0]['entries'])->toHaveCount(2);

    $students = collect($data['without_assessment']['students'])->keyBy('user_id');
    foreach ([$this->student->id, $peer->id] as $userId) {
        $types = $students[$userId]['semesters'][0]['parts'][0]['types'];
        $manualType = collect($types)->firstWhere('id', $manual->id);
        $writtenType = collect($types)->firstWhere('id', $written->id);
        expect($manualType['entries'])->toBeEmpty()
            ->and($writtenType['entries'])->toHaveCount($userId === $this->student->id ? 1 : 0);
    }
    expect($this->roster->fresh()->sem_grade)->toBe('4');
});

test('simulation rejects unknown, foreign-course and not assessable options with 422 and keeps authorization', function () {
    $present = evaluationDefinition($this, ['short_name' => 'PR', 'name' => 'Prüfung']);
    evaluationEntry($this, $present, '2', ['date' => '2026-10-01']);

    $laterOnly = evaluationDefinition($this, ['short_name' => 'SP', 'name' => 'Späte Arbeit']);
    $laterWork = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'SP', 'title' => 'Späte Arbeit',
        'date_for_all_groups' => '2027-03-15', 'finish_until_date' => '2027-03-15', 'is_group_work' => false, 'status' => [],
    ]);
    evaluationEntry($this, $laterOnly, '4', [
        'source' => 'course_work', 'teaching_course_work_id' => $laterWork->id, 'date' => '2027-03-15',
    ]);

    $unprocessed = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'PR', 'title' => 'Unbearbeitet', 'groups' => [], 'status' => [],
    ]);
    evaluationEntry($this, $present, null, [
        'source' => 'course_work', 'teaching_course_work_id' => $unprocessed->id, 'date' => '2026-10-20',
    ]);

    $foreignCourse = TeachingCourse::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $foreignWork = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $foreignCourse->id, 'type' => 'PR', 'title' => 'Fremde Kursarbeit', 'status' => [],
    ]);
    evaluationEntry($this, $present, '1', [
        'teaching_course_id' => $foreignCourse->id, 'source' => 'course_work',
        'teaching_course_work_id' => $foreignWork->id, 'date' => '2026-10-02',
    ]);

    $base = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&simulation=1&without_assessment=";
    $this->getJson($base.urlencode('type:'.$present->id))->assertUnauthorized();

    $this->actingAs($this->teacher, 'sanctum');
    foreach (['work:999999999', 'type:999999999', 'work:'.$foreignWork->id, 'work:'.$laterWork->id, 'type:'.$laterOnly->id, 'work:'.$unprocessed->id, 'work:abc', 'invalid'] as $option) {
        $this->getJson($base.urlencode($option))->assertUnprocessable();
    }
    $this->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&without_assessment=".urlencode('type:'.$present->id))->assertUnprocessable();

    $semesterThree = $this->getJson("/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=3&simulation=1&without_assessment=".urlencode('work:'.$laterWork->id))->assertOk()->json('data');
    expect(array_column($semesterThree['assessment_options'], 'value'))->not->toContain('work:'.$foreignWork->id)
        ->and($semesterThree['without_assessment']['value'])->toBe('work:'.$laterWork->id);

    $otherTeacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $otherTeacher->assignRole('teacher');
    $this->actingAs($otherTeacher, 'sanctum')
        ->getJson($base.urlencode('type:'.$present->id))
        ->assertForbidden();
});

test('simulation auto without assessment picks the unique exact exam name match and really compares', function () {
    $this->part->update(['points_assessment_mode' => 'individual']);
    $exam = evaluationDefinition($this, ['short_name' => 'PF', 'name' => '  PRÜFUNG  ']);
    $written = evaluationDefinition($this, ['short_name' => 'SA', 'name' => 'Schularbeit']);
    $similar = evaluationDefinition($this, ['short_name' => 'P1', 'name' => 'Prüfung 1']);
    evaluationEntry($this, $exam, '5', ['date' => '2026-10-01']);
    evaluationEntry($this, $written, '2', ['date' => '2026-10-02']);
    evaluationEntry($this, $similar, '4', ['date' => '2026-10-03']);

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&simulation=1";
    $auto = $this->actingAs($this->teacher, 'sanctum')->getJson($url.'&without_assessment=auto')->assertOk()->json('data');
    $explicit = $this->getJson($url.'&without_assessment='.urlencode('type:'.$exam->id))->assertOk()->json('data');

    expect($auto['without_assessment'])->toEqual($explicit['without_assessment'])
        ->and($auto['without_assessment']['value'])->toBe('type:'.$exam->id);

    $baselineSemester = $auto['students'][0]['semesters'][0];
    $comparedSemester = $auto['without_assessment']['students'][0]['semesters'][0];
    $baselineExam = collect($baselineSemester['parts'][0]['types'])->firstWhere('id', $exam->id);
    $comparedExam = collect($comparedSemester['parts'][0]['types'])->firstWhere('id', $exam->id);
    $comparedWritten = collect($comparedSemester['parts'][0]['types'])->firstWhere('id', $written->id);
    $comparedSimilar = collect($comparedSemester['parts'][0]['types'])->firstWhere('id', $similar->id);

    expect($baselineExam['entries'])->toHaveCount(1)
        ->and($comparedExam['entries'])->toBeEmpty()
        ->and($comparedWritten['entries'])->toHaveCount(1)
        ->and($comparedSimilar['entries'])->toHaveCount(1)
        ->and($comparedSemester['result_exact'])->not->toBe($baselineSemester['result_exact'])
        ->and($comparedSemester['result'])->not->toBe($baselineSemester['result']);
});

test('simulation auto without assessment matches normalized case among assessable definitions only', function () {
    $byName = evaluationDefinition($this, ['short_name' => 'PF', 'name' => ' prÜfung ']);
    $onlyLater = evaluationDefinition($this, ['short_name' => 'PN', 'name' => 'Prüfung']);
    evaluationEntry($this, $byName, '3', ['date' => '2026-10-01']);
    evaluationEntry($this, $onlyLater, '2', ['date' => '2027-03-10']);

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&simulation=1&without_assessment=auto";
    $data = $this->actingAs($this->teacher, 'sanctum')->getJson($url)->assertOk()->json('data');

    expect($data['without_assessment']['value'])->toBe('type:'.$byName->id)
        ->and(array_column($data['assessment_options'], 'value'))->toContain('type:'.$byName->id)
        ->and(array_column($data['assessment_options'], 'value'))->not->toContain('type:'.$onlyLater->id);
});

test('simulation auto without assessment returns 200 without comparison when exam default is ambiguous or missing', function (string $scenario) {
    $other = evaluationDefinition($this, ['short_name' => 'SA', 'name' => 'Schularbeit']);
    evaluationEntry($this, $other, '2', ['date' => '2026-10-01']);

    if ($scenario === 'ambiguous') {
        $examA = evaluationDefinition($this, ['short_name' => 'PA', 'name' => 'Prüfung']);
        $examB = evaluationDefinition($this, ['short_name' => 'PRB', 'name' => ' prÜfung ']);
        evaluationEntry($this, $examA, '2', ['date' => '2026-10-02']);
        evaluationEntry($this, $examB, '4', ['date' => '2026-10-03']);
    } elseif ($scenario === 'fuzzy_only') {
        $fuzzy = evaluationDefinition($this, ['short_name' => 'MP', 'name' => 'Mündliche Prüfung']);
        evaluationEntry($this, $fuzzy, '2', ['date' => '2026-10-02']);
        $work = TeachingCourseWork::factory()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'SA', 'title' => 'Prüfung',
            'groups' => [], 'status' => [], 'finish_until_date' => '2026-10-20',
        ]);
        evaluationEntry($this, $other, null, [
            'source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-10-20',
        ]);
    } else {
        $unassessedOnly = evaluationDefinition($this, ['short_name' => 'PU', 'name' => 'Prüfung']);
        $work = TeachingCourseWork::factory()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'PU', 'title' => 'Offene Prüfung',
            'groups' => [], 'status' => [], 'finish_until_date' => '2026-10-20',
        ]);
        evaluationEntry($this, $unassessedOnly, null, [
            'source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-10-20',
        ]);
    }

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1&simulation=1";
    $data = $this->actingAs($this->teacher, 'sanctum')->getJson($url.'&without_assessment=auto')->assertOk()->json('data');

    expect($data)->not->toHaveKey('without_assessment')
        ->and($data['assessment_options'])->not->toBeEmpty()
        ->and($data['students'])->toHaveCount(1);

    if ($scenario === 'ambiguous') {
        $manual = $this->getJson($url.'&without_assessment='.urlencode('type:'.$examA->id))->assertOk()->json('data');
        expect($manual['without_assessment']['value'])->toBe('type:'.$examA->id);
    }
})->with([
    'two assessable exam types' => ['ambiguous'],
    'only fuzzy names and work titles match' => ['fuzzy_only'],
    'only non-assessable exam definition' => ['unassessed_only'],
]);

test('simulation excluded entries add unprocessed work title and type name only in simulation and comparison', function () {
    $workType = evaluationDefinition($this, ['short_name' => 'WA', 'name' => 'Schularbeit']);
    $examType = evaluationDefinition($this, ['short_name' => 'PR', 'name' => 'Prüfung']);
    $examEntry = evaluationEntry($this, $examType, '2', ['date' => '2026-10-01']);
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'WA', 'title' => 'Prüfung',
        'groups' => [], 'status' => [], 'date_for_all_groups' => '2026-10-20', 'finish_until_date' => '2026-10-20',
    ]);
    $unprocessedEntry = evaluationEntry($this, $workType, null, [
        'source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-10-20',
    ]);

    $base = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1";
    $this->actingAs($this->teacher, 'sanctum');
    $normalSemester = $this->getJson($base)->assertOk()->json('data.students.0.semesters.0');
    $normalExcluded = collect($normalSemester['excluded_entries'])->firstWhere('id', $unprocessedEntry->id);

    expect($normalExcluded['issues'][0]['code'])->toBe('unprocessed_work')
        ->and($normalExcluded)->not->toHaveKeys(['work_title', 'type_name']);

    $data = $this->getJson($base.'&simulation=1&without_assessment=auto')->assertOk()->json('data');
    expect($data['without_assessment']['value'])->toBe('type:'.$examType->id);

    foreach (['students', 'without_assessment.students'] as $path) {
        $semester = data_get($data, $path.'.0.semesters.0');
        $excluded = collect($semester['excluded_entries'])->firstWhere('id', $unprocessedEntry->id);
        expect($excluded)->not->toBeNull()
            ->and($excluded['work_id'])->toBe($work->id)
            ->and($excluded['work_title'])->toBe('Prüfung')
            ->and($excluded['type_name'])->toBe('Schularbeit')
            ->and($excluded['issues'][0]['code'])->toBe('unprocessed_work');
    }

    $simulatedSemester = $data['without_assessment']['students'][0]['semesters'][0];
    $simulatedExam = collect($simulatedSemester['parts'][0]['types'])->firstWhere('id', $examType->id);
    $includedExam = collect($normalSemester['parts'][0]['types'])->firstWhere('id', $examType->id);

    expect(collect($includedExam['entries'])->pluck('id')->all())->toBe([$examEntry->id])
        ->and($simulatedExam['entries'])->toBeEmpty();
});

test('structured trace contributors expose applied 2 to 1 weights and omit optional children', function () {
    $groupId = '00000000-0000-4000-8000-000000000201';
    $this->part->update(['name' => 'Basisarbeit', 'points_assessment_mode' => 'grade_each', 'grading_group_id' => $groupId]);
    $basisType = evaluationDefinition($this, [
        'short_name' => 'BA', 'name' => 'Basisarbeit', 'calculation_mode' => 'grades',
        'standard_grade_occurrences' => ['mode' => 'single', 'count' => null],
    ]);
    $examPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Prüfung', 'points_assessment_mode' => 'grade_each',
        'grading_group_id' => 'root',
    ]);
    $examType = evaluationDefinition($this, [
        'short_name' => 'PR', 'name' => 'Prüfung', 'calculation_mode' => 'grades',
        'teaching_entry_grading_part_id' => $examPart->id,
        'standard_grade_occurrences' => ['mode' => 'single', 'count' => null],
    ]);
    $optionalPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Optionale Vertiefung', 'is_required' => false,
        'points_assessment_mode' => 'grade_each', 'grading_group_id' => 'root',
    ]);
    evaluationDefinition($this, [
        'short_name' => 'OP', 'name' => 'Optional', 'teaching_entry_grading_part_id' => $optionalPart->id,
    ]);
    $basisEntry = evaluationEntry($this, $basisType, '5', ['date' => '2026-10-01']);
    $examEntry = evaluationEntry($this, $examType, '4', ['date' => '2026-10-02']);
    $this->area->update([
        'grading_part_groups' => [[
            'id' => $groupId, 'name' => 'Basisgruppe',
            'weights' => [['part_id' => $this->part->id, 'weight' => 1]],
        ]],
        'grading_level_weights' => [
            ['group_id' => $groupId, 'weight' => 2],
            ['part_id' => $examPart->id, 'weight' => 1],
            ['part_id' => $optionalPart->id, 'weight' => 5],
        ],
    ]);

    $url = "/api/admin/teaching/courses/{$this->course->id}/evaluations?semester=1";
    $this->actingAs($this->teacher, 'sanctum');
    $semester = $this->getJson($url)->assertOk()->json('data.students.0.semesters.0');
    $group = collect($semester['groups'])->firstWhere('id', $groupId);

    expect($semester['result_exact'])->toBe('14/3')
        ->and($semester['result'])->toBe(5)
        ->and($semester['trace']['contributors'])->toBe([
            ['name' => 'Basisgruppe', 'value_exact' => '5', 'weight_exact' => '2'],
            ['name' => 'Prüfung', 'value_exact' => '4', 'weight_exact' => '1'],
        ])
        ->and($group['trace']['method'])->toBe('weighted_children')
        ->and($group['trace']['contributors'])->toBe([
            ['name' => 'Basisarbeit', 'value_exact' => '5', 'weight_exact' => '1'],
        ]);

    $simulated = $this->getJson($url.'&simulation=1&without_assessment=auto')->assertOk()->json('data');
    expect($simulated['without_assessment']['value'])->toBe('type:'.$examType->id)
        ->and($simulated['without_assessment']['students'][0]['semesters'][0]['result_exact'])->not->toBe('14/3');

    $examEntry->update(['grade' => 'unbekannt']);
    $incomplete = $this->getJson($url)->assertOk()->json('data.students.0.semesters.0');
    expect($incomplete['result_exact'])->toBeNull()
        ->and($incomplete['trace'])->not->toHaveKey('contributors')
        ->and($basisEntry->fresh()->grade)->toBe('5');
});

test('legacy total trace contributors expose effective and configured active part weights', function () {
    $this->area->update(['grading_part_groups' => [], 'grading_level_weights' => null]);
    $this->part->update(['name' => 'Basisarbeit', 'points_assessment_mode' => 'grade_each', 'weight' => 2]);
    $basisType = evaluationDefinition($this, [
        'short_name' => 'BA', 'name' => 'Basisarbeit', 'calculation_mode' => 'grades',
        'standard_grade_occurrences' => ['mode' => 'single', 'count' => null],
    ]);
    $examPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Prüfung', 'points_assessment_mode' => 'grade_each',
        'weight' => 1,
    ]);
    $examType = evaluationDefinition($this, [
        'short_name' => 'PR', 'name' => 'Prüfung', 'calculation_mode' => 'grades',
        'teaching_entry_grading_part_id' => $examPart->id,
        'standard_grade_occurrences' => ['mode' => 'single', 'count' => null],
    ]);
    $emptyOptional = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Leer optional', 'is_required' => false, 'weight' => 7,
    ]);
    evaluationDefinition($this, [
        'short_name' => 'LO', 'name' => 'Leer', 'teaching_entry_grading_part_id' => $emptyOptional->id,
    ]);
    evaluationEntry($this, $basisType, '5', ['date' => '2026-10-01']);
    evaluationEntry($this, $examType, '4', ['date' => '2026-10-02']);

    $semester = evaluationSemester($this);

    expect($semester['trace']['method'])->toBe('part_weighting')
        ->and($semester['result_exact'])->toBe('14/3')
        ->and($semester['trace']['contributors'])->toBe([
            ['name' => 'Basisarbeit', 'value_exact' => '5', 'weight_exact' => '20', 'configured_weight_exact' => '2'],
            ['name' => 'Prüfung', 'value_exact' => '4', 'weight_exact' => '10', 'configured_weight_exact' => '1'],
        ]);
});

test('resolves definition IDs authoritatively in previous and proposed modes without dropping legacy code fallback', function () {
    $this->part->update(['points_assessment_mode' => 'sum_percent']);
    $first = evaluationDefinition($this, ['short_name' => 'ST', 'name' => 'Erster Typ', 'properties_mode' => 'points', 'maximum_points' => 10]);
    $second = evaluationDefinition($this, ['short_name' => 'SN', 'name' => 'Zweiter Typ', 'properties_mode' => 'points', 'maximum_points' => 10]);
    $other = evaluationDefinition($this, ['short_name' => 'SO', 'name' => 'Sonstiger Typ', 'properties_mode' => 'points', 'maximum_points' => 10]);
    $outOfScope = evaluationDefinition($this, [
        'short_name' => 'VR', 'category' => 'Verhalten', 'properties_mode' => 'points', 'maximum_points' => 10,
    ]);
    $foreignArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id,
    ]);
    $foreignAreaDefinition = evaluationDefinition($this, [
        'short_name' => 'FA', 'teaching_entry_area_id' => $foreignArea->id, 'properties_mode' => 'points', 'maximum_points' => 10,
    ]);

    $linkDefinition = function (TeachingCourseStudentEntry $entry, ?int $definitionId): TeachingCourseStudentEntry {
        $entry->forceFill(['teaching_entry_definition_id' => $definitionId])->save();

        return $entry;
    };

    // Stale code "ST" belongs to $first, but explicit IDs route the first entry to $second.
    $secondEntry = $linkDefinition(evaluationEntry($this, $first, '8'), $second->id);
    $firstEntry = $linkDefinition(evaluationEntry($this, $other, '2'), $first->id);
    $legacyEntry = $linkDefinition(evaluationEntry($this, $other, '5'), null);
    $unscopedIdEntry = $linkDefinition(evaluationEntry($this, $other, '9'), $outOfScope->id);
    $orphanIdEntry = $linkDefinition(evaluationEntry($this, $first, '9'), $foreignAreaDefinition->id);

    $service = app(TeachingCourseEvaluationService::class);
    $legacyReport = $service->report($this->course->fresh(), 1);
    $legacy = $legacyReport['students'][0]['semesters'][0];
    $types = collect($legacy['parts'])->flatMap(fn (array $part): array => $part['types'])->keyBy('id');

    expect(array_column($types[$first->id]['entries'], 'id'))->toBe([$firstEntry->id])
        ->and($types[$first->id]['trace']['sum_exact'])->toBe('2')
        ->and(array_column($types[$second->id]['entries'], 'id'))->toBe([$secondEntry->id])
        ->and($types[$second->id]['trace']['sum_exact'])->toBe('8')
        ->and(array_column($types[$other->id]['entries'], 'id'))->toBe([$legacyEntry->id])
        ->and($types[$other->id]['trace']['sum_exact'])->toBe('5')
        ->and($legacy['result'])->toBe(4.0)
        ->and(collect($legacy['excluded_entries'])->pluck('id')->all())->not->toContain($orphanIdEntry->id, $unscopedIdEntry->id);

    $this->area->update(['partial_note_drafts' => [
        ['id' => 'draft-second', 'name' => 'Neu', 'mode' => 'at_50', 'entry_definition_ids' => [$second->id]],
        ['id' => 'draft-other', 'name' => 'Sonst', 'mode' => 'at_50', 'entry_definition_ids' => [$other->id]],
    ]]);
    $this->teacher->forceFill(['teaching_grade_columns_by_schoolyear' => ['calculation_mode' => 'proposed']])->save();

    $proposedReport = $service->report($this->course->fresh(), 1, useConfiguredCalculation: true);
    $proposedTypes = collect($proposedReport['students'][0]['semesters'][0]['parts'])->flatMap(fn (array $part): array => $part['types'])->keyBy('id');

    expect($proposedReport['calculation_mode'])->toBe('proposed')
        ->and($proposedReport['students'][0]['semesters'][0]['result_exact'])->toBe('3')
        ->and($proposedReport['students'][0]['semesters'][0]['result'])->toBe(3)
        ->and(array_column($proposedTypes[$first->id]['entries'], 'id'))->toBe([$firstEntry->id])
        ->and(array_column($proposedTypes[$second->id]['entries'], 'id'))->toBe([$secondEntry->id])
        ->and(array_column($proposedTypes[$other->id]['entries'], 'id'))->toBe([$legacyEntry->id])
        ->and($orphanIdEntry->fresh()->type)->toBe('ST')
        ->and($orphanIdEntry->fresh()->grade)->toBe('9')
        ->and((int) $orphanIdEntry->fresh()->teaching_entry_definition_id)->toBe($foreignAreaDefinition->id)
        ->and($legacyEntry->fresh()->teaching_entry_definition_id)->toBeNull()
        ->and($unscopedIdEntry->fresh()->type)->toBe('SO')
        ->and((int) $unscopedIdEntry->fresh()->teaching_entry_definition_id)->toBe($outOfScope->id);
});

test('simulation omits types and mirrored works by resolved definition ID', function () {
    $target = evaluationDefinition($this, ['short_name' => 'EX', 'name' => 'Prüfung']);
    $twin = evaluationDefinition($this, ['short_name' => 'ZP', 'name' => 'Zweite Prüfung']);
    $other = evaluationDefinition($this, ['short_name' => 'MU', 'name' => 'Mündlich']);

    $linkDefinition = function (TeachingCourseStudentEntry $entry, ?int $definitionId): TeachingCourseStudentEntry {
        $entry->forceFill(['teaching_entry_definition_id' => $definitionId])->save();

        return $entry;
    };

    $targetByIdOnly = $linkDefinition(evaluationEntry($this, $other, '5'), $target->id);
    $targetLegacy = $linkDefinition(evaluationEntry($this, $target, '4'), null);
    $twinById = $linkDefinition(evaluationEntry($this, $target, '2'), $twin->id);
    $otherEntry = $linkDefinition(evaluationEntry($this, $other, '1'), null);

    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'type' => 'MU', 'title' => 'Prüfungsarbeit',
        'date_for_all_groups' => '2026-10-01', 'finish_until_date' => '2026-10-01', 'groups' => [], 'status' => [],
    ]);
    $work->forceFill(['teaching_entry_definition_id' => $target->id])->save();
    $mirrorAttributes = ['source' => 'course_work', 'teaching_course_work_id' => $work->id, 'date' => '2026-10-01'];
    $mirrorOne = $linkDefinition(evaluationEntry($this, $other, '3', $mirrorAttributes), $target->id);
    $mirrorTwo = $linkDefinition(evaluationEntry($this, $other, '3', $mirrorAttributes), $target->id);

    $service = app(TeachingCourseEvaluationService::class);
    $baseline = $service->report($this->course->fresh(), 1);
    $baselineSemester = $baseline['students'][0]['semesters'][0];
    $typesFor = fn (array $semester): Collection => collect($semester['parts'])->flatMap(fn (array $part): array => $part['types'])->keyBy('id');
    $baselineTypes = $typesFor($baselineSemester);

    expect(array_column($baselineTypes[$target->id]['entries'], 'id'))->toEqualCanonicalizing([$targetByIdOnly->id, $targetLegacy->id, $mirrorOne->id])
        ->and(array_column($baselineTypes[$twin->id]['entries'], 'id'))->toBe([$twinById->id])
        ->and(array_column($baselineTypes[$other->id]['entries'], 'id'))->toBe([$otherEntry->id])
        ->and(collect($baselineSemester['excluded_entries'])->firstWhere('id', $mirrorTwo->id)['issues'][0]['code'])->toBe('duplicate_work');

    $byType = $service->report($this->course->fresh(), 1, simulation: true, withoutAssessment: 'type:'.$target->id);
    $byTypeSemester = $byType['without_assessment']['students'][0]['semesters'][0];
    $byTypeTypes = $typesFor($byTypeSemester);

    expect($byType['students'])->toEqual($baseline['students'])
        ->and(array_column($byType['assessment_options'], 'value'))->toContain('type:'.$target->id, 'work:'.$work->id)
        ->and($byTypeTypes[$target->id]['entries'])->toBe([])
        ->and(array_column($byTypeTypes[$twin->id]['entries'], 'id'))->toBe([$twinById->id])
        ->and(array_column($byTypeTypes[$other->id]['entries'], 'id'))->toBe([$otherEntry->id]);

    $byWork = $service->report($this->course->fresh(), 1, simulation: true, withoutAssessment: 'work:'.$work->id);
    $byWorkSemester = $byWork['without_assessment']['students'][0]['semesters'][0];
    $byWorkTypes = $typesFor($byWorkSemester);

    expect(array_column($byWorkTypes[$target->id]['entries'], 'id'))->toEqualCanonicalizing([$targetByIdOnly->id, $targetLegacy->id])
        ->and(collect($byWorkSemester['issues'])->where('code', 'duplicate_work'))->toBeEmpty()
        ->and($work->fresh()->teachingCourseStudentEntries)->toHaveCount(2)
        ->and($this->roster->fresh()->sem_grade)->toBe('4');
});

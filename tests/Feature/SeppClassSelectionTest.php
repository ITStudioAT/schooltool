<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\StudentTimetableEntry;
use App\Models\StudentTimetableRecognitionImport;
use App\Models\StudentTimetableRecognitionRow;
use App\Models\StudentTimetableSubjectRow;
use App\Models\TimetableImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('selects only the current intended modules and exact class offers in the planning term', function () {
    $this->travelTo(now()->setDate(2026, 12, 16));
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create([
        'school_id' => $school->id, 'from' => '2026-09-07', 'sem_2_start' => '2027-02-15', 'until' => '2027-07-04',
    ]);
    $tool = SchoolTool::factory()->create([
        'school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'students_timetables_visible_admin' => true, 'version_four_features' => ['admin_design' => true],
    ]);
    grantSchoolToolLicenceForTests($school, 'StudentsTimetables');
    $actor = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $actor->assignRole(Role::findOrCreate('studentstimetables_admin', 'web'));
    $student = Import116::factory()->importedBy($actor)->create([
        'school_id' => $school->id, 'schoolyear_id' => $year->id, 'class' => '2C', 'school_level' => '09_2',
        'student_code' => 'FIXTURE-2C', 'religion' => 'ETH',
    ]);
    foreach (['E2' => 2, 'D2' => 2, 'BE2' => 2, 'ME2' => 2, 'GW2' => 2, 'M2' => 2, 'E1' => 1, 'E3' => 3] as $code => $semester) {
        StudentTimetableSubjectRow::query()->create([
            'school_id' => $school->id, 'schoolyear_id' => $year->id, 'semester' => $semester,
            'json_code' => $code, 'json_subject' => preg_replace('/\d+$/u', '', $code),
            'name' => $code, 'branch' => in_array($code, ['BE2', 'ME2'], true) ? 'gymnasial' : 'common',
            'hours_per_week' => 1, 'is_active' => true,
        ]);
    }

    $recognition = StudentTimetableRecognitionImport::query()->create([
        'school_id' => $school->id, 'schoolyear_id' => $year->id, 'user_id' => $actor->id,
        'original_filename' => 'test.csv', 'stored_filename' => 'test.csv', 'file_path' => 'fixtures/test.csv',
        'total_rows' => 2, 'imported_rows' => 2, 'skipped_rows' => 0, 'import_status' => 'completed', 'imported_at' => now(),
    ]);
    foreach (['GW2' => '2', 'M2' => '5'] as $subject => $grade) {
        StudentTimetableRecognitionRow::query()->create([
            'student_timetable_recognition_import_id' => $recognition->id,
            'school_id' => $school->id, 'schoolyear_id' => $year->id, 'student_code' => $student->student_code,
            'row_number' => (int) $grade, 'subject' => $subject, 'grade' => $grade, 'note' => $grade, 'raw_data' => ['semester' => '2'],
        ]);
    }

    $import = TimetableImport::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $datedOffers = [
        ['E2', 'E2-2C-DEMO', '2026-12-15', 10],
        ['E2', 'E2-2C-DEMO', '2027-02-16', 10],
        ['E2', 'E2-2C-ANDERS', '2026-12-17', 10],
        ['E2', 'E2-2A-DEMO', '2026-12-15', 10],
        ['E2', 'E2-2C1-DEMO', '2026-12-15', 10],
        ['E2', 'E2-GRUPPE 2C-DEMO', '2026-12-16', 10],
        ['D2', 'D2-2A/2C-DEMO', '2026-12-16', 10],
        ['BE2', 'BE2-2C-DEMO', '2026-12-14', 10],
        ['ME2', 'ME2-2C-DEMO', '2026-12-14', 10],
        ['GW2', 'GW2-2C-DEMO', '2026-12-14', 10],
        ['M2', 'M2-2C-DEMO', '2026-12-14', 10],
        ['E1', 'E1-2C-DEMO', '2026-12-15', 10],
        ['E3', 'E3-2C-DEMO', '2026-12-15', 10],
    ];
    foreach ($datedOffers as $index => [$code, $classField, $date, $hour]) {
        StudentTimetableEntry::factory()->create([
            'school_id' => $school->id, 'schoolyear_id' => $year->id, 'timetable_import_id' => $import->id,
            'line_number' => $index + 1, 'date' => $date, 'semester' => $date < '2027-02-15' ? 1 : 2,
            'period' => (string) $hour, 'starts_at' => '17:05', 'ends_at' => '17:50',
            'module_code' => $code, 'subject' => $code, 'course' => $code, 'class_name' => $classField,
        ]);
    }

    $choices = ['religion' => 'ETH', 'language' => '', 'branch' => 'gymnasial', 'arts_subject' => 'BE'];
    $query = http_build_query(['student_code' => $student->student_code, 'class_selection' => 1, 'selection' => $choices]);
    $route = '/api/admin/students-timetables/timetable-v3/student-information?'.$query;
    $this->actingAs($actor);
    $imported = collect($this->getJson('/api/admin/students-timetables/course-groups')->assertOk()->json('data'));
    $offerKeys = fn (string $code, array $fields, int $term): array => $imported->where('module_code', $code)
        ->where('semester', $term)->filter(fn (array $offer): bool => in_array($offer['class_name'], $fields, true))
        ->pluck('key')->sort()->values()->all();
    $proposal = $this->getJson($route)->assertOk()
        ->assertJsonPath('data.class', '2C')->assertJsonPath('data.term', 1)->json('data');
    $catalog = collect($this->getJson('/api/admin/students-timetables/timetable-v3/student-information?'.http_build_query([
        'student_code' => $student->student_code,
        'selection' => $choices,
    ]))->assertOk()->json('data.module_selection_groups'))->keyBy('key');
    expect(collect($catalog['finished']['modules'])->pluck('code')->all())->toContain('GW2')
        ->and(collect($catalog['negative']['modules'])->pluck('code')->all())->toContain('M2');
    $offers = collect($proposal['modules'])->mapWithKeys(fn (array $module): array => [
        $module['module_key'] => collect($module['course_keys'])->sort()->values()->all(),
    ]);
    expect($offers->get('current:E2'))->toBe($offerKeys('E2', ['E2-2C-DEMO', 'E2-2C-ANDERS'], 1))
        ->and($offers->get('current:D2'))->toBe($offerKeys('D2', ['D2-2A/2C-DEMO'], 1))
        ->and($offers->get('current:BE2'))->toBe($offerKeys('BE2', ['BE2-2C-DEMO'], 1))
        ->and($offers->keys()->sort()->values()->all())->toBe(['current:BE2', 'current:D2', 'current:E2']);
    $this->getJson($route)->assertOk()->assertJsonPath('data', $proposal);

    $workspaceId = 'c658fc1a-ae02-4ab7-be1c-a07c2113a4fe';
    $blocked = $offerKeys('E2', ['E2-2C-DEMO'], 1)[0];
    $context = ['workspace_id' => $workspaceId, 'planning_mode' => 'with_student', 'student_code' => $student->student_code];
    $availability = $this->putJson('/api/admin/students-timetables/timetable-v3-state', [
        'context' => $context,
        'state' => [
            'entrySelection' => ['mode' => 'with_student', 'student' => ['studentCode' => $student->student_code]],
            'weeklyAvailability' => ['closed_days' => [], 'closed_slots' => ['2-10']],
        ],
    ])->assertOk()->json('data.availability.blocked_course_keys');
    expect($availability)->toContain($blocked);
    $variant = $this->putJson('/api/admin/students-timetables/timetable-v3/timetable', [
        'modules' => $offers->keys()->all(),
        'parameters' => [...$context, 'selection' => $choices, 'selected_course_keys' => $offers->flatten()->all()],
        'options' => ['allow_saturday_lessons' => true],
    ])->assertOk()->json('data');
    expect($variant['timetables'])->toHaveCount(1)
        ->and(array_keys($variant['timetables'][0]['slots']))->not->toContain('2-10')
        ->and($variant['timetables'][0]['slots']['4-10']['courseGroup']['key'])->toBe($offerKeys('E2', ['E2-2C-ANDERS'], 1)[0]);

    $this->travelTo(now()->setDate(2027, 2, 16));
    $this->getJson($route)->assertOk()
        ->assertJsonPath('data.term', 2)
        ->assertJsonPath('data.modules', [['module_key' => 'current:E2', 'course_keys' => $offerKeys('E2', ['E2-2C-DEMO'], 2)]]);
    $this->travelTo(now()->setDate(2026, 12, 16));
    $student->update(['class' => '2C1']);
    $this->getJson($route)->assertOk()->assertJsonPath('data.class', '2C1')
        ->assertJsonPath('data.modules', [['module_key' => 'current:E2', 'course_keys' => $offerKeys('E2', ['E2-2C1-DEMO'], 1)]]);
    $student->update(['class' => '2Z']);
    $this->getJson($route)->assertOk()->assertJsonPath('data.modules', [])->assertJsonPath('data.message', 'Für 2Z gibt es keine zugeordneten Angebote in den aktuellen Modulen.');
    $student->update(['class' => '2A/2C']);
    $this->getJson($route)->assertOk()->assertJsonPath('data.class', null)->assertJsonPath('data.modules', []);
    $tool->update(['version_four_features' => ['admin_design' => false]]);
    $this->getJson($route)->assertNotFound();
});

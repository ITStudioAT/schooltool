<?php

use App\Models\Import116;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseBehaviourEntry;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingSchema;
use App\Models\User;
use App\Services\TeachingStudentFiles;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('warning report orders bind a reviewed mixed-course selection and record it exactly once', function () {
    Storage::fake(TeachingWorkSubmissions::OVH_DISK);
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27', 'from' => '2026-09-01', 'until' => '2027-08-31']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
    $area = TeachingEntryArea::factory()->create([...$scope, 'semester_count' => 2]);
    TeachingEntryDefinition::factory()->create([...$scope, 'teaching_entry_area_id' => $area->id, 'category' => 'Weitere', 'short_name' => 'FW']);
    $this->student->update(['schoolclass' => '1A']);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $second = TeachingCourse::factory()->create([...$scope, 'teaching_entry_area_id' => $area->id]);
    $first = $this->course->teachingCourseStudents()->firstOrFail();
    $first->update(['sem_1_grade' => '5']);
    $other = $second->teachingCourseStudents()->create(['user_id' => $this->student->id, 'sem_1_grade' => 'Nicht genügend']);
    $cases = [$first, $other];
    $payload = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'semester' => 1,
        'date' => '2026-12-15', 'request_id' => (string) Str::uuid(), 'cases' => array_map(fn ($member) => [
            'course_id' => $member->teaching_course_id, 'membership_id' => $member->id, 'user_id' => $this->student->id,
        ], $cases)];
    $url = '/api/admin/teaching/warning-orders';
    $this->actingAs($this->teacher, 'sanctum')->postJson("$url/preview", $payload)->assertForbidden();
    $this->actingAs($this->admin, 'sanctum');
    $preview = $this->postJson("$url/preview", $payload)->assertOk()->assertJsonCount(2, 'cases');
    $confirmed = [...$payload, 'confirmation' => $preview->json('confirmation')];
    $next = [...$payload, 'request_id' => (string) Str::uuid()];
    $otherPreview = $this->postJson("$url/preview", $next)->assertOk();
    $this->assertDatabaseCount('teaching_course_student_entries', 0);
    $this->postJson($url, [...$confirmed, 'date' => '2026-12-16'])->assertConflict();
    $other->update(['sem_1_grade' => '4']);
    $this->postJson($url, $confirmed)->assertConflict();
    $other->update(['sem_1_grade' => 'Nicht genügend']);
    $disk = Storage::disk(TeachingWorkSubmissions::OVH_DISK);
    $path = TeachingStudentFiles::directWarningDirectory($this->school->id, $this->student->id, $second->id, 'mahnungen').'/synthetic.pdf';
    $disk->put($path, 'synthetic');
    $this->postJson($url, $confirmed)->assertConflict();
    $this->assertDatabaseCount('teaching_course_student_entries', 0);
    $disk->delete($path);
    $this->postJson($url, $confirmed)->assertOk();
    $this->postJson($url, $confirmed)->assertOk();
    $this->postJson($url, [...$next, 'confirmation' => $otherPreview->json('confirmation')])->assertConflict();
    $this->assertDatabaseCount('teaching_course_student_entries', 2);
    foreach ($cases as $member) {
        $this->assertDatabaseHas('teaching_course_student_entries', ['teaching_course_id' => $member->teaching_course_id,
            'user_id' => $this->student->id, 'type' => 'FW', 'source' => 'manual', 'eduflow_info' => null]);
    }
    $this->assertDatabaseCount('teaching_course_student_entry_notifications', 0);
});

test('stores a private original PDF only for the selected Sokrates entry', function (string $diskName) {
    Storage::fake($diskName);
    config(['filesystems.teaching_work_submissions' => $diskName]);
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
    $area = TeachingEntryArea::factory()->create($scope);
    foreach (['FW', 'LA', 'NB', 'GE'] as $type) {
        TeachingEntryDefinition::factory()->create([...$scope, 'teaching_entry_area_id' => $area->id,
            'category' => 'Weitere', 'short_name' => $type]);
    }
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $this->actingAs($this->admin, 'sanctum');

    $url = '/api/admin/teaching/course_student_entries';
    $payload = ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'FW'];
    $bytes = "%PDF-1.4\n% synthetic original\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";
    $pdf = fn () => UploadedFile::fake()->createWithContent('Synthetisch.pdf', $bytes);
    foreach (['FW', 'LA', 'NB'] as $type) {
        $this->postJson($url, [...$payload, 'type' => $type])->assertCreated()->assertJsonPath('data.has_sokrates_pdf', false);
    }
    $this->post($url, [...$payload, 'type' => 'GE', 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('sokrates_pdf');
    $unrelatedStudent = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $this->post($url, [...$payload, 'user_id' => $unrelatedStudent->id, 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertForbidden();
    $this->post($url, [...$payload, 'sokrates_pdf' => UploadedFile::fake()->createWithContent('falsch.pdf', 'Keine PDF')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('sokrates_pdf');

    config(['schooltool.upload_scanner' => 'configured-scanner']);
    Process::fake(['*' => Process::sequence()->push(Process::result(exitCode: 1))->push(Process::result(exitCode: 0))]);
    $this->post($url, [...$payload, 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(TeachingCourseStudentEntry::whereNotNull('sokrates_pdf_path')->count())->toBe(0);
    Storage::disk($diskName)->assertDirectoryEmpty('/');

    $created = $this->post($url, [...$payload, 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.has_sokrates_pdf', true)->assertJsonMissingPath('data.sokrates_pdf_path');
    Process::assertRanTimes(fn ($process) => ($process->command[0] ?? null) === 'configured-scanner', 2);
    config(['schooltool.upload_scanner' => null]);
    $entry = TeachingCourseStudentEntry::findOrFail($created->json('data.id'));
    $originalPath = $entry->sokrates_pdf_path;
    expect(Storage::disk($diskName)->get($originalPath))->toBe($bytes)
        ->and($originalPath)->toContain("/user-{$this->student->id}/documents/mahnungen/{$entry->id}/");

    $entryUrl = "$url/{$entry->id}";
    $this->putJson($entryUrl, ['type' => 'FW', 'description' => 'Bearbeitet'])
        ->assertOk()->assertJsonPath('data.has_sokrates_pdf', true);
    expect($entry->fresh()->sokrates_pdf_path)->toBe($originalPath);
    $response = $this->get("$entryUrl/sokrates-pdf")->assertOk()
        ->assertDownload('Sokrates-Fruehwarnung.pdf')->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toBe($bytes);

    $otherEntry = TeachingCourseStudentEntry::where('type', 'NB')->firstOrFail();
    $otherEntry->forceFill(['sokrates_pdf_path' => $originalPath])->save();
    $this->get("$url/{$otherEntry->id}/sokrates-pdf")->assertNotFound();
    $this->actingAs($this->teacher, 'sanctum')->get("$entryUrl/sokrates-pdf")->assertForbidden();
    $this->actingAs($this->student, 'sanctum')->get("$entryUrl/sokrates-pdf")->assertForbidden();
    $this->assertDatabaseCount('teaching_course_student_entry_notifications', 0);

    $this->actingAs($this->admin, 'sanctum');
    $revised = str_replace('synthetic original', 'synthetic replacement', $bytes);
    $replacement = UploadedFile::fake()->createWithContent('Ersatz.pdf', $revised);
    $this->post($entryUrl, ['_method' => 'PUT', 'type' => 'FW', 'sokrates_pdf' => $replacement], ['Accept' => 'application/json'])
        ->assertConflict();
    expect($entry->fresh()->sokrates_pdf_path)->toBe($originalPath);
    expect($this->get("$entryUrl/sokrates-pdf")->assertOk()->streamedContent())->toBe($bytes);
    Storage::disk($diskName)->assertExists($originalPath);

    $unattached = TeachingCourseStudentEntry::where('type', 'FW')->whereNull('sokrates_pdf_path')->firstOrFail();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->twice()->andReturn(false);
    $disk->shouldReceive('delete')->twice()->andReturn(true);
    Storage::shouldReceive('disk')->with($diskName)->andReturn($disk);
    $this->post($url, [...$payload, 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertServiceUnavailable();
    $this->post("$url/{$unattached->id}", ['_method' => 'PUT', 'type' => 'FW', 'sokrates_pdf' => $pdf()], ['Accept' => 'application/json'])
        ->assertServiceUnavailable();
    expect($unattached->fresh()->sokrates_pdf_path)->toBeNull();
    $this->assertDatabaseCount('teaching_course_student_entries', 4);
})->with(['local', 'ovh_submissions']);

test('stores an independent edu.FLOW choice for an eligible manual entry', function () {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
    $area = TeachingEntryArea::factory()->create($scope);
    $definitions = [...$scope, 'teaching_entry_area_id' => $area->id, 'category' => 'Verhalten', 'has_notifications' => false];
    $template = TeachingEntryDefinition::factory()->create([...$definitions, 'short_name' => 'FW', 'eduflow_info' => true]);
    TeachingEntryDefinition::factory()->create([...$definitions, 'short_name' => 'GE', 'eduflow_info' => false]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $this->actingAs($this->admin, 'sanctum');

    $url = '/api/admin/teaching/course_student_entries';
    $payload = ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'FW'];
    $legacy = TeachingCourseStudentEntry::create($payload);
    $response = $this->postJson($url, [...$payload, 'eduflow_info' => false])
        ->assertCreated()->assertJsonPath('data.eduflow_info', false);
    $id = $response->json('data.id');
    $index = $url.'?course_id='.$this->course->id;
    $this->getJson($index)->assertOk()
        ->assertJsonPath('data.0.eduflow_info', false)
        ->assertJsonPath('data.1.eduflow_info', null);

    $this->putJson("$url/$id", ['type' => 'FW', 'eduflow_info' => true])
        ->assertOk()->assertJsonPath('data.eduflow_info', true);
    $this->putJson("$url/$id", ['type' => 'FW', 'description' => 'Geändert'])
        ->assertOk()->assertJsonPath('data.eduflow_info', true);
    $this->getJson($index)->assertOk()->assertJsonPath('data.0.eduflow_info', true);
    $this->putJson("$url/$id", ['type' => 'FW', 'eduflow_info' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors('eduflow_info');
    $this->postJson($url, [...$payload, 'type' => 'GE', 'eduflow_info' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('eduflow_info');
    $this->putJson("$url/$id", ['type' => 'GE'])
        ->assertOk()->assertJsonPath('data.eduflow_info', null);

    expect($legacy->fresh()->eduflow_info)->toBeNull()
        ->and($template->fresh()->eduflow_info)->toBeTrue();
    $this->assertDatabaseCount('teaching_course_student_entry_notifications', 0);
});

test('honors linked work maximum plus on manual entry creation and updates', function () {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
        'teaching_entry_area_id' => $area->id, 'short_name' => 'MA', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'plus', 'allows_maximum_plus' => true,
    ]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'type' => 'MA', 'maximum_plus' => 3]);
    $this->actingAs($this->admin, 'sanctum');
    $payload = ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'MA', 'teaching_course_work_id' => $work->id];
    $this->postJson('/api/admin/teaching/course_student_entries', [...$payload, 'grade' => '++++'])
        ->assertUnprocessable()->assertJsonValidationErrors('grade');
    $response = $this->postJson('/api/admin/teaching/course_student_entries', [...$payload, 'grade' => '+++'])->assertCreated();
    $entryId = $response->json('data.id');
    $this->putJson("/api/admin/teaching/course_student_entries/{$entryId}", ['type' => 'MA', 'grade' => '++++'])
        ->assertUnprocessable()->assertJsonValidationErrors('grade');
    $this->putJson("/api/admin/teaching/course_student_entries/{$entryId}", ['type' => 'MA', 'grade' => '++'])
        ->assertOk()->assertJsonPath('data.grade', '++');
    $work->update(['maximum_plus' => null]);
    $this->postJson('/api/admin/teaching/course_student_entries', [...$payload, 'grade' => '+'])
        ->assertUnprocessable()->assertJsonValidationErrors('grade');
    $work->update(['teaching_course_id' => $this->otherCourse->id]);
    $this->postJson('/api/admin/teaching/course_student_entries', [...$payload, 'grade' => '+'])
        ->assertUnprocessable()->assertJsonValidationErrors('teaching_course_work_id');
});

test('validates repeated sign grades on entry create and update', function (string $mode, ?string $grade, bool $valid, array $specialProperties = ['NA', 'VL', 'F']) {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
        'teaching_entry_area_id' => $area->id, 'short_name' => 'MA', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => $mode,
        'maximum_points' => $mode === 'points' ? 10.5 : null,
        'enabled_special_properties' => $specialProperties,
    ]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $this->actingAs($this->admin, 'sanctum');
    $payload = ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'MA', 'grade' => $grade];
    $response = $this->postJson('/api/admin/teaching/course_student_entries', $payload);
    if ($valid) {
        $response->assertCreated()->assertJsonPath('data.grade', $grade);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('grade');
    }
    $entry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'MA', 'grade' => '+',
    ]);
    if (! $valid) {
        $entry->update(['type' => 'OLD', 'grade' => $grade]);
        $this->putJson("/api/admin/teaching/course_student_entries/{$entry->id}", ['type' => 'MA'])
            ->assertUnprocessable()->assertJsonValidationErrors('grade');
        $entry->update(['type' => 'MA', 'grade' => '+']);
    }
    $response = $this->putJson("/api/admin/teaching/course_student_entries/{$entry->id}", ['type' => 'MA', 'grade' => $grade]);
    if ($valid) {
        $response->assertOk()->assertJsonPath('data.grade', $grade);
        expect($entry->fresh()->grade)->toBe($grade);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('grade');
        expect($entry->fresh()->grade)->toBe('+');
    }
})->with([
    ['points', '0', true], ['points', '10.5', true], ['points', 'NA', true],
    ['points', '-1', false], ['points', '10.6', false], ['points', 'abc', false], ['points', '1e999', false],
    ['plus', '+++', true], ['plus', '-', false], ['plus', '1', false],
    ['plus_minus', '+++', true], ['plus_minus', '---', true], ['plus_minus', '+-', false],
    ['plus_minus', '0', true], ['plus_minus', '~', true], ['plus_minus', '~~', false],
    ['plus_minus', null, true], ['plus', str_repeat('+', 51), false],
    ['plus', 'NA', true], ['plus_minus', 'VL', true], ['fixed', 'F', true], ['free', 'F', true, []],
    ['free', 'NA', true, []], ['free', 'VL', true, []],
    ['plus', 'NA', true, []], ['plus', 'VL', true, ['F']], ['plus', 'F', true, ['NA']],
    ['plus_minus', 'NA', true, []], ['plus_minus', 'VL', true, []], ['plus_minus', 'F', true, ['VL']],
    ['points', 'NA', true, []], ['points', 'VL', true, ['F']], ['points', 'F', true, []],
    ['fixed', 'NA', true, []], ['fixed', 'VL', true, ['NA']],
    ['plus', 'NA-', false, []], ['plus_minus', 'NAVL', false, []], ['points', 'VL1', false, []],
]);

beforeEach(function () {
    collect([
        'super_admin',
        'admin',
        'teaching_admin',
        'teacher',
        'student',
        'user',
    ])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    $teachingLicence = Licence::firstOrCreate(
        ['name' => 'Lehrertool'],
        ['long_name' => 'Lehrertool', 'is_selectable' => true]
    );
    $this->school->licences()->attach($teachingLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'teaching_visible_admin' => true,
        'teaching_visible_user' => true,
    ]);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->teacher->assignRole('teacher');

    $this->regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->regularUser->assignRole('user');

    $this->student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->student->assignRole('student');

    $this->otherSchool = School::factory()->create();
    $this->otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->otherSchool->id,
    ]);
    $this->otherStudent = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
    ]);
    $this->otherStudent->assignRole('student');

    $this->schemaId = 'schema-entry';
    TeachingSchema::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'schema_id' => $this->schemaId,
        'name' => 'Standard',
        'works' => [
            [
                'short_name' => 'MA',
                'name' => 'Mitarbeit',
                'calculation' => 'average',
                'default_grade' => '3',
                'grades' => [
                    ['grade' => '1', 'value' => '1'],
                    ['grade' => '2', 'value' => '2'],
                    ['grade' => '3', 'value' => '3'],
                    ['grade' => '4', 'value' => '4'],
                    ['grade' => 'NA', 'value' => ''],
                ],
            ],
            [
                'short_name' => 'SA',
                'name' => 'Schularbeit',
                'calculation' => 'average',
                'default_grade' => null,
                'grades' => [
                    ['grade' => '1', 'value' => '1'],
                    ['grade' => '2', 'value' => '2'],
                    ['grade' => '3', 'value' => '3'],
                    ['grade' => '4', 'value' => '4'],
                    ['grade' => 'NA', 'value' => ''],
                ],
            ],
        ],
        'grading' => [],
    ]);
    TeachingSchema::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'schema_id' => $this->schemaId,
        'name' => 'Teacher',
        'works' => [
            [
                'short_name' => 'TE',
                'name' => 'Teacher Entry',
                'calculation' => 'average',
                'default_grade' => null,
                'grades' => [
                    ['grade' => '1', 'value' => '1'],
                    ['grade' => '2', 'value' => '2'],
                ],
            ],
        ],
        'grading' => [],
    ]);

    $this->course = TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'teaching_schema_id' => $this->schemaId,
        'classes' => ['1A'],
    ]);
    $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);

    $this->otherCourse = TeachingCourse::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
        'teaching_schema_id' => $this->schemaId,
        'classes' => ['9Z'],
    ]);
});

describe('authorization and index', function () {
    test('returns 401 when unauthenticated', function () {
        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id)
            ->assertStatus(401);
    });

    test('returns 403 for user without role', function () {
        $this->actingAs($this->regularUser, 'sanctum');

        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id)
            ->assertStatus(403);
    });

    test('validates required course_id', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->getJson('/api/admin/teaching/course_student_entries')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['course_id']);
    });

    test('returns entries sorted by date desc and id desc and sets effective_grade fallback', function () {
        $this->actingAs($this->admin, 'sanctum');

        $older = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => null,
            'date' => '2026-02-01',
            'source' => 'manual',
        ]);

        $newer = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '2',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);

        $response = $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id);

        $response->assertOk()->assertJsonCount(2, 'data');
        expect($response->json('data.0.id'))->toBe($newer->id)
            ->and($response->json('data.0.effective_grade'))->toBe('2')
            ->and($response->json('data.1.id'))->toBe($older->id)
            ->and($response->json('data.1.effective_grade'))->toBe('3');
    });

    test('marks entries with sent notifications that still need confirmation', function () {
        $this->actingAs($this->admin, 'sanctum');

        $pendingEntry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'date' => '2026-03-03',
            'source' => 'manual',
        ]);
        $confirmedEntry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'date' => '2026-03-02',
            'source' => 'manual',
        ]);
        $unsentEntry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);

        TeachingCourseStudentEntryNotification::factory()->create([
            'teaching_course_student_entry_id' => $pendingEntry->id,
            'informed_at' => now(),
            'confirmed_at' => null,
        ]);
        TeachingCourseStudentEntryNotification::factory()->create([
            'teaching_course_student_entry_id' => $confirmedEntry->id,
            'informed_at' => now()->subHour(),
            'confirmed_at' => now(),
        ]);
        TeachingCourseStudentEntryNotification::factory()->create([
            'teaching_course_student_entry_id' => $unsentEntry->id,
            'informed_at' => null,
            'confirmed_at' => null,
        ]);

        $response = $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id)
            ->assertOk();
        $entries = collect($response->json('data'))->keyBy('id');

        expect($entries[$pendingEntry->id]['has_pending_notification_confirmation'])->toBeTrue()
            ->and($entries[$confirmedEntry->id]['has_pending_notification_confirmation'])->toBeFalse()
            ->and($entries[$unsentEntry->id]['has_pending_notification_confirmation'])->toBeFalse();
    });

    test('can include all data required by the entries table in one response', function () {
        $this->actingAs($this->admin, 'sanctum');

        $studentEntry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '2',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);
        $behaviourEntry = TeachingCourseBehaviourEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'OK',
            'kind' => 'behaviour',
            'date' => '2026-03-02',
        ]);
        $courseWork = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'SA',
            'title' => 'Testarbeit',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-03-03',
            'groups' => [],
            'status' => [],
        ]);

        $response = $this->getJson(
            '/api/admin/teaching/course_student_entries?course_id='.$this->course->id.'&include_table_data=1'
        );

        $response->assertOk()
            ->assertJsonPath('data.0.id', $studentEntry->id)
            ->assertJsonPath('behaviour_entries.0.id', $behaviourEntry->id)
            ->assertJsonPath('course_works.0.id', $courseWork->id);
    });

    test('filters by user_id and enforces school isolation', function () {
        $this->actingAs($this->admin, 'sanctum');

        TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '1',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);
        TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->admin->id,
            'type' => 'MA',
            'grade' => '2',
            'date' => '2026-03-02',
            'source' => 'manual',
        ]);

        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id.'&user_id='.$this->student->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $this->student->id);

        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id.'&user_id='.$this->otherStudent->id)
            ->assertStatus(403);
    });

    test('teacher cannot access another teachers course or another schoolyear', function () {
        $this->actingAs($this->teacher, 'sanctum');

        $sameSchoolOtherYear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
        ]);
        $otherYearCourse = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $sameSchoolOtherYear->id,
            'user_id' => $this->teacher->id,
            'teaching_schema_id' => $this->schemaId,
            'classes' => ['2B'],
        ]);

        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$this->course->id)
            ->assertStatus(403);

        $this->getJson('/api/admin/teaching/course_student_entries?course_id='.$otherYearCourse->id)
            ->assertStatus(403);
    });
});

describe('store update destroy', function () {
    test('store creates entry', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '1',
            'date' => '2026-03-03',
            'description' => 'Created by test',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'MA')
            ->assertJsonPath('data.user_id', $this->student->id);

        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '1',
            'source' => 'manual',
        ]);
    });

    test('store validates type and student school access', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'INVALID',
        ])->assertStatus(422)->assertJsonValidationErrors(['type']);

        $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->otherStudent->id,
            'type' => 'MA',
        ])->assertStatus(403);
    });

    test('store returns 403 when the selected student is not an active course member', function (string $membershipState) {
        $this->actingAs($this->admin, 'sanctum');
        $student = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        if ($membershipState === 'canceled') {
            $this->course->teachingCourseStudents()->create([
                'user_id' => $student->id,
                'canceled_at' => now(),
            ]);
        }
        if ($membershipState === 'other_schoolyear') {
            $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
            $import = Import116::factory()->create([
                'school_id' => $this->school->id,
                'schoolyear_id' => $otherSchoolyear->id,
                'user_id' => $student->id,
                'import_user_id' => $this->admin->id,
            ]);
            $this->course->teachingCourseStudents()->create(['import116_id' => $import->id]);
        }

        $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $student->id,
            'type' => 'MA',
            'grade' => '1',
        ])->assertForbidden();

        $this->assertDatabaseMissing('teaching_course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'user_id' => $student->id,
        ]);
    })->with([
        'same-school nonmember' => 'missing',
        'canceled member' => 'canceled',
        'other-schoolyear imported member' => 'other_schoolyear',
    ]);

    test('store uses the course owner schema definitions for admins', function () {
        $this->actingAs($this->admin, 'sanctum');

        $teacherCourse = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id,
            'teaching_schema_id' => $this->schemaId,
            'classes' => ['2A'],
        ]);
        $teacherCourse->teachingCourseStudents()->create(['user_id' => $this->student->id]);

        $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $teacherCourse->id,
            'user_id' => $this->student->id,
            'type' => 'TE',
            'grade' => '1',
        ])->assertCreated()->assertJsonPath('data.type', 'TE');
    });

    test('store accepts behaviour and other definitions from the assigned entry area', function () {
        $schoolyear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
            'name' => '2026/27',
        ]);
        $entryArea = TeachingEntryArea::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $schoolyear->id,
            'user_id' => $this->admin->id,
            'name' => 'Alle Einträge',
        ]);
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $schoolyear->id,
            'user_id' => $this->admin->id,
            'teaching_entry_area_id' => $entryArea->id,
            'short_name' => 'V',
            'name' => 'Verwarnung',
            'category' => 'Verhalten',
        ]);
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $schoolyear->id,
            'user_id' => $this->admin->id,
            'teaching_entry_area_id' => $entryArea->id,
            'short_name' => 'W',
            'name' => 'Weitere Beobachtung',
            'category' => 'Weitere',
        ]);
        $course = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $schoolyear->id,
            'user_id' => $this->admin->id,
            'teaching_entry_area_id' => $entryArea->id,
            'teaching_schema_id' => $this->schemaId,
            'classes' => ['2B'],
        ]);
        $course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
        $this->admin->update(['schoolyear_id' => $schoolyear->id]);
        $this->actingAs($this->admin->refresh(), 'sanctum');

        foreach (['V', 'W'] as $type) {
            $this->postJson('/api/admin/teaching/course_student_entries', [
                'teaching_course_id' => $course->id,
                'user_id' => $this->student->id,
                'type' => $type,
                'date' => '2026-10-20',
            ])->assertCreated()->assertJsonPath('data.type', $type);
        }

        $this->postJson('/api/admin/teaching/course_student_entries', [
            'teaching_course_id' => $course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);
    });

    test('update modifies manual entry', function () {
        $this->actingAs($this->admin, 'sanctum');

        $entry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '2',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);

        $this->putJson('/api/admin/teaching/course_student_entries/'.$entry->id, [
            'type' => 'SA',
            'grade' => '4',
            'date' => '2026-03-05',
            'description' => 'Updated',
        ])->assertOk()->assertJsonPath('data.type', 'SA');

        $entry->refresh();
        expect($entry->type)->toBe('SA')
            ->and($entry->grade)->toBe('4');
    });

    test('update returns 403 for a same-school nonmember entry', function () {
        $this->actingAs($this->admin, 'sanctum');
        $nonmember = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $entry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $nonmember->id,
            'type' => 'MA',
            'grade' => '2',
            'source' => 'manual',
        ]);

        $this->putJson("/api/admin/teaching/course_student_entries/{$entry->id}", [
            'type' => 'SA',
            'grade' => '4',
        ])->assertForbidden();

        $entry->refresh();
        expect($entry->type)->toBe('MA')
            ->and($entry->grade)->toBe('2');
    });

    test('update and destroy reject course_work sourced entries', function () {
        $this->actingAs($this->admin, 'sanctum');

        $entry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '2',
            'date' => '2026-03-01',
            'source' => 'course_work',
        ]);

        $this->putJson('/api/admin/teaching/course_student_entries/'.$entry->id, [
            'type' => 'MA',
            'grade' => '1',
        ])->assertStatus(409);

        $this->deleteJson('/api/admin/teaching/course_student_entries/'.$entry->id)
            ->assertStatus(409);
    });

    test('destroy deletes manual entry', function () {
        $this->actingAs($this->admin, 'sanctum');

        $entry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '3',
            'date' => '2026-03-01',
            'source' => 'manual',
        ]);

        $this->deleteJson('/api/admin/teaching/course_student_entries/'.$entry->id)->assertNoContent();

        $this->assertDatabaseMissing('teaching_course_student_entries', ['id' => $entry->id]);
    });
});

describe('transfer saved entries', function () {
    beforeEach(function () {
        $this->target = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
        foreach ([$this->student, $this->target] as $student) {
            $this->course->teachingCourseStudents()->firstOrCreate(['user_id' => $student->id]);
        }
        $this->courseDate = $this->course->teachingCourseDates()->create(['date' => '2026-03-03', 'status' => []]);
        $this->sourceEntry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA', 'grade' => '2', 'description' => 'Übertragener Eintrag',
            'date' => '2026-03-03', 'status' => ['reviewed'], 'source' => 'manual',
        ]);
        $this->transferUrl = "/api/admin/teaching/course_student_entries/{$this->sourceEntry->id}/transfer";
        $this->transferPayload = ['course_date_id' => $this->courseDate->id, 'user_ids' => [$this->target->id]];
    });

    test('creates independent copies and preserves occupied cells and notifications', function () {
        $this->actingAs($this->admin, 'sanctum');
        $secondTarget = User::factory()->create(['school_id' => $this->school->id]);
        $this->course->teachingCourseStudents()->create(['user_id' => $secondTarget->id]);
        $existing = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id, 'user_id' => $this->target->id,
            'type' => 'MA', 'grade' => '1', 'date' => '2026-03-03',
        ]);
        TeachingCourseStudentEntryNotification::factory()->create([
            'teaching_course_student_entry_id' => $this->sourceEntry->id,
            'informed_at' => now(), 'confirmed_at' => null,
        ]);
        $response = $this->postJson($this->transferUrl, [
            ...$this->transferPayload, 'user_ids' => [$this->target->id, $secondTarget->id],
            'grade' => '4', 'description' => 'Client must not replace the saved source',
        ])->assertCreated()->assertJsonCount(2, 'data');
        foreach ($response->json('data') as $copy) {
            expect($copy['id'])->not->toBe($this->sourceEntry->id)
                ->and($copy['grade'])->toBe('2')
                ->and($copy['description'])->toBe('Übertragener Eintrag')
                ->and($copy['status'])->toBe(['reviewed'])
                ->and($copy['source'])->toBe('manual')
                ->and($copy['has_pending_notification_confirmation'])->toBeFalse();
        }
        $copyId = $response->json('data.0.id');
        $this->putJson("/api/admin/teaching/course_student_entries/{$copyId}", ['type' => 'MA', 'grade' => '4'])->assertOk();
        expect($this->sourceEntry->fresh()->grade)->toBe('2')
            ->and($existing->fresh()->grade)->toBe('1')
            ->and(TeachingCourseStudentEntry::find($response->json('data.1.id'))->grade)->toBe('2');
        $this->assertDatabaseCount('teaching_course_student_entries', 4);
        $this->assertDatabaseCount('teaching_course_student_entry_notifications', 1);
    });

    test('creates updates and copies all warning types on the student without taking a lesson date or linking a work', function (string $type) {
        $this->actingAs($this->admin, 'sanctum');
        $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
        $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
        $area = TeachingEntryArea::factory()->create($scope);
        TeachingEntryDefinition::factory()->create([...$scope, 'teaching_entry_area_id' => $area->id, 'short_name' => $type, 'category' => 'Weitere']);
        $this->course->update(['teaching_entry_area_id' => $area->id]);
        $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id]);
        $url = '/api/admin/teaching/course_student_entries';
        $id = $this->postJson($url, ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id,
            'type' => $type, 'date' => '2026-10-19', 'teaching_course_work_id' => $work->id,
            'course_date_id' => $this->courseDate->id])->assertCreated()
            ->assertJsonPath('data.teaching_course_work_id', null)->json('data.id');
        $entry = TeachingCourseStudentEntry::findOrFail($id);
        expect($entry->date->toDateString())->toBe('2026-10-19');

        $entry->update(['teaching_course_work_id' => $work->id, 'status' => ['warning_report_order' => 'batch-marker']]);
        $this->putJson("$url/$id", ['type' => $type, 'description' => 'Synthetische Änderung', 'date' => '2026-10-20'])
            ->assertOk()->assertJsonPath('data.teaching_course_work_id', null);
        expect($entry->fresh()->date->toDateString())->toBe('2026-10-20');

        $copied = $this->postJson("$url/$id/transfer", ['user_ids' => [$this->target->id]])->assertCreated()
            ->assertJsonPath('data.0.user_id', $this->target->id)
            ->assertJsonPath('data.0.teaching_course_id', $this->course->id)
            ->assertJsonPath('data.0.teaching_course_work_id', null)
            ->assertJsonMissingPath('data.0.status.warning_report_order');
        expect(TeachingCourseStudentEntry::findOrFail($copied->json('data.0.id'))->date->toDateString())->toBe('2026-10-20');
        $this->postJson("$url/$id/transfer", ['user_ids' => [$this->otherStudent->id]])->assertUnprocessable();
    })->with(['FW', 'LA', 'NB']);

    test('rejects invalid targets without any partial copy', function (string $case) {
        $this->actingAs($this->admin, 'sanctum');
        $invalid = User::factory()->create(['school_id' => $this->school->id]);
        if (in_array($case, ['canceled', 'deleted', 'other_school'], true)) {
            $membership = $this->course->teachingCourseStudents()->create(['user_id' => $invalid->id]);
            if ($case === 'canceled') {
                $membership->update(['canceled_at' => now()]);
            }
            if ($case === 'deleted') {
                $membership->delete();
            }
            if ($case === 'other_school') {
                $invalid->update(['school_id' => $this->otherSchool->id]);
            }
        }
        $ids = match ($case) {
            'empty' => [],
            'duplicate' => [$this->target->id, (string) $this->target->id],
            'source' => [$this->target->id, $this->student->id],
            default => [$this->target->id, $invalid->id],
        };
        $this->postJson($this->transferUrl, [...$this->transferPayload, 'user_ids' => $ids])->assertUnprocessable();
        $this->assertDatabaseCount('teaching_course_student_entries', 1);
    })->with(['outsider', 'canceled', 'deleted', 'other_school', 'empty', 'duplicate', 'source']);

    test('rejects unsuitable dates and unavailable source students', function (string $case) {
        $this->actingAs($this->admin, 'sanctum');
        match ($case) {
            'wrong_date' => $this->courseDate->update(['date' => '2026-03-04']),
            'other_course' => $this->courseDate->update(['teaching_course_id' => $this->otherCourse->id]),
            'free' => $this->courseDate->update(['status' => ['free']]),
            'cancelled_date' => $this->courseDate->update(['status' => ['entfaellt']]),
            'source_canceled' => $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['canceled_at' => now()]),
            'source_other_school' => $this->student->update(['school_id' => $this->otherSchool->id]),
        };
        $this->postJson($this->transferUrl, $this->transferPayload)->assertUnprocessable();
        $this->assertDatabaseCount('teaching_course_student_entries', 1);
    })->with(['wrong_date', 'other_course', 'free', 'cancelled_date', 'source_canceled', 'source_other_school']);

    test('enforces authentication and course ownership school and schoolyear', function (string $case) {
        if ($case !== 'guest') {
            $this->actingAs($case === 'wrong_teacher' ? $this->teacher : ($case === 'wrong_role' ? $this->regularUser : $this->admin), 'sanctum');
        }
        if ($case === 'wrong_school') {
            $this->course->update(['school_id' => $this->otherSchool->id]);
        }
        if ($case === 'wrong_year') {
            $this->course->update(['schoolyear_id' => $this->otherSchoolyear->id]);
        }
        $this->postJson($this->transferUrl, $this->transferPayload)->assertStatus($case === 'guest' ? 401 : 403);
        $this->assertDatabaseCount('teaching_course_student_entries', 1);
    })->with(['guest', 'wrong_role', 'wrong_teacher', 'wrong_school', 'wrong_year']);

    test('revalidates source rules and rejects generated entries', function (string $case) {
        $this->actingAs($this->admin, 'sanctum');
        if ($case === 'generated') {
            $this->sourceEntry->update(['source' => 'course_work']);
        }
        if ($case === 'invalid_type') {
            $this->sourceEntry->update(['type' => 'REMOVED']);
        }
        if ($case === 'foreign_work') {
            $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->otherCourse->id, 'type' => 'MA']);
            $this->sourceEntry->update(['teaching_course_work_id' => $work->id]);
        }
        if (in_array($case, ['invalid_grade', 'maximum_plus'], true)) {
            $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
            $area = TeachingEntryArea::factory()->create([
                'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
            ]);
            TeachingEntryDefinition::factory()->create([
                'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
                'teaching_entry_area_id' => $area->id, 'short_name' => 'MA', 'category' => 'Benotung',
                'has_properties' => true, 'properties_mode' => 'plus', 'allows_maximum_plus' => true,
            ]);
            $this->course->update(['teaching_entry_area_id' => $area->id]);
            if ($case === 'maximum_plus') {
                $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'type' => 'MA', 'maximum_plus' => 1]);
                $this->sourceEntry->update(['grade' => '++', 'teaching_course_work_id' => $work->id]);
            }
        }
        $this->postJson($this->transferUrl, $this->transferPayload)->assertStatus($case === 'generated' ? 409 : 422);
        $this->assertDatabaseCount('teaching_course_student_entries', 1);
    })->with(['generated', 'invalid_type', 'foreign_work', 'invalid_grade', 'maximum_plus']);

    test('uses the course owner definitions when an admin transfers entries', function () {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->update(['user_id' => $this->teacher->id]);
        $this->sourceEntry->update(['type' => 'TE']);
        $this->postJson($this->transferUrl, $this->transferPayload)->assertCreated()->assertJsonPath('data.0.type', 'TE');
    });
});

describe('configured plus minus grade scale for single entries', function () {
    beforeEach(function () {
        $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
        $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
        $this->entryArea = TeachingEntryArea::factory()->create($scope);
        $this->course->update(['teaching_entry_area_id' => $this->entryArea->id]);
        $this->scaleScope = [...$scope, 'teaching_entry_area_id' => $this->entryArea->id,
            'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus'];
        $this->actingAs($this->admin, 'sanctum');
    });

    test('accepts only plus minus defined scale properties and always NA VL F on post', function (array $definitionAttributes, array $validGrades, array $invalidGrades) {
        TeachingEntryDefinition::factory()->create([
            ...$this->scaleScope, 'short_name' => 'MA', ...$definitionAttributes,
        ]);
        $url = '/api/admin/teaching/course_student_entries';
        $payload = ['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'type' => 'MA'];

        foreach ($validGrades as $grade) {
            $this->postJson($url, [...$payload, 'grade' => $grade])
                ->assertCreated()->assertJsonPath('data.grade', $grade);
        }
        foreach ($invalidGrades as $grade) {
            $this->postJson($url, [...$payload, 'grade' => $grade])
                ->assertUnprocessable()->assertJsonValidationErrors('grade');
        }
    })->with([
        'legacy scale unchanged' => [
            ['fixed_properties' => []],
            ['+', '-', '++', '--', '0', '~', 'NA', 'VL', 'F'],
            ['+-', '~~', '1', 'NA-'],
        ],
        'anchor only scale' => [
            ['fixed_properties' => ['+', '-'], 'property_evaluations' => []],
            ['+', '-', 'NA', 'VL', 'F', null],
            ['0', '~', '++', '--', '−', 'P'],
        ],
        'custom intermediate scale without zero and tilde' => [
            ['fixed_properties' => ['+', '-', 'P'], 'property_evaluations' => [['property' => 'P', 'evaluation' => 0.25]]],
            ['+', '-', 'P', 'NA', 'VL', 'F'],
            ['0', '~', '++', '--', '−', 'Q'],
        ],
        'zero and tilde explicitly defined in scale' => [
            ['fixed_properties' => ['+', '-', '0', '~'], 'property_evaluations' => [['property' => '0', 'evaluation' => 0], ['property' => '~', 'evaluation' => 0.5]]],
            ['+', '-', '0', '~', 'NA', 'VL', 'F'],
            ['++', '--', 'P'],
        ],
    ]);

    test('put allows stored historical grade only unchanged on the same type and transfer revalidates strictly', function () {
        TeachingEntryDefinition::factory()->create([
            ...$this->scaleScope, 'short_name' => 'MA',
            'fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]],
        ]);
        TeachingEntryDefinition::factory()->create([
            ...$this->scaleScope, 'short_name' => 'SA',
            'fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]],
        ]);

        $entry = TeachingCourseStudentEntry::query()->create([
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'type' => 'MA',
            'grade' => '++',
            'source' => 'manual',
            'date' => '2026-10-12',
        ]);
        $url = '/api/admin/teaching/course_student_entries';
        $entryUrl = "$url/{$entry->id}";

        $this->putJson($entryUrl, ['type' => 'MA', 'grade' => '++'])
            ->assertOk()->assertJsonPath('data.grade', '++');
        $this->putJson($entryUrl, ['type' => 'MA', 'description' => 'Nur Metadaten'])
            ->assertOk()->assertJsonPath('data.grade', '++');

        foreach (['--', '0', 'unknown'] as $changedGrade) {
            $this->putJson($entryUrl, ['type' => 'MA', 'grade' => $changedGrade])
                ->assertUnprocessable()->assertJsonValidationErrors('grade');
        }

        $this->putJson($entryUrl, ['type' => 'SA', 'grade' => '++'])
            ->assertUnprocessable()->assertJsonValidationErrors('grade');
        $this->putJson($entryUrl, ['type' => 'SA'])
            ->assertUnprocessable()->assertJsonValidationErrors('grade');
        $this->putJson($entryUrl, ['type' => 'MA', 'grade' => '~'])
            ->assertOk()->assertJsonPath('data.grade', '~');
        expect($entry->fresh()->grade)->toBe('~');

        $entry->fresh()->update(['grade' => '++']);
        $target = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
        $target->assignRole('student');
        $this->course->teachingCourseStudents()->create(['user_id' => $target->id]);
        $courseDate = $this->course->teachingCourseDates()->create(['date' => '2026-10-12', 'status' => []]);

        $this->postJson("$entryUrl/transfer", [
            'course_date_id' => $courseDate->id, 'user_ids' => [$target->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('grade');

        $this->postJson($url, [
            'teaching_course_id' => $this->course->id, 'user_id' => $target->id, 'type' => 'MA', 'grade' => '++',
        ])->assertUnprocessable()->assertJsonValidationErrors('grade');

        $this->assertDatabaseMissing('teaching_course_student_entries', [
            'teaching_course_id' => $this->course->id, 'user_id' => $target->id,
        ]);
        expect($entry->fresh()->grade)->toBe('++');
    });
});

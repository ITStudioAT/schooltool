<?php

/**
 * Import116Controller Tests
 *
 * Tests the Teaching Import116 controller including:
 * - loadClassStudents endpoint for fetching imported students by class
 * - Authorization checks for admin, teaching_admin, and teacher roles
 * - Filtering by single schoolclass or multiple schoolclasses
 * - School and schoolyear isolation
 */

use App\Http\Controllers\Admin\Teaching\Import116Controller;
use App\Models\Import116;
use App\Models\Import116Run;
use App\Models\Import116RunChange;
use App\Models\Licence;
use App\Models\MaturaSession;
use App\Models\RestaurantMenuPlan;
use App\Models\RestaurantMenuPlanBooking;
use App\Models\RestaurantMenuPlanEntry;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\User;
use App\Services\Import116SourceArchive;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Create required roles
    collect([
        'super_admin',
        'admin',
        'teaching_admin',
        'teacher',
        'user',
    ])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    // Create test school
    $this->school = School::factory()->create([
        'short_name' => 'IMP',
        'long_name' => 'Import Test School',
    ]);
    enableSchoolToolModuleForTests($this->school, 'teaching');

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

    // Create test users with different roles
    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'admin@import.test',
    ]);
    $this->admin->assignRole('admin');

    $this->teachingAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'teachingadmin@import.test',
    ]);
    $this->teachingAdmin->assignRole('teaching_admin');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'teacher@import.test',
    ]);
    $this->teacher->assignRole('teacher');

    $this->regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'user@import.test',
    ]);
    $this->regularUser->assignRole('user');

    // Create another school for isolation tests
    $this->otherSchool = School::factory()->create([
        'short_name' => 'OTHER',
        'long_name' => 'Other School',
    ]);

    $this->otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->otherSchool->id,
    ]);
});

// ============================================================================
// Authorization Tests
// ============================================================================

test('marks an authorized Import 116 source download private and non-storable', function () {
    enableSchoolToolModuleForTests($this->school, 'students_timetables');
    $licence = Licence::firstOrCreate(
        ['name' => 'StudentsTimetables'],
        ['long_name' => 'Tool zum Verwalten von Schülerstundenplänen', 'is_selectable' => true],
    );
    $this->school->licences()->syncWithoutDetaching([
        $licence->id => ['valid_until' => now()->addYear()->toDateString()],
    ]);

    $relative = "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/cache-fixture.xlsx";
    $file = storage_path($relative);
    File::ensureDirectoryExists(dirname($file));
    File::put($file, 'Synthetic Import 116 workbook fixture');
    $run = Import116Run::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'source_path' => $relative,
        'status' => 'completed',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);

    try {
        app(Import116SourceArchive::class)->seal($file, $file);
        $this->actingAs($this->admin, 'sanctum')->actingAs($this->admin, 'web')->withHeader('Origin', config('app.url'))
            ->getJson("/api/admin/students-timetables/import116/runs/{$run->id}/download")->assertStatus(428);
        confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::IMPORT116_SOURCE_DOWNLOAD, $run->id);
        $response = $this
            ->get("/api/admin/students-timetables/import116/runs/{$run->id}/download")
            ->assertOk()->assertDownload('cache-fixture.xlsx');
        expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')->not->toContain('public');
        $plaintext = $response->baseResponse->getFile()->getPathname();
        try {
            expect(File::get($plaintext))->toBe('Synthetic Import 116 workbook fixture');
        } finally {
            File::delete($plaintext);
        }
        $this->assertDatabaseHas('admin_user_change_audits', ['event' => 'import116_source_download', 'target_id' => $run->id]);
        $this->getJson("/api/admin/students-timetables/import116/runs/{$run->id}/download")->assertStatus(428);
    } finally {
        File::delete($file);
    }
});

describe('authorization', function () {
    test('returns 401 when user is not authenticated', function () {
        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(401);
    });

    test('returns 403 when user has no allowed role', function () {
        $this->actingAs($this->regularUser, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(403);
    });

    test('admin can access load_class_students', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);
    });

    test('teaching_admin can access load_class_students', function () {
        $this->actingAs($this->teachingAdmin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);
    });

    test('teacher receives only minimal candidates for explicitly selected classes and cannot view import runs', function () {
        $this->actingAs($this->teacher, 'sanctum');
        $candidate = Import116::factory()->create([
            'school_id' => $this->teacher->school_id, 'schoolyear_id' => $this->teacher->schoolyear_id, 'class' => '5A',
        ]);

        $this->getJson('/api/admin/teaching/import116/load_class_students')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass=5A')->assertOk()
            ->assertJsonPath('data.0.import116_id', $candidate->id)->assertJsonMissingPath('data.0.birth_date')
            ->assertJsonMissingPath('data.0.mother_email')->assertJsonMissingPath('data.0.religion');
        $this->getJson('/api/admin/teaching/import116/runs')->assertForbidden();
        $this->getJson('/api/admin/teaching/search116')->assertOk()->assertJsonCount(0, 'data');

        $course = TeachingCourse::factory()->create([
            'school_id' => $this->teacher->school_id, 'schoolyear_id' => $this->teacher->schoolyear_id, 'user_id' => $this->teacher->id,
        ]);
        $member = TeachingCourseStudent::query()->create(['teaching_course_id' => $course->id, 'import116_id' => $candidate->id]);
        $candidate->update(['mother_email' => 'synthetic-guardian@example.test', 'religion' => 'Synthetic field']);
        $this->getJson('/api/admin/teaching/search116')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $candidate->id)
            ->assertJsonMissingPath('data.0.mother_email')->assertJsonMissingPath('data.0.religion')
            ->assertJsonMissingPath('data.0.birth_date');
        $this->getJson('/api/admin/teaching/search116?search_string=synthetic-guardian')
            ->assertOk()->assertJsonCount(0, 'data');
        $member->update(['canceled_at' => now()]);
        $this->getJson('/api/admin/teaching/search116')->assertOk()->assertJsonCount(0, 'data');
    });
});

// ============================================================================
// Response Structure Tests
// ============================================================================

describe('response structure', function () {
    test('returns correct JSON structure with data and classes', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Create import records
        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'classes',
            ]);
    });

    test('returns empty data array when no records exist', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200)
            ->assertJson([
                'data' => [],
            ]);
    });

    test('includes explicit import116_id in each result row', function () {
        $this->actingAs($this->admin, 'sanctum');

        $import = Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
            'last_name' => 'Husic',
            'first_name' => 'Alina',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass=5A');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.import116_id', $import->id);
    });
});

// ============================================================================
// School Isolation Tests
// ============================================================================

describe('school isolation', function () {
    test('only returns records from users own school', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Create records for current school
        Import116::factory()->count(2)->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
        ]);

        // Create records for other school
        Import116::factory()->count(3)->create([
            'school_id' => $this->otherSchool->id,
            'schoolyear_id' => $this->otherSchoolyear->id,
            'import_user_id' => $this->admin->id,
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
    });

    test('only returns records from users own schoolyear', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Create another schoolyear for same school
        $otherSchoolyear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
        ]);

        // Create records for current schoolyear
        Import116::factory()->count(2)->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
        ]);

        // Create records for other schoolyear
        Import116::factory()->count(3)->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $otherSchoolyear->id,
            'import_user_id' => $this->admin->id,
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
    });
});

// ============================================================================
// Filtering Tests
// ============================================================================

describe('filtering', function () {
    beforeEach(function () {
        // Create import records with different classes
        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
            'last_name' => 'Abel',
            'first_name' => 'Anna',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5B',
            'last_name' => 'Bauer',
            'first_name' => 'Bruno',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '6A',
            'last_name' => 'Mueller',
            'first_name' => 'Maria',
        ]);
    });

    test('returns all records when no filter is applied', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(3);
    });

    test('filters by single schoolclass', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass=5A');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(1)
            ->and($data[0]['last_name'])->toBe('Abel');
    });

    test('filters by multiple schoolclasses array', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclasses[]=5A&schoolclasses[]=5B');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
    });

    test('schoolclasses array takes precedence over single schoolclass', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass=6A&schoolclasses[]=5A&schoolclasses[]=5B');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(2);
    });

    test('returns empty when filtering by non-existent class', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass=NONEXISTENT');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(0);
    });
});

// ============================================================================
// Sorting Tests
// ============================================================================

describe('sorting', function () {
    test('results are sorted by class then last_name then first_name', function () {
        $this->actingAs($this->admin, 'sanctum');

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '6A',
            'last_name' => 'Abel',
            'first_name' => 'Anna',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
            'last_name' => 'Zimmermann',
            'first_name' => 'Anton',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
            'last_name' => 'Abel',
            'first_name' => 'Zora',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
            'last_name' => 'Abel',
            'first_name' => 'Anna',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $data = $response->json('data');
        expect($data)->toHaveCount(4)
            // First by class
            ->and($data[0]['class'])->toBe('5A')
            ->and($data[0]['last_name'])->toBe('Abel')
            ->and($data[0]['first_name'])->toBe('Anna')
            // Then last_name, first_name within same class
            ->and($data[1]['class'])->toBe('5A')
            ->and($data[1]['last_name'])->toBe('Abel')
            ->and($data[1]['first_name'])->toBe('Zora')
            // Zimmermann comes after Abel
            ->and($data[2]['class'])->toBe('5A')
            ->and($data[2]['last_name'])->toBe('Zimmermann')
            // Different class comes last
            ->and($data[3]['class'])->toBe('6A');
    });
});

// ============================================================================
// Classes List Tests
// ============================================================================

describe('classes list', function () {
    test('returns distinct classes from import records', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Create records with same and different classes
        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A', // Same class
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '6B',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $classes = $response->json('classes');
        expect($classes)->toHaveCount(2)
            ->and($classes)->toContain('5A')
            ->and($classes)->toContain('6B');
    });

    test('classes are sorted in ascending order', function () {
        $this->actingAs($this->admin, 'sanctum');

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '6B',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '6A',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $classes = $response->json('classes');
        expect($classes[0])->toBe('5A')
            ->and($classes[1])->toBe('6A')
            ->and($classes[2])->toBe('6B');
    });

    test('excludes empty class values from classes list', function () {
        $this->actingAs($this->admin, 'sanctum');

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '5A',
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'class' => '',
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students');

        $response->assertStatus(200);

        $classes = $response->json('classes');
        expect($classes)->toHaveCount(1)
            ->and($classes)->toContain('5A');
    });
});

// ============================================================================
// Import Run History Integration Tests
// ============================================================================

describe('import run history integration', function () {
    test('serialized runs expose their owner for status polling', function () {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'running',
            'started_at' => now(),
        ]);
        $controller = app(Import116Controller::class);
        $serializeRun = new ReflectionMethod($controller, 'serializeRun');
        $serializeRun->setAccessible(true);

        $payload = $serializeRun->invoke($controller, $run);

        expect($payload['user_id'])->toBe($this->admin->id);
    });

    test('lists created runs and returns grouped run details for a selected run', function () {
        $this->actingAs($this->admin, 'sanctum');
        $warning = 'Excel-Zeile 2: Abel Anna (Klasse 2U, Schülerkennzahl STU-001): Im Kompaktstudium ist die Schulstufe 10_1 nicht zulässig.';

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'source_path' => '/tmp/import-2026-03-02.csv',
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'counts' => [
                'inserted' => 1,
                'updated' => 0,
                'deleted' => 0,
                'unchanged' => 0,
                'changes_total' => 1,
                'processed_rows' => 1,
                'seen_students' => 1,
                'warning_rows' => 12,
            ],
            'report_summary' => [
                'inserted' => ['STU-001'],
                'updated' => [],
                'deleted' => [],
                'warnings' => array_fill(0, 12, $warning),
            ],
        ]);

        Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'STU-001',
            'change_type' => 'inserted',
            'before_snapshot' => null,
            'after_snapshot' => [
                'student_code' => 'STU-001',
                'class' => '5A',
                'first_name' => 'Anna',
                'last_name' => 'Abel',
            ],
            'summary' => [
                'class' => '5A',
                'name' => 'Abel Anna',
                'changed_fields' => [],
            ],
        ]);

        $runsResponse = $this->getJson('/api/admin/teaching/import116/runs');
        $runsResponse->assertStatus(200)
            ->assertJsonPath('data.0.id', $run->id)
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.counts.warning_rows', 12)
            ->assertJsonCount(10, 'data.0.report_summary_preview.warnings')
            ->assertJsonPath('data.0.report_summary_preview.warnings.0', $warning)
            ->assertJsonPath('meta.available_reset_runs', 1);

        $detailsResponse = $this->getJson("/api/admin/teaching/import116/runs/{$run->id}");
        $detailsResponse->assertStatus(200)
            ->assertJsonPath('run.id', $run->id)
            ->assertJsonPath('run.report_summary.warnings.0', $warning)
            ->assertJsonCount(12, 'run.report_summary.warnings')
            ->assertJsonPath('changes.inserted.0.student_code', 'STU-001')
            ->assertJsonPath('changes.inserted.0.class', '5A')
            ->assertJsonPath('changes.inserted.0.name', 'Abel Anna')
            ->assertJsonMissingPath('changes.inserted.0.before_snapshot')
            ->assertJsonMissingPath('changes.inserted.0.after_snapshot');
    });

    test('runs endpoint applies history limit cap even when request limit is higher', function () {
        $this->actingAs($this->admin, 'sanctum');
        config()->set('schooltool.import116_runs_history_limit', 2);

        $runA = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(3),
            'finished_at' => now()->subMinutes(2),
        ]);
        $runB = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
        ]);
        $runC = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/runs?limit=50');

        $response->assertStatus(200)
            ->assertJsonPath('meta.history_limit', 2);

        $data = $response->json('data');
        expect($data)->toHaveCount(2)
            ->and((int) $data[0]['id'])->toBe((int) $runC->id)
            ->and((int) $data[1]['id'])->toBe((int) $runB->id)
            ->and((int) $runA->id)->toBeGreaterThan(0);
    });

    test('runs endpoint counts only completed non-undone runs as available reset runs', function () {
        $this->actingAs($this->admin, 'sanctum');

        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(4),
            'finished_at' => now()->subMinutes(3),
        ]);
        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(3),
            'finished_at' => now()->subMinutes(2),
            'undone_at' => now()->subMinute(),
        ]);
        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'failed',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
        ]);
        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'running',
            'started_at' => now()->subMinute(),
            'finished_at' => null,
        ]);

        $response = $this->getJson('/api/admin/teaching/import116/runs');

        $response->assertStatus(200)
            ->assertJsonPath('meta.available_reset_runs', 1);
    });

    test('run_details exposes unknown change types in grouped response', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'REST-001',
            'change_type' => 'restored',
            'before_snapshot' => [
                'student_code' => 'REST-001',
                'class' => '5B',
                'first_name' => 'Rita',
                'last_name' => 'Restore',
            ],
            'after_snapshot' => [
                'student_code' => 'REST-001',
                'class' => '5B',
                'first_name' => 'Rita',
                'last_name' => 'Restore',
            ],
            'summary' => [
                'class' => '5B',
                'name' => 'Restore Rita',
                'changed_fields' => [],
            ],
        ]);

        $response = $this->getJson("/api/admin/teaching/import116/runs/{$run->id}");

        $response->assertStatus(200)
            ->assertJsonPath('changes.restored.0.change_type', 'restored')
            ->assertJsonPath('changes.restored.0.student_code', 'REST-001');
    });

    test('destroy_run removes only the confirmed history and records an audit', function () {
        $this->actingAs($this->admin, 'sanctum');

        $relative = "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/test-source.xlsx";
        $source = storage_path($relative);
        File::ensureDirectoryExists(dirname($source));
        File::put($source, 'workbook fixture');
        $checksum = hash_file('sha256', $source);

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'source_path' => $relative,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $change = Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'DEL-001',
            'change_type' => 'inserted',
            'before_snapshot' => null,
            'after_snapshot' => [
                'student_code' => 'DEL-001',
                'class' => '5A',
                'first_name' => 'Delete',
                'last_name' => 'Me',
            ],
            'summary' => [],
        ]);

        $url = "/api/admin/teaching/import116/runs/{$run->id}";
        $this->withHeader('Origin', config('app.url'))->actingAs($this->admin, 'web');
        $preview = $this->getJson('/api/admin/teaching/import116/runs')->assertOk()->json('data.0.delete_preview');
        $this->deleteJson($url, ['preview' => $preview])->assertStatus(428);
        confirmSensitiveAdminAction($this, $this->admin, 'import116-history-delete', $run->id, ['preview' => $preview]);
        $run->update(['counts' => ['inserted' => 1]]);
        $this->deleteJson($url, ['preview' => $preview])->assertConflict();
        expect($source)->toBeFile();
        $this->assertDatabaseHas('import116_run_changes', ['id' => $change->id]);
        $preview = $this->getJson('/api/admin/teaching/import116/runs')->assertOk()->json('data.0.delete_preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-history-delete', $run->id, ['preview' => $preview]);
        $response = $this->deleteJson($url, ['preview' => $preview]);

        $response->assertStatus(200)
            ->assertJsonPath('source_status', 'quarantined')
            ->assertJsonPath('message', "Import #{$run->id} wurde gelöscht.");

        $this->assertDatabaseMissing('import116_runs', [
            'id' => $run->id,
        ]);
        $this->assertDatabaseMissing('import116_run_changes', [
            'id' => $change->id,
        ]);
        $this->assertDatabaseHas('admin_user_change_audits', ['event' => 'import116_history_deleted', 'target_id' => $run->id, 'actor_id' => $this->admin->id]);

        $vault = storage_path("app/private/{$this->school->id}/.import116-source-quarantine/{$this->schoolyear->id}/{$run->id}");
        $ciphertext = File::get("$vault/source.xlsx");
        expect($source)->not->toBeFile()
            ->and($ciphertext)->not->toContain('workbook fixture')
            ->and(File::get("$vault/manifest.encrypted"))->not->toContain('test-source.xlsx');
        $this->artisan('private:restore-import116-source', ['school' => $this->school->id, 'schoolyear' => $this->schoolyear->id + 1, 'run' => $run->id])->assertFailed();
        File::put("$vault/source.xlsx", 'modified workbook fixture');
        $this->artisan('private:restore-import116-source', ['school' => $this->school->id, 'schoolyear' => $this->schoolyear->id, 'run' => $run->id])->assertFailed();
        expect($source)->not->toBeFile();
        File::put("$vault/source.xlsx", $ciphertext);
        $this->artisan('private:restore-import116-source', ['school' => $this->school->id, 'schoolyear' => $this->schoolyear->id, 'run' => $run->id])->assertSuccessful();
        $plaintext = app(Import116SourceArchive::class)->materialize($source);
        try {
            expect(hash_file('sha256', $plaintext))->toBe($checksum)->and("$vault/source.xlsx")->not->toBeFile();
        } finally {
            File::delete($plaintext);
        }
    });

    test('destroy_run retains a shared source and restores a moved file if the audit fails', function () {
        $relative = "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/shared-source.xlsx";
        $source = storage_path($relative);
        File::ensureDirectoryExists(dirname($source));
        File::put($source, 'shared workbook fixture');
        $attributes = [
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'status' => 'completed', 'started_at' => now()->subMinute(), 'finished_at' => now(),
        ];
        $retained = Import116Run::create(array_replace($attributes, ['schoolyear_id' => null, 'source_path' => dirname($relative).'/./shared-source.xlsx']));
        $first = Import116Run::create($attributes + ['source_path' => $relative]);
        $base = '/api/admin/teaching/import116/runs';

        $this->actingAs($this->admin, 'web')->withHeader('Origin', config('app.url'));
        $preview = $this->getJson($base)->assertOk()->json('data.0.delete_preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-history-delete', $first->id, ['preview' => $preview]);
        $this->deleteJson("$base/{$first->id}", ['preview' => $preview])->assertOk()->assertJsonPath('source_status', 'referenced');
        expect(File::get($source))->toBe('shared workbook fixture');

        $retained->update(['schoolyear_id' => $this->schoolyear->id]);
        $preview = $this->getJson($base)->assertOk()->json('data.0.delete_preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-history-delete', $retained->id, ['preview' => $preview]);
        $this->mock(UserService::class)->shouldReceive('recordSecurityEvent')->once()->andThrow(new RuntimeException('Fiktiver Fehler im Audit.'));
        $this->deleteJson("$base/{$retained->id}", ['preview' => $preview])->assertInternalServerError();
        $this->assertDatabaseHas('import116_runs', ['id' => $retained->id]);
        $plaintext = app(Import116SourceArchive::class)->materialize($source);
        try {
            expect(File::get($plaintext))->toBe('shared workbook fixture');
        } finally {
            File::delete($plaintext);
        }
    });

    test('destroy_run never moves a source outside its archive scope', function () {
        $otherSchool = School::factory()->create();
        $relative = "app/private/{$otherSchool->id}/import116-sources/{$this->schoolyear->id}/other-source.xlsx";
        $source = storage_path($relative);
        File::ensureDirectoryExists(dirname($source));
        File::put($source, 'different school fixture');
        File::ensureDirectoryExists(storage_path("app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}"));
        $run = Import116Run::create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'status' => 'completed', 'started_at' => now()->subMinute(), 'source_path' => $relative,
        ]);
        $base = '/api/admin/teaching/import116/runs';
        $this->actingAs($this->admin, 'web')->withHeader('Origin', config('app.url'));
        $preview = $this->getJson($base)->assertOk()->json('data.0.delete_preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-history-delete', $run->id, ['preview' => $preview]);

        $this->deleteJson("$base/{$run->id}", ['preview' => $preview])->assertOk()->assertJsonPath('source_status', 'unavailable');
        expect(File::get($source))->toBe('different school fixture');
    });

    test('runs endpoint validates limit parameter', function (mixed $limit) {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/runs?limit='.urlencode((string) $limit));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['limit']);
    })->with([
        'limit smaller than minimum' => 0,
        'limit higher than max' => 51,
        'limit is not an integer' => 'abc',
    ]);

    test('runs endpoint returns 409 when run tracking tables are unavailable', function () {
        $this->actingAs($this->admin, 'sanctum');

        Schema::shouldReceive('hasTable')
            ->with('school_tools')
            ->andReturn(true);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('import116_runs')
            ->andReturn(false);

        $response = $this->getJson('/api/admin/teaching/import116/runs');

        $response->assertStatus(409);
        expect((string) $response->json('message'))->toContain('Import-Protokolle sind noch nicht verfügbar');
    });
});

// ============================================================================
// Validation Tests
// ============================================================================

describe('validation', function () {
    test('schoolclass must be max 255 characters', function () {
        $this->actingAs($this->admin, 'sanctum');

        $longString = str_repeat('a', 256);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclass='.$longString);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['schoolclass']);
    });

    test('schoolclasses must be an array', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclasses=notanarray');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['schoolclasses']);
    });

    test('schoolclasses items must be max 255 characters', function () {
        $this->actingAs($this->admin, 'sanctum');

        $longString = str_repeat('a', 256);

        $response = $this->getJson('/api/admin/teaching/import116/load_class_students?schoolclasses[]='.$longString);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['schoolclasses.0']);
    });
});

// ============================================================================
// Reset Runs Tests
// ============================================================================

describe('reset runs', function () {
    test('rechecks scoped Matura and restaurant references when applying an approved reset', function (string $reference, bool $inScope) {
        $student = Import116::factory()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id, 'student_code' => 'LINKED-001',
        ]);
        $scope = ['school_id' => $student->school_id, 'schoolyear_id' => $student->schoolyear_id];
        $run = Import116Run::create($scope + ['status' => 'completed', 'started_at' => now()->subMinute(), 'finished_at' => now()]);
        Import116RunChange::create($scope + [
            'import116_run_id' => $run->id, 'student_code' => $student->student_code, 'change_type' => 'inserted',
            'after_snapshot' => ['student_code' => $student->student_code],
        ]);
        $base = '/api/admin/teaching/import116/runs';
        $this->actingAs($this->admin, 'web')->withHeader('Origin', config('app.url'));
        $preview = $this->postJson("$base/reset-preview", ['count' => 1])->assertOk()->json('data.preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-reset', context: ['preview' => $preview]);

        if ($reference === 'matura-session') {
            if (! $inScope) {
                $scope['schoolyear_id'] = Schoolyear::factory()->create(['school_id' => $this->school->id])->id;
            }
            $session = MaturaSession::create($scope + ['created_by' => $this->admin->id, 'name' => 'Fixture', 'exam_date' => now()]);
            $session->students()->create(['import116_id' => $student->id, 'name' => 'Fixture']);
        } elseif ($reference === 'matura-additional') {
            $classId = DB::table('matura_additional_classes')->insertGetId($scope + ['name' => 'Fixture', 'name_key' => 'fixture', 'deleted_at' => now()]);
            DB::table('matura_additional_students')->insert(['matura_additional_class_id' => $classId, 'import116_id' => $student->id]);
        } else {
            $school = $inScope ? $this->school : School::factory()->create();
            $booker = $inScope ? $this->admin : User::factory()->create(['school_id' => $school->id]);
            $plan = RestaurantMenuPlan::factory()->create(['school_id' => $school->id]);
            $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
            RestaurantMenuPlanBooking::create([
                'school_id' => $school->id, 'user_id' => $booker->id, 'restaurant_menu_plan_entry_id' => $entry->id,
                'import116_id' => $reference === 'restaurant-direct' ? $student->id : null,
                'metadata' => $reference === 'restaurant-secondary' ? ['recipients' => [
                    ['name' => 'First', 'import116_id' => null], ['name' => 'Second', 'import116_id' => (string) $student->id],
                ]] : null,
            ]);
        }

        $response = $this->postJson("$base/reset", ['count' => 1, 'preview' => $preview]);
        if ($inScope) {
            $response->assertConflict();
            $this->postJson("$base/reset-preview", ['count' => 1])->assertConflict();
            $this->assertDatabaseHas('import116', ['id' => $student->id]);
            $this->assertDatabaseHas('import116_runs', ['id' => $run->id, 'status' => 'completed']);
            $this->assertDatabaseMissing('admin_user_change_audits', ['event' => 'import116_run_reset', 'target_id' => $run->id]);
        } else {
            $response->assertOk();
            $this->assertDatabaseMissing('import116', ['id' => $student->id]);
        }
    })->with([
        'Matura session' => ['matura-session', true],
        'archived additional Matura class' => ['matura-additional', true],
        'restaurant primary recipient' => ['restaurant-direct', true],
        'restaurant secondary recipient' => ['restaurant-secondary', true],
        'Matura from another year' => ['matura-session', false],
        'restaurant from another school' => ['restaurant-direct', false],
    ]);

    test('rejects reset count above configured maximum', function () {
        $this->actingAs($this->admin, 'sanctum');
        config()->set('schooltool.import116_reset_max_runs', 2);

        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(3),
            'finished_at' => now()->subMinutes(2),
        ]);
        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
        ]);
        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $response = $this->postJson('/api/admin/teaching/import116/runs/reset', [
            'count' => 3,
        ]);

        $response->assertStatus(422);
        expect((string) $response->json('message'))->toContain('maximal 2');
    });

    test('resets runs selected by target_import_id and returns rollback result payload', function () {
        $this->actingAs($this->admin, 'sanctum');
        config()->set('schooltool.import116_reset_max_runs', 5);

        $runOld = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(5),
            'finished_at' => now()->subMinutes(4),
        ]);
        $runMid = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(3),
            'finished_at' => now()->subMinutes(2),
        ]);
        $runNew = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'student_code' => 'KEEP-001',
            'class' => '5A',
            'last_name' => 'Keep',
            'first_name' => 'Old',
        ]);
        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'student_code' => 'MID-001',
            'class' => '5A',
            'last_name' => 'Mid',
            'first_name' => 'Run',
        ]);
        Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'student_code' => 'NEW-001',
            'class' => '5A',
            'last_name' => 'New',
            'first_name' => 'Run',
        ]);

        Import116RunChange::query()->create([
            'import116_run_id' => $runMid->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'MID-001',
            'change_type' => 'inserted',
            'before_snapshot' => null,
            'after_snapshot' => [
                'student_code' => 'MID-001',
                'class' => '5A',
                'first_name' => 'Run',
                'last_name' => 'Mid',
            ],
            'summary' => [],
        ]);
        Import116RunChange::query()->create([
            'import116_run_id' => $runNew->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'NEW-001',
            'change_type' => 'inserted',
            'before_snapshot' => null,
            'after_snapshot' => [
                'student_code' => 'NEW-001',
                'class' => '5A',
                'first_name' => 'Run',
                'last_name' => 'New',
            ],
            'summary' => [],
        ]);

        $selection = ['target_import_id' => $runMid->id];
        $this->withHeader('Origin', config('app.url'))->actingAs($this->admin, 'web');
        $preview = $this->postJson('/api/admin/teaching/import116/runs/reset-preview', $selection)->assertOk()
            ->assertJsonPath('data.runs.0.id', $runNew->id)->assertJsonPath('data.runs.1.id', $runMid->id)->json('data.preview');
        $this->postJson('/api/admin/teaching/import116/runs/reset', $selection + ['preview' => $preview])->assertStatus(428);
        confirmSensitiveAdminAction($this, $this->admin, 'import116-reset', context: ['preview' => $preview]);
        $this->postJson('/api/admin/teaching/import116/runs/reset', ['target_import_id' => $runNew->id, 'preview' => $preview])->assertConflict();
        $changed = Import116::query()->where('student_code', 'MID-001')->firstOrFail();
        $changed->update(['first_name' => 'Später gespeichert']);
        $this->postJson('/api/admin/teaching/import116/runs/reset', $selection + ['preview' => $preview])->assertConflict();
        $this->assertDatabaseHas('import116_runs', ['id' => $runNew->id, 'status' => 'completed']);
        $this->assertDatabaseHas('import116', ['student_code' => 'NEW-001']);
        $changed->update(['first_name' => 'Run']);
        $preview = $this->postJson('/api/admin/teaching/import116/runs/reset-preview', $selection)->assertOk()->json('data.preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-reset', context: ['preview' => $preview]);
        $response = $this->postJson('/api/admin/teaching/import116/runs/reset', $selection + ['preview' => $preview]);

        $response->assertStatus(200)
            ->assertJsonPath('result.requested_count', 2)
            ->assertJsonPath('result.reset_count', 2)
            ->assertJsonPath('result.runs.0.id', $runNew->id)
            ->assertJsonPath('result.runs.1.id', $runMid->id);

        $this->assertDatabaseHas('import116_runs', [
            'id' => $runMid->id,
            'status' => 'undone',
        ]);
        $this->assertDatabaseHas('import116_runs', [
            'id' => $runNew->id,
            'status' => 'undone',
        ]);
        $this->assertDatabaseHas('import116_runs', [
            'id' => $runOld->id,
            'status' => 'completed',
        ]);

        $this->assertDatabaseMissing('import116', [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'MID-001',
        ]);
        $this->assertDatabaseMissing('import116', [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'NEW-001',
        ]);
        $this->assertDatabaseHas('import116', [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'KEEP-001',
        ]);
    });

    test('returns 422 when target_import_id is not available in active runs', function () {
        $this->actingAs($this->admin, 'sanctum');

        Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $response = $this->postJson('/api/admin/teaching/import116/runs/reset', [
            'target_import_id' => 999999,
        ]);

        $response->assertStatus(422);
        expect((string) $response->json('message'))->toContain('kann nicht zurückgesetzt werden');
    });

    test('returns 409 when rollback would delete a student that is still used in a course', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $importRow = Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'student_code' => 'USED-001',
            'class' => '5A',
            'last_name' => 'Used',
            'first_name' => 'Student',
        ]);

        Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'USED-001',
            'change_type' => 'inserted',
            'before_snapshot' => null,
            'after_snapshot' => [
                'student_code' => 'USED-001',
                'class' => '5A',
                'first_name' => 'Student',
                'last_name' => 'Used',
            ],
            'summary' => [],
        ]);

        $course = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'title' => 'Import dependency',
            'classes' => ['5A'],
        ]);

        TeachingCourseStudent::query()->create([
            'teaching_course_id' => $course->id,
            'import116_id' => $importRow->id,
        ]);

        $response = $this->postJson('/api/admin/teaching/import116/runs/reset-preview', ['count' => 1]);

        $response->assertStatus(409);
        expect((string) $response->json('message'))->toContain('wird noch in Kursen verwendet');

        $this->assertDatabaseHas('import116_runs', [
            'id' => $run->id,
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('import116', [
            'id' => $importRow->id,
            'student_code' => 'USED-001',
        ]);
    });

    test('restores before snapshots for updated and deleted students and relinks user import116_id', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $linkedUser = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);

        $updatedRow = Import116::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'import_user_id' => $this->admin->id,
            'student_code' => 'UPD-001',
            'class' => '7A',
            'last_name' => 'Changed',
            'first_name' => 'After',
            'user_id' => null,
        ]);

        $deletedStudentCode = 'DEL-RESTORE-001';

        Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'UPD-001',
            'change_type' => 'updated',
            'before_snapshot' => [
                'school_id' => $this->school->id,
                'schoolyear_id' => $this->schoolyear->id,
                'class' => '5A',
                'student_code' => 'UPD-001',
                'last_name' => 'Original',
                'first_name' => 'Before',
                'import_user_id' => $this->admin->id,
                'user_id' => $linkedUser->id,
                'import_date' => now()->subDays(2)->toDateTimeString(),
                'exists_date' => now()->subDays(1)->toDateTimeString(),
            ],
            'after_snapshot' => [
                'school_id' => $this->school->id,
                'schoolyear_id' => $this->schoolyear->id,
                'class' => '7A',
                'student_code' => 'UPD-001',
                'last_name' => 'Changed',
                'first_name' => 'After',
            ],
            'summary' => [],
        ]);

        Import116RunChange::query()->create([
            'import116_run_id' => $run->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => $deletedStudentCode,
            'change_type' => 'deleted',
            'before_snapshot' => [
                'school_id' => $this->school->id,
                'schoolyear_id' => $this->schoolyear->id,
                'class' => '5B',
                'student_code' => $deletedStudentCode,
                'last_name' => 'Deleted',
                'first_name' => 'Before',
                'import_user_id' => $this->admin->id,
                'import_date' => now()->subDays(3)->toDateTimeString(),
                'exists_date' => now()->subDays(2)->toDateTimeString(),
            ],
            'after_snapshot' => null,
            'summary' => [],
        ]);

        $selection = ['count' => 1];
        $otherStudent = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
        $linkedUser->update(['import116_id' => $otherStudent->id]);
        $this->postJson('/api/admin/teaching/import116/runs/reset-preview', $selection)->assertConflict();
        $linkedUser->update(['import116_id' => null]);
        $preview = $this->postJson('/api/admin/teaching/import116/runs/reset-preview', $selection)->assertOk()->json('data.preview');
        confirmSensitiveAdminAction($this, $this->admin, 'import116-reset', context: ['preview' => $preview]);
        $response = $this->postJson('/api/admin/teaching/import116/runs/reset', $selection + ['preview' => $preview]);

        $response->assertStatus(200)
            ->assertJsonPath('result.reset_count', 1);

        $this->assertDatabaseHas('import116', [
            'id' => $updatedRow->id,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'UPD-001',
            'class' => '5A',
            'last_name' => 'Original',
            'first_name' => 'Before',
            'user_id' => $linkedUser->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $linkedUser->id,
            'import116_id' => $updatedRow->id,
        ]);

        $this->assertDatabaseHas('import116', [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => $deletedStudentCode,
            'class' => '5B',
            'last_name' => 'Deleted',
            'first_name' => 'Before',
        ]);
    });
});

// ============================================================================
// Run Details and Destroy Run Authorization / Isolation Tests
// ============================================================================

describe('run details and destroy run auth-isolation', function () {
    test('run_details returns 403 for users without allowed role', function () {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->regularUser, 'sanctum');

        $response = $this->getJson("/api/admin/teaching/import116/runs/{$run->id}");
        $response->assertStatus(403);
    });

    test('run_details returns 404 for run outside authenticated users schoolyear', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->otherSchoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $response = $this->getJson("/api/admin/teaching/import116/runs/{$run->id}");
        $response->assertStatus(404);
    });

    test('destroy_run returns 403 for teacher role', function () {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->teacher, 'sanctum');

        $response = $this->deleteJson("/api/admin/teaching/import116/runs/{$run->id}");
        $response->assertStatus(403);
    });

    test('destroy_run returns 404 for run outside authenticated users schoolyear', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->otherSchoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $response = $this->deleteJson("/api/admin/teaching/import116/runs/{$run->id}");
        $response->assertStatus(404);

        $this->assertDatabaseHas('import116_runs', [
            'id' => $run->id,
        ]);
    });

    test('run_details returns 409 when run tracking tables are unavailable', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        Schema::shouldReceive('hasTable')
            ->with('school_tools')
            ->andReturn(true);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('import116_runs')
            ->andReturn(false);

        $response = $this->getJson("/api/admin/teaching/import116/runs/{$run->id}");

        $response->assertStatus(409);
        expect((string) $response->json('message'))->toContain('Import-Protokolle sind noch nicht verfügbar');
    });

    test('reset_runs returns 409 when run tracking tables are unavailable', function () {
        $this->actingAs($this->admin, 'sanctum');

        Schema::shouldReceive('hasTable')
            ->with('school_tools')
            ->andReturn(true);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('import116_runs')
            ->andReturn(false);

        $response = $this->postJson('/api/admin/teaching/import116/runs/reset', [
            'count' => 1,
        ]);

        $response->assertStatus(409);
        expect((string) $response->json('message'))->toContain('Import-Protokolle sind noch nicht verfügbar');
    });

    test('destroy_run returns 409 when run tracking tables are unavailable', function () {
        $this->actingAs($this->admin, 'sanctum');

        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        Schema::shouldReceive('hasTable')
            ->with('school_tools')
            ->andReturn(true);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('import116_runs')
            ->andReturn(false);

        $response = $this->deleteJson("/api/admin/teaching/import116/runs/{$run->id}");

        $response->assertStatus(409);
        expect((string) $response->json('message'))->toContain('Import-Protokolle sind noch nicht verfügbar');
    });
});

// ============================================================================
// Run Endpoint Authorization Matrix Tests
// ============================================================================

describe('run endpoint authorization matrix', function () {
    test('returns 401 for unauthenticated requests :dataset', function (string $method, callable $uriResolver, array $payload = []) {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $uri = $uriResolver($run->id);

        $response = match ($method) {
            'GET' => $this->getJson($uri),
            'POST' => $this->postJson($uri, $payload),
            'DELETE' => $this->deleteJson($uri),
        };

        $response->assertStatus(401);
    })->with([
        'runs list' => ['GET', fn (int $runId): string => '/api/admin/teaching/import116/runs'],
        'run details' => ['GET', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}"],
        'runs reset' => ['POST', fn (int $runId): string => '/api/admin/teaching/import116/runs/reset', ['count' => 1]],
        'run destroy' => ['DELETE', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}"],
    ]);

    test('returns 403 for regular user role :dataset', function (string $method, callable $uriResolver, array $payload = []) {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->regularUser, 'sanctum');
        $uri = $uriResolver($run->id);

        $response = match ($method) {
            'GET' => $this->getJson($uri),
            'POST' => $this->postJson($uri, $payload),
            'DELETE' => $this->deleteJson($uri),
        };

        $response->assertStatus(403);
    })->with([
        'runs list' => ['GET', fn (int $runId): string => '/api/admin/teaching/import116/runs'],
        'run details' => ['GET', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}"],
        'runs reset' => ['POST', fn (int $runId): string => '/api/admin/teaching/import116/runs/reset', ['count' => 1]],
        'run destroy' => ['DELETE', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}"],
    ]);

    test('teacher role cannot access import runs :dataset', function (string $method, callable $uriResolver, array $payload, int $expectedStatus) {
        $run = Import116Run::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'status' => 'completed',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->teacher, 'sanctum');
        $uri = $uriResolver($run->id);

        $response = match ($method) {
            'GET' => $this->getJson($uri),
            'POST' => $this->postJson($uri, $payload),
            'DELETE' => $this->deleteJson($uri),
        };

        $response->assertStatus($expectedStatus);
    })->with([
        'runs list forbidden' => ['GET', fn (int $runId): string => '/api/admin/teaching/import116/runs', [], 403],
        'run details forbidden' => ['GET', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}", [], 403],
        'runs reset forbidden' => ['POST', fn (int $runId): string => '/api/admin/teaching/import116/runs/reset', ['count' => 1], 403],
        'run destroy forbidden' => ['DELETE', fn (int $runId): string => "/api/admin/teaching/import116/runs/{$runId}", [], 403],
    ]);
});

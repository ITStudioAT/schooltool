<?php

/**
 * TeacherController Tests
 *
 * Tests the Teacher management controller including:
 * - index (list teachers with pagination and search)
 * - store (create new teacher)
 * - update (update existing teacher)
 * - deleteTeachers (bulk delete teachers)
 *
 * All endpoints require admin role
 */

use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Create test school and schoolyear
    $this->school = School::factory()->create([
        'long_name' => 'Test School',
        'short_name' => 'TS',
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2024/2025',
    ]);

    // Create roles
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

    // Create admin user
    $this->adminUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Admin',
        'last_name' => 'User',
        'email' => 'admin@test.com',
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
    $this->adminUser->assignRole('admin');

    // Create non-admin user
    $this->normalUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Normal',
        'last_name' => 'User',
        'email' => 'user@test.com',
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
    $this->normalUser->assignRole('user');
});

// ============================================================================
// Index Tests - Authorization
// ============================================================================

test('teacher CSV requires authentication and administration permission', function () {
    $this->getJson('/api/admin/teachers/export')->assertUnauthorized();
    $this->actingAs($this->normalUser, 'sanctum')->get('/api/admin/teachers/export')->assertForbidden();
});

test('teacher CSV exports the complete selected school roster including inactive teachers without credentials', function () {
    config(['schooltool.pagination' => 1]);
    $active = User::factory()->create(['school_id' => $this->school->id, 'short' => 'MÜ',
        'last_name' => 'Müller; "Nord"', 'first_name' => "Anna\nMaria", 'email' => 'müller@example.test', 'is_active' => true]);
    $inactive = User::factory()->create(['school_id' => $this->school->id, 'short' => '=1+1',
        'last_name' => 'Zeller', 'first_name' => 'Zoe', 'email' => 'inactive@example.test', 'is_active' => false]);
    $foreign = User::factory()->create(['email' => 'foreign@example.test']);
    foreach ([$active, $inactive, $foreign] as $teacher) {
        $teacher->assignRole('teacher');
    }
    $this->actingAs($this->adminUser, 'sanctum');
    $response = $this->get('/api/admin/teachers/export?school_id='.$foreign->school_id.'&search_string=nobody&page=99&selected_teachers[]='.$active->id.'&is_active=1');
    $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment;', 'Lehrer_Schule_'.$this->school->id.'_');
    $csv = $response->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBF")->toContain("\r\n")
        ->not->toContain($active->password, $inactive->password, 'foreign@example.test', 'password', 'token', 'roles');
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, substr($csv, 3));
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, null, ';', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);
    expect($rows)->toBe([
        ['Kurz', 'Nachname', 'Vorname', 'Email', 'Aktiv'],
        ['MÜ', 'Müller; "Nord"', "Anna\nMaria", 'müller@example.test', 'Ja'],
        ["'=1+1", 'Zeller', 'Zoe', 'inactive@example.test', 'Nein'],
    ]);
});

test('teacher CSV follows the authenticated selected school after a school switch', function () {
    $teacher = User::factory()->create(['email' => 'other-school@example.test']);
    $teacher->assignRole('teacher');
    $this->adminUser->update(['school_id' => $teacher->school_id]);
    $response = $this->actingAs($this->adminUser, 'sanctum')->get('/api/admin/teachers/export')->assertOk();
    expect($response->streamedContent())->toContain('other-school@example.test')->not->toContain('admin@test.com');
});

test('admin can access index endpoint', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $response = $this->getJson('/api/admin/teachers');

    $response->assertStatus(200);
});

test('non-admin cannot access index endpoint', function () {
    $this->actingAs($this->normalUser, 'sanctum');

    $response = $this->getJson('/api/admin/teachers');

    $response->assertStatus(403);
});

test('guest cannot access index endpoint', function () {
    $response = $this->getJson('/api/admin/teachers');

    $response->assertStatus(401);
});

// ============================================================================
// Index Tests - Functionality
// ============================================================================

test('index returns paginated teachers', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    // Create 3 teachers
    for ($i = 1; $i <= 3; $i++) {
        $teacher = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'short' => "T{$i}",
            'first_name' => "Teacher{$i}",
            'last_name' => "Last{$i}",
            'email' => "teacher{$i}@test.com",
        ]);
        $teacher->assignRole('teacher');
    }

    $response = $this->getJson('/api/admin/teachers');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => ['id', 'short', 'first_name', 'last_name', 'email'],
            ],
            'meta' => ['current_page', 'per_page', 'total'],
        ]);

    expect($response->json('data'))->toHaveCount(3);
});

test('index filters teachers by school_id', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);

    // Create teacher in current school
    $teacher1 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T1',
        'email' => 'teacher1@test.com',
    ]);
    $teacher1->assignRole('teacher');

    // Create teacher in other school
    $teacher2 = User::factory()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'short' => 'T2',
        'email' => 'teacher2@test.com',
    ]);
    $teacher2->assignRole('teacher');

    $response = $this->getJson('/api/admin/teachers');

    $response->assertStatus(200);
    $teachers = $response->json('data');

    expect($teachers)->toHaveCount(1)
        ->and($teachers[0]['email'])->toBe('teacher1@test.com');
});

test('index searches by short', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $teacher1 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'KRO',
        'last_name' => 'Kron',
        'email' => 'kron@test.com',
    ]);
    $teacher1->assignRole('teacher');

    $teacher2 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'MUS',
        'last_name' => 'Mueller',
        'email' => 'mueller@test.com',
    ]);
    $teacher2->assignRole('teacher');

    $response = $this->getJson('/api/admin/teachers?search_string=KRO');

    $response->assertStatus(200);
    $teachers = $response->json('data');

    expect($teachers)->toHaveCount(1)
        ->and($teachers[0]['short'])->toBe('KRO');
});

test('index searches by last_name', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $teacher1 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'KRO',
        'last_name' => 'Kron',
        'email' => 'kron@test.com',
    ]);
    $teacher1->assignRole('teacher');

    $teacher2 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'MUS',
        'last_name' => 'Mueller',
        'email' => 'mueller@test.com',
    ]);
    $teacher2->assignRole('teacher');

    $response = $this->getJson('/api/admin/teachers?search_string=Kron');

    $response->assertStatus(200);
    $teachers = $response->json('data');

    expect($teachers)->toHaveCount(1)
        ->and($teachers[0]['last_name'])->toBe('Kron');
});

test('index orders teachers by surname and first name across pages', function () {
    $this->actingAs($this->adminUser, 'sanctum');
    config(['schooltool.pagination' => 2]);

    $teachers = User::factory()->count(4)->sequence(
        ['short' => 'AAA', 'last_name' => 'Zimmer', 'first_name' => 'Anna', 'email' => 'anna.zimmer@example.test'],
        ['short' => 'BBB', 'last_name' => 'Mueller', 'first_name' => 'Zoe', 'email' => 'zoe.bbb@example.test'],
        ['short' => 'ZZZ', 'last_name' => 'Mueller', 'first_name' => 'Anna', 'email' => 'anna.zzz@example.test'],
        ['short' => null, 'last_name' => 'Bauer', 'first_name' => 'Max', 'email' => 'max.bauer@example.test'],
    )->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $teachers->each(fn (User $teacher) => $teacher->assignRole('teacher'));

    $this->getJson('/api/admin/teachers?page=1')
        ->assertSuccessful()
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('data.0.id', $teachers[3]->id)
        ->assertJsonPath('data.1.id', $teachers[2]->id)
        ->assertJsonPath('data.1.short', 'ZZZ');

    $this->getJson('/api/admin/teachers?page=2')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', $teachers[1]->id)
        ->assertJsonPath('data.1.id', $teachers[0]->id);

    $this->getJson('/api/admin/teachers?search_string=Mueller')
        ->assertSuccessful()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $teachers[2]->id)
        ->assertJsonPath('data.1.id', $teachers[1]->id);
});

// ============================================================================
// Store Tests - Authorization
// ============================================================================

test('admin can create teacher', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $data = [
        'short' => 'KRO',
        'first_name' => 'Max',
        'last_name' => 'Mustermann',
        'email' => 'max@test.com',
    ];

    $response = $this->postJson('/api/admin/teachers', $data);

    $response->assertStatus(200)
        ->assertJsonStructure(['id', 'short', 'first_name', 'last_name', 'email']);

    $teacher = User::where('email', 'max@test.com')->firstOrFail();
    expect($teacher->hasRole('teacher'))->toBeTrue()
        ->and($teacher->confirmed_at)->not->toBeNull()
        ->and($teacher->email_verified_at)->toBeNull();
});

test('non-admin cannot create teacher', function () {
    $this->actingAs($this->normalUser, 'sanctum');

    $data = [
        'short' => 'KRO',
        'first_name' => 'Max',
        'last_name' => 'Mustermann',
        'email' => 'max@test.com',
    ];

    $response = $this->postJson('/api/admin/teachers', $data);

    $response->assertStatus(403);
});

// ============================================================================
// Store Tests - Validation
// ============================================================================

test('store validates required fields', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $response = $this->postJson('/api/admin/teachers', []);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['last_name', 'email']);
});

test('store validates email format', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $data = [
        'short' => 'KRO',
        'first_name' => 'Max',
        'last_name' => 'Mustermann',
        'email' => 'invalid-email',
    ];

    $response = $this->postJson('/api/admin/teachers', $data);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

// ============================================================================
// Update Tests - Authorization
// ============================================================================

test('non-admin cannot update teacher', function () {
    $this->actingAs($this->normalUser, 'sanctum');

    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'KRO',
        'email' => 'max@test.com',
    ]);
    $teacher->assignRole('teacher');

    $data = [
        'id' => $teacher->id,
        'short' => 'MUS',
        'first_name' => 'Maria',
        'last_name' => 'Mueller',
        'email' => 'maria@test.com',
    ];

    $response = $this->putJson("/api/admin/teachers/{$teacher->id}", $data);

    $response->assertStatus(403);
});

test('changing a teacher login email requires an exact teacher and address proof and revokes existing access', function () {
    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'previous-teacher@example.test',
        'email_verified_at' => now(),
        'remember_token' => 'fixture-remember-token',
        'auth_session_version' => 'old-version',
    ])->assignRole('teacher');
    $teacher->issueEmailVerificationToken();
    $teacher->createToken('fixture');
    $other = User::factory()->create(['school_id' => $this->school->id])->assignRole('teacher');
    $url = "/api/admin/teachers/{$teacher->id}";
    $values = ['id' => $teacher->id, 'last_name' => 'Updated', 'email' => 'new-teacher@example.test'];

    $this->withHeader('Origin', config('app.url'))->actingAs($this->adminUser, 'web')
        ->putJson($url, $values)->assertStatus(428);
    $this->putJson("/api/admin/teachers/{$other->id}", $values)->assertUnprocessable();
    $this->putJson($url, [...$values, 'email' => $teacher->email])->assertOk();
    expect(AdminUserChangeAudit::count())->toBe(0);

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
        $teacher->id, context: ['action' => 'teacher-email', 'email' => $values['email']]);
    $this->putJson($url, [...$values, 'email' => 'unapproved@example.test'])->assertStatus(428);
    $this->putJson("/api/admin/teachers/{$other->id}", [...$values, 'id' => $other->id])->assertStatus(428);
    $this->putJson($url, $values)->assertOk();

    $teacher->refresh();
    $audit = AdminUserChangeAudit::where('target_id', $teacher->id)->sole();
    expect($teacher->email)->toBe($values['email'])
        ->and($teacher->email_verified_at)->toBeNull()
        ->and($teacher->uuid)->toBeNull()
        ->and($teacher->remember_token)->toBeNull()
        ->and($teacher->auth_session_version)->not->toBe('old-version')
        ->and($teacher->tokens()->exists())->toBeFalse()
        ->and($audit->before['email'])->toBe('previous-teacher@example.test')
        ->and($audit->after['email'])->toBe($values['email'])
        ->and($audit->getRawOriginal('after'))->not->toContain($values['email']);
});

// ============================================================================
// DeleteTeachers Tests - Authorization
// ============================================================================

test('admin can delete teachers', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $teacher1 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T1',
        'email' => 'teacher1@test.com',
    ]);
    $teacher1->assignRole('teacher');

    $teacher2 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T2',
        'email' => 'teacher2@test.com',
    ]);
    $teacher2->assignRole('teacher');

    $ids = [$teacher1->id, $teacher2->id];
    $preview = $this->postJson('/api/admin/teachers/preview_delete_teachers', ['data' => array_reverse($ids)])
        ->assertOk()->assertJsonPath('data.ids', $ids)->assertJsonPath('data.deletable_count', 2)->json('data.preview');
    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
        context: ['ids' => $ids, 'scope' => 'teachers', 'preview' => $preview]);
    $response = $this->postJson('/api/admin/teachers/delete_teachers', ['data' => $ids, 'preview' => $preview]);

    $response->assertStatus(204);

    expect(User::find($teacher1->id))->toBeNull()
        ->and(User::find($teacher2->id))->toBeNull()
        ->and(AdminUserChangeAudit::whereIn('target_id', $ids)->count())->toBe(2);
});

test('non-admin cannot delete teachers', function () {
    $this->actingAs($this->normalUser, 'sanctum');

    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T1',
        'email' => 'teacher1@test.com',
    ]);
    $teacher->assignRole('teacher');

    $response = $this->postJson('/api/admin/teachers/delete_teachers', [
        'data' => [$teacher->id],
    ]);

    $response->assertStatus(403);
});

// ============================================================================
// DeleteTeachers Tests - Functionality
// ============================================================================

test('teacher deletion rejects a generic proof and a stale preview without partial deletion', function () {
    $this->withHeader('Origin', config('app.url'))->actingAs($this->adminUser, 'web');

    $teacher1 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T1',
        'email' => 'teacher1@test.com',
    ]);
    $teacher1->assignRole('teacher');

    $teacher2 = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'short' => 'T2',
        'email' => 'teacher2@test.com',
    ]);
    $teacher2->assignRole('teacher');

    $ids = [$teacher1->id, $teacher2->id];
    $previewEndpoint = '/api/admin/teachers/preview_delete_teachers';
    $deleteEndpoint = '/api/admin/teachers/delete_teachers';
    $preview = $this->postJson($previewEndpoint, ['data' => $ids])->assertOk()->json('data.preview');
    $payload = ['data' => $ids, 'preview' => $preview];
    $this->postJson($deleteEndpoint, $payload)->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => $ids]);
    $this->postJson($deleteEndpoint, $payload)->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
        context: ['ids' => $ids, 'scope' => 'teachers', 'preview' => $preview]);
    $teacher2->assignRole('user');
    $this->postJson($deleteEndpoint, $payload)->assertConflict();
    $this->assertModelExists($teacher1);
    $this->assertModelExists($teacher2);
    expect(AdminUserChangeAudit::count())->toBe(0);

    $this->postJson($previewEndpoint, ['data' => $ids])->assertOk()
        ->assertJsonPath('data.deletable_count', 1)
        ->assertJsonPath('data.accounts.1.deletable', false);
});

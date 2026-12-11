<?php

/**
 * TeachersListController Tests
 *
 * Tests the Teachers List (Excel import) controller including:
 * - index (list teachers from Teacher model)
 * - upload (initiate chunked file upload)
 * - uploadNext (handle chunked upload and trigger import job)
 *
 * All endpoints require admin role
 */

use App\Jobs\ImportTeachersListJob;
use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\UserGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('queues the approved roster only after exact confirmation and only once', function () {
    $preview = str_repeat('a', 64);
    $path = "app/private/{$this->school->id}/excel/teachers_list_{$this->adminUser->id}.csv";
    Cache::put(ImportTeachersListJob::approvalCacheKey($this->school->id, $this->adminUser->id), ['preview' => $preview, 'path' => $path]);
    $url = '/api/admin/teachers_list/confirm_import';
    $this->actingAs($this->adminUser)->withHeader('Origin', config('app.url'))
        ->postJson($url, ['preview' => $preview])->assertStatus(428);
    Queue::assertNothingPushed();

    confirmSensitiveAdminAction($this, $this->adminUser, 'teacher-roster-import', context: ['preview' => $preview]);
    $this->postJson($url, ['preview' => str_repeat('b', 64)])->assertConflict();
    $this->postJson($url, ['preview' => $preview])->assertAccepted();
    Queue::assertPushed(ImportTeachersListJob::class, fn (ImportTeachersListJob $job): bool => $job->path === $path && $job->approvedPreview === $preview);
    $this->postJson($url, ['preview' => $preview])->assertConflict();
    Queue::assertPushed(ImportTeachersListJob::class, 1);
});

it('removes only the unchanged previewed imported teachers with exact security confirmation and audit', function () {
    $teachers = collect(['anna', 'bea', 'cora'])->map(fn ($name) => Teacher::create([
        'school_id' => $this->school->id,
        'last_name' => ucfirst($name),
        'email' => "$name@example.test",
    ]));
    $ids = $teachers->take(2)->pluck('id')->all();
    $this->actingAs($this->adminUser)->withHeader('Origin', config('app.url'));
    $previewUrl = '/api/admin/teachers_list/preview_delete_teachers';
    $deleteUrl = '/api/admin/teachers_list/delete_teachers';

    $preview = $this->postJson($previewUrl, ['data' => array_reverse($ids)])->assertOk()
        ->assertJsonPath('data.ids', $ids)->json('data.preview');
    $this->postJson($deleteUrl, ['data' => $ids, 'preview' => $preview])->assertStatus(428);
    $this->postJson($deleteUrl, ['data' => $teachers->pluck('id')->all(), 'preview' => $preview])->assertConflict();

    confirmSensitiveAdminAction($this, $this->adminUser, 'admin-account-delete', context: ['ids' => $ids, 'scope' => 'teacher_list', 'preview' => $preview]);
    $teachers[1]->update(['last_name' => 'Aktualisiert']);
    $this->postJson($deleteUrl, ['data' => $ids, 'preview' => $preview])->assertConflict();
    $this->assertDatabaseHas('teachers', ['id' => $ids[0]]);
    $this->assertDatabaseCount('admin_user_change_audits', 0);

    $currentPreview = $this->postJson($previewUrl, ['data' => $ids])->assertOk()->json('data.preview');
    $this->postJson($deleteUrl, ['data' => $ids, 'preview' => $currentPreview])->assertStatus(428);
    confirmSensitiveAdminAction($this, $this->adminUser, 'admin-account-delete', context: ['ids' => $ids, 'scope' => 'teacher_list', 'preview' => $currentPreview]);
    $this->postJson($deleteUrl, ['data' => $ids, 'preview' => $currentPreview])->assertNoContent();
    $this->assertDatabaseCount('teachers', 1);
    $this->assertDatabaseHas('teachers', ['id' => $teachers[2]->id]);
    expect(AdminUserChangeAudit::where('event', 'imported_teacher_deleted')->pluck('target_id')->all())->toEqualCanonicalizing($ids);
});

it('retains the entire selection if a group membership appears after preview or a teacher belongs elsewhere', function () {
    $teacher = Teacher::create(['school_id' => $this->school->id, 'last_name' => 'Ada', 'email' => 'a@example.test']);
    $dependent = Teacher::create(['school_id' => $this->school->id, 'last_name' => 'Bea', 'email' => 'b@example.test']);
    $foreign = Teacher::create(['school_id' => School::factory()->create()->id, 'last_name' => 'Cora', 'email' => 'c@example.test']);
    $ids = [$teacher->id, $dependent->id];
    $this->actingAs($this->adminUser);
    $previewUrl = '/api/admin/teachers_list/preview_delete_teachers';
    $this->postJson($previewUrl, ['data' => [$teacher->id, $foreign->id]])->assertNotFound();
    $preview = $this->postJson($previewUrl, ['data' => $ids])->assertOk()->json('data.preview');

    $group = UserGroup::create(['school_id' => $this->school->id, 'type' => UserGroup::TYPE_OWN, 'name' => 'Lehrkräfte', 'created_by_user_id' => $this->adminUser->id]);
    UserGroupMember::create([
        'user_group_id' => $group->id,
        'school_id' => $this->school->id,
        'member_provider' => UserGroupMember::PROVIDER_TEACHER_LIST_TEACHER,
        'member_ref' => "teacher_list.teacher:{$dependent->id}",
        'display_name' => $dependent->last_name,
        'display_email' => $dependent->email,
    ]);
    $this->postJson('/api/admin/teachers_list/delete_teachers', ['data' => $ids, 'preview' => $preview])->assertConflict();
    $this->assertDatabaseCount('teachers', 3);
    $this->assertDatabaseCount('admin_user_change_audits', 0);
});

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');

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

    Cache::forget(ImportTeachersListJob::statusCacheKey($this->school->id, $this->adminUser->id));
});

// ============================================================================
// Index Tests - Authorization
// ============================================================================

test('admin can access index endpoint', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertStatus(200);
});

test('non-admin cannot access index endpoint', function () {
    $this->actingAs($this->normalUser, 'sanctum');

    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertStatus(403);
});

test('guest cannot access index endpoint', function () {
    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertStatus(401);
});

test('admin can poll the current teacher list import status', function () {
    ImportTeachersListJob::markRunning($this->school->id, $this->adminUser->id);

    $this->actingAs($this->adminUser, 'sanctum')
        ->getJson('/api/admin/teachers_list_import_status')
        ->assertSuccessful()
        ->assertJsonPath('state', 'running')
        ->assertJsonPath('status', null);

    ImportTeachersListJob::markFinished(
        $this->school->id,
        $this->adminUser->id,
        200,
        'Lehrerliste importiert.',
        ['created' => 2],
    );

    $this->actingAs($this->adminUser, 'sanctum')
        ->getJson('/api/admin/teachers_list_import_status')
        ->assertSuccessful()
        ->assertJsonPath('state', 'finished')
        ->assertJsonPath('status', 200)
        ->assertJsonPath('message', 'Lehrerliste importiert.')
        ->assertJsonPath('data.created', 2);
});

test('non-admin cannot poll the teacher list import status', function () {
    $this->actingAs($this->normalUser, 'sanctum')
        ->getJson('/api/admin/teachers_list_import_status')
        ->assertForbidden();
});

// ============================================================================
// Index Tests - Functionality
// ============================================================================

test('index returns teachers from Teacher model', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    // Create teachers in Teacher model
    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'KRO',
        'first_name' => 'Max',
        'last_name' => 'Mustermann',
        'email' => 'max@test.com',
    ]);

    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'MUS',
        'first_name' => 'Maria',
        'last_name' => 'Mueller',
        'email' => 'maria@test.com',
    ]);

    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertStatus(200)
        ->assertJsonCount(2, 'items');

    $teachers = $response->json('items');
    expect($teachers[0]['short'])->toBe('MUS')
        ->and($teachers[1]['short'])->toBe('KRO');
});

test('index filters by school_id', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $otherSchool = School::factory()->create();

    // Create teacher in current school
    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'KRO',
        'first_name' => 'Max',
        'last_name' => 'Mustermann',
        'email' => 'max@test.com',
    ]);

    // Create teacher in other school
    Teacher::create([
        'school_id' => $otherSchool->id,
        'short' => 'MUS',
        'first_name' => 'Maria',
        'last_name' => 'Mueller',
        'email' => 'maria@test.com',
    ]);

    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertStatus(200)
        ->assertJsonCount(1, 'items');

    $teachers = $response->json('items');
    expect($teachers[0]['short'])->toBe('KRO');
});

test('index excludes teacher list entries that already have a registered school user', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'REG',
        'first_name' => 'Registered',
        'last_name' => 'Teacher',
        'email' => 'registered@example.test',
    ]);
    User::factory()->create([
        'school_id' => $this->school->id,
        'email' => 'registered@example.test',
    ]);
    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'NEW',
        'first_name' => 'New',
        'last_name' => 'Teacher',
        'email' => 'new@example.test',
    ]);

    $response = $this->getJson('/api/admin/teachers_list');

    $response->assertOk()
        ->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.email', 'new@example.test');
});

test('index orders alphabetically by last name first name and short', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'ZZZ',
        'first_name' => 'Anna',
        'last_name' => 'Abele',
        'email' => 'anna.abele@test.com',
    ]);

    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'MMM',
        'first_name' => 'Michaela',
        'last_name' => 'Mayr',
        'email' => 'michaela.mayr@test.com',
    ]);

    Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'AAA',
        'first_name' => 'Zoe',
        'last_name' => 'Zeller',
        'email' => 'zoe.zeller@test.com',
    ]);

    $response = $this->getJson('/api/admin/teachers_list');

    $teachers = $response->json('items');
    expect(array_column($teachers, 'last_name'))->toBe(['Abele', 'Mayr', 'Zeller']);
});

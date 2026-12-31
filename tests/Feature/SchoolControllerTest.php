<?php

/**
 * SchoolController Tests
 *
 * Coverage mirrors the RegisterUserController suite style and focuses on:
 * - Role-based access for all endpoints
 * - Happy-path payload handling and validation failures
 * - Integration with injected services where applicable
 */

use App\Models\AdminUserChangeAudit;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolUserLicence;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\HopperAuthentication;
use App\Services\ProfileSecurityConfirmation;
use App\Services\SchoolService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create([
        'long_name' => 'Main School',
        'short_name' => 'MAIN',
        'email' => 'main@example.com',
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2024/2025',
    ]);

    collect(['super_admin', 'admin', 'register_admin', 'lunch_admin'])->each(
        fn (string $role) => Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'])
    );

    $this->superAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'super.admin@test.com',
    ]);
    $this->superAdmin->assignRole('super_admin');

    $this->adminUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'admin@test.com',
    ]);
    $this->adminUser->assignRole('admin');

    $this->registerAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'register.admin@test.com',
    ]);
    $this->registerAdmin->assignRole('register_admin');

    $this->lunchAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'lunch.admin@test.com',
    ]);
    $this->lunchAdmin->assignRole('lunch_admin');
});

// ============================================================================
// index
// ============================================================================

test('super admin can list schools ordered by long_name and filter by search', function () {
    $alpha = School::factory()->create(['long_name' => 'Alpha School', 'short_name' => 'ALP', 'email' => 'alpha@example.com']);
    $charlie = School::factory()->create(['long_name' => 'Charlie School', 'short_name' => 'CHR', 'email' => 'charlie@example.com']);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/schools?search_string=School');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                ['id', 'long_name', 'short_name', 'logo', 'color', 'email', 'is_selectable'],
            ],
            'meta' => ['per_page', 'current_page', 'last_page'],
        ]);

    $names = collect($response->json('data'))->pluck('long_name')->all();

    expect($names)->toBe([
        'Alpha School',
        'Charlie School',
        'Main School',
    ]);
});

test('super admin can search schools by assigned licence name', function () {
    $targetSchool = School::factory()->create([
        'long_name' => 'Target School',
        'short_name' => 'TAR',
        'email' => 'target@example.com',
    ]);
    $otherSchool = School::factory()->create([
        'long_name' => 'Other School',
        'short_name' => 'OTH',
        'email' => 'other@example.com',
    ]);

    $targetLicence = Licence::create([
        'name' => 'anmeldetool',
        'long_name' => 'Anmeldetool',
    ]);
    $otherLicence = Licence::create([
        'name' => 'foo',
        'long_name' => 'Foo',
    ]);

    $targetSchool->licences()->attach($targetLicence->id, ['valid_until' => now()->addYear()->toDateString()]);
    $otherSchool->licences()->attach($otherLicence->id, ['valid_until' => now()->addYear()->toDateString()]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/schools?search_string=anmeldetool');

    $response->assertStatus(200);

    $names = collect($response->json('data'))->pluck('long_name')->all();

    expect($names)->toContain('Target School')
        ->and($names)->not->toContain('Other School');
});

test('super admin can filter schools with at least one expired school licence', function () {
    $expiredSchool = School::factory()->create([
        'long_name' => 'Expired School',
        'short_name' => 'EXP',
        'email' => 'expired@example.com',
    ]);
    $activeSchool = School::factory()->create([
        'long_name' => 'Active School',
        'short_name' => 'ACT',
        'email' => 'active@example.com',
    ]);
    $mixedSchool = School::factory()->create([
        'long_name' => 'Mixed School',
        'short_name' => 'MIX',
        'email' => 'mixed@example.com',
    ]);

    $expiredLicence = Licence::create([
        'name' => 'expired-licence',
        'long_name' => 'Expired Licence',
    ]);
    $activeLicence = Licence::create([
        'name' => 'active-licence',
        'long_name' => 'Active Licence',
    ]);

    $expiredSchool->licences()->attach($expiredLicence->id, ['valid_until' => now()->subDay()->toDateString()]);
    $activeSchool->licences()->attach($activeLicence->id, ['valid_until' => now()->addMonth()->toDateString()]);
    $mixedSchool->licences()->attach($activeLicence->id, ['valid_until' => now()->addMonth()->toDateString()]);
    $mixedSchool->licences()->attach($expiredLicence->id, ['valid_until' => now()->subDay()->toDateString()]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/schools?expired_only=1');

    $response->assertStatus(200);

    $names = collect($response->json('data'))->pluck('long_name')->all();

    expect($names)->toContain('Expired School')
        ->and($names)->toContain('Mixed School')
        ->and($names)->not->toContain('Active School');
});

test('expired schools filter ignores expired licences when school licence is not required', function () {
    $ignoredSchool = School::factory()->create([
        'long_name' => 'Ignored Expired School',
        'short_name' => 'IGN',
        'email' => 'ignored-expired@example.com',
    ]);
    $requiredSchool = School::factory()->create([
        'long_name' => 'Required Expired School',
        'short_name' => 'REQ',
        'email' => 'required-expired@example.com',
    ]);

    $notRequiredLicence = Licence::create([
        'name' => 'not-required-expired-licence',
        'long_name' => 'Not Required Expired Licence',
    ]);
    $requiredLicence = Licence::create([
        'name' => 'required-expired-licence',
        'long_name' => 'Required Expired Licence',
    ]);

    $ignoredSchool->licences()->attach($notRequiredLicence->id, [
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => json_encode([
            'school_licence_required' => false,
            'affected_roles' => [],
            'user_licence_required_by_role' => [],
        ]),
    ]);
    $requiredSchool->licences()->attach($requiredLicence->id, [
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => json_encode([
            'school_licence_required' => true,
            'affected_roles' => [],
            'user_licence_required_by_role' => [],
        ]),
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/schools?expired_only=1');
    $response->assertStatus(200);

    $names = collect($response->json('data'))->pluck('long_name')->all();
    expect($names)->toContain('Required Expired School')
        ->and($names)->not->toContain('Ignored Expired School');
});

test('expired schools filter respects template model when school licence model is missing', function () {
    $ignoredSchool = School::factory()->create([
        'long_name' => 'Template Ignored School',
        'short_name' => 'TIGN',
        'email' => 'template-ignored@example.com',
    ]);
    $requiredSchool = School::factory()->create([
        'long_name' => 'Template Required School',
        'short_name' => 'TREQ',
        'email' => 'template-required@example.com',
    ]);

    $notRequiredTemplateLicence = Licence::create([
        'name' => 'template-not-required-expired-licence',
        'long_name' => 'Template Not Required Expired Licence',
        'licence_model' => [
            'school_licence_required' => false,
            'affected_roles' => [],
            'user_licence_required_by_role' => [],
        ],
    ]);
    $requiredTemplateLicence = Licence::create([
        'name' => 'template-required-expired-licence',
        'long_name' => 'Template Required Expired Licence',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => [],
            'user_licence_required_by_role' => [],
        ],
    ]);

    $ignoredSchool->licences()->attach($notRequiredTemplateLicence->id, [
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => null,
    ]);
    $requiredSchool->licences()->attach($requiredTemplateLicence->id, [
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => null,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/schools?expired_only=1');
    $response->assertStatus(200);

    $names = collect($response->json('data'))->pluck('long_name')->all();
    expect($names)->toContain('Template Required School')
        ->and($names)->not->toContain('Template Ignored School');
});

test('non super admin receives 403 on listing schools', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->getJson('/api/admin/schools')
        ->assertStatus(403);
});

test('guest receives 401 on listing schools', function () {
    $this->getJson('/api/admin/schools')
        ->assertStatus(401);
});

// ============================================================================
// store
// ============================================================================

test('store requires super admin role', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/schools', [
        'long_name' => 'Blocked School',
        'short_name' => 'BLK',
        'email' => 'blocked@example.com',
    ])->assertStatus(403);
});

// ============================================================================
// update
// ============================================================================

test('admin can update school via service', function () {
    $schoolToUpdate = $this->school;
    $schoolToUpdate->update([
        'long_name' => 'Updatable School',
        'short_name' => 'UPD',
        'email' => 'upd@example.com',
    ]);

    $payload = [
        'id' => $schoolToUpdate->id,
        'long_name' => 'Updated Name',
        'short_name' => 'UPDX',
        'email' => 'updated@example.com',
        'is_selectable' => false,
    ];

    $updatedSchool = new School($payload);
    $updatedSchool->id = $schoolToUpdate->id;

    $this->mock(SchoolService::class, function ($mock) use ($schoolToUpdate, $payload, $updatedSchool) {
        $mock->shouldReceive('update')
            ->once()
            ->with(Mockery::on(fn ($school) => $school->id === $schoolToUpdate->id), $payload)
            ->andReturn($updatedSchool);
    });

    $this->actingAs($this->adminUser, 'sanctum');

    $this->putJson("/api/admin/schools/{$schoolToUpdate->id}", $payload)
        ->assertStatus(200)
        ->assertJson([
            'id' => $schoolToUpdate->id,
            'long_name' => 'Updated Name',
            'short_name' => 'UPDX',
            'email' => 'updated@example.com',
            'is_selectable' => false,
        ]);
});

test('update requires valid payload', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->putJson("/api/admin/schools/{$this->school->id}", [
        'long_name' => 'Missing ID',
    ])->assertStatus(422);
});

test('admin can persist the color of their own school', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->putJson("/api/admin/schools/{$this->school->id}", [
        'id' => $this->school->id,
        'long_name' => $this->school->long_name,
        'short_name' => $this->school->short_name,
        'email' => $this->school->email,
        'color' => '#336699',
        'is_selectable' => true,
    ])
        ->assertSuccessful()
        ->assertJsonPath('color', '#336699');

    expect($this->school->fresh()->color)->toBe('#336699');
});

test('super admin can persist the color of another school', function () {
    $otherSchool = School::factory()->create(['color' => '#1976D2']);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/schools/{$otherSchool->id}", [
        'id' => $otherSchool->id,
        'long_name' => $otherSchool->long_name,
        'short_name' => $otherSchool->short_name,
        'email' => $otherSchool->email,
        'color' => '#AA33CC',
        'is_selectable' => (bool) $otherSchool->is_selectable,
    ])
        ->assertSuccessful()
        ->assertJsonPath('color', '#AA33CC');

    expect($otherSchool->fresh()->color)->toBe('#AA33CC');
});

test('admin cannot change the color of another school', function () {
    $otherSchool = School::factory()->create(['color' => '#1976D2']);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->putJson("/api/admin/schools/{$otherSchool->id}", [
        'id' => $otherSchool->id,
        'long_name' => $otherSchool->long_name,
        'short_name' => $otherSchool->short_name,
        'email' => $otherSchool->email,
        'color' => '#AA33CC',
        'is_selectable' => (bool) $otherSchool->is_selectable,
    ])->assertForbidden();

    expect($otherSchool->fresh()->color)->toBe('#1976D2');
});

test('non admin cannot change their school color', function () {
    $this->school->update(['color' => '#1976D2']);

    $this->actingAs($this->registerAdmin, 'sanctum');

    $this->putJson("/api/admin/schools/{$this->school->id}", [
        'id' => $this->school->id,
        'long_name' => $this->school->long_name,
        'short_name' => $this->school->short_name,
        'email' => $this->school->email,
        'color' => '#AA33CC',
        'is_selectable' => true,
    ])->assertForbidden();

    expect($this->school->fresh()->color)->toBe('#1976D2');
});

test('guest cannot change a school color', function () {
    $this->school->update(['color' => '#1976D2']);

    $this->putJson("/api/admin/schools/{$this->school->id}", [
        'id' => $this->school->id,
        'long_name' => $this->school->long_name,
        'short_name' => $this->school->short_name,
        'email' => $this->school->email,
        'color' => '#AA33CC',
        'is_selectable' => true,
    ])->assertUnauthorized();

    expect($this->school->fresh()->color)->toBe('#1976D2');
});

test('school color must be a six digit hex value', function (string $color) {
    $this->school->update(['color' => '#1976D2']);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->putJson("/api/admin/schools/{$this->school->id}", [
        'id' => $this->school->id,
        'long_name' => $this->school->long_name,
        'short_name' => $this->school->short_name,
        'email' => $this->school->email,
        'color' => $color,
        'is_selectable' => true,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('color');

    expect($this->school->fresh()->color)->toBe('#1976D2');
})->with([
    'named color' => 'red',
    'short hex' => '#123',
    'alpha hex' => '#12345678',
    'css injection' => '#123456; background: red',
]);

// ============================================================================
// loadSwitchableSchools
// ============================================================================

test('super admin can load only confirmed school links', function () {
    $otherSchool = School::factory()->create(['long_name' => 'Beta School', 'short_name' => 'BTA']);

    $target = User::factory()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->superAdmin->email,
        'is_active' => true,
    ]);
    $target->assignRole('super_admin');

    $this->actingAs($this->superAdmin, 'sanctum');
    $this->postJson('/api/admin/schools/load_switchable_schools')->assertExactJson([]);
    app(HopperAuthentication::class)->rememberVerifiedLink($this->superAdmin->refresh(), $target->refresh());

    $response = $this->postJson('/api/admin/schools/load_switchable_schools');

    $response->assertStatus(200)
        ->assertJsonCount(1)
        ->assertJson([
            ['long_name' => 'Beta School'],
        ]);
});

test('non super admin cannot load switchable schools', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/schools/load_switchable_schools')
        ->assertStatus(403);
});

// ============================================================================
// switchSchool
// ============================================================================

test('super admin can switch school in one step for a verified target without an authenticator requirement', function () {
    $targetSchool = School::factory()->create(['long_name' => 'Target School', 'short_name' => 'TRG']);

    $targetUser = User::factory()->create([
        'school_id' => $targetSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->superAdmin->email,
        'is_active' => true,
    ]);
    $targetUser->assignRole(Role::findOrCreate('materials_moderator', 'web'));
    $source = $this->superAdmin->refresh();
    $this->actingAs($source, 'web')->postJson('/api/admin/schools/switch_school', ['school_id' => $targetSchool->id])
        ->assertForbidden();
    $this->assertAuthenticatedAs($source, 'web');
    app(HopperAuthentication::class)->rememberVerifiedLink($source->refresh(), $targetUser->refresh());
    $this->withSession(['auth.hopper.primary' => $source->id]);

    $this->postJson('/api/admin/schools/switch_school', ['school_id' => $targetSchool->id])->assertNoContent();
    $this->assertAuthenticatedAs($targetUser, 'web');
});

test('a protected target school without a fresh browser proof requests direct authentication', function (string $role) {
    $source = $this->superAdmin->refresh();
    $target = User::factory()->create([
        'school_id' => School::factory()->create()->id, 'email' => $source->email, 'is_active' => true,
    ]);
    $target->assignRole(Role::findOrCreate($role, 'web'));
    app(HopperAuthentication::class)->rememberVerifiedLink($source->refresh(), $target->refresh());

    $this->actingAs($source, 'web')->withSession(['auth.hopper.primary' => $source->id])
        ->postJson('/api/admin/schools/switch_school', ['school_id' => $target->school_id])
        ->assertAccepted()->assertJsonPath('reauthentication_required', true)->assertJsonPath('login_hint.school_id', $target->school_id);
    $this->assertGuest('web');
})->with(['super_admin', 'teacher', 'studentstimetables_moderator']);

test('school switching rejects selection of another account by a super admin', function () {
    $targetSchool = School::factory()->create();
    $target = User::factory()->create(['school_id' => $targetSchool->id]);

    $this->actingAs($this->superAdmin)
        ->postJson('/api/admin/schools/switch_school', [
            'school_id' => $targetSchool->id,
            'email' => $target->email,
        ])->assertForbidden();

    $this->assertAuthenticatedAs($this->superAdmin, 'web');
});

test('switch school requires authentication', function () {
    $this->postJson('/api/admin/schools/switch_school', ['school_id' => $this->school->id])
        ->assertStatus(401);
});

// ============================================================================
// loadSchoolInfos
// ============================================================================

test('admin can load school infos and queues background job', function () {
    Queue::fake();

    $expectedData = [
        'licences' => [],
        'admins' => [],
    ];

    $this->mock(SchoolService::class, function ($mock) use ($expectedData) {
        $mock->shouldReceive('schoolInfos')
            ->once()
            ->andReturn($expectedData);
    });

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/schools/load_school_infos', ['school_id' => $this->school->id])
        ->assertStatus(200)
        ->assertJson($expectedData);
});

test('lunch admin can load school infos for dashboard licences', function () {
    Queue::fake();

    $expectedData = [
        'licences' => [],
        'admins' => [],
    ];

    $this->mock(SchoolService::class, function ($mock) use ($expectedData) {
        $mock->shouldReceive('schoolInfos')
            ->once()
            ->andReturn($expectedData);
    });

    $this->actingAs($this->lunchAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/load_school_infos', ['school_id' => $this->school->id])
        ->assertStatus(200)
        ->assertJson($expectedData);
});

test('school staff cannot load foreign school details and their own dashboard receives only permitted fields', function () {
    $other = School::factory()->create();
    $otherAdmin = User::factory()->create(['school_id' => $other->id, 'email_2fa' => 'private-second-factor@example.test']);
    $otherAdmin->assignRole('admin');

    $this->actingAs($this->lunchAdmin, 'sanctum')
        ->postJson('/api/admin/schools/load_school_infos', ['school_id' => $other->id])->assertForbidden();
    $this->postJson('/api/admin/schools/load_school_infos', ['school_id' => $this->school->id])
        ->assertOk()->assertJsonPath('admins', []);

    $this->actingAs($this->adminUser, 'sanctum')
        ->postJson('/api/admin/schools/load_school_infos', ['school_id' => $other->id])->assertForbidden();

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson('/api/admin/schools/load_school_infos', ['school_id' => $other->id])
        ->assertOk()->assertJsonPath('admins.0.email', $otherAdmin->email)
        ->assertJsonMissingPath('admins.0.email_2fa')
        ->assertJsonMissingPath('admins.0.login_ip')
        ->assertJsonMissingPath('admins.0.import116_children');
});

test('load school infos blocks unauthorized user', function () {
    $this->actingAs($this->registerAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/load_school_infos', []) // missing validation too
        ->assertStatus(422);
});

// ============================================================================
// addLicence & deleteLicence
// ============================================================================

test('super admin can add licence to selected school', function () {
    $licence = Licence::create([
        'name' => 'core',
        'long_name' => 'Core Licence',
        'price_per_year' => 100,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->postJson('/api/admin/schools/add_licence', [
        'data' => [
            'licence_id' => $licence->id,
            'valid_until' => now()->addYear()->toDateString(),
        ],
    ]);

    $response->assertStatus(200)
        ->assertJsonFragment([
            'id' => $licence->id,
            'name' => 'core',
            'long_name' => 'Core Licence',
        ]);
});

test('super admin can add licence to explicitly provided school id', function () {
    $targetSchool = School::factory()->create([
        'long_name' => 'Target School',
        'short_name' => 'TS',
    ]);

    $licence = Licence::create([
        'name' => 'target_only',
        'long_name' => 'Target Only Licence',
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/add_licence', [
        'data' => [
            'school_id' => $targetSchool->id,
            'licence_id' => $licence->id,
            'valid_until' => now()->addYear()->toDateString(),
        ],
    ])->assertStatus(200);

    $this->assertDatabaseHas('school_licences', [
        'school_id' => $targetSchool->id,
        'licence_id' => $licence->id,
    ]);
});

test('super admin can change an existing school licence validity without replacing it', function (?string $newDate) {
    $licence = Licence::create(['name' => 'renewable', 'long_name' => 'Renewable Licence']);
    $assignment = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2025-07-31',
        'charged_school_price' => 80,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson('/api/admin/schools/add_licence', ['data' => [
            'school_id' => $this->school->id,
            'licence_id' => $licence->id,
            'school_licence_id' => $assignment->id,
            'valid_until' => $newDate,
        ]])
        ->assertOk()
        ->assertJsonFragment(['school_licence_id' => $assignment->id, 'valid_until' => $newDate]);

    $this->assertDatabaseHas('school_licences', [
        'id' => $assignment->id,
        'valid_until' => $newDate,
        'charged_school_price' => 80,
    ]);
})->with(['extended' => ['2030-07-31'], 'unlimited' => [null]]);

test('editing a stale or mismatched school licence cannot create or change an assignment', function (bool $hasReplacement) {
    $licence = Licence::create(['name' => 'renewable', 'long_name' => 'Renewable Licence']);
    $otherSchool = School::factory()->create();
    $assignment = SchoolLicence::create([
        'school_id' => $otherSchool->id,
        'licence_id' => $licence->id,
        'valid_until' => '2025-07-31',
    ]);
    if ($hasReplacement) {
        SchoolLicence::create([
            'school_id' => $this->school->id,
            'licence_id' => $licence->id,
            'valid_until' => '2026-07-31',
        ]);
    }

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson('/api/admin/schools/add_licence', ['data' => [
            'school_id' => $this->school->id,
            'licence_id' => $licence->id,
            'school_licence_id' => $assignment->id,
            'valid_until' => '2030-07-31',
        ]])
        ->assertConflict();

    $this->assertDatabaseHas('school_licences', ['id' => $assignment->id, 'valid_until' => '2025-07-31']);
    $targetAssignments = SchoolLicence::query()
        ->whereBelongsTo($this->school)
        ->where('licence_id', $licence->id)
        ->pluck('valid_until')
        ->all();
    expect($targetAssignments)->toBe($hasReplacement ? ['2026-07-31'] : []);
})->with(['no assignment' => [false], 'current assignment with a different id' => [true]]);

test('a regular school admin cannot change the validity of a school licence', function () {
    $licence = Licence::create(['name' => 'restricted', 'long_name' => 'Restricted Licence']);
    $assignment = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2025-07-31',
    ]);

    $this->actingAs($this->adminUser, 'sanctum')
        ->postJson('/api/admin/schools/add_licence', ['data' => [
            'school_id' => $this->school->id,
            'licence_id' => $licence->id,
            'school_licence_id' => $assignment->id,
            'valid_until' => '2030-07-31',
        ]])
        ->assertForbidden();

    $this->assertDatabaseHas('school_licences', ['id' => $assignment->id, 'valid_until' => '2025-07-31']);
});

test('adding licence assigns template licence model to school licence', function () {
    $licence = Licence::create([
        'name' => 'modelled',
        'long_name' => 'Modelled Licence',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['admin'],
            'user_licence_required_by_role' => ['admin' => true],
        ],
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/add_licence', [
        'data' => [
            'licence_id' => $licence->id,
            'valid_until' => now()->addYear()->toDateString(),
        ],
    ])->assertStatus(200);

    $schoolLicence = SchoolLicence::where('school_id', $this->school->id)
        ->where('licence_id', $licence->id)
        ->first();

    expect($schoolLicence)->not->toBeNull()
        ->and($schoolLicence->licence_model['school_licence_required'] ?? null)->toBeTrue()
        ->and($schoolLicence->licence_model['affected_roles'] ?? [])->toBe(['admin'])
        ->and($schoolLicence->licence_model['user_licence_required_by_role']['admin'] ?? null)->toBeTrue();
});

test('super admin can delete school licence', function () {
    $licence = Licence::create([
        'name' => 'removable',
        'long_name' => 'Removable Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/delete_licence', [
        'school_licence_id' => $schoolLicence->id,
    ])->assertStatus(200);
});

test('super admin can delete school licence when only legacy user assignment data exists', function () {
    $licence = Licence::create([
        'name' => 'removable_legacy_only',
        'long_name' => 'Removable Legacy Only Licence',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'user_licence_assignments' => [
            (string) $user->id => [
                'materials_admin' => [
                    'valid_until' => now()->addMonth()->toDateString(),
                    'charged_price' => 5,
                ],
            ],
        ],
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/delete_licence', [
        'school_licence_id' => $schoolLicence->id,
    ])->assertSuccessful();

    $this->assertDatabaseMissing('school_licences', [
        'id' => $schoolLicence->id,
    ]);
});

test('super admin cannot delete school licence when structured user licences still exist', function () {
    $licence = Licence::create([
        'name' => 'not_removable_structured',
        'long_name' => 'Not Removable Structured Licence',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
    ]);

    SchoolUserLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'user_id' => $user->id,
        'assignment_type' => 'admin',
        'valid_from' => now()->subDay()->toDateString(),
        'valid_until' => now()->addMonth()->toDateString(),
        'base_price_per_year' => '5.00',
        'charged_price' => '5.00',
        'is_active' => true,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/schools/delete_licence', [
        'school_licence_id' => $schoolLicence->id,
    ])->assertUnprocessable()
        ->assertJson([
            'message' => 'Lizenz kann nicht entfernt werden, solange noch Benutzerlizenzen vorhanden sind.',
        ]);

    $this->assertDatabaseHas('school_licences', [
        'id' => $schoolLicence->id,
    ]);
});

test('super admin can save school specific licence model', function () {
    $licence = Licence::create([
        'name' => 'model_school_specific',
        'long_name' => 'Model School Specific',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/save_licence_model", [
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['admin'],
            'user_licence_required_by_role' => [
                'admin' => true,
            ],
        ],
    ])->assertStatus(200);

    $schoolLicence->refresh();

    expect($schoolLicence->licence_model['school_licence_required'] ?? null)->toBeTrue()
        ->and($schoolLicence->licence_model['affected_roles'] ?? [])->toBe(['admin'])
        ->and($schoolLicence->licence_model['user_licence_required_by_role']['admin'] ?? null)->toBeTrue();
});

test('super admin can save admin billing fields on school licence', function () {
    $licence = Licence::create([
        'name' => 'admin_billing',
        'long_name' => 'Admin Billing Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/save_school", [
        'charged_admin_price' => 79.5,
        'admin_extra_storage_units' => 2,
        'admin_extra_storage_unit_price' => 5,
    ])->assertNoContent();

    $schoolLicence->refresh();

    expect((float) $schoolLicence->charged_admin_price)->toBe(79.5)
        ->and($schoolLicence->admin_extra_storage_units)->toBe(2)
        ->and((float) $schoolLicence->admin_extra_storage_unit_price)->toBe(5.0);
});

test('super admin only loads assigned user licence users for user licences card', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_filter',
        'long_name' => 'Users Filter Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['admin', 'teacher'],
            'user_licence_required_by_role' => [
                'admin' => false,
                'teacher' => true,
            ],
        ],
    ]);

    $matching = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Match',
        'first_name' => 'Teacher',
        'email' => 'match.teacher@test.com',
    ]);
    $matching->assignRole('teacher');

    $assignedTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Assigned',
        'first_name' => 'Teacher',
        'email' => 'assigned.teacher@test.com',
    ]);
    $assignedTeacher->assignRole('teacher');

    $nonMatching = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Nope',
        'first_name' => 'Student',
        'email' => 'nope.student@test.com',
    ]);
    $nonMatching->assignRole('student');

    $otherSchool = School::factory()->create();
    $otherSchoolUser = User::factory()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Other',
        'first_name' => 'Teacher',
        'email' => 'other.teacher@test.com',
    ]);
    $otherSchoolUser->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $assignedTeacher->id => [
            'teacher' => [
                'valid_until' => now()->addMonth()->toDateString(),
                'is_activated' => true,
                'plan_id' => 3,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users");

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                ['id', 'first_name', 'last_name', 'email', 'roles'],
            ],
            'meta' => ['per_page', 'current_page', 'last_page'],
            'roles',
        ])
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonMissingPath('data.0.email_2fa')
        ->assertJsonMissingPath('data.0.login_ip')
        ->assertJsonMissingPath('data.0.phone')
        ->assertJsonMissingPath('data.0.import116_children');

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain($assignedTeacher->id)
        ->and($ids)->not->toContain($matching->id)
        ->and($ids)->not->toContain($nonMatching->id)
        ->and($ids)->not->toContain($otherSchoolUser->id)
        ->and($response->json('roles'))->toBe(['teacher'])
        ->and($response->json('active_role_filters'))->toBe([]);

    $roleStatuses = $response->json('role_statuses_by_user');
    expect(data_get($roleStatuses, "{$assignedTeacher->id}.teacher.assigned"))->toBeTrue()
        ->and(data_get($roleStatuses, "{$assignedTeacher->id}.teacher.is_active"))->toBeTrue()
        ->and(data_get($roleStatuses, "{$assignedTeacher->id}.teacher.is_activated"))->toBeTrue()
        ->and(data_get($roleStatuses, "{$assignedTeacher->id}.teacher.valid_until"))->toBe(now()->addMonth()->toDateString())
        ->and(data_get($roleStatuses, "{$assignedTeacher->id}.teacher.plan_id"))->toBe(3);

    $responseAllSelected = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?role_names[]=teacher");
    $idsAllSelected = collect($responseAllSelected->json('data'))->pluck('id')->all();

    expect($idsAllSelected)->toContain($assignedTeacher->id)
        ->and($idsAllSelected)->not->toContain($matching->id)
        ->and($idsAllSelected)->not->toContain($nonMatching->id)
        ->and($responseAllSelected->json('active_role_filters'))->toBe(['teacher']);
});

test('school licence users response marks outdated user role licences', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_role_status_outdated',
        'long_name' => 'Users Role Status Outdated',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $user->id => [
            'teacher' => [
                'valid_until' => now()->subDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users");

    $response->assertStatus(200)
        ->assertJsonPath("role_statuses_by_user.{$user->id}.teacher.assigned", true)
        ->assertJsonPath("role_statuses_by_user.{$user->id}.teacher.is_active", false);
});

test('school licence users response ignores expired school licence when school licence is not required', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_role_status_school_not_required',
        'long_name' => 'Users Role Status School Not Required',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => [
            'school_licence_required' => false,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $user->id => [
            'teacher' => [
                'valid_until' => now()->addDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users");

    $response->assertStatus(200)
        ->assertJsonPath("role_statuses_by_user.{$user->id}.teacher.is_active", true);
});

test('super admin can filter school licence users by expired user licences', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_filter_expired_only',
        'long_name' => 'Users Filter Expired Only',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $outdatedUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $outdatedUser->assignRole('teacher');

    $activeUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $activeUser->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $outdatedUser->id => [
            'teacher' => [
                'valid_until' => now()->subDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
        (string) $activeUser->id => [
            'teacher' => [
                'valid_until' => now()->addDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?expired_only=1");
    $response->assertStatus(200);

    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($outdatedUser->id)
        ->and($ids)->not->toContain($activeUser->id);
});

test('expired user licences filter ignores expired school licence when school licence is not required', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_filter_expired_only_school_not_required',
        'long_name' => 'Users Filter Expired Only School Not Required',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->subDay()->toDateString(),
        'licence_model' => [
            'school_licence_required' => false,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $outdatedUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $outdatedUser->assignRole('teacher');

    $activeUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $activeUser->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $outdatedUser->id => [
            'teacher' => [
                'valid_until' => now()->subDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
        (string) $activeUser->id => [
            'teacher' => [
                'valid_until' => now()->addDay()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?expired_only=1");
    $response->assertStatus(200);

    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($outdatedUser->id)
        ->and($ids)->not->toContain($activeUser->id);
});

test('super admin can filter school licence users by selected licence model roles', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'users_filter_roles',
        'long_name' => 'Users Filter Roles Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['admin', 'teacher'],
            'user_licence_required_by_role' => [
                'admin' => true,
                'teacher' => true,
            ],
        ],
    ]);

    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Role',
        'first_name' => 'Teacher',
        'email' => 'role.teacher@test.com',
    ]);
    $teacher->assignRole('teacher');

    $student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Role',
        'first_name' => 'Student',
        'email' => 'role.student@test.com',
    ]);
    $student->assignRole('student');

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?role_names[]=teacher");

    $response->assertStatus(200);

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain($teacher->id)
        ->and($ids)->not->toContain($student->id)
        ->and($response->json('active_role_filters'))->toBe(['teacher']);
});

test('super admin can filter school licence users by structured admin licence roles', function () {
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'structured_admin_filter',
        'long_name' => 'Structured Admin Filter Licence',
        'admin_licence_enabled' => true,
        'admin_role_names' => ['admin'],
        'licence_schema_version' => 2,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [],
    ]);

    $admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Role',
        'first_name' => 'Admin',
        'email' => 'role.admin@test.com',
    ]);
    $admin->assignRole('admin');

    $student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Role',
        'first_name' => 'Student',
        'email' => 'role.student.structured@test.com',
    ]);
    $student->assignRole('student');

    $schoolLicence->user_licence_assignments = [
        (string) $admin->id => [
            'admin' => [
                'valid_until' => now()->addMonth()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?role_names[]=admin");

    $response->assertStatus(200)
        ->assertJsonPath('roles.0', 'admin');

    $ids = collect($response->json('data'))->pluck('id')->all();
    $roleStatuses = $response->json('role_statuses_by_user');

    expect($ids)->toContain($admin->id)
        ->and($ids)->not->toContain($student->id)
        ->and(data_get($roleStatuses, "{$admin->id}.admin"))->toBeArray()
        ->and($response->json('active_role_filters'))->toBe(['admin']);
});

test('super admin school licence user list exposes extra storage units for admin assignments', function () {
    $licence = Licence::create([
        'name' => 'structured_admin_storage',
        'long_name' => 'Structured Admin Storage Licence',
        'admin_licence_enabled' => true,
        'admin_role_names' => ['admin'],
        'licence_schema_version' => 2,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [],
        'user_licence_assignments' => [],
    ]);

    $admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'admin.storage@test.com',
    ]);
    $admin->assignRole('admin');

    $schoolLicence->user_licence_assignments = [
        (string) $admin->id => [
            'admin' => [
                'valid_until' => now()->addMonth()->toDateString(),
                'is_activated' => true,
                'extra_storage_units' => 4,
                'extra_storage_unit_price' => 7,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?role_names[]=admin")
        ->assertOk()
        ->assertJsonPath("role_statuses_by_user.{$admin->id}.admin.extra_storage_units", 4)
        ->assertJsonPath("role_statuses_by_user.{$admin->id}.admin.extra_storage_unit_price", 7);
});

test('saving structured admin licence roles syncs aggregated school user licence assignment', function () {
    $licence = Licence::create([
        'name' => 'structured_admin_sync',
        'long_name' => 'Structured Admin Sync Licence',
        'admin_licence_enabled' => true,
        'admin_role_names' => ['admin'],
        'admin_price_per_year' => '5',
        'licence_schema_version' => 2,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [],
        'user_licence_assignments' => [],
    ]);

    $admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'admin.sync@test.com',
    ]);
    $admin->assignRole('admin');

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$admin->id}/roles", [
        'roles' => [
            [
                'name' => 'admin',
                'assigned' => true,
                'valid_until' => '2026-10-15',
                'is_activated' => true,
                'charged_price' => 5,
            ],
        ],
    ])->assertOk();

    $storedAssignment = SchoolUserLicence::query()
        ->where('school_id', $this->school->id)
        ->where('licence_id', $licence->id)
        ->where('user_id', $admin->id)
        ->where('assignment_type', 'admin')
        ->first();

    expect($storedAssignment)->not->toBeNull()
        ->and($storedAssignment?->valid_until?->format('Y-m-d'))->toBe('2026-10-15')
        ->and((float) $storedAssignment?->charged_price)->toBe(5.0)
        ->and($storedAssignment?->is_active)->toBeTrue();
});

test('super admin can load unassigned admin-role users for admin add mode', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'structured_admin_add',
        'long_name' => 'Structured Admin Add',
        'admin_licence_enabled' => true,
        'admin_role_names' => ['admin'],
        'licence_schema_version' => 2,
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
        'licence_model' => [],
        'user_licence_assignments' => [],
    ]);

    $assignedAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Assigned',
        'first_name' => 'Admin',
        'email' => 'assigned.admin@test.com',
    ]);
    $assignedAdmin->assignRole('admin');

    $availableAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Available',
        'first_name' => 'Admin',
        'email' => 'available.admin@test.com',
    ]);
    $availableAdmin->assignRole('admin');

    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Only',
        'email' => 'teacher.only@test.com',
    ]);
    $teacher->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $assignedAdmin->id => [
            'admin' => [
                'valid_until' => now()->addMonth()->toDateString(),
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users?role_names[]=admin&assigned_only=0");

    $response->assertStatus(200)
        ->assertJsonPath("role_statuses_by_user.{$assignedAdmin->id}.admin.assigned", true)
        ->assertJsonPath("role_statuses_by_user.{$availableAdmin->id}.admin.assigned", false);

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain($assignedAdmin->id)
        ->and($ids)->toContain($availableAdmin->id)
        ->and($ids)->not->toContain($teacher->id);
});

test('super admin can load school licence user role details', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_details',
        'long_name' => 'User Roles Details Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher', 'admin'],
            'user_licence_required_by_role' => [
                'teacher' => true,
                'admin' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence->user_licence_assignments = [
        (string) $user->id => [
            'teacher' => [
                'valid_until' => '2026-12-31',
                'is_activated' => true,
            ],
        ],
    ];
    $schoolLicence->save();

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles");

    $response->assertStatus(200)
        ->assertJsonPath('school_licence_valid_until', '2027-01-31')
        ->assertJsonPath('roles.0.name', 'teacher')
        ->assertJsonPath('roles.0.assigned', true)
        ->assertJsonPath('roles.0.valid_until', '2026-12-31')
        ->assertJsonPath('roles.1.name', 'admin')
        ->assertJsonPath('roles.1.assigned', false);
});

test('school licence model can disable user licence requirement for a role', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_override',
        'long_name' => 'User Roles Override Licence',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => false,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles");

    $response->assertStatus(200)
        ->assertJsonPath('roles.0.name', 'teacher')
        ->assertJsonPath('roles.0.user_licence_required', false)
        ->assertJsonPath('roles.0.assigned', true)
        ->assertJsonPath('roles.0.is_activated', true)
        ->assertJsonPath('roles.0.valid_until', null)
        ->assertJsonPath('roles.0.plan_id', null);
});

test('super admin licence-role changes require exact reauthentication and preserve privileged roles', function () {
    Role::firstOrCreate(['name' => 'teaching_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'register_user', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_spatie_sync',
        'long_name' => 'User Roles Spatie Sync Licence',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['student', 'register_user', 'teaching_admin', 'super_admin'],
            'user_licence_required_by_role' => [
                'teaching_admin' => true,
            ],
        ],
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['student', 'register_user', 'teaching_admin', 'super_admin'],
            'user_licence_required_by_role' => [
                'teaching_admin' => false,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ])->assignRole('register_user', 'teaching_admin', 'super_admin');
    $user->createToken('test-token');
    $otherUser = User::factory()->create(['school_id' => $this->school->id]);
    $base = "/api/admin/school_licences/{$schoolLicence->id}/users";
    $url = "{$base}/{$user->id}/spatie_roles";
    $input = ['school_id' => $this->school->id, 'role_names' => ['student'], 'managed_roles' => ['student', 'register_user']];

    $this->withHeader('Origin', config('app.url'))->actingAs($this->superAdmin, 'sanctum')->actingAs($this->superAdmin, 'web');
    $this->putJson($url, $input)->assertStatus(428);
    $this->putJson($url, array_replace($input, ['role_names' => ['super_admin']]))->assertUnprocessable();
    $this->putJson($url, array_replace($input, ['role_names' => ['teaching_admin']]))->assertUnprocessable();

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::SCHOOL_LICENCE_ROLE_CHANGE,
        $user->id, ['licence_id' => $schoolLicence->id] + $input);
    $this->putJson("{$base}/{$otherUser->id}/spatie_roles", $input)->assertStatus(428);
    $this->putJson($url, array_replace($input, ['managed_roles' => ['student']]))->assertConflict();
    $this->putJson($url, array_replace($input, ['role_names' => []]))->assertStatus(428);
    $this->putJson($url, $input)->assertOk()
        ->assertJsonPath('roles.0.name', 'student')
        ->assertJsonPath('roles.0.user_licence_required', false)
        ->assertJsonPath('roles.0.assigned', true)
        ->assertJsonPath('roles.0.licence_role_editable', true)
        ->assertJsonPath('roles.2.licence_role_editable', false)
        ->assertJsonPath('roles.3.licence_role_editable', false);

    $updated = $user->fresh();
    expect($updated->roles->pluck('name')->sort()->values()->all())->toBe(['student', 'super_admin', 'teaching_admin'])
        ->and($updated->auth_session_version)->not->toBe($user->auth_session_version)
        ->and($updated->remember_token)->toBeNull()
        ->and($updated->tokens()->count())->toBe(0);
    $audit = AdminUserChangeAudit::where('event', 'school_licence_roles_changed')->where('target_id', $user->id)->sole();
    expect($audit->before['roles'])->toBe(['register_user', 'super_admin', 'teaching_admin'])
        ->and($audit->after['school_licence_id'])->toBe($schoolLicence->id);
    $this->putJson($url, array_replace($input, ['role_names' => []]))->assertStatus(428);
});

test('super admin can save school licence user role details with valid until', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_save',
        'long_name' => 'User Roles Save Licence',
    ]);

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher', 'admin'],
            'user_licence_required_by_role' => [
                'teacher' => true,
                'admin' => true,
            ],
        ],
        'user_licence_assignments' => [],
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles", [
        'roles' => [
            ['name' => 'teacher', 'assigned' => false, 'valid_until' => null],
            ['name' => 'admin', 'assigned' => true, 'valid_until' => '2026-10-15'],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('roles.0.name', 'teacher')
        ->assertJsonPath('roles.0.assigned', false)
        ->assertJsonPath('roles.1.name', 'admin')
        ->assertJsonPath('roles.1.assigned', false)
        ->assertJsonPath('roles.1.valid_until', null);

    $user->refresh();
    expect($user->hasRole('teacher'))->toBeTrue()
        ->and($user->hasRole('admin'))->toBeFalse();

    $schoolLicence->refresh();
    expect(isset($schoolLicence->user_licence_assignments[(string) $user->id]))->toBeFalse();
});

test('saving school licence user roles clears charged price when null is submitted', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_clear_price',
        'long_name' => 'User Roles Clear Price Licence',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [
            (string) $user->id => [
                'teacher' => [
                    'valid_until' => '2026-10-15',
                    'is_activated' => true,
                    'charged_price' => 19.5,
                ],
            ],
        ],
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles", [
        'roles' => [
            [
                'name' => 'teacher',
                'assigned' => true,
                'valid_until' => '2026-10-15',
                'is_activated' => true,
                'charged_price' => null,
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('roles.0.charged_price', null);

    $schoolLicence->refresh();

    expect(data_get($schoolLicence->user_licence_assignments, "{$user->id}.teacher.charged_price"))->toBeNull();
});

test('saving school licence user roles preserves zero as charged price override', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_zero_price',
        'long_name' => 'User Roles Zero Price Licence',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [
            (string) $user->id => [
                'teacher' => [
                    'valid_until' => '2026-10-15',
                    'is_activated' => true,
                    'charged_price' => 19.5,
                ],
            ],
        ],
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles", [
        'roles' => [
            [
                'name' => 'teacher',
                'assigned' => true,
                'valid_until' => '2026-10-15',
                'is_activated' => true,
                'charged_price' => 0,
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('roles.0.charged_price', 0);

    $schoolLicence->refresh();

    expect(data_get($schoolLicence->user_licence_assignments, "{$user->id}.teacher.charged_price"))->toBe(0);
});

test('saving school licence user roles stores extra storage units', function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    $licence = Licence::create([
        'name' => 'user_roles_storage_units',
        'long_name' => 'User Roles Storage Units Licence',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('teacher');

    $schoolLicence = SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => '2027-01-31',
        'licence_model' => [
            'school_licence_required' => true,
            'affected_roles' => ['teacher'],
            'user_licence_required_by_role' => [
                'teacher' => true,
            ],
        ],
        'user_licence_assignments' => [
            (string) $user->id => [
                'teacher' => [
                    'valid_until' => '2026-10-15',
                    'is_activated' => true,
                    'extra_storage_units' => 1,
                    'extra_storage_unit_price' => 5,
                ],
            ],
        ],
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->putJson("/api/admin/school_licences/{$schoolLicence->id}/users/{$user->id}/roles", [
        'roles' => [
            [
                'name' => 'teacher',
                'assigned' => true,
                'valid_until' => '2026-10-15',
                'is_activated' => true,
                'extra_storage_units' => 3,
                'extra_storage_unit_price' => 7,
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('roles.0.extra_storage_units', 3)
        ->assertJsonPath('roles.0.extra_storage_unit_price', 7);

    $schoolLicence->refresh();

    expect(data_get($schoolLicence->user_licence_assignments, "{$user->id}.teacher.extra_storage_units"))->toBe(3)
        ->and(data_get($schoolLicence->user_licence_assignments, "{$user->id}.teacher.extra_storage_unit_price"))->toBe(7);
});

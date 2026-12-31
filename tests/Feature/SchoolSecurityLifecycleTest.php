<?php

use App\Models\AdminUserChangeAudit;
use App\Models\Licence;
use App\Models\Register;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolLifecycleArchive;
use App\Models\SchoolUserLicence;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['super_admin', 'admin', 'register_admin', 'teacher'] as $name) {
        Role::findOrCreate($name, 'web');
    }

    Storage::fake('local');
    Storage::fake('public');
    $this->home = School::factory()->create();
    $this->other = School::factory()->create(['logo' => 'example.png', 'is_selectable' => true]);
    $this->year = Schoolyear::factory()->create(['school_id' => $this->other->id]);
    $this->actor = User::factory()->create(['school_id' => $this->home->id, 'is_active' => true])->assignRole('super_admin');
    $this->withHeader('Origin', config('app.url'))->actingAs($this->actor, 'sanctum')->actingAs($this->actor, 'web');
});

it('binds an authenticator confirmation to an exact school, year, account and roles', function () {
    $payload = [
        'school_id' => $this->other->id,
        'schoolyear_id' => $this->year->id,
        'data' => ['last_name' => 'Admin', 'email' => 'new-school-admin@example.test'],
        'roles' => ['register_admin', 'admin'],
    ];
    $url = '/api/admin/schools/add_admin';
    $this->postJson($url, $payload)->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, context: ['action' => 'create'] + $payload);
    $this->postJson($url, array_replace($payload, ['roles' => ['admin']]))->assertStatus(428);
    $this->postJson($url, array_replace($payload, ['school_id' => $this->home->id]))->assertNotFound();
    $result = $this->postJson($url, $payload)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $created = User::findOrFail($result->json('id'));
    expect($created->school_id)->toBe($this->other->id)
        ->and($created->hasAllRoles(['admin', 'register_admin']))->toBeTrue()
        ->and($created->email_verified_at)->toBeNull()
        ->and(Hash::check($result->json('setup_password'), $created->getAuthPassword()))->toBeTrue();
    $this->assertDatabaseHas('admin_user_change_audits', [
        'school_id' => $this->other->id,
        'actor_id' => $this->actor->id,
        'target_id' => $created->id,
        'event' => 'school_admin_created',
    ]);

    $token = $created->issueEmailVerificationToken();
    $reused = $payload;
    $reused['data']['email'] = 'another-school-admin@example.test';
    $this->postJson($url, $reused)->assertStatus(428);

    $this->postJson('/api/admin/execute_logout')->assertOk();
    Auth::forgetGuards();
    Notification::fake();
    $login = [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $created->email,
        'password' => $result->json('setup_password'),
        'school' => ['id' => $this->other->id],
    ];
    $this->postJson('/api/admin/login_step_2', ['data' => $login])->assertStatus(423);
    Notification::assertNothingSent();
    $this->postJson('/api/admin/users/email_verification', ['token' => $token])->assertOk();
    expect($created->fresh()->email_verified_at)->not->toBeNull();
    $this->postJson('/api/admin/login_step_2', ['data' => $login])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertAuthenticatedAs($created, 'web');
    expect($created->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    Notification::assertNothingSent();
});

it('requires fresh confirmation to create a school and gives its bootstrap account a unique password', function () {
    config(['schooltool.sa_email' => 'bootstrap@example.test']);
    $data = ['long_name' => 'Test School', 'short_name' => 'TS', 'email' => 'school@example.test', 'is_selectable' => true];
    $url = '/api/admin/schools';
    $this->postJson($url, $data)->assertStatus(428);
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, context: [
        'action' => 'create-school', 'data' => $data,
    ]);
    $created = $this->postJson($url, $data)->assertOk()->assertJsonPath('setup_account_email', 'bootstrap@example.test');
    $bootstrap = User::query()->where('school_id', $created->json('id'))->sole();
    expect($bootstrap->email_verified_at)->toBeNull()
        ->and($bootstrap->hasRole('super_admin'))->toBeTrue()
        ->and(Hash::check($created->json('setup_password'), $bootstrap->getAuthPassword()))->toBeTrue();
});

it('creates a school with the exact licence and validity date that were confirmed', function () {
    $licence = Licence::create(['name' => 'Planning', 'long_name' => 'School Planning']);
    $otherLicence = Licence::create(['name' => 'Courses', 'long_name' => 'School Courses']);
    $data = [
        'long_name' => 'School North',
        'short_name' => 'SN',
        'email' => 'north@example.test',
        'initial_licence' => ['licence_id' => $licence->id, 'valid_until' => '2028-07-31'],
    ];
    $url = '/api/admin/schools';
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, context: [
        'action' => 'create-school', 'data' => $data,
    ]);

    $this->postJson($url, array_replace($data, ['initial_licence' => ['licence_id' => $otherLicence->id, 'valid_until' => '2028-07-31']]))
        ->assertStatus(428);
    $this->postJson($url, array_replace($data, ['initial_licence' => ['licence_id' => $licence->id, 'valid_until' => null]]))
        ->assertStatus(428);
    $this->assertDatabaseMissing('schools', ['email' => $data['email']]);

    $created = $this->postJson($url, $data)->assertOk()->assertJsonStructure(['setup_password', 'setup_account_email']);
    $this->assertDatabaseHas('school_licences', [
        'school_id' => $created->json('id'),
        'licence_id' => $licence->id,
        'valid_until' => '2028-07-31',
    ]);
});

it('does not leave a school behind if the initial licence can no longer be assigned', function () {
    $licence = Licence::create(['name' => 'Planning', 'long_name' => 'School Planning']);
    $data = [
        'long_name' => 'School South',
        'short_name' => 'SS',
        'email' => 'south@example.test',
        'initial_licence' => ['licence_id' => $licence->id],
    ];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, context: [
        'action' => 'create-school', 'data' => $data,
    ]);
    $licence->update(['school_licence_enabled' => false]);

    $this->postJson('/api/admin/schools', $data)->assertStatus(409);

    $this->assertDatabaseMissing('schools', ['email' => $data['email']]);
    $this->assertDatabaseMissing('school_licences', ['licence_id' => $licence->id]);
});

it('rejects an initial licence without an id in the school confirmation step', function () {
    $data = [
        'long_name' => 'School South',
        'short_name' => 'SS',
        'email' => 'south@example.test',
        'initial_licence' => ['valid_until' => '2028-07-31'],
    ];

    $this->postJson('/api/admin/users/confirm-security', [
        'purpose' => ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE,
        'password' => 'password',
        'context' => ['action' => 'create-school', 'data' => $data],
    ])->assertUnprocessable()->assertJsonValidationErrors('context.data.initial_licence');
});

it('uses the same licence in different schools without overwriting an existing assignment in add-only mode', function () {
    $licence = Licence::create(['name' => 'Planning', 'long_name' => 'School Planning']);
    SchoolLicence::create(['school_id' => $this->home->id, 'licence_id' => $licence->id, 'valid_until' => null]);
    $url = '/api/admin/schools/add_licence';
    $data = [
        'school_id' => $this->other->id,
        'licence_id' => $licence->id,
        'valid_until' => '2028-07-31',
        'only_unassigned' => true,
    ];

    $this->postJson($url, ['data' => $data])->assertOk();
    $this->postJson($url, ['data' => array_replace($data, ['valid_until' => null])])->assertStatus(409);

    expect(SchoolLicence::query()->where('licence_id', $licence->id)->count())->toBe(2);
    $this->assertDatabaseHas('school_licences', [
        'school_id' => $this->other->id,
        'licence_id' => $licence->id,
        'valid_until' => '2028-07-31',
    ]);
});

it('revokes only the named roles and invalidates browser, remember and API sessions atomically', function () {
    $target = User::factory()->create(['school_id' => $this->other->id])->assignRole('admin', 'register_admin', 'teacher');
    $target->createToken('test-token');
    $context = [
        'action' => 'revoke',
        'school_id' => $this->other->id,
        'account_email' => $target->email,
        'roles' => ['register_admin'],
    ];
    $url = '/api/admin/schools/delete_admin';
    $payload = $context + ['admin_id' => $target->id];
    $this->postJson($url, $payload)->assertStatus(428);
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, $target->id, $context);
    $this->postJson($url, array_replace($payload, ['school_id' => $this->home->id]))->assertNotFound();
    $this->postJson($url, $payload)->assertNoContent();
    $updated = $target->fresh();
    expect($updated->roles->pluck('name')->sort()->values()->all())->toBe(['admin', 'teacher'])
        ->and($updated->remember_token)->toBeNull()
        ->and($updated->auth_session_version)->not->toBe($target->auth_session_version)
        ->and($updated->tokens()->count())->toBe(0);
    $audit = AdminUserChangeAudit::where('school_id', $this->other->id)->where('target_id', $target->id)->sole();
    expect($audit->before['roles'])->toBe(['admin', 'register_admin', 'teacher'])
        ->and($audit->after['roles'])->toBe(['admin', 'teacher']);
});

it('checks complete account deletion for dependencies before mutating roles', function () {
    $target = User::factory()->create(['school_id' => $this->other->id])->assignRole('admin');
    $licence = Licence::create(['name' => 'deletion-dependency']);
    SchoolUserLicence::create([
        'school_id' => $this->other->id,
        'licence_id' => $licence->id,
        'user_id' => $target->id,
        'assignment_type' => 'admin',
    ]);
    $context = [
        'action' => 'delete',
        'school_id' => $this->other->id,
        'account_email' => $target->email,
        'roles' => ['admin'],
    ];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, $target->id, $context);
    $this->postJson('/api/admin/schools/delete_admin', $context + ['admin_id' => $target->id])->assertConflict();
    expect($target->fresh()->hasRole('admin'))->toBeTrue();
    expect(AdminUserChangeAudit::where('target_id', $target->id)->exists())->toBeFalse();
});

it('audits a full deletion and only removes the confirmed account without dependencies', function () {
    $target = User::factory()->create(['school_id' => $this->other->id])->assignRole('admin');
    $target->createToken('test-token');
    $anotherAdmin = User::factory()->create(['school_id' => $this->other->id])->assignRole('admin');
    $context = [
        'action' => 'delete',
        'school_id' => $this->other->id,
        'account_email' => $target->email,
        'roles' => ['admin'],
    ];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, $target->id, $context);
    $url = '/api/admin/schools/delete_admin';
    $this->postJson($url, $context + ['admin_id' => $anotherAdmin->id])->assertConflict();
    $this->postJson($url, $context + ['admin_id' => $target->id])->assertNoContent();
    expect(User::find($target->id))->toBeNull()->and($target->tokens()->count())->toBe(0);
    expect($anotherAdmin->fresh()->hasRole('admin'))->toBeTrue();
    $audit = AdminUserChangeAudit::where('school_id', $this->other->id)->where('target_id', $target->id)->sole();
    expect($audit->event)->toBe('school_admin_deleted')->and($audit->after)->toBe(['deleted' => true]);
});

it('archives only a confirmed current preview and can restore the retained data', function () {
    $target = User::factory()->create(['school_id' => $this->other->id, 'is_active' => true])->assignRole('super_admin');
    $target->createToken('test-token');
    $schoolId = $this->other->id;
    Storage::disk('local')->put("materials/schools/{$schoolId}/file.pdf", 'kept-data');
    Storage::disk('public')->put('images/logos/example.png', 'kept-logo');
    $previewUrl = '/api/admin/schools/lifecycle-preview';
    $applyUrl = '/api/admin/schools/delete_schools';
    $selection = ['action' => 'archive', 'ids' => [$schoolId]];

    $preview = $this->postJson($previewUrl, $selection)->assertOk()
        ->assertJsonPath('schools.0.id', $schoolId)
        ->assertJsonPath('schools.0.private_files', 1)
        ->assertJsonPath('schools.0.accounts', 1)
        ->assertJsonPath('schools.0.logo', true);
    $context = $selection + ['preview' => $preview->json('preview')];
    $this->postJson($applyUrl, $context)->assertStatus(428);
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_DELETION, context: $context);
    Storage::disk('local')->put("{$schoolId}/added.txt", 'additional file');
    $this->postJson($applyUrl, $context)->assertConflict();
    expect(School::find($schoolId))->not->toBeNull();

    $context = $selection + ['preview' => $this->postJson($previewUrl, $selection)->assertOk()->json('preview')];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_DELETION, context: $context);
    $this->postJson($applyUrl, $context)->assertNoContent();
    expect(School::find($schoolId))->toBeNull();
    expect($target->fresh()->isExplicitlyInactive())->toBeTrue()->and($target->tokens()->count())->toBe(0);
    expect($this->year->fresh())->not->toBeNull();
    expect(SchoolLifecycleArchive::where('school_id', $schoolId)->sole()->restore_state['accounts'][$target->id]['is_active'])->toBeTrue();
    Storage::disk('local')->assertExists("materials/schools/{$schoolId}/file.pdf");
    Storage::disk('public')->assertExists('images/logos/example.png');
    $this->getJson('/api/admin/schools?archived_only=1')->assertOk()->assertJsonPath('data.0.id', $schoolId);

    $selection['action'] = 'restore';
    Storage::disk('local')->delete("{$schoolId}/added.txt");
    $this->postJson($previewUrl, $selection)->assertConflict();
    Storage::disk('local')->put("{$schoolId}/added.txt", 'additional file');
    $context = $selection + ['preview' => $this->postJson($previewUrl, $selection)->assertOk()->json('preview')];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SCHOOL_DELETION, context: $context);
    $this->postJson($applyUrl, $context)->assertNoContent();
    expect(School::find($schoolId))->not->toBeNull();
    expect($target->fresh()->isExplicitlyInactive())->toBeFalse()->and($target->tokens()->count())->toBe(0);
    expect(SchoolLifecycleArchive::where('school_id', $schoolId)->sole()->restored_by)->toBe($this->actor->id);
});

it('rejects school archive previews for ordinary admins, own schools or licensed schools', function () {
    $url = '/api/admin/schools/lifecycle-preview';
    $payload = ['action' => 'archive', 'ids' => [$this->other->id]];
    $localAdmin = User::factory()->create(['school_id' => $this->home->id])->assignRole('admin');
    $this->actingAs($localAdmin, 'sanctum')->actingAs($localAdmin, 'web')->postJson($url, $payload)->assertForbidden();
    $this->actingAs($this->actor, 'sanctum')->actingAs($this->actor, 'web')
        ->postJson($url, ['action' => 'archive', 'ids' => [$this->home->id]])->assertConflict();
    $licence = Licence::create(['name' => 'archive-dependency']);
    SchoolLicence::create(['school_id' => $this->other->id, 'licence_id' => $licence->id]);
    $this->postJson($url, $payload)->assertConflict();
});

it('previews all schools before applying a batch and rejects a school with active registrations', function () {
    $subsequent = School::factory()->create();
    $register = Register::factory()->create(['school_id' => $subsequent->id]);
    $this->postJson('/api/admin/schools/lifecycle-preview', [
        'action' => 'archive', 'ids' => [$this->other->id, $subsequent->id],
    ])->assertConflict();
    expect($this->other->fresh())->not->toBeNull()
        ->and($subsequent->fresh())->not->toBeNull()
        ->and($register->fresh())->not->toBeNull();
});

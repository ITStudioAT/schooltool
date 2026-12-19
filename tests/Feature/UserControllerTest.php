<?php

/**
 * UserController Tests
 *
 * Focused coverage on:
 * - Role-protected listing and updates (loadUsers, updateUser, index)
 * - Role assignment
 * - Public verification email trigger
 */

use App\Enums\TwoFaResult;
use App\Enums\VerificationResult;
use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create([
        'long_name' => 'Main School',
        'short_name' => 'MAIN',
        'email' => 'main@example.com',
    ]);

    $this->otherSchool = School::factory()->create([
        'long_name' => 'Other School',
        'short_name' => 'OTH',
        'email' => 'other@example.com',
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2024/2025',
    ]);

    collect(['super_admin', 'admin', 'user', 'teacher', 'register_admin', 'lunch_admin'])->each(
        fn (string $role) => Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'])
    );

    $this->superAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Super',
        'first_name' => 'Admin',
        'email' => 'super@test.com',
    ]);
    $this->superAdmin->assignRole('super_admin');

    $this->adminUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Admin',
        'first_name' => 'User',
        'email' => 'admin@test.com',
    ]);
    $this->adminUser->assignRole('admin');

    $this->standardUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Standard',
        'first_name' => 'User',
        'email' => 'standard@test.com',
    ]);
    $this->standardUser->assignRole('user');

    $this->lunchAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Lunch',
        'first_name' => 'Admin',
        'email' => 'lunch@test.com',
    ]);
    $this->lunchAdmin->assignRole('lunch_admin');
});

// ============================================================================
// storeUser (super admin and admin)
// ============================================================================

test('super admin can store user via UserService', function () {
    $payload = [
        'last_name' => 'Newbie',
        'first_name' => 'Test',
        'email' => 'newbie@test.com',
        'roles' => [
            ['name' => 'admin', 'checked' => true],
        ],
    ];

    $createdUser = User::factory()->make([
        'id' => 999,
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Newbie',
        'first_name' => 'Test',
        'email' => $payload['email'],
    ]);

    $this->mock(UserService::class, function ($mock) use ($createdUser, $payload) {
        $mock->shouldReceive('store')
            ->once()
            ->with($this->superAdmin->school_id, $payload, $this->superAdmin, Mockery::type(Request::class))
            ->andReturn($createdUser);
    });

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/users20/store', $payload)
        ->assertStatus(200)
        ->assertJsonFragment([
            'email' => $payload['email'],
            'last_name' => 'Newbie',
        ]);
});

test('legacy user creation stores no password', function () {
    $email = 'legacy-create@example.test';

    $this->actingAs($this->adminUser, 'sanctum')
        ->postJson('/api/admin/users', ['last_name' => 'Testkonto', 'email' => $email, 'is_verified' => true, 'is_confirmed' => true])
        ->assertOk();

    $this->assertDatabaseHas('users', [
        'email' => $email,
        'school_id' => $this->adminUser->school_id,
        'password' => null,
        'email_verified_at' => null,
    ]);
    expect(User::where('email', $email)->firstOrFail()->confirmed_at)->toBeNull();
});

test('admin can store user with regular roles but not super_admin', function () {
    $payload = [
        'last_name' => 'Nope',
        'email' => 'nope@test.com',
        'roles' => [
            ['name' => 'teacher', 'checked' => true],
            ['name' => 'super_admin', 'checked' => true],
        ],
    ];
    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'create', 'email' => $payload['email'], 'roles' => $payload['roles']]);
    $this->postJson('/api/admin/users20/store', [...$payload, 'email' => 'other@example.test'])->assertStatus(428);
    $this->postJson('/api/admin/users20/store', $payload)->assertOk();

    $createdUser = User::where('email', 'nope@test.com')->firstOrFail();

    expect($createdUser->hasRole('teacher'))->toBeTrue()
        ->and($createdUser->password)->toBeNull()
        ->and($createdUser->email_verified_at)->toBeNull()
        ->and($createdUser->confirmed_at)->not->toBeNull()
        ->and($createdUser->hasRole('super_admin'))->toBeFalse();
});

// ============================================================================
// deleteUsers (super admin and admin)
// ============================================================================

test('super admin can delete users through service', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => [$target->id]]);
    $this->postJson('/api/admin/users20/delete_users', ['data' => [$target->id]])
        ->assertStatus(204);
    $this->assertModelMissing($target);
});

test('deleteUsers is allowed for admin', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => [$this->standardUser->id]]);
    $this->postJson('/api/admin/users20/delete_users', ['data' => [$this->standardUser->id]])
        ->assertStatus(204);
    $this->assertModelMissing($this->standardUser);
});

test('bulk deletion validates every selected account before changing roles or deleting records', function (string $protectedAccount, int $status) {
    $eligible = $this->standardUser;
    $actor = $this->adminUser;
    $protected = match ($protectedAccount) {
        'super_admin' => $this->superAdmin,
        'self' => $actor,
        'another school' => User::factory()->create(['school_id' => $this->otherSchool->id]),
    };

    $this->actingAs($actor, 'sanctum')
        ->postJson('/api/admin/users20/delete_users', ['data' => [$eligible->id, $protected->id]])
        ->assertStatus($status);

    $this->assertModelExists($protected);
    expect($eligible->fresh()->hasRole('user'))->toBeTrue();
})->with([
    'super admin' => ['super_admin', 403],
    'self' => ['self', 403],
    'another school' => ['another school', 404],
]);

// ============================================================================
// show / update (admin / register_admin)
// ============================================================================

test('register admin can read only the fields needed to identify a user', function () {
    $registerAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'regadmin@test.com',
    ]);
    $registerAdmin->assignRole('register_admin');

    $this->actingAs($registerAdmin, 'sanctum');

    $this->getJson('/api/admin/users/'.$this->standardUser->id)
        ->assertOk()
        ->assertExactJson([
            'id' => $this->standardUser->id,
            'first_name' => $this->standardUser->first_name,
            'last_name' => $this->standardUser->last_name,
            'schoolclass' => $this->standardUser->schoolclass,
        ]);
});

test('admin cannot read a user from another school', function () {
    $otherSchoolUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'email' => 'other-school@test.com',
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->getJson('/api/admin/users/'.$otherSchoolUser->id)
        ->assertNotFound();
});

// ============================================================================
// destroy / destroyMultiple (admin)
// ============================================================================

test('admin can destroy another user', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => [$target->id]]);
    $this->deleteJson('/api/admin/users/'.$target->id)
        ->assertStatus(204);

    expect(User::find($target->id))->toBeNull();
});

test('admin cannot destroy themselves', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->deleteJson('/api/admin/users/'.$this->adminUser->id)
        ->assertStatus(403);
});

test('admin can destroy multiple users and not self', function () {
    $targets = User::factory()->count(2)->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ])->pluck('id')->all();

    $this->actingAs($this->adminUser, 'sanctum');

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => array_reverse($targets)]);
    $this->postJson('/api/admin/users/destroy_multiple', $targets)
        ->assertStatus(204);

    expect(User::whereIn('id', $targets)->count())->toBe(0);
});

test('admin cannot destroy users from another school', function () {
    $otherSchoolUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'email' => 'other-delete@test.com',
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->deleteJson('/api/admin/users/'.$otherSchoolUser->id)
        ->assertNotFound();

    expect($otherSchoolUser->fresh())->not->toBeNull();
});

test('profile update cannot target a different route user', function () {
    $this->actingAs($this->lunchAdmin, 'sanctum');

    $this->putJson('/api/admin/users/update_profile/'.$this->standardUser->id, [
        'id' => $this->lunchAdmin->id,
        'last_name' => 'Changed',
        'first_name' => 'Lunch',
        'email' => $this->lunchAdmin->email,
        'is_2fa' => false,
    ])->assertForbidden();

    expect($this->standardUser->fresh()->last_name)->toBe('Standard')
        ->and($this->lunchAdmin->fresh()->last_name)->toBe('Lunch');
});

// ============================================================================
// sendVerificationEmail / confirm (admin)
// ============================================================================

test('admin can trigger verification email for ids', function () {
    Notification::fake();

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users/send_verification_email', [
        'ids' => [$this->standardUser->id],
    ])->assertStatus(200)
        ->assertSee(VerificationResult::EMAIL_SENT->value);
});

test('admin can confirm users', function () {
    Notification::fake();

    $unconfirmed = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'confirmed_at' => null,
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users/confirm', [
        'ids' => [$unconfirmed->id],
    ])->assertStatus(200)
        ->assertSee(VerificationResult::EMAIL_SENT->value);

    expect(User::find($unconfirmed->id)->uuid)->not->toBeNull();
});

test('admin invitation batches authorize every account before sending emails', function () {
    Notification::fake();
    $other = User::factory()->unverified()->create(['school_id' => $this->otherSchool->id]);

    $this->actingAs($this->adminUser, 'sanctum');
    foreach (['confirm', 'send_verification_email'] as $action) {
        $this->postJson('/api/admin/users/'.$action, ['ids' => [$this->standardUser->id, $other->id]])
            ->assertNotFound();
    }
    $this->postJson('/api/admin/users/send_verification_email', [
        'ids' => [$this->standardUser->id, $this->superAdmin->id],
    ])->assertForbidden();

    Notification::assertNothingSent();
    expect($this->standardUser->fresh()->uuid)->toBeNull()->and($other->fresh()->uuid)->toBeNull();
});

test('bulk deletion and role updates preserve authorized targets when a batch is rejected', function () {
    $local = User::factory()->create(['school_id' => $this->school->id]);
    $other = User::factory()->create(['school_id' => $this->otherSchool->id]);

    $this->actingAs($this->adminUser, 'sanctum')->postJson('/api/admin/users/destroy_multiple', [
        $local->id, $this->standardUser->id,
    ])->assertForbidden();
    expect($local->fresh())->not->toBeNull();

    $this->actingAs($this->superAdmin, 'sanctum')->postJson('/api/admin/users/save_user_roles', [
        'user_ids' => [$local->id, $other->id],
        'role_ids' => [['id' => Role::findByName('teacher', 'web')->id, 'role_check' => 1]],
    ])->assertNotFound();
    expect($local->fresh()->hasRole('teacher'))->toBeFalse();
});

// ============================================================================
// loadUsers (super admin and admin)
// ============================================================================

test('super admin can load users for their school with pagination and sorting', function () {
    $alpha = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Alpha',
        'first_name' => 'User',
        'email' => 'alpha@test.com',
        'email_verified_at' => '2026-04-01 00:00:00',
        'confirmed_at' => '2026-04-02 00:00:00',
        'login_at' => '2026-04-03 08:15:00',
        'login_ip' => '127.0.0.1',
        'email_2fa' => 'private-second-factor@example.test',
        'phone' => '555-0101',
    ]);
    $beta = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Beta',
        'first_name' => 'User',
        'email' => 'beta@test.com',
    ]);
    $otherSchoolUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Other',
        'first_name' => 'User',
        'email' => 'other@test.com',
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->getJson('/api/admin/users20/load_users');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                ['id', 'first_name', 'last_name', 'email', 'email_verified_at', 'confirmed_at', 'login_at', 'roles'],
            ],
            'meta' => ['current_page', 'per_page', 'total', 'last_page', 'from', 'to'],
        ])
        ->assertJsonFragment([
            'email' => 'alpha@test.com',
            'email_verified_at' => '01.04.2026',
            'confirmed_at' => '02.04.2026',
            'login_at' => '03.04.2026  08:15',
        ])
        ->assertJsonMissing(['email' => $otherSchoolUser->email])
        ->assertJsonMissingPath('data.0.login_ip')
        ->assertJsonMissingPath('data.0.phone')
        ->assertJsonMissingPath('data.0.email_2fa')
        ->assertJsonMissingPath('data.0.import116_children');

    $this->getJson("/api/admin/users20/{$alpha->id}")
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('login_ip', '127.0.0.1')
        ->assertJsonPath('phone', '555-0101')
        ->assertJsonMissingPath('email_2fa');
    $this->getJson("/api/admin/users20/{$otherSchoolUser->id}")->assertNotFound();
    $this->actingAs($this->standardUser->assignRole('teacher'), 'sanctum');
    $this->getJson("/api/admin/users20/{$alpha->id}")->assertForbidden();

    $lastNames = collect($response->json('data'))->pluck('last_name')->all();
    $sorted = collect($lastNames)->sort()->values()->all();
    expect($lastNames)->toEqual($sorted);
});

test('admin can also load users', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->getJson('/api/admin/users20/load_users')
        ->assertStatus(200);
});

test('users20 load_users supports searching by school class', function () {
    $classUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Class',
        'first_name' => 'Search',
        'email' => 'class-search@test.com',
        'schoolclass' => '7B',
    ]);
    $otherClassUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Other',
        'first_name' => 'Class',
        'email' => 'other-class@test.com',
        'schoolclass' => '8C',
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->getJson('/api/admin/users20/load_users?search_string=7B')
        ->assertStatus(200)
        ->assertJsonFragment(['id' => $classUser->id])
        ->assertJsonMissing(['id' => $otherClassUser->id]);
});

test('account approvals bind the justification and exact accounts and email requires ownership', function () {
    $this->travelTo(Carbon::parse('2026-04-04 10:30:00'));
    Notification::fake();

    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email_verified_at' => null,
        'confirmed_at' => null,
    ]);
    $secondTarget = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email_verified_at' => null,
        'confirmed_at' => null,
    ]);

    $this->withHeader('Origin', config('app.url'))->actingAs($this->adminUser, 'web');
    $endpoint = '/api/admin/users20/mark_account_status';
    $reason = 'Support hat das Schulkonto geprüft.';
    $linkRequest = [
        'user_ids' => [$target->id, $secondTarget->id],
        'field' => 'verification_link',
        'reason' => $reason,
    ];
    $this->postJson($endpoint, array_replace($linkRequest, ['field' => 'email_verified_at']))->assertUnprocessable();
    $this->postJson($endpoint, $linkRequest)->assertStatus(428);
    Notification::assertNothingSent();
    confirmSensitiveAdminAction($this, $this->adminUser, 'admin-account-approval',
        context: ['ids' => $linkRequest['user_ids'], 'field' => 'verification_link', 'reason' => $reason]);
    $this->postJson($endpoint, array_replace($linkRequest, ['user_ids' => [$target->id]]))->assertStatus(428);
    $this->postJson($endpoint, $linkRequest)->assertOk();
    $this->postJson($endpoint, $linkRequest)->assertStatus(428);
    Notification::assertSentTimes(StandardEmail::class, 2);
    expect($target->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($secondTarget->refresh()->hasVerifiedEmail())->toBeFalse();

    confirmSensitiveAdminAction($this, $this->adminUser, 'admin-account-approval',
        context: ['ids' => [$target->id], 'field' => 'confirmed_at', 'reason' => $reason]);
    $approval = [
        'user_ids' => [$target->id],
        'field' => 'confirmed_at',
        'reason' => $reason,
    ];
    $this->postJson($endpoint, array_replace($approval, ['reason' => 'Eine andere Begründung']))->assertStatus(428);
    $this->postJson($endpoint, $approval)->assertOk()
        ->assertJsonFragment(['id' => $target->id, 'email_verified_at' => null, 'confirmed_at' => '04.04.2026']);

    $audit = AdminUserChangeAudit::where('event', 'account_approved')->sole();
    expect($audit->after['reason'])->toBe($reason)
        ->and($audit->getRawOriginal('after'))->not->toContain($reason)
        ->and($secondTarget->refresh()->confirmed_at)->toBeNull();
});

test('admin cannot mark users20 account status for another school', function () {
    $foreignUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email_verified_at' => null,
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users20/mark_account_status', [
        'user_ids' => [$foreignUser->id],
        'field' => 'verification_link',
        'reason' => 'Support hat das Schulkonto geprüft.',
    ])->assertNotFound();

    expect($foreignUser->fresh()->email_verified_at)->toBeNull();
});

test('guest is unauthorized from loading users', function () {
    $this->getJson('/api/admin/users20/load_users')
        ->assertStatus(401);
});

// ============================================================================
// toggleIsActive (users20 endpoint)
// ============================================================================

test('requires a one-use proof for the exact accounts and state before changing account access', function () {
    [$first, $second] = User::factory()->count(2)->create(['school_id' => $this->school->id, 'is_active' => true]);
    $endpoint = '/api/admin/users20/toggle_is_active';
    $payload = ['user_ids' => [$first->id, $second->id], 'is_active' => false];

    $this->withHeader('Origin', config('app.url'))->actingAs($this->adminUser, 'web')->postJson($endpoint, $payload)
        ->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: [
        'ids' => [$second->id, $first->id], 'active' => false,
    ]);

    $this->postJson($endpoint, ['user_id' => $first->id, 'is_active' => false])->assertStatus(428);
    $this->postJson($endpoint, ['user_ids' => $payload['user_ids']])->assertStatus(428);
    $this->postJson($endpoint, [...$payload, 'is_active' => true])->assertStatus(428);
    expect((bool) $first->fresh()->is_active)->toBeTrue()
        ->and((bool) $second->fresh()->is_active)->toBeTrue()
        ->and(AdminUserChangeAudit::whereIn('target_id', $payload['user_ids'])->count())->toBe(0);

    $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('updated_count', 2);
    $this->postJson($endpoint, $payload)->assertStatus(428);

    $audits = AdminUserChangeAudit::whereIn('target_id', $payload['user_ids'])->orderBy('target_id')->get();
    expect($audits)->toHaveCount(2)
        ->and($audits[0]->actor_id)->toBe($this->adminUser->id)
        ->and($audits[0]->before['is_active'])->toBeTrue()
        ->and($audits[0]->after['is_active'])->toBeFalse()
        ->and($audits[0]->getRawOriginal('before'))->not->toContain($first->email);
});

test('deletion requires the selected account proof and records the encrypted outcome', function () {
    [$first, $second] = User::factory()->count(2)->create(['school_id' => $this->school->id]);
    $endpoint = '/api/admin/users20/delete_users';

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, context: ['ids' => [$first->id]]);

    $this->postJson($endpoint, ['data' => [$first->id, $second->id]])->assertStatus(428);
    $this->assertModelExists($first);
    $this->assertModelExists($second);

    $this->postJson($endpoint, ['data' => [$first->id]])->assertNoContent();
    $this->assertModelMissing($first);
    $this->assertModelExists($second);
    $audit = AdminUserChangeAudit::where('target_id', $first->id)->sole();
    expect($audit->actor_id)->toBe($this->adminUser->id)
        ->and($audit->before['email'])->toBe($first->email)
        ->and($audit->after)->toBe(['deleted' => true])
        ->and($audit->getRawOriginal('before'))->not->toContain($first->email);
});

test('super admin can toggle a single user active state via users20 endpoint', function () {
    Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);
    $target->assignRole('student');

    $this->actingAs($this->superAdmin, 'sanctum');

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: ['ids' => [$target->id], 'active' => null]);
    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_id' => $target->id,
    ])->assertStatus(200)
        ->assertJsonFragment([
            'id' => $target->id,
            'is_active' => false,
        ]);

    expect((bool) $target->fresh()->is_active)->toBeFalse()
        ->and($target->fresh()->hasRole('student'))->toBeTrue();
});

test('super admin can force active state for multiple users via users20 endpoint', function () {
    $first = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => false,
    ]);
    $second = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => false,
    ]);

    $this->actingAs($this->superAdmin, 'sanctum');

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: ['ids' => [$second->id, $first->id], 'active' => true]);
    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_ids' => [$first->id, $second->id],
        'is_active' => true,
    ])->assertStatus(200)
        ->assertJsonFragment([
            'updated_count' => 2,
            'selected_count' => 2,
        ]);

    expect((bool) $first->fresh()->is_active)->toBeTrue();
    expect((bool) $second->fresh()->is_active)->toBeTrue();
});

test('admin cannot toggle a user from another school via users20 endpoint', function () {
    $foreignUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_id' => $foreignUser->id,
    ])->assertStatus(403);
});

test('teacher receives 403 and cannot deactivate same-school staff via users20 endpoint', function (string $roleName) {
    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);
    $teacher->assignRole('teacher');

    Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    $staffUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);
    $staffUser->assignRole($roleName);

    $this->actingAs($teacher, 'sanctum')
        ->postJson('/api/admin/users20/toggle_is_active', [
            'user_ids' => [$staffUser->id],
            'is_active' => false,
        ])->assertForbidden();

    expect((bool) $staffUser->fresh()->is_active)->toBeTrue();
})->with([
    'teacher' => 'teacher',
    'register administrator' => 'register_admin',
    'teaching administrator' => 'teaching_admin',
    'materials administrator' => 'materials_admin',
    'materials moderator' => 'materials_moderator',
    'lunch administrator' => 'lunch_admin',
    'timetable administrator' => 'studentstimetables_admin',
    'timetable moderator' => 'studentstimetables_moderator',
    'ABA teacher' => 'aba_teacher',
    'tutoring administrator' => 'tutoring_admin',
    'administrator' => 'admin',
    'super administrator' => 'super_admin',
]);

test('teacher receives 403 and cannot reactivate protected users via users20 endpoint', function (string $roleName) {
    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);
    $teacher->assignRole('teacher');

    $protectedUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => false,
    ]);
    $protectedUser->assignRole($roleName);

    $this->actingAs($teacher, 'sanctum')
        ->postJson('/api/admin/users20/toggle_is_active', [
            'user_id' => $protectedUser->id,
            'is_active' => true,
        ])->assertForbidden();

    expect((bool) $protectedUser->fresh()->is_active)->toBeFalse();
})->with(['admin', 'super_admin']);

test('users20 toggle_is_active blocks deactivating protected admin roles', function (string $roleName) {
    $protectedAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => true,
    ]);
    $protectedAdmin->assignRole($roleName);

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_id' => $protectedAdmin->id,
        'is_active' => false,
    ])->assertStatus(403);

    expect((bool) $protectedAdmin->fresh()->is_active)->toBeTrue();
})->with(['admin', 'super_admin']);

test('users20 toggle_is_active allows reactivating an inactive super admin', function () {
    $protectedSuperAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => false,
    ]);
    $protectedSuperAdmin->assignRole('super_admin');

    $this->actingAs($this->superAdmin, 'sanctum');

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: ['ids' => [$protectedSuperAdmin->id], 'active' => true]);
    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_id' => $protectedSuperAdmin->id,
        'is_active' => true,
    ])->assertSuccessful()
        ->assertJsonFragment([
            'id' => $protectedSuperAdmin->id,
            'is_active' => true,
        ]);

    expect((bool) $protectedSuperAdmin->fresh()->is_active)->toBeTrue();
});

test('guest is unauthorized from toggling users20 active state', function () {
    $this->postJson('/api/admin/users20/toggle_is_active', [
        'user_id' => $this->standardUser->id,
    ])->assertStatus(401);
});

// ============================================================================
// updateUser (super admin and admin)
// ============================================================================

test('super admin updates user through service', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'target@test.com',
    ]);

    $payload = [
        'id' => $target->id,
        'last_name' => 'Updated',
        'first_name' => 'Name',
        'phone' => '123456789',
        'email' => 'updated@test.com',
    ];

    $updatedUser = clone $target;
    $updatedUser->last_name = 'Updated';
    $updatedUser->first_name = 'Name';
    $updatedUser->phone = '123456789';
    $updatedUser->email = 'updated@test.com';
    $superAdminId = $this->superAdmin->id;

    $this->mock(UserService::class, function ($mock) use ($payload, $updatedUser, $superAdminId) {
        $mock->shouldReceive('update')
            ->once()
            ->withArgs(function ($data, $actingUser) use ($payload, $superAdminId) {
                return $data === $payload
                    && $actingUser instanceof User
                    && $actingUser->id === $superAdminId;
            })
            ->andReturn($updatedUser);
    });

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/users20/update', $payload)
        ->assertStatus(200)
        ->assertJsonFragment([
            'id' => $target->id,
            'last_name' => 'Updated',
            'first_name' => 'Name',
            'email' => 'updated@test.com',
        ]);
});

test('updateUser is allowed for admin', function () {
    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'update', 'id' => $this->standardUser->id, 'email' => 'blocked@test.com']);

    $this->postJson('/api/admin/users20/update', [
        'id' => $this->standardUser->id,
        'last_name' => 'Blocked',
        'email' => 'blocked@test.com',
    ])->assertStatus(200);
});

test('super admin can assign super_admin role via users20 update', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'assignable@test.com',
        'last_name' => 'Assignable',
    ]);

    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'update', 'id' => $target->id, 'email' => $target->email, 'roles' => [['name' => 'super_admin', 'checked' => true]]]);

    $this->postJson('/api/admin/users20/update', [
        'id' => $target->id,
        'last_name' => 'Assignable',
        'first_name' => $target->first_name,
        'email' => $target->email,
        'roles' => [
            ['name' => 'super_admin', 'checked' => true],
        ],
    ])->assertStatus(200);

    expect($target->fresh()->hasRole('super_admin'))->toBeTrue();
});

test('admin cannot assign super_admin role via users20 update', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'noescalation@test.com',
        'last_name' => 'NoEscalation',
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users20/update', [
        'id' => $target->id,
        'last_name' => 'NoEscalation',
        'first_name' => $target->first_name,
        'email' => $target->email,
        'roles' => [
            ['name' => 'super_admin', 'checked' => true],
        ],
    ])->assertStatus(200);

    expect($target->fresh()->hasRole('super_admin'))->toBeFalse();
});

test('admin cannot remove super_admin role via users20 update', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'no-demotion@test.com',
        'last_name' => 'NoDemotion',
    ]);
    $target->assignRole('super_admin');

    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users20/update', [
        'id' => $target->id,
        'last_name' => 'NoDemotion',
        'first_name' => $target->first_name,
        'email' => $target->email,
        'roles' => [
            ['name' => 'super_admin', 'checked' => false],
        ],
    ])->assertForbidden();

    expect($target->fresh()->hasRole('super_admin'))->toBeTrue();
});

test('admin can assign regular roles via users20 update', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'roleblock@test.com',
        'last_name' => 'RoleBlock',
    ]);

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'update', 'id' => $target->id, 'email' => $target->email, 'roles' => [['name' => 'teacher', 'checked' => true]]]);

    $this->postJson('/api/admin/users20/update', [
        'id' => $target->id,
        'last_name' => 'RoleBlock',
        'first_name' => $target->first_name,
        'email' => $target->email,
        'roles' => [
            ['name' => 'teacher', 'checked' => true],
        ],
    ])->assertStatus(200);

    expect($target->fresh()->hasRole('teacher'))->toBeTrue();
});

test('updating the profile of an existing super admin leaves the assigned role in place', function () {
    $target = User::factory()->create(['school_id' => $this->school->id]);
    $target->assignRole('super_admin');

    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/users20/update', [
        'id' => $target->id,
        'last_name' => 'Updated',
        'email' => $target->email,
        'roles' => [['name' => 'super_admin', 'checked' => false]],
    ])->assertOk();

    expect($target->fresh()->hasRole('super_admin'))->toBeTrue();
});

test('admin cannot remove admin role from themselves via users20 update', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users20/update', [
        'id' => $this->adminUser->id,
        'last_name' => $this->adminUser->last_name,
        'first_name' => $this->adminUser->first_name,
        'email' => $this->adminUser->email,
        'roles' => [
            ['name' => 'admin', 'checked' => false],
        ],
    ])->assertStatus(200);

    expect($this->adminUser->fresh()->hasRole('admin'))->toBeTrue();
});

test('super_admin cannot remove super_admin role from themselves via users20 update', function () {
    $this->superAdmin->assignRole('admin');
    $this->actingAs($this->superAdmin, 'sanctum');

    $this->postJson('/api/admin/users20/update', [
        'id' => $this->superAdmin->id,
        'last_name' => $this->superAdmin->last_name,
        'first_name' => $this->superAdmin->first_name,
        'email' => $this->superAdmin->email,
        'roles' => [
            ['name' => 'super_admin', 'checked' => false],
            ['name' => 'admin', 'checked' => false],
        ],
    ])->assertStatus(200);

    expect($this->superAdmin->fresh()->hasRole('super_admin'))->toBeTrue();
    expect($this->superAdmin->fresh()->hasRole('admin'))->toBeTrue();
});

// ============================================================================
// index (admin) with filters
// ============================================================================

test('admin can filter users by active flag', function () {
    $activeUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'active@test.com',
        'is_active' => true,
    ]);
    $inactiveUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'inactive@test.com',
        'is_active' => false,
    ]);

    $this->actingAs($this->adminUser, 'sanctum');

    $response = $this->getJson('/api/admin/users?'.http_build_query([
        'search_model' => ['is_active' => '1'],
    ]));

    $response->assertStatus(200);

    $payload = $response->json('data') ?? $response->json();
    $users = collect($payload);

    expect($users)->not->toBeEmpty();

    $usersWithFlag = $users->filter(fn ($user) => data_get($user, 'is_active') !== null);
    expect($usersWithFlag->every(fn ($user) => data_get($user, 'is_active') === true))->toBeTrue();
    expect($users->contains(fn ($user) => data_get($user, 'email') === 'inactive@test.com'))->toBeFalse();
});

test('standard user is forbidden from index endpoint', function () {
    $this->actingAs($this->standardUser, 'sanctum');

    $this->getJson('/api/admin/users')
        ->assertForbidden();
});

// ============================================================================
// saveUserRoles (super admin only)
// ============================================================================

test('super admin can save user roles', function () {
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'roles@test.com',
    ]);
    $target->assignRole('register_admin'); // will be removed

    $assignRole = Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $removeRole = Role::firstOrCreate(['name' => 'register_admin', 'guard_name' => 'web']);

    $payload = [
        'user_ids' => [$target->id],
        'role_ids' => [
            ['id' => $assignRole->id, 'role_check' => 1],
            ['id' => $removeRole->id, 'role_check' => 2],
        ],
    ];
    confirmSensitiveAdminAction($this, $this->superAdmin, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'bulk-roles', 'ids' => $payload['user_ids'], 'role_ids' => $payload['role_ids']]);
    $this->postJson('/api/admin/users/save_user_roles', [...$payload, 'user_ids' => [$this->standardUser->id]])->assertStatus(428);
    $this->postJson('/api/admin/users/save_user_roles', $payload)->assertNoContent();

    expect($target->fresh()->hasRole('teacher'))->toBeTrue();
    expect($target->fresh()->hasRole('register_admin'))->toBeFalse();
});

test('a sensitive account edit requires a fresh proof and records encrypted before and after values', function () {
    $target = $this->standardUser;
    $previousEmail = $target->email;
    $payload = [
        'id' => $target->id,
        'last_name' => $target->last_name,
        'email' => 'new-login@example.test',
        'roles' => [['name' => 'teacher', 'checked' => true]],
    ];
    $url = '/api/admin/users20/update';
    $this->actingAs($this->adminUser, 'web')->postJson($url, $payload)->assertStatus(428);
    expect(AdminUserChangeAudit::count())->toBe(0);
    expect($target->fresh()->email)->toBe($previousEmail);
    $oldSessionVersion = $target->fresh()->auth_session_version;

    confirmSensitiveAdminAction($this, $this->adminUser, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'update', 'id' => $target->id, 'email' => $payload['email'], 'roles' => $payload['roles']]);
    $this->postJson($url, [...$payload, 'roles' => [['name' => 'admin', 'checked' => true]]])->assertStatus(428);
    $this->postJson($url, $payload)->assertOk();
    $audit = AdminUserChangeAudit::sole();
    expect($audit->actor_id)->toBe($this->adminUser->id)
        ->and($audit->target_id)->toBe($target->id)
        ->and($audit->before)->toBe(['email' => $previousEmail, 'roles' => ['user'], 'is_active' => true])
        ->and($audit->after)->toBe(['email' => $payload['email'], 'roles' => ['teacher', 'user'], 'is_active' => true])
        ->and($audit->getRawOriginal('after'))->not->toContain($payload['email'])
        ->and($target->fresh()->auth_session_version)->not->toBe($oldSessionVersion)
        ->and($target->fresh()->email_verified_at)->toBeNull();
    $payload['email'] = 'another-login@example.test';
    $this->postJson($url, $payload)->assertStatus(428);
    expect(AdminUserChangeAudit::count())->toBe(1);
});

test('admin cannot save user roles', function () {
    $this->actingAs($this->adminUser, 'sanctum');

    $this->postJson('/api/admin/users/save_user_roles', [
        'user_ids' => [$this->standardUser->id],
        'role_ids' => [],
    ])->assertStatus(403);
});

test('save user roles requires super admin role', function () {
    $this->actingAs($this->standardUser, 'sanctum');

    $this->postJson('/api/admin/users/save_user_roles', [
        'user_ids' => [$this->standardUser->id],
        'role_ids' => [],
    ])->assertStatus(403);
});

// ============================================================================
// sendVerificationEmailInitializedFromUser (public)
// ============================================================================

test('user can request verification email without authentication', function () {
    Notification::fake();

    $user = User::factory()->unverified()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'verifyme@test.com',
    ]);

    $endpoint = '/api/admin/users/send_verification_email_initialized_from_user';
    $original = $user->issueEmailVerificationToken();
    $uuid = $user->fresh()->uuid;
    $payload = ['email' => $user->email, 'school_id' => $this->school->id];
    $sent = $this->postJson($endpoint, $payload)->assertOk()
        ->assertSee(VerificationResult::EMAIL_SENT->value);

    $this->postJson($endpoint, $payload)->assertOk()->assertContent($sent->getContent());
    $this->postJson($endpoint, ['school_id' => $this->school->id + 1] + $payload)
        ->assertOk()->assertContent($sent->getContent());
    $this->postJson($endpoint, ['email' => 'unknown-verification@example.test'] + $payload)
        ->assertOk()->assertContent($sent->getContent());

    expect($uuid)->not->toBeNull()->and($user->fresh()->uuid)->toBe($uuid);
    Notification::assertSentTimes(StandardEmail::class, 1);
    $notification = Notification::sent(new AnonymousNotifiable, StandardEmail::class)->first();
    $resent = Str::after($notification->data['url'], '#token=');
    expect($user->fresh()->matchesEmailVerificationToken($resent))->toBeTrue();
    $this->postJson('/api/admin/users/email_verification', ['token' => $original])->assertOk();
    $this->postJson('/api/admin/users/email_verification', ['token' => $resent])->assertForbidden();
});

test('only eligible verification resends use the school delivery budget', function (): void {
    Notification::fake();
    $endpoint = '/api/admin/users/send_verification_email_initialized_from_user';
    $school = ['school_id' => $this->school->id];
    $accountSchool = $school + ['schoolyear_id' => $this->schoolyear->id];
    $verified = User::factory()->create($accountSchool + ['email' => 'verified-resend@example.test']);
    $verified->verifyCurrentMailbox($verified->email);
    $response = $this->postJson($endpoint, $school + ['email' => $verified->email])->assertOk()->getContent();

    foreach (range(1, 21) as $index) {
        $this->postJson($endpoint, $school + ['email' => "absent-resend-{$index}@example.test"])
            ->assertOk()->assertContent($response);
    }
    Notification::assertNothingSent();

    $recipients = User::factory()->unverified()->count(21)->create($accountSchool);
    foreach ($recipients as $recipient) {
        $this->postJson($endpoint, $school + ['email' => $recipient->email])->assertOk()->assertContent($response);
    }

    Notification::assertSentTimes(StandardEmail::class, 20);
    expect($recipients->first()->fresh()->uuid)->not->toBeNull()
        ->and($recipients->last()->fresh()->uuid)->toBeNull();
});

// ============================================================================
// emailVerification (public)
// ============================================================================

test('email verification consumes the valid token exactly once', function () {
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'verify@test.com',
        'email_verified_at' => null,
    ]);
    $token = $user->issueEmailVerificationToken();

    $this->postJson('/api/admin/users/email_verification', [
        'token' => $token,
    ])->assertStatus(200)
        ->assertSee(VerificationResult::VERIFICATION_SUCCESS->value);

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    $this->postJson('/api/admin/users/email_verification', ['token' => $token])->assertForbidden();
});

// ============================================================================
// save2Fa / save2FaWithCode (admin)
// ============================================================================

test('admin can start 2FA setup and receive result', function () {
    Notification::fake();

    $this->actingAs($this->adminUser, 'web');
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'two-factor', 'password' => 'password'])
        ->assertOk()->assertJsonPath('confirmed', true);

    $this->postJson('/api/admin/users/save_2fa', [
        'id' => $this->adminUser->id,
        'is_2fa' => true,
        'email_2fa' => '2fa@example.com',
    ])->assertStatus(200)
        ->assertJsonFragment(['result' => TwoFaResult::TWO_FA_EMAIL_IS_NEW]);
});

test('admin can complete 2FA with code', function () {
    Notification::fake();
    $this->actingAs($this->adminUser, 'web');
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'two-factor', 'password' => 'password'])
        ->assertOk()->assertJsonPath('confirmed', true);

    $settings = [
        'id' => $this->adminUser->id,
        'is_2fa' => true,
        'email_2fa' => 'secure@test.com',
    ];
    $this->postJson('/api/admin/users/save_2fa', $settings)->assertOk();
    $token = lastAdminEmailCode();

    $this->postJson('/api/admin/users/save_2fa_with_code', $settings + ['token_2fa' => $token])->assertStatus(200)
        ->assertJsonFragment(['result' => TwoFaResult::TWO_FA_SET]);

    $refreshed = $this->adminUser->fresh();
    expect((bool) $refreshed->is_2fa)->toBeTrue();
    expect($refreshed->email_2fa)->toBe('secure@test.com');
});

test('profile names and legacy two-factor settings stay within the authenticated school account', function () {
    Notification::fake();
    $user = $this->adminUser;
    $other = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'email' => $user->email,
        'is_2fa' => true,
        'email_2fa' => 'other-factor@example.test',
    ]);
    $otherName = $other->last_name;
    $this->actingAs($user, 'web');

    $this->putJson("/api/admin/users/update_profile/{$user->id}", [
        'id' => $user->id, 'last_name' => 'Changed', 'email' => $user->email,
    ])->assertOk()->assertJsonPath('last_name', 'Changed');

    $settings = ['id' => $user->id, 'is_2fa' => true, 'email_2fa' => 'own-factor@example.test'];
    $credentials = ['purpose' => 'two-factor', 'password' => 'password'];
    $this->postJson('/api/admin/users/confirm-security', $credentials)->assertOk()->assertJsonPath('confirmed', true);
    $this->postJson('/api/admin/users/save_2fa', $settings)->assertOk();
    $code = lastAdminEmailCode();

    $this->postJson('/api/admin/users/save_2fa_with_code', [
        ...$settings, 'email_2fa' => 'different-factor@example.test', 'token_2fa' => $code,
    ])->assertUnauthorized();
    $this->postJson('/api/admin/users/save_2fa_with_code', $settings + ['token_2fa' => $code])->assertOk();
    $this->postJson('/api/admin/users/save_2fa', ['id' => $user->id, 'is_2fa' => false])->assertStatus(428);
    $this->postJson('/api/admin/users/confirm-security', $credentials)->assertOk()
        ->assertJsonPath('confirmed', false)->assertJsonPath('factor', 'email');
    $this->postJson('/api/admin/users/confirm-security', $credentials + ['code' => lastAdminEmailCode()])
        ->assertOk()->assertJsonPath('confirmed', true);
    $this->postJson('/api/admin/users/save_2fa', ['id' => $user->id, 'is_2fa' => false])->assertOk();

    expect((bool) $user->fresh()->is_2fa)->toBeFalse()
        ->and($other->refresh()->last_name)->toBe($otherName)
        ->and((bool) $other->is_2fa)->toBeTrue()
        ->and($other->email_2fa)->toBe('other-factor@example.test');
});

test('email confirmation applies only to the requested address and authenticated account', function () {
    Notification::fake();
    $user = $this->adminUser;
    $originalEmail = $user->email;
    $user->forceFill(['remember_token' => 'old-remember-token', 'token_2fa' => '101010'])->save();
    $oldSessionVersion = $user->auth_session_version;
    $personalToken = $user->createToken('test device')->accessToken;
    $other = User::factory()->create(['school_id' => $this->otherSchool->id, 'email' => $originalEmail]);
    $this->actingAs($user, 'web');
    $form = ['id' => $user->id, 'last_name' => $user->last_name, 'email' => 'confirmed-address@example.test'];

    $this->putJson("/api/admin/users/update_profile/{$user->id}", $form)->assertStatus(428);
    Notification::assertNothingSent();
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'email', 'password' => 'wrong'])
        ->assertUnprocessable();
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'email', 'password' => 'password'])
        ->assertOk()->assertJsonPath('confirmed', true);
    $this->putJson("/api/admin/users/update_profile/{$user->id}", $form)
        ->assertOk()->assertJsonPath('answer', 'INPUT_CODE');
    $code = lastAdminEmailCode();
    expect($user->fresh()->email)->toBe($originalEmail);

    $this->postJson('/api/admin/users/update_with_code', [
        ...$form, 'email' => 'different-address@example.test', 'token_2fa' => $code,
    ])->assertUnauthorized();
    $this->postJson('/api/admin/users/update_with_code', [
        ...$form, 'id' => $other->id, 'token_2fa' => $code,
    ])->assertForbidden();
    $this->postJson('/api/admin/users/update_with_code', $form + ['token_2fa' => $code])
        ->assertOk()->assertJsonPath('email', $form['email']);
    $updated = $user->fresh();
    expect($updated->email_verified_at)->not->toBeNull()
        ->and($updated->hasCurrentMailboxProof())->toBeTrue()
        ->and($updated->auth_session_version)->not->toBe($oldSessionVersion)
        ->and($updated->remember_token)->toBeNull()
        ->and($updated->token_2fa)->toBeNull()
        ->and($personalToken->fresh())->toBeNull()
        ->and($updated->matchesAuthSession(session()->driver(), 'web'))->toBeTrue();
    $this->withSession([
        Auth::guard('web')->getName() => $updated->id,
        $updated->authSessionKey('web') => $oldSessionVersion,
    ])
        ->putJson("/api/admin/users/update_profile/{$updated->id}", $form)->assertUnauthorized();
    expect($other->fresh()->email)->toBe($originalEmail);
});

test('a profile confirmation is single-purpose and expires after repeated invalid entries', function () {
    Notification::fake();
    $user = $this->adminUser;
    $this->actingAs($user, 'web');
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'email', 'password' => 'password'])
        ->assertOk()->assertJsonPath('confirmed', true);
    $form = ['id' => $user->id, 'last_name' => $user->last_name, 'email' => 'new-profile@example.test'];
    $originalEmail = $user->email;
    $originalPassword = $user->password;
    $this->putJson("/api/admin/users/update_profile/{$user->id}", $form)->assertOk();
    $code = lastAdminEmailCode();

    $this->postJson('/api/admin/users/save_password_with_code', [
        'password' => 'DifferentPassword123!', 'password_repeat' => 'DifferentPassword123!', 'token_2fa' => $code,
    ])->assertUnauthorized();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/admin/users/update_with_code', $form + ['token_2fa' => '000000'])->assertUnauthorized();
    }

    $this->postJson('/api/admin/users/update_with_code', $form + ['token_2fa' => $code])->assertUnauthorized();
    expect($user->refresh()->email)->toBe($originalEmail)
        ->and($user->password)->toBe($originalPassword);
});

test('lunch admin can load own profile through admin profile endpoint', function () {
    $this->actingAs($this->lunchAdmin, 'sanctum');

    $this->getJson("/api/admin/users/{$this->lunchAdmin->id}")
        ->assertStatus(200)
        ->assertJsonFragment([
            'email' => 'lunch@test.com',
        ]);
});

test('lunch admin can start 2FA setup for own profile', function () {
    Notification::fake();

    $this->actingAs($this->lunchAdmin, 'web');
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'two-factor', 'password' => 'password'])
        ->assertOk()->assertJsonPath('confirmed', true);

    $this->postJson('/api/admin/users/save_2fa', [
        'id' => $this->lunchAdmin->id,
        'is_2fa' => true,
        'email_2fa' => 'lunch-2fa@example.com',
    ])->assertStatus(200)
        ->assertJsonFragment(['result' => TwoFaResult::TWO_FA_EMAIL_IS_NEW]);
});

test('school directory users cannot see another account security metadata', function (string $role) {
    $school = School::factory()->create();
    $actor = User::factory()->create(['school_id' => $school->id]);
    $actor->assignRole(Role::findOrCreate($role, 'web'));
    $target = User::factory()->create(['school_id' => $school->id, 'login_at' => now(), 'is_2fa' => true]);

    $this->actingAs($actor, 'sanctum')->getJson('/api/admin/users/'.$target->id)->assertOk()
        ->assertJsonPath('id', $target->id)
        ->assertJsonMissingPath('email')->assertJsonMissingPath('login_at')
        ->assertJsonMissingPath('roles')->assertJsonMissingPath('is_2fa');
})->with(['teacher', 'register_admin']);

<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(RefreshDatabase::class);

function hopperPasswordLogin(TestCase $test, User $user, string $password): TestResponse
{
    return $test->withCredentials()->withHeader('Origin', config('app.url'))->postJson('/api/admin/login_step_2', [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $user->email,
            'school' => ['id' => $user->school_id],
            'password' => $password,
        ],
    ]);
}

function carryHopperBrowserSession(TestCase $test, TestResponse $response): void
{
    carryAdminSessionCookie($test, $response);
    Auth::forgetGuards();
    Auth::shouldUse('web');
}

function hopperAuthenticatorSecret(User $account): string
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $account->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $secret;
}

beforeEach(function () {
    $this->school = School::factory()->create([
        'long_name' => 'Main School',
        'short_name' => 'MAIN',
        'email' => 'main@example.com',
    ]);

    $this->otherSchool = School::factory()->create([
        'long_name' => 'Second School',
        'short_name' => 'SEC',
        'email' => 'second@example.com',
    ]);

    $this->thirdSchool = School::factory()->create([
        'long_name' => 'Third School',
        'short_name' => 'THI',
        'email' => 'third@example.com',
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2025/2026',
    ]);

    $this->otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->otherSchool->id,
        'name' => '2025/2026',
    ]);

    $this->thirdSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->thirdSchool->id,
        'name' => '2025/2026',
    ]);

    collect(['admin', 'teacher', 'user', 'lunch_admin', 'super_admin'])->each(
        fn (string $role) => Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'])
    );

    $this->currentUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Anna',
        'email' => 'anna.main@example.com',
        'password' => Hash::make('main-password'),
        'is_active' => true,
    ]);
    $this->currentUser->assignRole('teacher');

    $this->targetUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Anna',
        'email' => 'anna.second@example.com',
        'password' => Hash::make('target-password'),
        'is_active' => true,
    ]);
    $this->targetUser->assignRole('teacher');
});

test('links two accounts after genuine same-browser login and allows fast hops in both directions', function () {
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));

    $pending = $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted()
        ->assertJsonPath('reauthentication_required', true)
        ->assertJsonPath('redirect', '/admin/login')
        ->assertJsonPath('login_hint.email', $this->targetUser->email)
        ->assertJsonPath('login_hint.school_id', $this->otherSchool->id)
        ->assertJsonPath('login_hint.school_label', 'Second School')
        ->assertJsonMissingPath('token');
    carryHopperBrowserSession($this, $pending);
    $this->assertGuest('web');
    expect($this->currentUser->fresh()->hopper_account_ids)->toBeNull()
        ->and($this->targetUser->fresh()->hopper_account_ids)->toBeNull();

    hopperPasswordLogin($this, $this->targetUser, 'wrong-password')->assertUnauthorized();
    $this->assertGuest('web');
    $this->assertDatabaseCount('hopper_verified_links', 0);

    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    expect($this->currentUser->fresh()->hopper_account_ids)->toBe([$this->targetUser->id])
        ->and($this->targetUser->fresh()->hopper_account_ids)->toBe([$this->currentUser->id]);
    $this->assertDatabaseCount('hopper_verified_links', 1);
    $this->assertAuthenticatedAs($this->targetUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->currentUser->id,
    ])->assertNoContent());
    $this->assertAuthenticatedAs($this->currentUser, 'web');

    $this->getJson('/api/admin/hopper_accounts')
        ->assertOk()
        ->assertJsonPath('data.0.id', $this->targetUser->id)
        ->assertJsonPath('data.0.school_label', 'Second School');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertNoContent());
    $this->assertAuthenticatedAs($this->targetUser, 'web');

    $this->currentUser->forceFill(['hopper_account_ids' => []])->save();
    carryHopperBrowserSession($this, $this->getJson('/api/admin/hopper_accounts')->assertUnauthorized());
    $this->assertGuest('web');
});

test('starting to link requires genuine direct login to the source browser account', function () {
    $this->actingAs($this->currentUser, 'web')->withHeader('Origin', config('app.url'));

    $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertStatus(428);

    expect($this->currentUser->fresh()->hopper_account_ids)->toBeNull()
        ->and($this->targetUser->fresh()->hopper_account_ids)->toBeNull();
});

test('logging into the target in another browser does not complete the first browser’s link', function () {
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());
    $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted();

    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->flushSession()->withUnencryptedCookie(config('session.cookie'), '');
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));

    expect($this->currentUser->fresh()->hopper_account_ids)->toBeNull()
        ->and($this->targetUser->fresh()->hopper_account_ids)->toBeNull();
    $this->assertDatabaseCount('hopper_verified_links', 0);
});

test('admin shell user can load switchable schools and search matching accounts', function () {
    $sameEmailTarget = User::factory()->create([
        'school_id' => $this->thirdSchool->id,
        'schoolyear_id' => $this->thirdSchoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Anna',
        'email' => 'anna.shared@example.com',
    ]);
    $sameEmailTarget->assignRole('teacher');

    $otherSameLastName = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Berta',
        'email' => 'berta.teacher@example.com',
    ]);
    $otherSameLastName->assignRole('teacher');

    $this->actingAs($this->currentUser, 'sanctum');

    $this->postJson('/api/admin/hopper_accounts/load_switchable_schools', [
        'email' => 'anna.shared@example.com',
    ])->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $this->thirdSchool->id)
        ->assertJsonPath('0.long_name', 'Third School');

    $this->postJson('/api/admin/hopper_accounts/search_users', [
        'last_name' => 'Teacher',
    ])->assertOk()
        ->assertJsonFragment([
            'email' => $this->targetUser->email,
        ])
        ->assertJsonFragment([
            'email' => $otherSameLastName->email,
        ]);
});

test('reciprocal legacy bookmarks only start a normal login', function () {
    $this->currentUser->forceFill(['hopper_account_ids' => [$this->targetUser->id]])->save();
    $this->targetUser->forceFill(['hopper_account_ids' => [$this->currentUser->id]])->save();
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertAccepted()
        ->assertJsonPath('reauthentication_required', true)
        ->assertJsonPath('login_hint.email', $this->targetUser->email)
        ->assertJsonMissingPath('token'));

    $this->assertGuest('web');
    $this->assertDatabaseCount('hopper_verified_links', 0);
});

test('a fast hop to a privileged account requires its own recent authenticator proof in this browser', function () {
    $this->targetUser->assignRole('admin');
    $secret = hopperAuthenticatorSecret($this->targetUser);
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted());

    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    $this->assertGuest('web');
    $this->assertDatabaseCount('hopper_verified_links', 0);
    carryHopperBrowserSession($this, $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    $this->assertDatabaseCount('hopper_verified_links', 1);
    $this->assertAuthenticatedAs($this->targetUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->currentUser->id,
    ])->assertNoContent());
    $this->assertAuthenticatedAs($this->currentUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertNoContent());
    $this->getJson('/api/admin/two-factor-authentication')->assertOk()->assertJsonPath('enabled', true);
    $this->assertAuthenticatedAs($this->targetUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->currentUser->id,
    ])->assertNoContent());
    $this->travel(11)->minutes();
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertAccepted()->assertJsonPath('reauthentication_required', true));
    $this->assertGuest('web');
});

test('bearer auth cannot start linking or switching browser accounts', function () {
    $this->currentUser->forceFill(['hopper_account_ids' => [$this->targetUser->id]])->save();
    $this->withToken($this->currentUser->createToken('synthetic-hopper-access')->plainTextToken);

    $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertForbidden();
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $this->targetUser->id])->assertForbidden();
    $this->assertDatabaseCount('hopper_verified_links', 0);
    $this->assertGuest('web');
});

test('an impersonated session cannot start linking or switching browser accounts', function () {
    $this->currentUser->forceFill(['hopper_account_ids' => [$this->targetUser->id]])->save();
    $this->targetUser->assignRole('super_admin');
    $secret = hopperAuthenticatorSecret($this->targetUser);
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    carryHopperBrowserSession($this, $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    carryHopperBrowserSession($this, $this->postJson('/api/admin/impersonation/start', [
        'user_id' => $this->currentUser->id,
    ])->assertOk());
    $this->getJson('/api/admin/impersonation/status')->assertOk()
        ->assertJsonPath('is_impersonating', true)->assertJsonPath('current_user.id', $this->currentUser->id);

    $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertForbidden();
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $this->targetUser->id])->assertForbidden();
    $this->assertDatabaseCount('hopper_verified_links', 0);
});

test('admin shell user can remove hopper accounts and clears reciprocal links', function () {
    $this->currentUser->forceFill([
        'hopper_account_ids' => [$this->targetUser->id],
    ])->save();
    $this->targetUser->forceFill([
        'hopper_account_ids' => [$this->currentUser->id],
    ])->save();

    $this->actingAs($this->currentUser, 'sanctum');

    $this->deleteJson('/api/admin/hopper_accounts', [
        'target_user_id' => $this->targetUser->id,
    ])->assertOk()
        ->assertJson(['data' => []]);

    expect($this->currentUser->fresh()->hopper_account_ids)->toBe([])
        ->and($this->targetUser->fresh()->hopper_account_ids)->toBe([]);
});

test('non admin shell users cannot access hopper account endpoints', function () {
    $regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'regular@example.com',
    ]);
    $regularUser->assignRole('user');

    $this->actingAs($regularUser, 'sanctum');

    $this->getJson('/api/admin/hopper_accounts')
        ->assertForbidden();
});

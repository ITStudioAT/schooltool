<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\HopperAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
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
        'is_selectable' => true,
    ]);

    $this->otherSchool = School::factory()->create([
        'long_name' => 'Second School',
        'short_name' => 'SEC',
        'email' => 'second@example.com',
        'is_selectable' => true,
    ]);

    $this->thirdSchool = School::factory()->create([
        'long_name' => 'Third School',
        'short_name' => 'THI',
        'email' => 'third@example.com',
        'is_selectable' => false,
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

    collect(['admin', 'teacher', 'studentstimetables_moderator', 'user', 'lunch_admin', 'super_admin'])->each(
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
    $this->currentUser->assignRole('studentstimetables_moderator');

    $this->targetUser = User::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
        'last_name' => 'Teacher',
        'first_name' => 'Anna',
        'email' => 'anna.second@example.com',
        'password' => Hash::make('target-password'),
        'is_active' => true,
    ]);
    $this->targetUser->assignRole('studentstimetables_moderator');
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

test('links a protected Hopp account only after email and authenticator enrollment', function () {
    Notification::fake();
    $this->targetUser->syncRoles(['admin']);
    $this->targetUser->forceFill(['email_verified_at' => now()])->save();
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());
    $this->getJson('/api/admin/config')->assertOk()->assertJsonMissing(['title' => 'Hopp']);

    $pending = $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->targetUser->school_id,
        'email' => $this->targetUser->email,
    ])->assertAccepted();
    carryHopperBrowserSession($this, $pending);

    $passwordStep = hopperPasswordLogin($this, $this->targetUser, 'target-password')
        ->assertOk()
        ->assertJsonPath('step', 'LOGIN_ENTER_TOKEN')
        ->assertJsonPath('authenticator_enrollment', true)
        ->assertJsonMissingPath('password');
    carryHopperBrowserSession($this, $passwordStep);
    $this->assertGuest('web');

    $data = [
        'step' => 'LOGIN_ENTER_TOKEN',
        'email' => $passwordStep->json('email'),
        'school' => $passwordStep->json('school'),
        'token_2fa' => lastAdminEmailCode(),
    ];
    $this->postJson('/api/admin/login_step_3', ['data' => $data])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('data.password');

    $emailStep = $this->postJson('/api/admin/login_step_3', ['data' => $data + ['password' => 'target-password']])
        ->assertOk()
        ->assertJsonPath('step', 'LOGIN_ENROLL_AUTHENTICATOR');
    carryHopperBrowserSession($this, $emailStep);
    $this->assertGuest('web');
    $this->assertDatabaseCount('hopper_verified_links', 0);

    $enrollment = $this->postJson('/api/admin/authenticator-enrollment', [
        'code' => (new Google2FA)->getCurrentOtp($emailStep->json('manual_key')),
    ])->assertOk()->assertJsonCount(8, 'recovery_codes');
    carryHopperBrowserSession($this, $enrollment);
    $this->assertAuthenticatedAs($this->targetUser, 'web');
    $this->assertDatabaseCount('hopper_verified_links', 1);
    $this->getJson('/api/admin/config')
        ->assertOk()
        ->assertJsonFragment(['title' => 'Hopp'])
        ->assertJsonFragment(['target_user_id' => $this->currentUser->id]);

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->currentUser->id,
    ])->assertNoContent());
    $this->assertAuthenticatedAs($this->currentUser, 'web');
    $this->getJson('/api/admin/config')
        ->assertOk()
        ->assertJsonFragment(['title' => 'Hopp'])
        ->assertJsonFragment(['target_user_id' => $this->targetUser->id]);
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

test('Hopp school selection exposes only the public admin login directory', function () {
    $this->actingAs($this->currentUser, 'sanctum');

    $this->getJson('/api/admin/hopper_accounts/schools')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $this->school->id, 'long_name' => 'Main School'],
            ['id' => $this->otherSchool->id, 'long_name' => 'Second School'],
        ]]);
    $this->postJson('/api/admin/hopper_accounts/load_switchable_schools', [
        'email' => $this->targetUser->email,
    ])->assertNotFound();
    $this->postJson('/api/admin/hopper_accounts/search_users', [
        'last_name' => 'Teacher',
    ])->assertNotFound();
});

test('enrollment starts the same login for a known, absent or inactive target', function (string $targetState) {
    $requestedEmail = $this->targetUser->email;
    if ($targetState === 'absent') {
        $this->targetUser->forceFill(['email' => 'different-account@example.test'])->save();
    } elseif ($targetState === 'inactive') {
        $this->targetUser->forceFill(['is_active' => false])->save();
    }
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $requestedEmail,
    ])->assertAccepted()->assertExactJson([
        'reauthentication_required' => true,
        'redirect' => '/admin/login',
        'login_hint' => [
            'email' => $requestedEmail,
            'school_id' => $this->otherSchool->id,
            'school_label' => 'Second School',
        ],
    ]));

    $this->assertGuest('web');
    $this->assertDatabaseCount('hopper_verified_links', 0);
})->with(['known', 'absent', 'inactive']);

test('an exact school number still supports known accounts in unlisted institutions', function () {
    $this->otherSchool->forceFill(['is_selectable' => false])->save();
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted()->assertJsonPath('login_hint.school_label', null));

    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')->assertOk());
    $this->assertDatabaseCount('hopper_verified_links', 1);
});

test('successful authentication at a different school does not finish pending enrollment', function () {
    $otherAccount = User::factory()->create([
        'email' => $this->targetUser->email,
        'school_id' => $this->thirdSchool->id,
        'schoolyear_id' => $this->thirdSchoolyear->id,
        'password' => Hash::make('third-password'),
    ])->assignRole('studentstimetables_moderator');
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted());
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $otherAccount, 'third-password')->assertOk());

    $this->assertAuthenticatedAs($otherAccount, 'web');
    $this->assertDatabaseCount('hopper_verified_links', 0);
});

test('the enrollment rate limit counts attempts without a recent source proof', function () {
    $this->actingAs($this->currentUser, 'web')->withHeader('Origin', config('app.url'));
    $identity = ['school_id' => $this->otherSchool->id, 'email' => $this->targetUser->email];

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/admin/hopper_accounts', $identity)->assertStatus(428);
    }

    $this->postJson('/api/admin/hopper_accounts', $identity)->assertTooManyRequests();
});

test('unverified legacy bookmarks expose no identity and can be verified again by normal login', function () {
    $this->currentUser->forceFill(['hopper_account_ids' => [$this->targetUser->id]])->save();
    $this->targetUser->forceFill(['hopper_account_ids' => [$this->currentUser->id]])->save();
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->currentUser, 'main-password')->assertOk());

    $this->getJson('/api/admin/hopper_accounts')->assertOk()->assertExactJson(['data' => []]);
    $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertForbidden()->assertJsonMissingPath('login_hint');
    $this->assertAuthenticatedAs($this->currentUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts', [
        'school_id' => $this->otherSchool->id,
        'email' => $this->targetUser->email,
    ])->assertAccepted());
    carryHopperBrowserSession($this, hopperPasswordLogin($this, $this->targetUser, 'target-password')->assertOk());
    $this->assertDatabaseCount('hopper_verified_links', 1);
});

test('a fast hop to a privileged account requires its own recent authenticator proof in this browser', function (bool $optIn, string $listenAddress, bool $extended, bool $proxy = false) {
    config(['spa.local_hopper_proof_reuse' => $optIn]);
    $this->withServerVariables(['SERVER_ADDR' => $listenAddress, 'REMOTE_ADDR' => '127.0.0.1']);
    if ($proxy) {
        $this->withHeader('X-Forwarded-For', '192.0.2.20');
    }
    $this->freezeTime();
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

    $this->travel($extended ? 1199 : 119)->seconds();
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertNoContent());
    $this->getJson('/api/admin/two-factor-authentication')->assertOk()->assertJsonPath('enabled', true);
    $this->assertAuthenticatedAs($this->targetUser, 'web');

    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->currentUser->id,
    ])->assertNoContent());
    $this->travel(1)->seconds();
    carryHopperBrowserSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->targetUser->id,
    ])->assertAccepted()->assertJsonPath('reauthentication_required', true));
    $this->assertGuest('web');
})->with([
    'default window' => [false, '127.0.0.1', false],
    'opted in loopback keeps the original proof for exactly twenty minutes' => [true, '127.0.0.1', true],
    'public listener ignores opt-in' => [true, '0.0.0.0', false],
    'proxied request ignores opt-in' => [true, '127.0.0.1', false, true],
]);

test('production never records the local Hopp proof even if the switch is set', function () {
    config(['spa.local_hopper_proof_reuse' => true]);
    $environment = app()->environment();
    $request = Request::create(config('app.url').'/api/admin/login_step_2', 'POST', server: [
        'SERVER_ADDR' => '127.0.0.1',
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_ORIGIN' => config('app.url'),
    ]);
    app()->instance('request', $request);
    $session = app('session.store');
    try {
        app()->instance('env', 'production');
        app(HopperAuthentication::class)->recordDirectLogin($session, $this->currentUser);
    } finally {
        app()->instance('env', $environment);
    }

    expect($session->get('auth.hopper.proofs.'.$this->currentUser->id.'.local_preview'))->toBeFalse();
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

<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create();
    $schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->password = Str::password(24);
    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $schoolyear->id,
        'password' => Hash::make($this->password),
        'confirmed_at' => now(),
        'email_verified_at' => now(),
        'is_active' => true,
        'is_2fa' => false,
    ]);
});

it('requires a new login after an administrator suspends and reactivates an account', function () {
    $this->user->assignRole(Role::findOrCreate('studentstimetables_moderator', 'web'));
    $secret = enrollTestAuthenticator($this->user);
    $recoveryCode = RecoveryCode::generate();
    $this->user->forceFill([
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([$recoveryCode], JSON_THROW_ON_ERROR)),
    ])->save();
    $this->withHeader('Origin', config('app.url'));
    $credentials = ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $this->user->email,
        'password' => $this->password,
        'remember' => true,
        'school' => ['id' => $this->school->id],
    ]];
    $challenge = $this->postJson('/api/admin/login_step_2', $credentials)
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $login = $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    expect($this->user->refresh()->remember_token)->toBeNull();
    $this->user->forceFill(['remember_token' => Str::random(60)])->save();
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();

    $admin = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    session()->flush();
    Auth::forgetGuards();
    $this->withUnencryptedCookie(config('session.cookie'), '')->actingAs($admin, 'web');
    confirmSensitiveAdminAction($this, $admin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: ['ids' => [$this->user->id], 'active' => false]);
    $this->postJson('/api/admin/users20/toggle_is_active', ['user_id' => $this->user->id, 'is_active' => false])
        ->assertOk();
    expect($this->user->refresh()->remember_token)->toBeNull()
        ->and($this->user->auth_session_version)->not->toBeNull();
    confirmSensitiveAdminAction($this, $admin, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS, context: ['ids' => [$this->user->id], 'active' => true]);
    $this->postJson('/api/admin/users20/toggle_is_active', ['user_id' => $this->user->id, 'is_active' => true])
        ->assertOk();

    session()->flush();
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
    session()->flush();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->withUnencryptedCookie(config('session.cookie'), '');
    $challenge = $this->postJson('/api/admin/login_step_2', $credentials)
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $freshLogin = $this->postJson('/api/admin/two-factor-challenge', ['recovery_code' => $recoveryCode])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    carryAdminSessionCookie($this, $freshLogin);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
});

it('revokes API tokens on account suspension and does not restore them on reactivation', function () {
    $this->user->assignRole(Role::findOrCreate('user', 'web'));
    $token = $this->user->createToken('test-client')->plainTextToken;
    $this->withToken($token)->getJson('/api/homepage/notes')->assertOk();
    $this->user->forceFill(['is_active' => false])->save();
    expect($this->user->tokens()->exists())->toBeFalse();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/homepage/notes')->assertUnauthorized();
    $this->user->forceFill(['is_active' => true])->save();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/homepage/notes')->assertUnauthorized();
});

it('does not use a bare API token as an authenticator session for a teacher', function () {
    $this->user->syncRoles([Role::findOrCreate('teacher', 'web')]);
    $token = $this->user->createToken('test-client')->plainTextToken;

    $this->withToken($token)->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
});

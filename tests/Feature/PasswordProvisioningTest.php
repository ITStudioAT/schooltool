<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
});

it('requires a configured account password in each regular password login', function (string $area, string $role) {
    $school = School::factory()->create();
    $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    SchoolTool::factory()->create(['school_id' => $school->id, 'active_schoolyear_id' => $schoolyear->id]);
    foreach (['teaching' => 'Lehrertool', 'students_timetables' => 'StudentsTimetables', 'restaurant' => 'Restaurant'] as $module => $licence) {
        enableSchoolToolModuleForTests($school, $module);
        grantSchoolToolLicenceForTests($school, $licence);
    }

    $role = Role::findOrCreate($role, 'web');
    $pending = app(UserService::class)->store($school->id, [
        'email' => 'pending@example.test',
        'last_name' => 'Testkonto',
        'schoolyear_id' => $schoolyear->id,
        'roles' => [['name' => $role->name, 'checked' => true]],
    ]);
    $password = Str::password(24);
    $established = User::factory()->create([
        'email' => 'established@example.test',
        'school_id' => $school->id,
        'schoolyear_id' => $schoolyear->id,
        'password' => Hash::make($password),
        'is_2fa' => false,
        'is_active' => true,
        'confirmed_at' => now(),
    ]);
    $established->assignRole($role);

    if ($area === 'admin') {
        $this->withHeader('Origin', config('app.url'));
        $secret = enrollTestAuthenticator($established);
    }

    if ($area === 'timetable') {
        foreach ([$pending, $established] as $student) {
            $import = Import116::factory()->create([
                'school_id' => $school->id,
                'schoolyear_id' => $schoolyear->id,
                'user_id' => $student->id,
                'email' => $student->email,
                'exists_date' => now(),
            ]);
            $student->forceFill(['import116_id' => $import->id])->save();
        }
    }

    User::factory()->create([
        'school_id' => $school->id,
        'password' => null,
        'is_active' => true,
    ])->assignRole(Role::findOrCreate('super_admin', 'web'));

    $endpoint = match ($area) {
        'admin' => '/api/admin/login_step_2',
        'homepage' => '/api/homepage/login_step_password',
        'teaching' => '/api/homepage/student/login_step_password',
        'timetable' => '/api/homepage/students-timetables/login_step_password',
        'restaurant' => '/api/homepage/restaurant/login_with_password',
    };
    $payload = function (User $user) use ($area, $school, $schoolyear, $password): array {
        $credentials = ['email' => $user->email, 'password' => $password];

        return match ($area) {
            'admin' => ['data' => $credentials + ['step' => 'LOGIN_ENTER_PASSWORD', 'school' => ['id' => $school->id]]],
            'homepage' => $credentials + ['school_id' => $school->id],
            'restaurant' => ['data' => $credentials + ['school_id' => $school->id, 'user_id' => $user->id]],
            default => $credentials + [
                'type' => 'login_with_password',
                'school_id' => $school->id,
                'schoolyear_id' => $schoolyear->id,
            ],
        };
    };

    $login = function (User $user) use ($area, $endpoint, $payload, $school) {
        if ($area === 'restaurant') {
            verifyRestaurantLookup($this, ['data' => [
                'school_id' => $school->id,
                'email' => $user->email,
            ]])->assertOk()->assertJsonPath('status', 'USER_FOUND');
        }

        return $this->postJson($endpoint, $payload($user));
    };

    $response = $login($pending);
    match ($area) {
        'admin', 'homepage' => $response->assertUnauthorized(),
        'restaurant' => $response->assertOk()->assertJsonPath('status', 'RETRY_PASSWORD'),
        default => $response->assertOk()->assertJsonPath('status', 'password_not_valid'),
    };
    $this->assertGuest('web');
    expect($pending->refresh()->password)->toBeNull();

    $response = $login($established)->assertOk();
    if ($area === 'admin') {
        carryAdminSessionCookie($this, $response->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
        $this->assertGuest('web');
        $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    }
    $this->assertAuthenticatedAs($established, 'web');
})->with([
    'admin shell' => ['admin', 'studentstimetables_moderator'],
    'homepage' => ['homepage', 'user'],
    'teaching' => ['teaching', 'student'],
    'timetable' => ['timetable', 'studentstimetables_user'],
    'restaurant' => ['restaurant', 'lunch_user'],
]);

it('provisions a timetable moderator through an invitation without granting email-only access', function () {
    $school = School::factory()->create();
    $role = Role::findOrCreate('studentstimetables_moderator', 'web');
    $user = app(UserService::class)->store($school->id, [
        'email' => 'moderator@example.test',
        'last_name' => 'Testkonto',
        'roles' => [['name' => $role->name, 'checked' => true]],
    ]);

    $this->withHeader('Origin', config('app.url'));
    $this->postJson('/api/admin/password_unknown_step_school', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL',
        'email' => $user->email,
        'school_id' => $school->id,
    ]])->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN');
    Notification::assertNothingSent();
    $this->assertGuest('web');
    expect($user->fresh()->password)->toBeNull();

    $admin = User::factory()->create(['school_id' => $school->id])
        ->assignRole(Role::findOrCreate('admin', 'web'));
    $invitationPath = "/api/admin/users20/{$user->id}/specialist-invitation";
    confirmSensitiveAdminAction($this, $admin, ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION);
    $invitation = [
        'user_id' => $user->id,
        'token' => $this->postJson($invitationPath)->assertOk()->json('token'),
    ];
    carryAdminSessionCookie($this, $this->postJson('/api/admin/execute_logout')->assertOk());
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->assertGuest('web');

    $start = $this->postJson('/api/admin/specialist-setup/start', $invitation)
        ->assertOk()->assertJsonPath('code_sent', true);
    carryAdminSessionCookie($this, $start);
    $password = Str::password(24);
    $code = lastAdminEmailCode();
    $this->postJson('/api/admin/password_unknown_step_password', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_PASSWORD',
        'email' => $user->email,
        'school_id' => $school->id,
        'password' => $password,
        'token_2fa' => $code,
    ]])->assertUnauthorized();

    $finish = $this->postJson('/api/admin/specialist-setup/finish', $invitation + [
        'password' => $password, 'password_confirmation' => $password, 'code' => $code,
    ])->assertOk()->assertJsonPath('school_id', $school->id);
    carryAdminSessionCookie($this, $finish);
    $this->assertGuest('web');
    expect(Hash::check($password, $user->refresh()->password))->toBeTrue()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $this->postJson('/api/admin/specialist-setup/start', $invitation)->assertUnprocessable();
    $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $user->email,
        'school' => ['id' => $school->id],
        'password' => $password,
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertAuthenticatedAs($user, 'web');
});

it('changes an existing profile password with a dedicated mailbox code when two-factor login is off', function () {
    $school = School::factory()->create();
    $user = User::factory()->create([
        'school_id' => $school->id,
        'password' => Hash::make('forgotten-password'),
        'is_2fa' => false,
        'login_second_factor_enabled' => false,
    ])->assignRole(Role::findOrCreate('teacher', 'web'));
    $this->withHeader('Origin', config('app.url'));
    $loginCode = startAdminEmailLogin($this, $user);
    carryAdminSessionCookie($this, $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $user->email,
        'school_id' => $school->id,
        'token_2fa' => $loginCode,
    ]])->assertOk()->assertJsonPath('auth', true));

    $password = Str::password(24);
    $payload = ['password' => $password, 'password_repeat' => $password];
    $endpoint = '/api/admin/users/save_password_with_code';
    $this->postJson($endpoint, $payload + ['token_2fa' => $loginCode])->assertUnauthorized();
    carryAdminSessionCookie($this, $this->postJson('/api/admin/users/save_password', $payload)
        ->assertOk()->assertJsonPath('step', 'PASSWORD_ENTER_TOKEN'));
    expect(Hash::check('forgotten-password', $user->fresh()->password))->toBeTrue();
    $this->postJson($endpoint, $payload + ['token_2fa' => lastAdminEmailCode()])->assertNoContent();
    expect(Hash::check($password, $user->fresh()->password))->toBeTrue();
});

it('changes only the authenticated school account password from the profile', function () {
    $school = School::factory()->create();
    $role = Role::findOrCreate('studentstimetables_moderator', 'web');
    $currentPassword = Str::password(24);
    $user = User::factory()->create([
        'email' => 'profile-setup@example.test',
        'school_id' => $school->id,
        'password' => Hash::make($currentPassword),
        'is_2fa' => false,
    ])->assignRole($role);
    $other = User::factory()->create(['email' => $user->email, 'school_id' => School::factory()->create()->id]);
    $otherPassword = $other->password;
    $this->withHeader('Origin', config('app.url'));
    $otp = new class extends Google2FA
    {
        public int $step = 60_000_000;

        public function getTimestamp(): int
        {
            return $this->step;
        }
    };
    app()->instance(Google2FA::class, $otp);
    $secret = enrollTestAuthenticator($user);

    $code = startAdminEmailLogin($this, $user);
    $challenge = $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $user->email,
        'school_id' => $school->id,
        'token_2fa' => $code,
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR')->assertJsonPath('auth', false);
    carryAdminSessionCookie($this, $challenge);
    $this->assertGuest('web');
    $login = $this->postJson('/api/admin/two-factor-challenge', ['code' => $otp->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('auth', true);
    carryAdminSessionCookie($this, $login);
    $this->assertAuthenticatedAs($user, 'web');

    $password = Str::password(24);
    $setup = ['password' => $password, 'password_repeat' => $password];
    $this->postJson('/api/admin/users/save_password_with_code', $setup + ['token_2fa' => $code])->assertStatus(428);
    $this->postJson('/api/admin/users/save_password', $setup)->assertStatus(428);
    expect(Hash::check($currentPassword, $user->fresh()->password))->toBeTrue();

    $otp->step += 3;
    $proof = $this->postJson('/api/admin/users/confirm-security', [
        'purpose' => ProfileSecurityConfirmation::PASSWORD,
        'password' => $currentPassword,
        'code' => $otp->getCurrentOtp($secret),
    ])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $proof);
    $changed = $this->postJson('/api/admin/users/save_password', $setup)
        ->assertOk()->assertJsonPath('step', 'PASSWORD_CHANGED');
    carryAdminSessionCookie($this, $changed);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->assertGuest('web');

    $challenge = $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $user->email,
        'school' => ['id' => $school->id],
        'password' => $password,
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $this->assertGuest('web');
    $otp->step += 3;
    $this->postJson('/api/admin/two-factor-challenge', ['code' => $otp->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('auth', true);
    $this->assertAuthenticatedAs($user, 'web');
    expect($other->refresh()->password)->toBe($otherPassword);
});

<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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

    $login($established)->assertOk();
    $this->assertAuthenticatedAs($established, 'web');
})->with([
    'admin shell' => ['admin', 'studentstimetables_moderator'],
    'homepage' => ['homepage', 'user'],
    'teaching' => ['teaching', 'student'],
    'timetable' => ['timetable', 'studentstimetables_user'],
    'restaurant' => ['restaurant', 'lunch_user'],
]);

it('requires a separate confirmed password change after a timetable moderator signs in by email', function () {
    $school = School::factory()->create();
    $role = Role::findOrCreate('studentstimetables_moderator', 'web');
    $user = app(UserService::class)->store($school->id, [
        'email' => 'moderator@example.test',
        'last_name' => 'Testkonto',
        'roles' => [['name' => $role->name, 'checked' => true]],
    ]);

    $loginCode = startAdminEmailLogin($this, $user);
    $this->assertGuest('web');
    $password = Str::password(24);
    $legacyRequest = [
        'step' => 'PASSWORD_UNKNOWN_ENTER_PASSWORD',
        'email' => $user->email,
        'school_id' => $school->id,
        'password' => $password,
    ];
    $this->postJson('/api/admin/password_unknown_step_password', ['data' => $legacyRequest + ['token_2fa' => $loginCode]])
        ->assertUnauthorized();

    $login = $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $user->email,
        'school_id' => $school->id,
        'token_2fa' => $loginCode,
    ]])->assertOk()->assertJsonPath('auth', true);
    carryAdminSessionCookie($this, $login);
    $this->assertAuthenticatedAs($user, 'web');
    expect($user->refresh()->password)->toBeNull();

    $setup = ['password' => $password, 'password_repeat' => $password];
    $this->postJson('/api/admin/users/save_password', $setup)->assertOk();
    $changeCode = lastAdminEmailCode();
    $this->postJson('/api/admin/password_unknown_step_password', ['data' => $legacyRequest + ['token_2fa' => $changeCode]])
        ->assertOk()->assertExactJson(['step' => 'PASSWORD_UNKNOWN_FINISHED']);
    expect(Hash::check($password, $user->refresh()->password))->toBeTrue();
    $this->postJson('/api/admin/password_unknown_step_password', ['data' => $legacyRequest + ['token_2fa' => $changeCode]])
        ->assertStatus(428);
});

it('changes only the authenticated school account password from the profile', function () {
    $school = School::factory()->create();
    $role = Role::findOrCreate('studentstimetables_moderator', 'web');
    $user = app(UserService::class)->store($school->id, [
        'email' => 'profile-setup@example.test',
        'last_name' => 'Testverwaltung',
        'roles' => [['name' => $role->name, 'checked' => true]],
    ]);
    $other = User::factory()->create(['email' => $user->email, 'school_id' => School::factory()->create()->id]);
    $otherPassword = $other->password;
    $code = startAdminEmailLogin($this, $user);
    $login = $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $user->email,
        'school_id' => $school->id,
        'token_2fa' => $code,
    ]])->assertOk()->assertJsonPath('auth', true);
    carryAdminSessionCookie($this, $login);
    $this->assertAuthenticatedAs($user, 'web');
    expect($user->refresh()->password)->toBeNull();

    $password = Str::password(24);
    $setup = ['password' => $password, 'password_repeat' => $password];
    $this->postJson('/api/admin/users/save_password', $setup)
        ->assertOk()->assertJsonPath('step', 'PASSWORD_ENTER_TOKEN');
    $changeCode = lastAdminEmailCode();
    $different = Str::password(24);
    $this->postJson('/api/admin/users/save_password_with_code', [
        'password' => $different, 'password_repeat' => $different, 'token_2fa' => $changeCode,
    ])->assertUnauthorized();
    $this->postJson('/api/admin/users/save_password_with_code', $setup + ['token_2fa' => $changeCode])->assertNoContent();

    $this->postJson('/api/admin/execute_logout')->assertOk();
    $this->assertGuest('web');
    $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $user->email,
        'school' => ['id' => $school->id],
        'password' => $password,
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertAuthenticatedAs($user, 'web');
    expect($other->refresh()->password)->toBe($otherPassword);
});

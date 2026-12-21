<?php

/**
 * AdminController Tests
 *
 * These tests cover the core functionality of the AdminController including:
 * - Configuration endpoint
 * - Login flow
 * - Logout functionality
 * - Role management
 *
 * Note: Some registration and password reset flows require mocking due to
 * database constraints in the test environment.
 */

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\AdminEmailCodes;
use App\Services\HopperAuthentication;
use App\Services\TeacherListService;
use App\Support\HomeVersionLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Create test school and schoolyear
    $this->school = School::factory()->create([
        'long_name' => 'Test School',
        'short_name' => 'TS',
        'logo' => 'test-logo.png',
        'is_selectable' => true,
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    // Create roles
    collect([
        'admin',
        'super_admin',
        'register_admin',
        'teaching_admin',
        'materials_admin',
        'materials_moderator',
        'teacher',
        'studentstimetables_moderator',
        'lunch_admin',
    ])->each(fn (string $roleName): Role => Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']));

    // Create test user
    $this->user = User::factory()->create([
        'email' => 'test@example.com',
        'first_name' => 'John',
        'last_name' => 'Doe',
        'password' => Hash::make('password123'),
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'confirmed_at' => now(),
        'email_verified_at' => now(),
        'is_active' => true,
    ]);

    // Assign role to user
    $this->user->assignRole('admin');
});

test('new teachers choose their login method after mailbox and school approval', function (bool $useAuthenticator) {
    Notification::fake();
    $teacher = Teacher::create([
        'school_id' => $this->school->id,
        'short' => 'T1',
        'first_name' => 'Test',
        'last_name' => 'Teacher',
        'email' => 'new-teacher@example.test',
    ]);

    $this->withHeader('Origin', config('app.url'));
    $select = $this->postJson('/api/admin/new_teacher_step_email', ['step' => 'NEW_TEACHER', 'email' => $teacher->email])
        ->assertOk()->assertJsonPath('step', 'NEW_TEACHER_SELECT_SCHOOL')->assertJsonMissingPath('school_id');
    Notification::assertNothingSent();
    carryAdminSessionCookie($this, $select);
    $start = $this->postJson('/api/admin/new_teacher_step_school', [
        'step' => 'NEW_TEACHER_SELECT_SCHOOL', 'school_id' => $teacher->school_id, 'email' => $teacher->email,
    ])->assertOk()->assertJsonPath('step', 'NEW_TEACHER_INPUT_CODE')->assertJsonMissingPath('school');

    $payload = [
        'step' => 'NEW_TEACHER_INPUT_CODE',
        'school_id' => $teacher->school_id,
        'email' => $teacher->email,
        'token' => lastAdminEmailCode(),
    ];
    confirmImpersonationMfaForTests($this->user);
    $activation = app(TeacherListService::class)->issueActivationCode($teacher, $this->user);
    $this->withUnencryptedCookie(config('session.cookie'), bin2hex(random_bytes(20)));
    $this->postJson('/api/admin/new_teacher_step_code', $payload + ['activation_code' => $activation])
        ->assertOk()->assertJsonPath('step', 'NEW_TEACHER_TOKEN_WRONG')->assertJsonMissingPath('token');
    $this->assertDatabaseMissing('users', ['email' => $teacher->email]);

    carryAdminSessionCookie($this, $start);
    $setup = $this->postJson('/api/admin/new_teacher_step_code', $payload)
        ->assertOk()->assertJsonPath('step', 'NEW_TEACHER_TOKEN_WRONG');
    carryAdminSessionCookie($this, $setup);
    if (! $useAuthenticator) {
        $password = 'New-teacher-example-password-2026!';
        $this->postJson('/api/admin/new_teacher_step_code', $payload + ['activation_code' => $activation, 'password' => $password])
            ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS')->assertJsonMissingPath('password');
        $account = User::where('school_id', $teacher->school_id)->where('email', $teacher->email)->firstOrFail();
        $this->assertAuthenticatedAs($account, 'web');
        expect($account->hasRole('teacher'))->toBeTrue()
            ->and(Hash::check($password, $account->getAuthPassword()))->toBeTrue()
            ->and($account->login_second_factor_enabled)->toBeFalse();

        return;
    }
    $setup = $this->postJson('/api/admin/new_teacher_step_code', $payload + ['activation_code' => $activation])
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENROLL_AUTHENTICATOR')->assertJsonMissingPath('token');
    $this->assertDatabaseMissing('users', ['email' => $teacher->email]);
    $this->assertGuest('web');
    carryAdminSessionCookie($this, $setup);
    $code = (new Google2FA)->getCurrentOtp($setup->json('manual_key'));
    $this->postJson('/api/admin/authenticator-enrollment', ['code' => $code, 'teacher_enrollment' => true])
        ->assertOk()->assertJsonStructure(['recovery_codes']);
    $user = User::where('school_id', $this->school->id)->where('email', $teacher->email)->firstOrFail();
    expect($user->hasRole('teacher'))->toBeTrue()
        ->and($user->hasCurrentMailboxProof())->toBeTrue()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeTrue();
    $this->assertAuthenticatedAs($user, 'web');
})->with(['password' => false, 'authenticator' => true]);

test('only a same-school administrator with recent MFA can issue a teacher activation code', function () {
    $teacher = Teacher::create(['school_id' => $this->school->id, 'short' => 'T2',
        'last_name' => 'Synthetic', 'email' => 'activation@example.test']);
    $other = Teacher::create(['school_id' => School::factory()->create()->id, 'short' => 'T3',
        'last_name' => 'Synthetic', 'email' => 'foreign-activation@example.test']);
    $url = "/api/admin/teachers_list/{$teacher->id}/activation-code";
    $this->postJson($url)->assertUnauthorized();
    $this->withHeader('Origin', config('app.url'))->actingAs($this->user, 'sanctum')->actingAs($this->user, 'web');
    $this->postJson($url)->assertStatus(428);

    confirmImpersonationMfaForTests($this->user);
    $this->postJson("/api/admin/teachers_list/{$other->id}/activation-code")->assertNotFound();
    $this->postJson($url)->assertOk()->assertJsonStructure(['activation_code']);
});

test('public teacher setup gives the same school options and code responses for listed and unlisted addresses', function () {
    Notification::fake();
    $hiddenSchool = School::factory()->create(['is_selectable' => false]);
    $known = 'listed-teacher@example.test';
    $unknown = 'unknown-teacher@example.test';
    Teacher::create(['school_id' => $hiddenSchool->id, 'short' => 'T2', 'last_name' => 'Teacher', 'email' => $known]);

    $offers = [];
    foreach ([$known, $unknown] as $email) {
        $offers[] = $this->postJson('/api/admin/new_teacher_step_email', ['step' => 'NEW_TEACHER', 'email' => $email])
            ->assertOk()->assertJsonPath('step', 'NEW_TEACHER_SELECT_SCHOOL')->assertJsonMissingPath('school_id')
            ->assertJsonMissing(['id' => $hiddenSchool->id])->json('schools');
    }
    expect($offers[0])->toBe($offers[1]);
    Notification::assertNothingSent();

    $choose = '/api/admin/new_teacher_step_school';
    foreach ([$known, $unknown] as $email) {
        $selection = ['school_id' => $hiddenSchool->id, 'email' => $email];
        $this->postJson($choose, $selection + ['step' => 'NEW_TEACHER_SELECT_SCHOOL'])
            ->assertOk()->assertExactJson($selection + ['step' => 'NEW_TEACHER_INPUT_CODE']);
        $this->postJson('/api/admin/new_teacher_step_code', $selection + ['step' => 'NEW_TEACHER_INPUT_CODE', 'token' => '000000'])
            ->assertOk()->assertExactJson($selection + ['step' => 'NEW_TEACHER_TOKEN_WRONG']);
    }

    Notification::assertSentOnDemandTimes(StandardEmail::class, 1);
    $this->assertGuest('web');
});

test('only an active teacher roster entry can receive and redeem an enrollment code', function () {
    Notification::fake();
    $teacher = Teacher::create([
        'school_id' => $this->school->id, 'short' => 'T3', 'last_name' => 'Test',
        'email' => 'inactive-roster@example.test', 'is_active' => false,
    ]);
    $this->withHeader('Origin', config('app.url'));
    $selection = ['school_id' => $teacher->school_id, 'email' => $teacher->email];
    $choose = '/api/admin/new_teacher_step_school';
    $selectionInput = $selection + ['step' => 'NEW_TEACHER_SELECT_SCHOOL'];

    $start = $this->postJson($choose, $selectionInput)->assertOk()
        ->assertExactJson($selection + ['step' => 'NEW_TEACHER_INPUT_CODE']);
    Notification::assertNothingSent();

    $teacher->update(['is_active' => true]);
    carryAdminSessionCookie($this, $start);
    $start = $this->postJson($choose, $selectionInput)->assertOk();
    Notification::assertSentOnDemandTimes(StandardEmail::class, 1);

    $teacher->update(['is_active' => false]);
    carryAdminSessionCookie($this, $start);
    $this->postJson('/api/admin/new_teacher_step_code', $selection + ['step' => 'NEW_TEACHER_INPUT_CODE', 'token' => lastAdminEmailCode()])
        ->assertOk()->assertExactJson($selection + ['step' => 'NEW_TEACHER_TOKEN_WRONG']);
    $this->assertDatabaseMissing('users', ['email' => $teacher->email]);
    $this->assertGuest('web');
});

// Config Tests
test('config returns json response with app configuration', function () {
    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'logo',
            'copyright',
            'title',
            'company',
            'version',
            'timeout',
            'is_auth',
            'user',
            'selected_school',
            'selected_schoolyear',
            'schoolwide_active_schoolyear',
            'selected_register',
            'menu',
            'capabilities',
            'roles',
            'health',
        ]);
});

test('config returns correct app information', function () {
    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJson([
            'title' => 'SchoolTool',
            'company' => 'ITStudio Dipl.-Ing. Günther Kron',
            'is_auth' => false,
        ]);
});

test('config returns user data when authenticated', function () {
    $this->actingAs($this->user);

    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJson([
            'is_auth' => true,
        ])
        ->assertJsonStructure([
            'user' => ['id', 'email', 'first_name', 'last_name'],
        ]);
});

test('home version follows the configured release even when helpers are available', function () {
    $this->user->syncRoles(['super_admin']);
    config(['schooltool.version' => '3.54.4']);

    $this->actingAs($this->user)
        ->getJson('/api/admin/config')
        ->assertOk()
        ->assertJsonPath('capabilities.helpers', true)
        ->assertJsonPath('version', '3.54.4')
        ->assertJsonPath('home_version', HomeVersionLabel::forProject(base_path(), '3.54.4'));
});

test('authenticated config returns the schoolwide active schoolyear separately from the selected schoolyear', function () {
    $schoolwideActiveSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => 'Schuljahr 2026/27',
        'concerns' => '2026/27',
    ]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'active_schoolyear_id' => $schoolwideActiveSchoolyear->id,
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/admin/config')
        ->assertSuccessful()
        ->assertJsonPath('selected_schoolyear.id', $this->schoolyear->id)
        ->assertJsonPath('schoolwide_active_schoolyear.id', $schoolwideActiveSchoolyear->id)
        ->assertJsonPath('schoolwide_active_schoolyear.name', 'Schuljahr 2026/27')
        ->assertJsonPath('schoolwide_active_schoolyear.concerns', '2026/27');
});

test('authenticated config does not expose a schoolwide schoolyear from another school', function () {
    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $otherSchool->id,
    ]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'active_schoolyear_id' => $otherSchoolyear->id,
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/admin/config')
        ->assertSuccessful()
        ->assertJsonPath('schoolwide_active_schoolyear', null);
});

test('authenticated config excludes environment versions by default', function () {
    $this->actingAs($this->user)
        ->getJson('/api/admin/config')
        ->assertSuccessful()
        ->assertJsonMissingPath('environment_versions');
});

test('authenticated config can include environment versions', function () {
    Cache::forget('admin.environment_versions.v13');
    config()->set('schooltool.environment_versions', [
        'composer' => '2.8.12',
        'npm' => '10.9.2',
        'node' => 'v22.16.0',
    ]);
    Process::fake();
    $this->actingAs($this->user);

    $this->getJson('/api/admin/config?include_environment_versions=1')
        ->assertSuccessful()
        ->assertJsonPath('environment_versions.app', config('schooltool.version', 'x.x.x'))
        ->assertJsonPath('environment_versions.laravel', app()->version())
        ->assertJsonPath('environment_versions.php', PHP_VERSION)
        ->assertJsonPath('environment_versions.composer', '2.8.12')
        ->assertJsonPath('environment_versions.npm', '10.9.2')
        ->assertJsonPath('environment_versions.node', 'v22.16.0')
        ->assertJsonPath('environment_versions.about.environment.environment', app()->environment())
        ->assertJsonPath('environment_versions.about.environment.debug_mode', (bool) config('app.debug'))
        ->assertJsonPath('environment_versions.about.environment.maintenance_mode', false)
        ->assertJsonPath('environment_versions.about.environment.timezone', config('app.timezone'))
        ->assertJsonPath('environment_versions.about.environment.locale', config('app.locale'))
        ->assertJsonPath('environment_versions.about.drivers.database', config('database.default'))
        ->assertJsonPath('environment_versions.about.drivers.queue', config('queue.default'))
        ->assertJsonMissingPath('environment_versions.about.storage')
        ->assertJsonStructure([
            'environment_versions' => [
                'app',
                'laravel',
                'php',
                'composer',
                'npm',
                'node',
                'vue',
                'vuetify',
                'vite',
                'about' => [
                    'packages' => [
                        'pulse',
                        'livewire',
                        'permissions',
                    ],
                    'environment' => [
                        'environment',
                        'debug_mode',
                        'url',
                        'maintenance_mode',
                        'timezone',
                        'locale',
                    ],
                    'cache' => [
                        'config',
                        'events',
                        'routes',
                        'views',
                    ],
                    'drivers' => [
                        'broadcasting',
                        'cache',
                        'database',
                        'logs',
                        'mail',
                        'queue',
                        'scout',
                        'session',
                    ],
                ],
            ],
        ]);

    Process::assertNothingRan();
});

test('authenticated config uses versions recorded during deployment without executing processes', function () {
    Cache::forget('admin.environment_versions.v13');
    config()->set('schooltool.environment_versions', [
        'composer' => null,
        'npm' => null,
        'node' => null,
    ]);
    Process::fake();

    $snapshotPath = storage_path('framework/environment-versions.json');
    $previousSnapshot = is_file($snapshotPath) ? file_get_contents($snapshotPath) : false;
    file_put_contents($snapshotPath, json_encode([
        'composer' => '2.10.0',
        'npm' => '11.17.0',
        'node' => 'v24.19.0',
    ], JSON_THROW_ON_ERROR));

    $this->actingAs($this->user);

    try {
        $this->getJson('/api/admin/config?include_environment_versions=1')
            ->assertSuccessful()
            ->assertJsonPath('environment_versions.composer', '2.10.0')
            ->assertJsonPath('environment_versions.npm', '11.17.0')
            ->assertJsonPath('environment_versions.node', 'v24.19.0');
    } finally {
        if ($previousSnapshot === false && is_file($snapshotPath)) {
            unlink($snapshotPath);
        }

        if ($previousSnapshot !== false) {
            file_put_contents($snapshotPath, $previousSnapshot);
        }
    }

    Process::assertNothingRan();
});

test('authenticated config handles a missing deployment version snapshot', function () {
    Cache::forget('admin.environment_versions.v13');
    config()->set('schooltool.environment_versions', [
        'composer' => null,
        'npm' => null,
        'node' => null,
    ]);

    $snapshotPath = storage_path('framework/environment-versions.json');
    $previousSnapshot = is_file($snapshotPath) ? file_get_contents($snapshotPath) : false;

    if (is_file($snapshotPath)) {
        unlink($snapshotPath);
    }

    $this->actingAs($this->user);

    try {
        $this->getJson('/api/admin/config?include_environment_versions=1')
            ->assertSuccessful()
            ->assertJsonPath('environment_versions.composer', null)
            ->assertJsonPath('environment_versions.npm', null)
            ->assertJsonPath('environment_versions.node', null);
    } finally {
        if ($previousSnapshot !== false) {
            file_put_contents($snapshotPath, $previousSnapshot);
        }
    }
});

test('non-admin config cannot include environment diagnostics', function () {
    $this->user->syncRoles(['teacher']);

    $this->actingAs($this->user)
        ->getJson('/api/admin/config?include_environment_versions=1')
        ->assertSuccessful()
        ->assertJsonMissingPath('environment_versions');
});

test('config can include selected school infos for admin home screen', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($this->user)
        ->getJson('/api/admin/config?include_school_infos=1')
        ->assertSuccessful()
        ->assertJsonPath('is_auth', true)
        ->assertJsonStructure([
            'school_infos' => [
                'licences',
                'admins',
                'teachers',
            ],
        ]);

    $selectedSchoolLookups = collect(DB::getQueryLog())
        ->pluck('query')
        ->map(fn (string $query): string => strtolower($query))
        ->filter(fn (string $query): bool => (str_contains($query, 'from "schools"') || str_contains($query, 'from `schools`'))
            && str_contains($query, 'limit 1'));

    $emptyLicenceAssignmentLookups = collect(DB::getQueryLog())
        ->pluck('query')
        ->map(fn (string $query): string => strtolower($query))
        ->filter(fn (string $query): bool => str_contains($query, 'from "school_user_licences"')
            || str_contains($query, 'from `school_user_licences`'));

    expect($selectedSchoolLookups)->toHaveCount(0)
        ->and($emptyLicenceAssignmentLookups)->toHaveCount(0);
});

test('authenticated config resolves dashboard licences with a bulk query', function () {
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'register_visible_admin' => true,
        'teaching_visible_admin' => true,
        'materials_visible_admin' => true,
        'restaurant_visible_admin' => true,
        'aba_visible_admin' => true,
        'students_timetables_visible_admin' => true,
    ]);

    collect([
        'Anmeldetool',
        'Lehrertool',
        'Materialientool',
        'Restaurant',
        'StudentsTimetables',
        'ABA',
    ])->each(function (string $licenceName): void {
        $licence = Licence::firstOrCreate(
            ['name' => $licenceName],
            ['long_name' => $licenceName]
        );

        $this->school->licences()->syncWithoutDetaching([
            $licence->id => ['valid_until' => now()->addYear()->toDateString()],
        ]);
    });

    $this->user->assignRole([
        Role::firstOrCreate(['name' => 'register_admin', 'guard_name' => 'web']),
        Role::firstOrCreate(['name' => 'teaching_admin', 'guard_name' => 'web']),
        Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']),
        Role::firstOrCreate(['name' => 'lunch_admin', 'guard_name' => 'web']),
        Role::firstOrCreate(['name' => 'studentstimetables_admin', 'guard_name' => 'web']),
        Role::firstOrCreate(['name' => 'aba_teacher', 'guard_name' => 'web']),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($this->user)
        ->getJson('/api/admin/config')
        ->assertSuccessful()
        ->assertJsonPath('is_auth', true);

    $queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->map(fn (string $query): string => strtolower($query));

    $licenceQueries = $queries->filter(fn (string $query): bool => str_contains($query, 'from "licences"') || str_contains($query, 'from `licences`'));
    $singleLicenceLookupQueries = $licenceQueries->filter(fn (string $query): bool => str_contains($query, '"name" =') || str_contains($query, '`name` ='));

    expect($singleLicenceLookupQueries)->toHaveCount(0)
        ->and($licenceQueries->contains(fn (string $query): bool => str_contains($query, '"name" in') || str_contains($query, '`name` in')))->toBeTrue();
});

test('config returns selected school when user has one', function () {
    $this->school->update([
        'color' => '#336699',
    ]);
    $this->user->use_school_color_for_admin_ui = false;
    $this->user->save();

    $this->actingAs($this->user);

    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'selected_school' => ['id', 'long_name', 'color'],
            'user' => ['use_school_color_for_admin_ui'],
        ])
        ->assertJsonPath('selected_school.color', '#336699')
        ->assertJsonPath('user.use_school_color_for_admin_ui', false);
});

test('config returns empty menu for unauthenticated user', function () {
    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJson([
            'menu' => [],
            'roles' => [],
            'capabilities' => [
                'home' => false,
                'profile' => false,
                'users' => false,
                'user_roles' => false,
                'super_admin' => false,
                'register_system' => false,
                'teaching' => false,
                'materials_v2' => false,
                'groups' => false,
                'restaurant' => false,
                'aba' => false,
            ],
        ]);
});

test('config includes health check data', function () {
    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJsonPath('health.queue_working', true);
});

// Login Tests
test('login step email offers the public school directory without account information', function () {
    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_EMAIL',
            'email' => $this->user->email,
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_email', $data);

    $response->assertStatus(200)
        ->assertJsonStructure([
            'step', 'schools' => [['id', 'long_name']],
        ])->assertJsonPath('step', 'LOGIN_SELECT_SCHOOL')
        ->assertJsonMissingPath('users_count')->assertJsonMissingPath('school_id');
});

test('login step email gives the same school directory for an unknown email', function () {
    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_EMAIL',
            'email' => 'nonexistent@example.com',
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_email', $data);

    $response->assertOk()->assertJsonPath('step', 'LOGIN_SELECT_SCHOOL');
    $known = $this->postJson('/api/admin/login_step_email', ['data' => [
        'step' => 'LOGIN_ENTER_EMAIL', 'email' => $this->user->email,
    ]])->assertOk();
    expect($response->json('schools'))->toBe($known->json('schools'));
});

test('login does not disclose an inactive admin during the public email step', function () {
    $this->user->forceFill(['is_active' => false])->save();

    $this->postJson('/api/admin/login_step_email', [
        'data' => [
            'step' => 'LOGIN_ENTER_EMAIL',
            'email' => $this->user->email,
        ],
    ])->assertOk()->assertJsonPath('step', 'LOGIN_SELECT_SCHOOL')->assertJsonMissingPath('users_count');
    $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD', 'email' => $this->user->email,
        'school' => ['id' => $this->school->id], 'password' => 'password123',
    ]])->assertUnauthorized()->assertJsonPath('message', 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    $this->assertGuest('web');
});

test('code login starts uniformly for known, inactive and unknown accounts', function () {
    Notification::fake();
    $this->user->syncRoles(['studentstimetables_moderator']);
    enrollTestAuthenticator($this->user);
    $known = ['step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL', 'school_id' => $this->school->id, 'email' => $this->user->email];
    $unknown = [...$known, 'email' => 'missing@example.test'];
    $start = '/api/admin/password_unknown_step_school';
    $this->postJson($start, ['data' => $unknown])->assertOk()->assertExactJson([...$unknown, 'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN']);
    Notification::assertNothingSent();
    $this->postJson($start, ['data' => $known])->assertOk()->assertExactJson([...$known, 'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN']);
    expect(lastAdminEmailCode())->toHaveLength(6);
    $this->user->forceFill(['is_active' => false])->save();
    $this->postJson($start, ['data' => $known])->assertOk()->assertExactJson([...$known, 'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN']);

    foreach ([$known, $unknown] as $entry) {
        $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
            ...$entry, 'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN', 'token_2fa' => '000000',
        ]])->assertUnauthorized()->assertExactJson(['message' => 'Token falsch oder abgelaufen']);
    }
});

test('login step 2 authenticates user with correct credentials', function () {
    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'password123',
            'remember' => true,
            'school' => [
                'id' => $this->school->id,
            ],
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_2', $data);

    $response->assertStatus(200)
        ->assertJsonStructure(['step']);
});

test('login step 2 rejects incorrect password', function () {
    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'wrongpassword',
            'school' => [
                'id' => $this->school->id,
            ],
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_2', $data);

    $response->assertStatus(401);
});

test('login step 2 rejects a same-school super admin password for a different account with MFA', function () {
    Notification::fake();

    $superAdmin = User::factory()->create([
        'email' => 'super-admin@example.com',
        'password' => Hash::make('super-admin-password'),
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'confirmed_at' => now(),
        'email_verified_at' => now(),
        'is_active' => true,
    ]);
    $superAdmin->assignRole('super_admin');

    $this->user->forceFill([
        'login_second_factor_enabled' => true, 'is_2fa' => true,
        'email_2fa' => 'target-second-factor@example.com',
        'token_2fa' => null,
    ])->save();

    $this->postJson('/api/admin/login_step_2', [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'super-admin-password',
            'remember' => false,
            'school' => [
                'id' => $this->school->id,
                'long_name' => $this->school->long_name,
            ],
        ],
    ])
        ->assertUnauthorized()
        ->assertJsonMissingPath('password');

    $this->assertGuest();
    expect($this->user->refresh()->token_2fa)->toBeNull();
    Notification::assertNothingSent();
});

test('login step 2 handles 2fa enabled users', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    enrollTestAuthenticator($this->user);

    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'password123',
            'remember' => true,
            'school' => [
                'id' => $this->school->id,
                'long_name' => $this->school->long_name,
            ],
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_2', $data);

    $response->assertStatus(200)
        ->assertJson([
            'step' => 'LOGIN_ENTER_TWO_FACTOR',
        ]);
});

test('login step 2 keeps remember token empty when remember is false', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    enrollTestAuthenticator($this->user);
    $this->user->remember_token = null;
    $this->user->save();
    $this->user->refresh();

    expect($this->user->remember_token)->toBeNull();

    $data = [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'password123',
            'remember' => false,
            'school' => [
                'id' => $this->school->id,
            ],
        ],
    ];

    $response = $this->postJson('/api/admin/login_step_2', $data);

    $response->assertStatus(200)
        ->assertJson([
            'step' => 'LOGIN_ENTER_TWO_FACTOR',
        ]);

    $this->user->refresh();
    expect($this->user->remember_token)->toBeNull();
});

test('allows an active specialist to sign in with a valid password when no optional factor is enabled', function (string $role) {
    Notification::fake();
    $account = User::factory()->create([
        'email' => 'specialist@example.test',
        'password' => Hash::make('password123'),
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'confirmed_at' => now(),
        'email_verified_at' => null,
        'is_active' => true,
    ])->assignRole($role);
    $this->withHeader('Origin', config('app.url'));

    $identity = ['step' => 'LOGIN_ENTER_PASSWORD', 'email' => $account->email, 'school' => ['id' => $this->school->id]];
    $this->postJson('/api/admin/login_step_2', ['data' => $identity])->assertUnprocessable();
    $this->postJson('/api/admin/login_step_2', ['data' => $identity + ['password' => 'wrong-password']])->assertUnauthorized();
    $this->postJson('/api/admin/password_unknown_step_school', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL', 'email' => $account->email, 'school_id' => $this->school->id,
    ]])->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN');
    $this->assertGuest('web');
    Notification::assertSentOnDemand(StandardEmail::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $account->email);

    $login = $this->postJson('/api/admin/login_step_2', ['data' => $identity + ['password' => 'password123', 'remember' => true]])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS')->assertJsonMissingPath('password');
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
    $this->assertAuthenticatedAs($account, 'web');
    expect($account->fresh()->remember_token)->toBeNull();
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'password', 'password' => 'password123'])->assertStatus(428);

    $account->assignRole('teacher');
    Auth::forgetGuards();
    $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
})->with(['register_admin', 'lunch_admin']);

test('accepts the own password for administrative roles including mixed roles', function (array $roles) {
    Notification::fake();
    $account = $this->user->syncRoles(array_map(fn (string $role): Role => Role::findOrCreate($role, 'web'), $roles));
    $this->withHeader('Origin', config('app.url'));
    $identity = ['step' => 'LOGIN_ENTER_PASSWORD', 'email' => $account->email, 'school' => ['id' => $this->school->id]];

    $this->postJson('/api/admin/login_step_2', ['data' => $identity + ['password' => 'wrong-password']])->assertUnauthorized();
    $this->postJson('/api/admin/password_unknown_step_school', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL', 'email' => $account->email, 'school_id' => $this->school->id,
    ]])->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN');
    $this->assertGuest('web');
    Notification::assertSentOnDemand(StandardEmail::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $account->email);

    $payload = ['data' => $identity + ['password' => 'password123']];
    $login = $this->postJson('/api/admin/login_step_2', $payload)->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
    $this->assertAuthenticatedAs($account, 'web');
    $this->postJson('/api/admin/users/confirm-security', ['purpose' => 'password', 'password' => 'password123'])->assertStatus(428);

    Notification::assertCount(1);
})->with([
    'school administrator' => [['admin']],
    'super administrator' => [['super_admin']],
    'teaching administrator' => [['teaching_admin']],
    'materials administrator' => [['materials_admin']],
    'timetable administrator' => [['studentstimetables_admin']],
    'teacher with administrator role' => [['teacher', 'admin']],
    'timetable moderator with administrator role' => [['studentstimetables_moderator', 'admin']],
    'multiple administration roles' => [['admin', 'studentstimetables_admin', 'lunch_user']],
]);

test('accepts the own password for teacher and moderator roles in the Admin entry point', function (array $roles) {
    Notification::fake();
    $this->user->syncRoles(array_map(fn (string $role): Role => Role::findOrCreate($role, 'web'), $roles));
    $this->withHeader('Origin', config('app.url'));

    $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD', 'email' => $this->user->email,
        'school' => ['id' => $this->school->id], 'password' => 'password123',
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertAuthenticatedAs($this->user, 'web');
})->with([
    'teacher' => [['teacher']],
    'tutoring administrator' => [['tutoring_admin']],
    'materials moderator' => [['materials_moderator']],
    'timetable moderator' => [['studentstimetables_moderator']],
]);

test('keeps the enrolled authenticator or legacy email factor for admin password logins', function (string $role, bool $authenticator) {
    Notification::fake();
    $account = User::factory()->create([
        'email' => 'specialist-factor@example.test',
        'password' => Hash::make('password123'),
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'login_second_factor_enabled' => true,
        'is_2fa' => ! $authenticator,
        'email_2fa' => $authenticator ? null : 'factor@example.test',
    ])->assignRole($role);
    $secret = $authenticator ? enrollTestAuthenticator($account) : null;
    $this->withHeader('Origin', config('app.url'));

    $payload = ['email' => $account->email, 'password' => 'password123', 'school' => ['id' => $this->school->id]];
    $challenge = $this->postJson('/api/admin/login_step_2', ['data' => $payload + ['step' => 'LOGIN_ENTER_PASSWORD']])
        ->assertOk()->assertJsonPath('step', $authenticator ? 'LOGIN_ENTER_TWO_FACTOR' : 'LOGIN_ENTER_TOKEN')
        ->assertJsonMissingPath('authenticator_enrollment');
    carryAdminSessionCookie($this, $challenge);
    $this->assertGuest('web');
    $login = $authenticator
        ? $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        : $this->postJson('/api/admin/login_step_3', ['data' => $payload + ['step' => 'LOGIN_ENTER_TOKEN', 'token_2fa' => lastAdminEmailCode()]]);
    carryAdminSessionCookie($this, $login->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    Auth::forgetGuards();
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
    $this->assertAuthenticatedAs($account, 'web');
})->with([
    'registration with an authenticator' => ['register_admin', true],
    'restaurant with an authenticator' => ['lunch_admin', true],
    'registration with email MFA' => ['register_admin', false],
    'restaurant with email MFA' => ['lunch_admin', false],
    'school administrator with an authenticator' => ['admin', true],
    'school administrator with email MFA' => ['admin', false],
]);

test('login allows students timetables admin and moderator roles', function (string $roleName) {
    Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);

    $user = User::factory()->create([
        'email' => "{$roleName}@example.com",
        'password' => Hash::make('password123'),
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'confirmed_at' => now(),
        'email_verified_at' => now(),
        'is_active' => true,
    ]);
    $user->assignRole($roleName);

    $this->postJson('/api/admin/login_step_email', [
        'data' => [
            'step' => 'LOGIN_ENTER_EMAIL',
            'email' => $user->email,
        ],
    ])
        ->assertSuccessful()
        ->assertJson([
            'step' => 'LOGIN_SELECT_SCHOOL',
        ]);

    $this->postJson('/api/admin/login_step_2', [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $user->email,
            'password' => 'password123',
            'remember' => false,
            'school' => [
                'id' => $this->school->id,
            ],
        ],
    ])
        ->assertSuccessful()
        ->assertJson([
            'step' => 'LOGIN_SUCCESS',
        ]);
})->with([
    'studentstimetables_admin',
    'studentstimetables_moderator',
]);

test('a timetable moderator cannot use a remember cookie after authenticator sign-in', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    $secret = enrollTestAuthenticator($this->user);
    $this->withHeader('Origin', config('app.url'));
    $this->user->forceFill(['remember_token' => 'previous-remember-token'])->save();

    $step2Data = [
        'data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->user->email,
            'password' => 'password123',
            'remember' => true,
            'school' => [
                'id' => $this->school->id,
                'long_name' => $this->school->long_name,
            ],
        ],
    ];

    $step2Response = $this->postJson('/api/admin/login_step_2', $step2Data);
    $step2Response->assertStatus(200)
        ->assertJson([
            'step' => 'LOGIN_ENTER_TWO_FACTOR',
        ]);

    carryAdminSessionCookie($this, $step2Response);
    $this->assertGuest('web');
    $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()
        ->assertJson([
            'step' => 'LOGIN_SUCCESS',
            'auth' => true,
        ]);

    $this->assertAuthenticatedAs($this->user, 'web');
    expect($this->user->refresh()->remember_token)->toBeNull();
});

// Logout Tests
test('execute logout logs out authenticated user', function () {
    $this->actingAs($this->user);

    expect(Auth::check())->toBeTrue();

    $response = $this->postJson('/api/admin/execute_logout');

    $response->assertStatus(200)
        ->assertJson([
            'is_auth' => false,
        ]);
});

test('execute logout works for unauthenticated user', function () {
    $response = $this->postJson('/api/admin/execute_logout');

    $response->assertStatus(200)
        ->assertJson([
            'is_auth' => false,
        ]);
});

test('execute logout returns config data', function () {
    $this->actingAs($this->user);

    $response = $this->postJson('/api/admin/execute_logout');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'logo',
            'copyright',
            'title',
            'is_auth',
            'menu',
        ]);
});

// Load Roles Tests
test('load roles returns roles for super admin', function () {
    if (! Role::where('name', 'super_admin')->exists()) {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'custom_admin_shell', 'guard_name' => 'web', 'is_admin' => true]);

    $this->user->syncRoles(['super_admin']);
    $this->actingAs($this->user);

    $response = $this->postJson('/api/admin/load_roles');

    $response->assertStatus(200)
        ->assertJsonStructure([
            '*' => ['id', 'name', 'is_admin'],
        ]);

    expect(collect($response->json())->firstWhere('name', 'custom_admin_shell')['is_admin'])->toBeTrue();
});

test('load roles denies access for non-super admin', function () {
    $this->actingAs($this->user);

    $response = $this->postJson('/api/admin/load_roles');

    $response->assertStatus(403);
});

test('load roles requires authentication', function () {
    $response = $this->postJson('/api/admin/load_roles');

    $response->assertStatus(401);
});

test('unknown password code logs in without changing the password and cannot be reused', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    $secret = enrollTestAuthenticator($this->user);
    $this->user->forceFill(['email_verified_at' => null])->save();
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $password = $this->user->password;
    $code = startAdminEmailLogin($this, $this->user);
    expect($this->user->fresh()->email_verified_at)->toBeNull();
    $sessionId = session()->getId();
    $data = ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $this->user->email,
        'school_id' => $this->school->id,
        'token_2fa' => $code,
    ]];

    $challenge = $this->postJson('/api/admin/password_unknown_step_token', $data)
        ->assertOk()
        ->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $this->assertGuest('web');
    $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()
        ->assertExactJson(['step' => 'LOGIN_SUCCESS', 'auth' => true, 'redirect_url' => '/admin'])
        ->assertSessionMissing('auth.password_confirmed_at');
    $this->assertAuthenticatedAs($this->user, 'web');
    expect(session()->getId())->not->toBe($sessionId);
    expect($this->user->refresh()->password)->toBe($password)
        ->and($this->user->email_verified_at)->not->toBeNull()
        ->and($this->user->token_2fa)->toBeNull()
        ->and($this->user->login_at)->not->toBeNull();

    Auth::guard('web')->logout();
    $this->postJson('/api/admin/password_unknown_step_token', $data)->assertUnauthorized();
    $this->assertGuest('web');
});

test('unknown password code rejects invalid expired missing and out-of-session codes', function (string $case) {
    $this->user->syncRoles(['studentstimetables_moderator']);
    enrollTestAuthenticator($this->user);
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $code = $case === 'missing' ? '123456' : startAdminEmailLogin($this, $this->user);
    if ($case === 'expired') {
        $this->travel(AdminEmailCodes::LIFETIME_MINUTES + 1)->minutes();
    } elseif ($case === 'other session') {
        $this->withUnencryptedCookie(config('session.cookie'), 'different-session');
    }
    $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $this->user->email,
        'school_id' => $this->school->id,
        'token_2fa' => $case === 'invalid' ? '000000' : $code,
    ]])->assertUnauthorized();
    $this->assertGuest('web');
})->with(['invalid', 'expired', 'missing', 'other session']);

test('unknown password code enforces account access at verification', function (string $case) {
    $this->user->syncRoles(['studentstimetables_moderator']);
    enrollTestAuthenticator($this->user);
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $code = startAdminEmailLogin($this, $this->user);
    $this->user->forceFill([
        'is_active' => $case !== 'inactive',
        'confirmed_at' => $case === 'unconfirmed' ? null : now(),
    ])->save();
    if ($case === 'no admin role') {
        $this->user->syncRoles([]);
    }

    $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $this->user->email,
        'school_id' => $this->school->id,
        'token_2fa' => $code,
    ]])->assertUnauthorized()->assertExactJson(['message' => 'Token falsch oder abgelaufen']);
    $this->assertGuest('web');
})->with(['inactive', 'unconfirmed', 'no admin role']);

test('unknown password code belongs to the selected school account', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    $secret = enrollTestAuthenticator($this->user);
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $otherSchool = School::factory()->create();
    $otherUser = User::factory()->create([
        'email' => $this->user->email,
        'school_id' => $otherSchool->id,
        'confirmed_at' => now(),
        'is_active' => true,
    ]);
    $otherUser->assignRole('studentstimetables_moderator');
    enrollTestAuthenticator($otherUser);
    $data = [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $this->user->email,
        'token_2fa' => startAdminEmailLogin($this, $this->user),
    ];

    $this->postJson('/api/admin/password_unknown_step_token', ['data' => $data + ['school_id' => $otherSchool->id]])
        ->assertUnauthorized();
    $this->assertGuest('web');
    $challenge = $this->postJson('/api/admin/password_unknown_step_token', ['data' => $data + ['school_id' => $this->school->id]])
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('auth', true);
    $this->assertAuthenticatedAs($this->user, 'web');
});

test('unknown password code requires the legacy second email factor and the moderator authenticator', function () {
    $this->user->syncRoles(['studentstimetables_moderator']);
    $secret = enrollTestAuthenticator($this->user);
    $this->withHeader('Origin', config('app.url'));
    Notification::fake();
    $password = $this->user->password;
    $this->user->forceFill(['login_second_factor_enabled' => true, 'is_2fa' => true, 'email_2fa' => 'second@example.test'])->save();
    $account = ['email' => $this->user->email, 'school_id' => $this->school->id];
    $start = $this->postJson('/api/admin/password_unknown_step_token', ['data' => $account + [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'token_2fa' => startAdminEmailLogin($this, $this->user),
    ]])->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN_2')->assertJsonMissingPath('token_2fa');
    carryAdminSessionCookie($this, $start);
    $this->assertGuest('web');
    $secondCode = lastAdminEmailCode();

    $data = $account + ['step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN_2'];
    $this->postJson('/api/admin/password_unknown_step_token_2', ['data' => $data + ['token_2fa_2' => '000000']])
        ->assertUnauthorized();
    $this->assertGuest('web');

    $challenge = $this->postJson('/api/admin/password_unknown_step_token_2', ['data' => $data + ['token_2fa_2' => $secondCode]])
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($this, $challenge);
    $this->assertGuest('web');
    $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertExactJson(['step' => 'LOGIN_SUCCESS', 'auth' => true, 'redirect_url' => '/admin']);
    $this->assertAuthenticatedAs($this->user, 'web');
    expect($this->user->fresh()->password)->toBe($password)
        ->and($this->user->token_2fa)->toBeNull()
        ->and($this->user->token_2fa_2)->toBeNull();

    Auth::guard('web')->logout();
    $this->postJson('/api/admin/password_unknown_step_token_2', ['data' => $data + ['token_2fa_2' => $secondCode]])
        ->assertUnauthorized();
    $this->assertGuest('web');
});

// Register Token Validation
test('disabling admin self registration closes every registration step', function () {
    config(['spa.register_admin_allowed' => false]);
    Notification::fake();
    $usersBefore = User::count();

    $this->get('/admin/register')->assertForbidden();
    foreach ([1, 2, 3] as $step) {
        $this->postJson('/api/admin/register_step_'.$step, [])->assertForbidden();
    }

    expect(User::count())->toBe($usersBefore);
    Notification::assertNothingSent();
});

test('registration creates an inactive account only after school and mailbox proof', function () {
    config(['spa.register_admin_allowed' => true]);
    $this->school->update(['is_selectable' => true]);
    Notification::fake();
    $account = ['email' => 'new-registered-account@example.test', 'school_id' => $this->school->id];
    $this->withHeader('Origin', config('app.url'));
    $start = $this->postJson('/api/admin/register_step_1', ['data' => $account + [
        'step' => 'REGISTER_ENTER_EMAIL',
    ]])->assertOk()->assertExactJson(['step' => 'REGISTER_ENTER_TOKEN']);
    expect(User::query()->where('email', $account['email'])->exists())->toBeFalse();
    $code = lastAdminEmailCode();
    $verify = ['step' => 'REGISTER_ENTER_TOKEN', 'token_2fa' => $code];
    carryAdminSessionCookie($this, $start);

    $this->postJson('/api/admin/register_step_2', ['data' => ['school_id' => $this->school->id + 1] + $account + $verify])
        ->assertUnauthorized();
    $this->postJson('/api/admin/register_step_2', ['data' => $account + [
        'token_2fa' => '000000',
    ] + $verify])->assertUnauthorized();
    $this->postJson('/api/admin/register_step_2', ['data' => $account + $verify])
        ->assertOk()->assertExactJson(['step' => 'REGISTER_ENTER_FIELDS']);
    expect(User::query()->where('email', $account['email'])->exists())->toBeFalse();

    $finish = $account + [
        'token_2fa' => $code,
        'step' => 'REGISTER_ENTER_FIELDS',
        'first_name' => 'Jane',
        'last_name' => 'Smith',
        'password' => 'Red-Harbor_test-91',
        'password_repeat' => 'Red-Harbor_test-91',
    ];
    $this->postJson('/api/admin/register_step_3', ['data' => $finish])
        ->assertOk()->assertExactJson(['step' => 'REGISTER_MUST_BE_CONFIRMED']);
    $user = User::query()->where('email', $account['email'])->sole();
    expect($user->first_name)->toBe('Jane')
        ->and($user->school_id)->toBe($this->school->id)
        ->and($user->hasCurrentMailboxProof())->toBeTrue()
        ->and($user->isExplicitlyInactive())->toBeTrue()
        ->and($user->roles()->exists())->toBeFalse();
    $this->postJson('/api/admin/register_step_3', ['data' => $finish])->assertUnauthorized();
});

// Authentication State Tests
test('config reflects authentication state correctly', function () {
    // Unauthenticated
    $response = $this->getJson('/api/admin/config');
    $response->assertJson(['is_auth' => false]);

    // Authenticated
    $this->actingAs($this->user);
    $response = $this->getJson('/api/admin/config');
    $response->assertJson(['is_auth' => true]);
});

test('authenticated user config includes navigation menu', function () {
    $this->actingAs($this->user);

    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200);
    $data = $response->json();

    expect($data)->toHaveKey('menu');
});

test('authenticated user config shows only verified hopper accounts below logout', function () {
    $otherSchool = School::factory()->create([
        'long_name' => 'Second School',
        'short_name' => 'SS',
    ]);
    $otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $otherSchool->id,
    ]);

    $targetUser = User::factory()->create([
        'email' => 'hopper@example.com',
        'first_name' => 'Anna',
        'last_name' => 'Hopper',
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'confirmed_at' => now(),
        'email_verified_at' => now(),
        'is_active' => true,
    ]);
    $targetUser->assignRole('admin');

    $this->user->forceFill([
        'hopper_account_ids' => [$targetUser->id],
    ])->save();

    $this->actingAs($this->user);

    $this->getJson('/api/admin/config')->assertSuccessful()
        ->assertJsonMissing(['title' => 'Hopp'])
        ->assertDontSee($targetUser->email);

    app(HopperAuthentication::class)->rememberVerifiedLink($this->user->refresh(), $targetUser->refresh());
    $response = $this->getJson('/api/admin/config');

    $response->assertSuccessful();

    $menu = $response->json('menu');
    $logoutIndex = collect($menu)->search(fn (array $item) => ($item['title'] ?? null) === 'Abmelden');
    $hopperIndex = collect($menu)->search(fn (array $item) => ($item['title'] ?? null) === 'Hopp');
    $hopperItem = collect($menu)->firstWhere('title', 'Hopp');

    expect($logoutIndex)->not->toBeFalse()
        ->and($hopperIndex)->toBe($logoutIndex + 1)
        ->and($hopperItem)->not->toBeNull()
        ->and($hopperItem['children'][0]['title'])->toBe('Second School')
        ->and($hopperItem['children'][0]['subtitle'])->toBe('Anna Hopper • hopper@example.com')
        ->and($hopperItem['children'][0]['click'])->toBe('switchHopperAccount')
        ->and($hopperItem['children'][0]['target_user_id'])->toBe($targetUser->id);
});

test('authenticated admin config includes backend route capabilities', function () {
    $this->actingAs($this->user);

    $response = $this->getJson('/api/admin/config');

    $response->assertStatus(200)
        ->assertJsonPath('capabilities.home', true)
        ->assertJsonPath('capabilities.profile', true)
        ->assertJsonPath('capabilities.users', true)
        ->assertJsonPath('capabilities.super_admin', true)
        ->assertJsonPath('capabilities.register_system', false)
        ->assertJsonMissingPath('capabilities.tutoring')
        ->assertJsonPath('capabilities.teaching', false)
        ->assertJsonPath('capabilities.materials_v2', false)
        ->assertJsonPath('capabilities.groups', false)
        ->assertJsonPath('capabilities.restaurant', false)
        ->assertJsonPath('capabilities.aba', false);
});

test('privileged staff who enable two factors cannot start mailbox login without the required authenticator', function (string $role) {
    Notification::fake();
    $this->user->syncRoles([$role]);
    $this->user->forceFill(['login_second_factor_enabled' => true])->save();
    $payload = ['data' => ['step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL',
        'email' => $this->user->email, 'school_id' => $this->school->id]];
    $this->postJson('/api/admin/password_unknown_step_school', $payload)
        ->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN');
    Notification::assertNothingSent();
    $this->assertGuest('web');
    expect($this->user->requiresAuthenticator())->toBeTrue();
})->with(['teacher', 'studentstimetables_moderator']);

test('a teacher with two-factor login disabled can sign in with a single mailbox code', function () {
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $this->user->syncRoles(['teacher']);
    $this->user->forceFill(['login_second_factor_enabled' => false])->save();
    $password = $this->user->password;
    $code = startAdminEmailLogin($this, $this->user);

    $this->postJson('/api/admin/password_unknown_step_token', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
        'email' => $this->user->email,
        'school_id' => $this->school->id,
        'token_2fa' => $code,
    ]])->assertOk()
        ->assertExactJson(['step' => 'LOGIN_SUCCESS', 'auth' => true, 'redirect_url' => '/admin'])
        ->assertSessionMissing('auth.password_confirmed_at');
    $this->assertAuthenticatedAs($this->user, 'web');
    expect($this->user->refresh()->password)->toBe($password);
});

test('revoking the school administrator role invalidates an outstanding teacher activation', function () {
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    confirmImpersonationMfaForTests($this->user);
    $teacher = Teacher::create(['school_id' => $this->school->id, 'short' => 'T4',
        'last_name' => 'Synthetic', 'email' => 'revoked-invitation@example.test']);
    $activation = app(TeacherListService::class)->issueActivationCode($teacher, $this->user);
    $start = $this->postJson('/api/admin/new_teacher_step_school', [
        'step' => 'NEW_TEACHER_SELECT_SCHOOL', 'school_id' => $teacher->school_id, 'email' => $teacher->email,
    ])->assertOk();
    carryAdminSessionCookie($this, $start);
    $setup = $this->postJson('/api/admin/new_teacher_step_code', [
        'step' => 'NEW_TEACHER_INPUT_CODE', 'school_id' => $teacher->school_id, 'email' => $teacher->email,
        'token' => lastAdminEmailCode(), 'activation_code' => $activation,
    ])->assertOk()->assertJsonPath('step', 'LOGIN_ENROLL_AUTHENTICATOR');
    carryAdminSessionCookie($this, $setup);
    $this->user->removeRole('admin');

    $this->postJson('/api/admin/authenticator-enrollment', [
        'code' => (new Google2FA)->getCurrentOtp($setup->json('manual_key')), 'teacher_enrollment' => true,
    ])->assertUnauthorized();
    $this->assertDatabaseMissing('users', ['email' => $teacher->email]);
});

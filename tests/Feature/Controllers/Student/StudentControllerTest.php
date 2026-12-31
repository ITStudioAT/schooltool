<?php

use App\Http\Middleware\ThrottleAccountPassword;
use App\Http\Resources\Admin\Teaching\StudentResource;
use App\Models\Import116;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\ParentStudentAccessService;
use App\Services\TeachingCourseService;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

beforeEach(function () {
    collect(['student', 'teacher', 'super_admin'])->each(function (string $role) {
        Role::firstOrCreate([
            'name' => $role,
            'guard_name' => 'web',
        ]);
    });

    $this->school = School::factory()->create([
        'short_name' => 'E2E',
        'long_name' => 'E2E School',
        'is_selectable' => true,
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'is_active' => true,
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'active_schoolyear_id' => $this->schoolyear->id,
        'teaching_visible_user' => true,
    ]);

    $licence = moduleLicenceForTests('Lehrertool', [
        'name' => 'Lehrertool',
        'long_name' => 'Lehrertool',
        'is_selectable' => true,
    ]);

    $this->school->licences()->attach($licence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    $this->student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'student@example.test',
        'password' => Hash::make('password123'),
        'first_name' => 'Max',
        'last_name' => 'Student',
    ]);
    $this->student->assignRole('student');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'teacher@example.test',
    ]);
    $this->teacher->assignRole('teacher');
});

test('imported course members receive one reusable account and sign in to their own performances by email code', function (string $case): void {
    Notification::fake();
    $email = 'course.member@example.test';
    $account = null;
    if (in_array($case, ['placeholder', 'active student', 'blocked student'], true)) {
        $account = User::factory()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'email' => $email, 'is_active' => $case === 'active student',
        ]);
        if ($case !== 'placeholder') {
            $account->assignRole('student');
        }
    }
    $import = Import116::factory()->importedBy($this->teacher)->create([
        'school_id' => $case === 'foreign import' ? School::factory()->create()->id : $this->school->id,
        'schoolyear_id' => $case === 'old import' ? Schoolyear::factory()->create(['school_id' => $this->school->id])->id : $this->schoolyear->id,
        'email' => $email, 'user_id' => $account?->id,
    ]);
    $account?->update(['import116_id' => $import->id]);
    $usersBefore = User::query()->count();
    $course = TeachingCourse::factory()->forSchool($this->school)->forSchoolyear($this->schoolyear)
        ->forTeacher($this->teacher)->create();

    $service = app(TeachingCourseService::class);
    $service->syncCourseStudents($course, [['import116_id' => $import->id]]);
    $service->syncCourseStudents($course, [['import116_id' => $import->id]]);

    if (in_array($case, ['foreign import', 'old import'], true)) {
        expect($course->teachingCourseStudents()->count())->toBe(0);
        $this->postJson('/api/homepage/student/login_step_email', [
            'type' => 'login_without_password', 'school_id' => $this->school->id, 'email' => $email,
        ])->assertOk()->assertJsonMissingPath('login_context');
        expect(User::query()->count())->toBe($usersBefore);
        Notification::assertNothingSent();

        return;
    }

    $linkedAccount = User::query()->findOrFail($import->fresh()->user_id);
    expect(User::query()->count())->toBe($usersBefore + ($case === 'new account' ? 1 : 0));
    expect($course->teachingCourseStudents()->count())->toBe(1);
    expect((int) $course->teachingCourseStudents()->firstOrFail()->user_id)->toBe($linkedAccount->id);
    expect((int) $linkedAccount->import116_id)->toBe($import->id);
    if ($account) {
        expect($linkedAccount->id)->toBe($account->id);
    }
    $originalPassword = $linkedAccount->password;
    $entry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $linkedAccount->id,
        'type' => 'MA', 'grade' => '2', 'date' => '2026-10-01',
    ]);
    TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $this->student->id,
        'type' => 'MA', 'grade' => '5', 'date' => '2026-10-01',
    ]);
    $response = $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password', 'school_id' => $this->school->id, 'email' => $email,
    ]);
    if ($case === 'blocked student') {
        $response->assertOk()->assertJsonPath('status', 'code_sent');
        expect((bool) $linkedAccount->fresh()->is_active)->toBeFalse();
        expect($linkedAccount->fresh()->hasRole('student'))->toBeTrue();
        Notification::assertNothingSent();
        $this->assertGuest();

        return;
    }

    $response->assertOk()->assertJsonPath('status', 'code_sent');
    Notification::assertSentOnDemand(StandardEmail::class);
    $this->assertGuest();
    carryAdminSessionCookie($this, $response);
    $code = lastAdminEmailCode();
    $credentials = [
        'type' => 'login_without_password', 'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id, 'email' => $email,
    ];
    $this->postJson('/api/homepage/student/login_step_code', $credentials + ['login_code' => $code === '000000' ? '111111' : '000000'])
        ->assertOk()->assertJsonPath('status', 'code_not_valid');
    $this->assertGuest();
    $this->postJson('/api/homepage/student/login_step_code', $credentials + ['login_code' => $code])
        ->assertOk()->assertJsonPath('status', 'login_ok');
    $this->assertAuthenticatedAs($linkedAccount, 'web');
    expect($linkedAccount->fresh()->password)->toBe($originalPassword);
    $this->getJson('/api/homepage/student/user')->assertOk()->assertJsonPath('user.id', $linkedAccount->id);
    $this->getJson('/api/homepage/student/courses/'.$course->id)->assertOk()->assertJsonPath('course.id', $course->id);
    $this->getJson('/api/homepage/student/courses/'.$course->id.'/entries')->assertOk()
        ->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.id', $entry->id)->assertJsonPath('entries.0.grade', '2');
    expect((int) $entry->fresh()->user_id)->toBe($linkedAccount->id);
})->with(['new account', 'placeholder', 'active student', 'blocked student', 'foreign import', 'old import']);

test('config returns only selectable schools with valid Lehrertool licence', function () {
    $schoolWithoutLicence = School::factory()->create([
        'is_selectable' => true,
    ]);

    $schoolNotSelectable = School::factory()->create([
        'is_selectable' => false,
    ]);
    $licence = Licence::where('name', 'Lehrertool')->firstOrFail();
    $schoolNotSelectable->licences()->attach($licence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    $response = $this->getJson('/api/homepage/student/config');

    $response->assertOk()
        ->assertJsonStructure([
            'schools',
            'config' => ['schooltool' => ['teaching_max_schools_shown']],
            'health' => ['queue_working'],
        ])
        ->assertJsonPath('config.schooltool.version', config('schooltool.version'));

    $schools = $response->json('schools');
    expect($schools)->toHaveCount(1)
        ->and($schools[0]['id'])->toBe($this->school->id)
        ->and((int) $response->json('config.schooltool.teaching_max_schools_shown'))->toBeGreaterThan(0);

    expect(collect($schools)->pluck('id'))->not->toContain($schoolWithoutLicence->id)
        ->not->toContain($schoolNotSelectable->id);
});

test('config keeps school selectable when expired licence is not required by model', function () {
    $licence = Licence::where('name', 'Lehrertool')->firstOrFail();
    $schoolLicence = SchoolLicence::where('school_id', $this->school->id)
        ->where('licence_id', $licence->id)
        ->firstOrFail();

    $schoolLicence->valid_until = now()->subDay()->toDateString();
    $schoolLicence->licence_model = [
        'school_licence_required' => false,
        'affected_roles' => [],
        'user_licence_required_by_role' => [],
    ];
    $schoolLicence->save();

    $response = $this->getJson('/api/homepage/student/config');

    $response->assertOk();
    $schools = $response->json('schools');
    expect(collect($schools)->pluck('id'))->toContain($this->school->id);
});

test('login step email returns enter_password for existing student', function () {
    $response = $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'enter_password')
        ->assertJsonPath('schoolyear_id', $this->schoolyear->id);
});

test('provisions an imported student only after confirming the first login code', function (): void {
    Notification::fake();
    $import = Import116::factory()->create([
        'email' => 'first-course-login@example.test',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'import_user_id' => $this->teacher->id,
    ]);
    $credentials = [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $import->email,
    ];

    $start = $this->postJson('/api/homepage/student/login_step_email', $credentials)
        ->assertOk()->assertJsonPath('status', 'code_sent');
    carryAdminSessionCookie($this, $start);
    $validCode = lastAdminEmailCode();
    $credentials['schoolyear_id'] = $this->schoolyear->id;
    expect($import->refresh()->user_id)->toBeNull()
        ->and(User::where('email', $import->email)->exists())->toBeFalse();
    $this->assertGuest('web');

    $this->postJson('/api/homepage/student/login_step_code', $credentials + [
        'login_code' => $validCode === '000000' ? '111111' : '000000',
    ])->assertOk()->assertJsonPath('status', 'code_not_valid');
    expect($import->refresh()->user_id)->toBeNull()
        ->and(User::where('email', $import->email)->exists())->toBeFalse();

    $this->postJson('/api/homepage/student/login_step_code', $credentials + [
        'login_code' => $validCode,
    ])->assertOk()->assertJsonPath('status', 'login_ok');
    $student = User::findOrFail($import->refresh()->user_id);
    expect($student->password)->toBeNull()->and($student->hasRole('student'))->toBeTrue()
        ->and($student->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($student, 'web');
});

test('student import does not reactivate an inactive account with the student role', function (string $loginType): void {
    Notification::fake();

    $this->student->is_active = false;
    $this->student->save();
    $import = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'user_id' => $this->student->id,
        'import_user_id' => $this->teacher->id,
    ]);
    $this->student->import116_id = $import->id;
    $this->student->save();

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => $loginType,
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ])->assertOk()->assertJsonMissingPath('login_context');

    $student = $this->student->fresh();
    expect((bool) $student->is_active)->toBeFalse()
        ->and($student->hasRole('student'))->toBeTrue();
    $this->assertGuest();
    Notification::assertNothingSent();
})->with([
    'using a password' => 'login_with_password',
    'using a code' => 'login_without_password',
]);

test('student import does not reactivate a suspended account without the student role', function (): void {
    Notification::fake();
    $this->student->removeRole('student');
    $this->student->forceFill(['is_active' => true])->save();
    $this->student->forceFill(['is_active' => false])->save();
    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'user_id' => $this->student->id,
        'import_user_id' => $this->teacher->id,
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ])->assertOk()->assertJsonMissingPath('login_context');

    expect($this->student->refresh()->isExplicitlyInactive())->toBeTrue()
        ->and($this->student->hasRole('student'))->toBeFalse();
    Notification::assertNothingSent();
});

test('matching imported students respect the existing account authentication requirements', function (bool $isActive, string $loginType, bool $isTeacher = false): void {
    $this->travelTo(Carbon::parse('2026-03-29 22:05:00', 'UTC')->setTimezone('Europe/Vienna'));
    Notification::fake();
    $this->student->removeRole('student');
    if ($isTeacher) {
        $this->student->assignRole('teacher');
    }
    // Load the historical placeholder state without simulating an administrative suspension.
    User::query()->whereKey($this->student->id)->update(['is_active' => $isActive]);
    $this->student->refresh();
    $originalPassword = $this->student->password;
    $usersBefore = User::query()->count();

    $import = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'user_id' => $this->student->id,
        'import_user_id' => $this->teacher->id,
    ]);

    $start = $this->postJson('/api/homepage/student/login_step_email', [
        'type' => $loginType,
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ])->assertOk()
        ->assertJsonPath('status', $loginType === 'login_with_password' ? 'enter_password' : 'code_sent')
        ->assertJsonMissingPath('login_context')
        ->assertJsonPath('schoolyear_id', $this->schoolyear->id);

    $student = $this->student->fresh();
    expect((bool) $student->is_active)->toBe($isActive)
        ->and($student->hasRole('student'))->toBeFalse()
        ->and($student->hasRole('teacher'))->toBe($isTeacher)
        ->and($student->password)->toBe($originalPassword)
        ->and($student->import116_id)->toBeNull()
        ->and(User::query()->count())->toBe($usersBefore);
    $this->assertGuest();

    $credentials = [
        'type' => $loginType,
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $student->email,
    ];
    if ($loginType === 'login_with_password') {
        Notification::assertNothingSent();
        $endpoint = '/api/homepage/student/login_step_password';
        $this->postJson($endpoint, [...$credentials, 'password' => 'incorrect-password'])
            ->assertOk()->assertJsonPath('status', 'password_not_valid');
        $validCredentials = [...$credentials, 'password' => 'password123'];
    } else {
        Notification::assertSentOnDemand(StandardEmail::class);
        carryAdminSessionCookie($this, $start);
        $endpoint = '/api/homepage/student/login_step_code';
        $this->postJson($endpoint, [...$credentials, 'login_code' => '000000'])
            ->assertOk()->assertJsonPath('status', 'code_not_valid');
        $validCredentials = [...$credentials, 'login_code' => lastAdminEmailCode()];
        $this->travel(11)->minutes();
        $this->postJson($endpoint, $validCredentials)
            ->assertOk()->assertJsonPath('status', 'code_not_valid');
        $newChallenge = $this->postJson('/api/homepage/student/login_step_email', $credentials)
            ->assertOk()->assertJsonPath('status', 'code_sent');
        carryAdminSessionCookie($this, $newChallenge);
        $validCredentials['login_code'] = lastAdminEmailCode();
    }

    $this->assertGuest();
    expect($student->fresh()->hasRole('student'))->toBeFalse()
        ->and((bool) $student->fresh()->is_active)->toBe($isActive);
    $login = $this->postJson($endpoint, $validCredentials);
    if ($isTeacher) {
        $login->assertStatus(423);
        $this->assertGuest();
        expect($student->refresh()->hasRole('student'))->toBeFalse()
            ->and($student->import116_id)->toBeNull();

        return;
    }

    $login->assertOk()->assertJsonPath('status', 'login_ok');
    $this->assertAuthenticatedAs($student, 'web');
    expect($student->refresh()->login_at)->toBe(now()->toDateTimeString())
        ->and($student->hasRole('student'))->toBeTrue()
        ->and((bool) $student->is_active)->toBeTrue()
        ->and((int) $student->import116_id)->toBe($import->id)
        ->and($student->password)->toBe($originalPassword)
        ->and(StudentResource::formatLoginAt($student->login_at))->toBe(now()->format('d.m.Y  H:i'));
})->with([
    'inactive account and password' => [false, 'login_with_password'],
    'inactive account and code' => [false, 'login_without_password'],
    'active account and password' => [true, 'login_with_password'],
    'active account and code' => [true, 'login_without_password'],
    'teacher account and password' => [true, 'login_with_password', true],
    'teacher account and code' => [true, 'login_without_password', true],
]);

test('an account without the student role is not released by a missing or mismatched import', function (string $importScope): void {
    Notification::fake();
    $this->student->removeRole('student');
    $this->student->is_active = false;
    $this->student->save();

    if ($importScope !== 'missing') {
        $school = $importScope === 'other school' ? School::factory()->create() : $this->school;
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
        Import116::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $importScope === 'other school' ? $this->schoolyear->id : $schoolyear->id,
            'email' => $this->student->email,
            'import_user_id' => $this->teacher->id,
        ]);
    }

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ])->assertOk()->assertJsonMissingPath('login_context');

    $student = $this->student->fresh();
    expect((bool) $student->is_active)->toBeFalse()
        ->and($student->hasRole('student'))->toBeFalse();
    $this->assertGuest();
    Notification::assertNothingSent();
})->with(['missing', 'other school', 'other schoolyear']);

test('changed import email does not reactivate a linked inactive student', function (): void {
    Notification::fake();
    $this->student->is_active = false;
    $this->student->save();
    $originalEmail = $this->student->email;
    $import = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'changed.student@example.test',
        'user_id' => $this->student->id,
        'import_user_id' => $this->teacher->id,
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'email' => $import->email,
    ])->assertOk()->assertJsonMissingPath('login_context');

    $student = $this->student->fresh();
    expect((bool) $student->is_active)->toBeFalse()
        ->and($student->hasRole('student'))->toBeTrue()
        ->and($student->email)->toBe($originalEmail);
    $this->assertGuest();
    Notification::assertNothingSent();
});

test('a teaching code cannot establish a second session for a privileged account', function (): void {
    Notification::fake();
    $user = $this->student;
    $user->assignRole(Role::findOrCreate('admin', 'web'));
    $user->forceFill([
        'two_factor_secret' => encrypt('test-authenticator-secret'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->withHeader('Origin', config('app.url'));

    $credentials = [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $user->email,
    ];
    $start = $this->postJson('/api/homepage/student/login_step_email', $credentials)->assertOk();
    carryAdminSessionCookie($this, $start);
    $this->postJson('/api/homepage/student/login_step_code', $credentials + ['login_code' => lastAdminEmailCode()])
        ->assertStatus(423);
    $this->assertGuest('web');
    $this->getJson('/api/admin/config?include_school_infos=1')->assertOk()
        ->assertJsonPath('is_auth', false)->assertJsonPath('user', null)->assertJsonMissingPath('school_infos');
    $this->postJson('/api/homepage/student/change_password', [
        'new_password' => 'different-password', 'confirm_password' => 'different-password',
    ])->assertUnauthorized();
});

test('teaching module logins reject accounts protected by legacy email MFA', function (): void {
    Notification::fake();
    $this->student->forceFill([
        'login_second_factor_enabled' => true, 'is_2fa' => true,
        'email_2fa' => 'student-secondary@example.test',
        'email_2fa_verified_at' => now(),
    ])->save();

    $this->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'password' => 'password123',
    ])->assertStatus(423);
    $this->assertGuest('web');

    $credentials = [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'login_context' => 'student',
    ];
    $start = $this->postJson('/api/homepage/student/login_step_email', $credentials)
        ->assertOk()
        ->assertJsonPath('status', 'code_sent');
    carryAdminSessionCookie($this, $start);

    $this->postJson('/api/homepage/student/login_step_code', [
        ...$credentials,
        'login_code' => lastAdminEmailCode(),
    ])->assertStatus(423);
    $this->assertGuest('web');
});

test('login step password authenticates with valid password', function () {
    $response = $this->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'password' => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'login_ok')
        ->assertJsonPath('user.email', $this->student->email);

    $this->assertAuthenticatedAs($this->student);
});

test('login step password returns password_not_valid for wrong password', function () {
    $response = $this->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'password' => 'wrong-password',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'password_not_valid');
});

test('student password login rejects a different account password', function (string $credentialType) {
    User::factory()->create([
        'school_id' => $this->school->id,
        'password' => Hash::make('different-admin-password'),
        'is_active' => true,
    ])->assignRole('super_admin');

    $passwordOwner = User::factory()->create([
        'school_id' => $credentialType === 'foreign-school' ? School::factory()->create()->id : $this->school->id,
        'password' => Hash::make('override-password'),
        'is_active' => $credentialType !== 'inactive',
    ]);
    $passwordOwner->assignRole($credentialType === 'teacher' ? 'teacher' : 'super_admin');
    $originalPassword = $this->student->password;

    $response = $this->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->student->email,
        'password' => 'override-password',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'password_not_valid')
        ->assertJsonMissingPath('password')
        ->assertDontSee('override-password', false);

    $this->assertGuest();

    expect($this->student->refresh()->password)->toBe($originalPassword);
})->with([
    'active same-school super admin' => 'active',
    'inactive super admin' => 'inactive',
    'other-school super admin' => 'foreign-school',
    'same-school teacher' => 'teacher',
]);

test('remembered student sign-in records the login once in Vienna time', function (string $utcTime, string $storedTime, string $displayTime, string $loginIp): void {
    config(['sanctum.stateful' => ['localhost']]);
    $this->travelTo(Carbon::parse($utcTime, 'UTC')->setTimezone('Europe/Vienna'));
    $this->student->forceFill([
        'login_at' => '2026-01-01 08:00:00',
        'login_ip' => '192.0.2.10',
        'remember_token' => 'student-remember-token',
    ])->save();
    $guard = Auth::guard('web');
    $sessionKey = $guard->getName();
    $cookieName = $guard->getRecallerName();
    $cookie = $this->student->id.'|student-remember-token|'.$this->student->password;
    $url = '/api/homepage/student/user?school_id='.$this->school->id;

    $this->withHeader('Origin', 'http://localhost')
        ->withCredentials()
        ->withCookie($cookieName, $cookie)
        ->withServerVariables(['REMOTE_ADDR' => $loginIp])
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('user.id', $this->student->id);

    expect($this->student->refresh()->login_at)->toBe($storedTime)
        ->and($this->student->login_ip)->toBe($loginIp)
        ->and((new StudentResource($this->student))->toArray(request())['login_at'])->toBe($displayTime);

    $this->travelTo(now()->addHour());
    Auth::forgetGuards();
    $this->withSession([$sessionKey => $this->student->id])
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('user.id', $this->student->id);

    expect($this->student->refresh()->login_at)->toBe($storedTime)
        ->and($this->student->login_ip)->toBe($loginIp);
})->with([
    'winter time' => ['2026-11-06 08:15:00', '2026-11-06 09:15:00', '06.11.2026  09:15', '203.0.113.42'],
    'summer time' => ['2026-07-06 08:15:00', '2026-07-06 10:15:00', '06.07.2026  10:15', '2001:db8::42'],
    'Vienna midnight' => ['2026-11-06 23:15:00', '2026-11-07 00:15:00', '07.11.2026  00:15', '203.0.113.43'],
]);

test('an invalid remember cookie does not change the student login timestamp', function (): void {
    config(['sanctum.stateful' => ['localhost']]);
    $this->student->forceFill([
        'login_at' => '2026-01-01 08:00:00',
        'login_ip' => '192.0.2.10',
        'remember_token' => 'student-remember-token',
    ])->save();

    $this->withHeader('Origin', 'http://localhost')
        ->withCredentials()
        ->withCookie(Auth::guard('web')->getRecallerName(), $this->student->id.'|invalid-token|'.$this->student->password)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->getJson('/api/homepage/student/user?school_id='.$this->school->id)
        ->assertOk()
        ->assertJsonPath('user', null);

    expect($this->student->refresh()->login_at)->toBe('2026-01-01 08:00:00')
        ->and($this->student->login_ip)->toBe('192.0.2.10');
});

test('user endpoint returns user only for authenticated students', function () {
    $url = '/api/homepage/student/user?school_id='.$this->school->id;

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('user', null);

    $this->actingAs($this->teacher)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('user', null);

    $this->actingAs($this->student, 'web')
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('user.id', $this->student->id);
});

test('student courses use the authenticated school even when a different licensed school is supplied', function (): void {
    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    SchoolTool::factory()->create([
        'school_id' => $otherSchool->id, 'active_schoolyear_id' => $otherSchoolyear->id, 'teaching_visible_user' => true,
    ]);
    $licenceId = Licence::query()->where('name', 'Lehrertool')->value('id');
    $otherSchool->licences()->attach($licenceId, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    $url = '/api/homepage/student/courses?school_id='.$otherSchool->id;

    $this->actingAs($this->student)->getJson($url)->assertOk();
    $this->school->licences()->updateExistingPivot($licenceId, ['valid_until' => now()->subDay()->toDateString()]);

    $this->getJson($url)->assertForbidden()->assertJsonPath('message', 'Lizenz abgelaufen.');
    $this->getJson('/api/homepage/student/user?school_id='.$otherSchool->id)->assertForbidden();
    $this->postJson('/api/homepage/student/login_step_email', [
        'school_id' => $otherSchool->id, 'type' => 'login_with_password', 'email' => 'new-login@example.test',
    ])->assertOk()->assertJsonPath('status', 'enter_password');
});

test('change password revokes authentication material for student and blocks other roles', function () {
    Notification::fake();
    $authSessionVersion = (string) Str::uuid();
    $this->student->forceFill([
        'remember_token' => 'student-remember-token',
        'auth_session_version' => $authSessionVersion,
        'token_2fa' => '123456',
        'token_2fa_expires_at' => now()->addMinutes(10),
        'token_2fa_2' => '654321',
        'token_2fa_2_expires_at' => now()->addMinutes(10),
    ])->save();
    $this->student->createToken('compromised-student-client');

    $payload = ['new_password' => 'new-password-123', 'confirm_password' => 'new-password-123'];
    $endpoint = '/api/homepage/student/change_password';
    $start = $this->actingAs($this->student)->postJson($endpoint, $payload + ['current_password' => 'password123'])
        ->assertOk()->assertJsonPath('status', 'code_sent');
    carryAdminSessionCookie($this, $start);
    expect(Hash::check('password123', $this->student->fresh()->password))->toBeTrue();

    $this->postJson($endpoint, $payload + ['code' => lastAdminEmailCode()])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $this->student->refresh();
    expect(Hash::check('new-password-123', $this->student->password))->toBeTrue();
    expect($this->student->remember_token)->toBeNull()
        ->and($this->student->auth_session_version)->not->toBe($authSessionVersion)
        ->and($this->student->token_2fa)->toBeNull()
        ->and($this->student->token_2fa_expires_at)->toBeNull()
        ->and($this->student->token_2fa_2)->toBeNull()
        ->and($this->student->token_2fa_2_expires_at)->toBeNull();
    expect($this->student->tokens()->exists())->toBeFalse();

    $this->actingAs($this->teacher, 'web')
        ->postJson('/api/homepage/student/change_password', [
            'new_password' => 'another-password-123',
            'confirm_password' => 'another-password-123',
        ])
        ->assertStatus(403);
});

test('uses the current account address for an import-linked student', function () {
    $importRow = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'new.import.email@student.test',
        'first_name' => 'Elena',
        'last_name' => 'Pabinger',
    ]);

    $existingLinkedUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'old.import.email@student.test',
        'first_name' => 'Elena',
        'last_name' => 'Pabinger',
        'import116_id' => $importRow->id,
        'password' => Hash::make('password123'),
    ]);
    $existingLinkedUser->assignRole('student');
    $previousVerification = $existingLinkedUser->email_verified_at;

    $usersBefore = User::query()->count();

    $response = $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'email' => 'new.import.email@student.test',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'enter_password')
        ->assertJsonPath('schoolyear_id', $this->schoolyear->id);

    $existingLinkedUser->refresh();
    $importRow->refresh();

    expect(User::query()->count())->toBe($usersBefore)
        ->and($existingLinkedUser->email)->toBe('old.import.email@student.test')
        ->and($importRow->user_id)->toBeNull();

    $credentials = [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $existingLinkedUser->email,
    ];
    $this->postJson('/api/homepage/student/login_step_password', $credentials + ['password' => 'incorrect-password'])
        ->assertOk()->assertJsonPath('status', 'password_not_valid');
    expect($existingLinkedUser->fresh()->email)->toBe('old.import.email@student.test');

    $this->postJson('/api/homepage/student/login_step_password', $credentials + ['password' => 'password123'])
        ->assertOk()->assertJsonPath('status', 'login_ok')->assertJsonPath('user.id', $existingLinkedUser->id);
    expect(User::query()->count())->toBe($usersBefore)
        ->and($existingLinkedUser->refresh()->email)->toBe('old.import.email@student.test')
        ->and($existingLinkedUser->email_verified_at)->toEqual($previousVerification)
        ->and($existingLinkedUser->import116_id)->toBe($importRow->id);
});

test('parent verifies its email and selects one of multiple eligible children without authenticating as the child', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-21 10:00:00', 'Europe/Vienna'));
    Notification::fake();

    $parentEmail = 'parent@example.test';
    $firstChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Anna',
        'last_name' => 'Adler',
        'class' => '2A',
        'birth_date' => '2008-07-22',
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $secondChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Berta',
        'last_name' => 'Bauer',
        'class' => '4B',
        'birth_date' => '2010-03-12',
        'mother_email' => null,
        'father_email' => $parentEmail,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $course = TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'title' => 'Digitale Grundbildung',
        'students' => [
            ['import116_id' => $firstChild->id],
            ['import116_id' => $secondChild->id],
        ],
    ]);

    $emailResponse = $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $parentEmail,
    ]);

    $emailResponse->assertOk()
        ->assertJsonPath('status', 'code_sent')
        ->assertJsonMissingPath('login_context')
        ->assertJsonMissingPath('students');

    $loginCode = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$loginCode): bool {
        $loginCode = (string) $notification->data['token_2fa'];

        return $notification->data['subject'] === 'Ihr Eltern-Login-Code für das Unterrichtstool';
    });

    $codeResponse = $this->postJson('/api/homepage/student/login_step_code', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $parentEmail,
        'login_code' => $loginCode,
        'login_context' => 'parent',
    ]);

    $codeResponse->assertOk()
        ->assertJsonPath('status', 'select_student')
        ->assertJsonCount(2, 'students')
        ->assertJsonPath('students.0.id', $firstChild->id)
        ->assertJsonPath('students.0.age', 17)
        ->assertJsonPath('students.1.id', $secondChild->id);

    $this->assertGuest();

    $selectionResponse = $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $secondChild->id,
    ]);

    $selectionResponse->assertOk()
        ->assertJsonPath('status', 'login_ok')
        ->assertJsonPath('viewer_type', 'parent')
        ->assertJsonPath('user.first_name', 'Berta');

    $this->assertGuest();

    $selectedChildUser = User::query()->where('import116_id', $secondChild->id)->firstOrFail();

    $this->getJson('/api/homepage/student/user?school_id='.$this->school->id)
        ->assertOk()
        ->assertJsonPath('viewer_type', 'parent')
        ->assertJsonPath('user.id', $selectedChildUser->id);

    $this->getJson('/api/homepage/student/parent_students')
        ->assertOk()
        ->assertJsonPath('status', 'select_student')
        ->assertJsonPath('school_id', $this->school->id)
        ->assertJsonPath('selected_student_import_id', $secondChild->id)
        ->assertJsonCount(2, 'students')
        ->assertJsonPath('students.0.id', $firstChild->id)
        ->assertJsonPath('students.1.id', $secondChild->id);

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $firstChild->id,
    ])->assertOk()
        ->assertJsonPath('viewer_type', 'parent')
        ->assertJsonPath('user.first_name', 'Anna');

    $selectedChildUser = User::query()->where('import116_id', $firstChild->id)->firstOrFail();

    $this->getJson('/api/homepage/student/user?school_id='.$this->school->id)
        ->assertOk()
        ->assertJsonPath('viewer_type', 'parent')
        ->assertJsonPath('user.id', $selectedChildUser->id);

    $this->getJson('/api/homepage/student/courses')
        ->assertOk()
        ->assertJsonCount(1, 'courses')
        ->assertJsonPath('courses.0.id', $course->id);

    $originalPassword = $selectedChildUser->password;

    $this->postJson('/api/homepage/student/change_password', [
        'new_password' => 'parent-must-not-change-this',
        'confirm_password' => 'parent-must-not-change-this',
    ])->assertUnauthorized();

    expect($selectedChildUser->fresh()->password)->toBe($originalPassword);

    $otherSchool = School::factory()->create();
    SchoolTool::factory()->create(['school_id' => $otherSchool->id, 'teaching_visible_user' => true]);
    $licenceId = Licence::query()->where('name', 'Lehrertool')->value('id');
    $otherSchool->licences()->attach($licenceId, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    $this->school->licences()->updateExistingPivot($licenceId, ['valid_until' => now()->subDay()->toDateString()]);
    $this->getJson('/api/homepage/student/courses?school_id='.$otherSchool->id)
        ->assertForbidden()->assertJsonPath('message', 'Lizenz abgelaufen.');
    $this->getJson('/api/homepage/student/parent_students?school_id='.$otherSchool->id)->assertForbidden();
    $this->school->licences()->updateExistingPivot($licenceId, ['valid_until' => now()->addYear()->toDateString()]);

    $this->postJson('/api/homepage/logout')
        ->assertOk()
        ->assertJsonPath('status', 'OK');

    $this->getJson('/api/homepage/student/user?school_id='.$this->school->id)
        ->assertOk()
        ->assertJsonPath('user', null)
        ->assertJsonPath('viewer_type', null);

    $this->assertGuest();
});

test('parent login only exposes active children under 18 and revokes access on their eighteenth birthday', function (string $currentTime, string $eligibleBirthDate, string $adultBirthDate) {
    Carbon::setTestNow(Carbon::parse($currentTime, 'Europe/Vienna'));
    Notification::fake();

    $parentEmail = 'filtered.parent@example.test';
    $eligibleChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => $eligibleBirthDate,
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $adultChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => $adultBirthDate,
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $inactiveChild = Import116::factory()->deleted()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => '2011-02-10',
        'mother_email' => $parentEmail,
        'father_email' => null,
        'import_user_id' => $this->teacher->id,
    ]);
    $otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'is_active' => false,
    ]);
    $otherSchoolyearChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'birth_date' => '2012-05-04',
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'students' => [
            ['import116_id' => $eligibleChild->id],
            ['import116_id' => $adultChild->id],
            ['import116_id' => $inactiveChild->id],
        ],
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => strtoupper($parentEmail),
    ])->assertOk();

    $loginCode = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$loginCode): bool {
        $loginCode = (string) $notification->data['token_2fa'];

        return true;
    });

    $response = $this->postJson('/api/homepage/student/login_step_code', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => strtoupper($parentEmail),
        'login_code' => $loginCode,
        'login_context' => 'parent',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', 'select_student')
        ->assertJsonCount(1, 'students')
        ->assertJsonPath('students.0.id', $eligibleChild->id);

    expect(collect($response->json('students'))->pluck('id'))
        ->not->toContain($adultChild->id)
        ->not->toContain($inactiveChild->id)
        ->not->toContain($otherSchoolyearChild->id);

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $adultChild->id,
    ])->assertForbidden();

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $eligibleChild->id,
    ])->assertOk()->assertJsonPath('viewer_type', 'parent');

    $this->travel(1)->minutes();

    $this->getJson('/api/homepage/student/user')
        ->assertOk()
        ->assertJsonPath('user', null)
        ->assertJsonPath('viewer_type', null);

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $eligibleChild->id,
    ])->assertForbidden();
})->with([
    'ordinary birthday' => ['2026-07-21 23:59:00', '2008-07-22', '2008-07-21'],
    'leap day before birthday' => ['2024-02-29 23:59:00', '2006-03-01', '2006-02-28'],
]);

test('parent cannot select another parents child and loses access when the selected child becomes inactive', function () {
    Notification::fake();

    $parentEmail = 'authorized.parent@example.test';
    $eligibleChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(12)->toDateString(),
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $otherParentsChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(10)->toDateString(),
        'mother_email' => 'other.parent@example.test',
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'students' => [
            ['import116_id' => $eligibleChild->id],
            ['import116_id' => $otherParentsChild->id],
        ],
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $parentEmail,
    ])->assertOk();

    $loginCode = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$loginCode): bool {
        $loginCode = (string) $notification->data['token_2fa'];

        return true;
    });

    $this->postJson('/api/homepage/student/login_step_code', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $parentEmail,
        'login_code' => $loginCode,
        'login_context' => 'parent',
    ])->assertOk()->assertJsonPath('status', 'select_student');

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $otherParentsChild->id,
    ])->assertForbidden();

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $eligibleChild->id,
    ])->assertOk();

    $eligibleChild->update(['exists_date' => null]);

    $this->getJson('/api/homepage/student/user')
        ->assertOk()
        ->assertJsonPath('user', null)
        ->assertJsonPath('viewer_type', null);
});

test('student password endpoint rejects non-student users', function () {
    $this->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $this->teacher->email,
        'password' => 'password',
    ])->assertOk()->assertJsonPath('status', 'password_not_valid');

    $this->assertGuest();
});

test('password failure limits are shared between the school account login routes', function (): void {
    $limiter = app(RateLimiter::class)->limiter('account-password');
    $teaching = Request::create('/api/homepage/student/login_step_password', 'POST', [
        'email' => 'Member@example.test', 'school_id' => $this->school->id,
    ], server: ['REMOTE_ADDR' => '192.0.2.10']);
    $timetable = Request::create('/api/homepage/students-timetables/login_step_password', 'POST', [
        'email' => 'member@example.test', 'school_id' => $this->school->id,
    ], server: ['REMOTE_ADDR' => '192.0.2.20']);
    $teachingLimits = $limiter($teaching);
    expect(array_column($teachingLimits, 'key'))->toBe(array_column($limiter($timetable), 'key'))
        ->and(($teachingLimits[0]->afterCallback)(response()->json(['status' => 'password_not_valid'])))->toBeTrue()
        ->and(($teachingLimits[0]->afterCallback)(response()->json(['status' => 'login_ok'])))->toBeFalse()
        ->and(($teachingLimits[0]->afterCallback)(response()->json([], 401)))->toBeTrue();

    foreach (['/api/admin/login_step_2', '/api/admin/login_step_3'] as $path) {
        $admin = Request::create($path, 'POST', [
            'data' => ['email' => 'member@example.test', 'school' => ['id' => $this->school->id]],
        ]);
        expect(app('router')->getRoutes()->match($admin)->gatherMiddleware())->toContain(ThrottleAccountPassword::class.':account-password')
            ->and(array_column($limiter($admin), 'key'))->toBe(array_column($teachingLimits, 'key'));
    }
});

test('student cannot open the parent child selection', function () {
    $this->actingAs($this->student)
        ->getJson('/api/homepage/student/parent_students')
        ->assertForbidden();
});

test('student email takes precedence when the same address is also a parent contact', function () {
    Notification::fake();

    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(10)->toDateString(),
        'mother_email' => $this->student->email,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'email' => $this->student->email,
    ])->assertOk()
        ->assertJsonPath('status', 'enter_password')
        ->assertJsonMissingPath('login_context');

    Notification::assertNothingSent();
});

test('parent cannot start a login on or after the childs eighteenth birthday', function (string $birthDate) {
    Carbon::setTestNow(Carbon::parse('2026-07-21 10:00:00', 'Europe/Vienna'));
    Notification::fake();

    $adultChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => $birthDate,
        'mother_email' => 'adult-only.parent@example.test',
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'students' => [
            ['import116_id' => $adultChild->id],
        ],
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => 'adult-only.parent@example.test',
    ])->assertOk()->assertJsonMissingPath('login_context');

    Notification::assertNothingSent();
})->with([
    'eighteenth birthday' => '2008-07-21',
    'already eighteen' => '2008-07-20',
    'nineteenth birthday' => '2007-07-21',
]);

test('parent child selection only includes children with an active course', function () {
    Notification::fake();

    $parentEmail = 'courses-only.parent@example.test';
    $childWithCourse = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(12)->toDateString(),
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $childWithoutCourse = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(10)->toDateString(),
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    $childWithCancelledCourse = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(8)->toDateString(),
        'mother_email' => $parentEmail,
        'father_email' => null,
        'exists_date' => now(),
        'import_user_id' => $this->teacher->id,
    ]);
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'students' => [
            ['import116_id' => $childWithCourse->id],
            [
                'import116_id' => $childWithCancelledCourse->id,
                'canceled_at' => now()->subDay()->toDateTimeString(),
            ],
        ],
    ]);

    $this->postJson('/api/homepage/student/login_step_email', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'email' => $parentEmail,
    ])->assertOk();

    $loginCode = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$loginCode): bool {
        $loginCode = (string) $notification->data['token_2fa'];

        return true;
    });

    $this->postJson('/api/homepage/student/login_step_code', [
        'type' => 'login_without_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $parentEmail,
        'login_code' => $loginCode,
        'login_context' => 'parent',
    ])->assertOk()
        ->assertJsonPath('status', 'select_student')
        ->assertJsonCount(1, 'students')
        ->assertJsonPath('students.0.id', $childWithCourse->id);

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $childWithoutCourse->id,
    ])->assertForbidden();

    $this->postJson('/api/homepage/student/login_step_parent_student', [
        'student_import_id' => $childWithCancelledCourse->id,
    ])->assertForbidden();
});

test('teaching parent email delivery honors the shared recipient limit', function () {
    Notification::fake();
    config(['schooltool.public_registration_mail_limits.recipient_per_hour' => 1]);
    $email = 'synthetic-parent@example.test';
    $child = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'birth_date' => now()->subYears(12)->toDateString(), 'mother_email' => $email, 'exists_date' => now(),
    ]);
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'students' => [['import116_id' => $child->id]],
    ]);
    $attempt = ['type' => 'login_without_password', 'school_id' => $this->school->id, 'email' => $email];
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/api/homepage/student/login_step_email', $attempt)->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->postJson('/api/homepage/student/login_step_email', $attempt)->assertOk();
    Notification::assertCount(1);
});

test('a successfully verified teaching parent code can be consumed only once', function (): void {
    Notification::fake();
    $access = app(ParentStudentAccessService::class);
    $email = 'one-use-parent@example.test';
    $access->startChallenge($email, $this->school->id, $this->schoolyear->id);
    $code = lastAdminEmailCode();

    expect($access->verifyChallenge($code, $email, $this->school->id, $this->schoolyear->id))->toBeTrue()
        ->and($access->verifyChallenge($code, $email, $this->school->id, $this->schoolyear->id))->toBeFalse();
});

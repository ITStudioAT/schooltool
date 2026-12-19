<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('records successful Schooltool logins for teachers who never open SEPP', function () {
    [$school, $year] = seppUsageSchool();
    $teacher = seppUsageUser($year, 'teacher');
    $credentials = [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'school' => ['id' => $school->id],
        'email' => $teacher->email,
        'password' => 'password',
    ];
    $url = '/api/admin/login_step_2';

    $this->postJson($url, ['data' => array_replace($credentials, ['password' => 'invalid-password'])])->assertUnauthorized();
    $this->assertDatabaseCount('sepp_usage_events', 0);

    $this->travelTo(now()->setDate(2026, 12, 4)->setTime(8, 15, 0));
    $success = $this->postJson($url, ['data' => $credentials])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertDatabaseHas('sepp_usage_events', [
        'user_id' => $teacher->id,
        'school_id' => $school->id,
        'context' => 'teacher',
        'action' => 'login',
        'occurred_at' => now('UTC')->toDateTimeString(),
    ]);

    carryAdminSessionCookie($this, $success);
    $this->app['auth']->forgetGuards();
    $this->withHeader('Origin', config('app.url'))->getJson('/api/admin/config')->assertOk();
    $this->assertDatabaseCount('sepp_usage_events', 1);

    $administrator = seppUsageUser($year, 'admin');
    $this->postJson($url, ['data' => array_replace($credentials, ['email' => $administrator->email])])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    $this->assertDatabaseCount('sepp_usage_events', 1);
});

it('counts distinct actions and repetitions while binding reports to the current school and administrator roles', function () {
    $this->freezeSecond();
    [, $year] = seppUsageSchool();
    [, $otherYear] = seppUsageSchool();
    $staff = seppUsageUser($year, 'studentstimetables_moderator');
    $reader = seppUsageUser($year, 'studentstimetables_admin');
    $student = seppUsageUser($year, 'studentstimetables_user');
    $other = seppUsageUser($otherYear, 'studentstimetables_moderator');
    $adminUsage = '/api/admin/students-timetables/usage';
    $studentUsage = '/api/homepage/students-timetables/usage';

    $this->withHeader('Origin', config('app.url'))->getJson($adminUsage)->assertUnauthorized();
    $this->actingAs($staff)->getJson($adminUsage)->assertForbidden();

    $click = ['action' => 'entry', 'request_id' => (string) Str::uuid()];
    $this->postJson($adminUsage, $click + ['user_id' => $student->id, 'school_id' => $otherYear->school_id])->assertNoContent();
    $this->postJson($adminUsage, $click)->assertNoContent();
    $this->travel(2)->minutes();
    foreach (['entry', 'student_selected', 'create_timetable', 'manual_timetable', 'without_student', 'without_student_continue', 'availability'] as $action) {
        $this->postJson($adminUsage, ['action' => $action, 'request_id' => (string) Str::uuid()])->assertNoContent();
    }

    $this->actingAs($student)->getJson($adminUsage)->assertForbidden();
    $this->postJson($adminUsage, $click)->assertForbidden();
    foreach (['entry', 'entry', 'empty_timetable', 'personal_timetable', 'published_timetable'] as $action) {
        $this->postJson($studentUsage, ['action' => $action, 'request_id' => (string) Str::uuid()])->assertNoContent();
    }
    $this->postJson($studentUsage, ['action' => 'manual_saved', 'request_id' => (string) Str::uuid()])->assertJsonValidationErrors('action');
    $this->assertDatabaseCount('sepp_usage_events', 13);

    $this->actingAs($other)->postJson($adminUsage, $click)->assertNoContent();
    $this->actingAs($reader)->getJson($adminUsage)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonCount(11, 'data')
        ->assertJsonFragment(['user_id' => $staff->id, 'context' => 'teacher', 'action' => 'entry', 'total' => 2])
        ->assertJsonFragment(['user_id' => $student->id, 'context' => 'student', 'action' => 'entry', 'total' => 2])
        ->assertJsonMissing(['user_id' => $other->id]);
    $timesUrl = $adminUsage.'?context=teacher&action=entry&user_id=';
    $times = $this->getJson($timesUrl.$staff->id)->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($times[0])->toBe(now('UTC')->toIso8601String())
        ->and($times[1])->toBe(now('UTC')->subMinutes(2)->toIso8601String());
    $this->getJson($timesUrl.$other->id)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($adminUsage.'?search='.$student->id)->assertOk()->assertJsonCount(4, 'data');
    $this->getJson($adminUsage.'?search='.$other->id)->assertOk()->assertJsonCount(0, 'data');
});

it('aggregates all matching events and shares the Vienna date range across both detail paths', function () {
    [$school, $year] = seppUsageSchool();
    [$foreignSchool, $foreignYear] = seppUsageSchool();
    $reader = seppUsageUser($year, 'studentstimetables_admin');
    $teacher = seppUsageUser($year, 'teacher');
    $student = seppUsageUser($year, 'studentstimetables_user');
    $foreign = seppUsageUser($foreignYear, 'studentstimetables_user');
    $extraUsers = User::factory()->count(25)->create(['school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $event = fn (User $actor, string $context, string $action, string $time, ?int $schoolId = null): array => [
        'school_id' => $schoolId ?? $actor->school_id,
        'user_id' => $actor->id,
        'context' => $context,
        'action' => $action,
        'occurred_at' => $time,
    ];
    DB::table('sepp_usage_events')->insert([
        ...$extraUsers->map(fn (User $user): array => $event($user, 'student', 'entry', '2026-03-29 12:00:00'))->all(),
        $event($student, 'student', 'entry', '2026-03-28 22:59:59'),
        $event($student, 'student', 'entry', '2026-03-28 23:00:00'),
        $event($student, 'student', 'entry', '2026-03-29 12:00:00'),
        $event($student, 'student', 'entry', '2026-03-29 21:59:59'),
        $event($student, 'student', 'entry', '2026-03-29 22:00:00'),
        $event($student, 'student', 'manual_saved', '2026-03-29 12:00:00'),
        $event($teacher, 'teacher', 'login', '2026-03-29 12:00:00'),
        $event($foreign, 'student', 'entry', '2026-03-29 12:00:00'),
        $event($foreign, 'student', 'entry', '2026-03-29 12:00:00', $school->id),
        $event($student, 'student', 'entry', '2026-03-29 12:00:00', $foreignSchool->id),
    ]);

    $url = '/api/admin/students-timetables/usage';
    $dateRange = 'from=2026-03-29&until=2026-03-29';
    $this->withHeader('Origin', config('app.url'))->actingAs($student)
        ->getJson($url.'?view=summary&'.$dateRange)->assertForbidden();
    $this->actingAs($reader)
        ->getJson($url.'?view=summary&page=2&'.$dateRange)
        ->assertOk()->assertJsonPath('data.student', [
            'events' => 29, 'users' => 26, 'entries' => 28, 'logins' => 0, 'manual_saves' => 1,
        ])->assertJsonPath('data.teacher', [
            'events' => 1, 'users' => 0, 'entries' => 0, 'logins' => 1, 'manual_saves' => 0,
        ]);
    $this->getJson($url.'?view=summary&context=teacher&'.$dateRange)->assertOk()
        ->assertJsonPath('data.student.events', 0)->assertJsonPath('data.teacher.logins', 1);
    $this->getJson($url.'?view=summary&from=2026-03-30')->assertOk()
        ->assertJsonPath('data.teacher.events', 0)->assertJsonPath('data.student.entries', 1);
    $this->getJson($url.'?view=summary&from=2026-04-01')->assertOk()
        ->assertJsonPath('data.teacher.events', 0)->assertJsonPath('data.student.events', 0);
    $this->getJson($url.'?view=summary&from=2026-03-30&until=2026-03-29')->assertJsonValidationErrors('until');

    $this->getJson($url.'?view=people&context=student&'.$dateRange)->assertOk()
        ->assertJsonCount(25, 'data')->assertJsonPath('last_page', 2);
    $this->getJson($url.'?view=people&search='.$student->id.'&'.$dateRange)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.total', 4);
    $this->getJson($url.'?user_id='.$student->id.'&'.$dateRange)->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.total', 3);
    $this->getJson($url.'?view=actions&context=student&'.$dateRange)->assertOk()
        ->assertExactJson(['data' => [
            ['context' => 'student', 'action' => 'entry', 'total' => 28],
            ['context' => 'student', 'action' => 'manual_saved', 'total' => 1],
        ], 'page' => 1, 'last_page' => 1]);
    $this->getJson($url.'?context=student&action=manual_saved&'.$dateRange)->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.user_id', $student->id);
    $this->getJson($url.'?user_id='.$student->id.'&context=student&action=entry&'.$dateRange)->assertOk()
        ->assertJsonPath('data', ['2026-03-29T21:59:59+00:00', '2026-03-29T12:00:00+00:00', '2026-03-28T23:00:00+00:00']);
});

function seppUsageSchool(): array
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create([
        'school_id' => $school->id,
        'active_schoolyear_id' => $year->id,
        'students_timetables_visible_admin' => true,
        'students_timetables_visible_user' => true,
    ]);
    grantSchoolToolLicenceForTests($school, 'StudentsTimetables');

    return [$school, $year];
}

function seppUsageUser(Schoolyear $year, string $role): User
{
    Role::findOrCreate($role, 'web');

    return User::factory()->create([
        'school_id' => $year->school_id,
        'schoolyear_id' => $year->id,
        'confirmed_at' => now(),
        'is_active' => true,
        'is_2fa' => false,
    ])->assignRole($role);
}

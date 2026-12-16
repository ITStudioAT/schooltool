<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\StudentsTimetables\StudentTimetableV4WeekCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('alternates from the first school week across the ISO year boundary', function (string $start, string $next) {
    $year = new Schoolyear(['from' => '2026-09-07', 'until' => '2027-07-04']);
    $year->forceFill(['sepp_first_week_monday' => '2026-09-07', 'sepp_first_week' => $start]);
    $cycle = new StudentTimetableV4WeekCycle($year);

    expect($cycle->weekOf('2026-09-07'))->toBe($start)
        ->and($cycle->weekOf('2026-09-14'))->toBe($next)
        ->and($cycle->weekOf('2026-12-28'))->toBe($start)
        ->and($cycle->weekOf('2027-01-04'))->toBe($next)
        ->and($cycle->weekOf('5.1.2027'))->toBe($next)
        ->and($cycle->weekOf('05.01.'))->toBeNull()
        ->and($cycle->weekOf('2027-01-11'))->toBe($start)
        ->and($cycle->weekOf('2027-03-29'))->toBe($next)
        ->and($cycle->weekForDates(['2026-12-31', '2027-01-14']))->toBe($start)
        ->and($cycle->weekForDates(['2026-12-28', '2027-01-04']))->toBeNull()
        ->and($cycle->weekForDates(['2026-12-28', '2027-02-29']))->toBeNull()
        ->and($cycle->weekForDates([]))->toBeNull()
        ->and($cycle->weekOf('2026-09-06'))->toBeNull()
        ->and($cycle->weekOf('2027-09-07'))->toBeNull();
})->with([['A', 'B'], ['B', 'A']]);

it('stores a validated assignment for the selected schoolyear and shares it with SEPP administrators', function () {
    [$actor, $year, $tool] = seppWeekActor();
    $peer = seppWeekUser($year);
    $otherYear = Schoolyear::factory()->create(['school_id' => $year->school_id, 'from' => '2027-09-06', 'until' => '2028-07-02']);
    [, $foreignYear] = seppWeekActor();
    $last = ['schoolyear_id' => $year->id, 'monday' => '2026-09-14', 'first_week' => 'B'];
    $path = '/api/admin/students-timetables/weeks';

    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($actor)->getJson($path)->assertOk()
        ->assertJsonPath('data.monday', '2026-09-07')
        ->assertJsonPath('data.sunday', '2026-09-13')
        ->assertJsonPath('data.first_week', null);
    $this->putJson($path, array_replace($last, ['first_week' => 'C']))->assertJsonValidationErrors('first_week');
    $this->putJson($path, array_replace($last, ['monday' => '2026-09-15']))->assertJsonValidationErrors('monday');
    $this->putJson($path, array_replace($last, ['monday' => '2027-09-06']))->assertJsonValidationErrors('monday');
    $this->putJson($path, array_replace($last, ['schoolyear_id' => $otherYear->id]))->assertConflict();
    $this->putJson($path, array_replace($last, ['schoolyear_id' => $foreignYear->id]))->assertConflict();
    $this->putJson($path, $last)->assertOk()->assertJsonPath('data.first_week', 'B');
    $this->actingAs($peer)->getJson($path)->assertOk()->assertJsonPath('data.monday', '2026-09-14')
        ->assertJsonPath('data.sunday', '2026-09-20')->assertJsonPath('data.first_week', 'B');
    $this->actingAs(seppWeekUser($year, 'studentstimetables_moderator'))->putJson($path, $last)->assertForbidden();
    $this->actingAs(seppWeekUser($otherYear))->getJson($path)->assertOk()->assertJsonPath('data.first_week', null);
    $this->actingAs(seppWeekUser($foreignYear))->getJson($path)->assertOk()->assertJsonPath('data.first_week', null);
    $this->assertDatabaseHas('schoolyears', ['id' => $year->id, 'sepp_first_week' => 'B']);
    $tool->update(['version_four_features' => ['admin_design' => false]]);
    $this->actingAs($actor->fresh())->getJson($path)->assertNotFound();
});

it('restricts reading and editing the V4 week settings to superadmins and TT admins', function (string $role, bool $allowed) {
    [, $year] = seppWeekActor();
    $user = seppWeekUser($year, $role);
    $path = '/api/admin/students-timetables/weeks';
    $assignment = ['schoolyear_id' => $year->id, 'monday' => '2026-09-07', 'first_week' => 'B'];

    $this->actingAs($user);
    $this->getJson($path)->assertStatus($allowed ? 200 : 403);
    $this->putJson($path, $assignment)->assertStatus($allowed ? 200 : 403);
    expect($year->refresh()->sepp_first_week)->toBe($allowed ? 'B' : null);
})->with([
    'Superadmin' => ['super_admin', true],
    'TT-Admin' => ['studentstimetables_admin', true],
    'allgemeiner Admin' => ['admin', false],
    'TT-Moderator' => ['studentstimetables_moderator', false],
    'Lehrkraft' => ['teacher', false],
]);

/** @return array{User, Schoolyear, SchoolTool} */
function seppWeekActor(): array
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create([
        'school_id' => $school->id, 'name' => '2026/27', 'from' => '2026-09-07', 'until' => '2027-07-04', 'sem_2_start' => '2027-02-15',
    ]);
    $tool = SchoolTool::factory()->create([
        'school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'students_timetables_visible_admin' => true, 'version_four_features' => ['admin_design' => true],
    ]);
    grantSchoolToolLicenceForTests($school, 'StudentsTimetables');

    return [seppWeekUser($year), $year, $tool];
}

function seppWeekUser(Schoolyear $year, string $role = 'studentstimetables_admin'): User
{
    Role::findOrCreate($role, 'web');
    $user = User::factory()->create(['school_id' => $year->school_id, 'schoolyear_id' => $year->id]);
    $user->assignRole($role);

    return $user;
}

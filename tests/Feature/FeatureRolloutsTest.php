<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function rolloutAccount(Schoolyear $year, string $role, array $attributes = []): User
{
    $account = User::factory()->create(array_replace([
        'school_id' => $year->school_id,
        'schoolyear_id' => $year->id,
        'is_active' => true,
    ], $attributes));
    $account->assignRole(Role::findOrCreate($role, 'web'));

    return $account;
}

beforeEach(function () {
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->tool = SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'version_four_visible' => false,
        'version_four_features' => ['elections' => true, 'matura' => false],
    ]);
    $this->manager = rolloutAccount($this->year, 'super_admin');
    $this->teacher = rolloutAccount($this->year, 'teacher', ['first_name' => 'Pilot', 'last_name' => 'Beispiel']);
    $this->updateUrl = route('admin.featureRollouts.update', ['feature' => 'elections']);
});

test('preserves the previous election release until the first explicit setting', function () {
    $this->actingAs($this->manager)->get(route('admin.featureRollouts'))->assertOk();
    $this->getJson(route('admin.featureRollouts.index'))->assertOk()
        ->assertJsonPath('features.0.mode', 'legacy')
        ->assertJsonPath('features.0.revision', 0);

    $classes = route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]);
    $this->getJson($classes)->assertOk();
    $this->actingAs($this->teacher)->getJson($classes)->assertForbidden();
    expect($this->tool->fresh()->version_four_features)->not->toHaveKey('rollouts');
});

test('applies pilot and off modes to both the menu and the protected API', function () {
    $this->actingAs($this->manager)->putJson($this->updateUrl, [
        'mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => [$this->teacher->id],
    ])->assertOk()
        ->assertJsonPath('feature.mode', 'pilot')
        ->assertJsonPath('feature.pilots.0.id', $this->teacher->id)
        ->assertJsonPath('feature.revision', 1);

    $classes = route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]);
    $notSelected = rolloutAccount($this->year, 'teacher');
    $this->actingAs($notSelected)->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('helpers_features.elections', false)
        ->assertJsonPath('capabilities.helpers', false);
    $this->getJson($classes)->assertForbidden();

    $this->actingAs($this->teacher)->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('helpers_features.elections', true)
        ->assertJsonPath('capabilities.helpers', true);
    $this->getJson($classes)->assertOk();

    $this->actingAs($this->manager)->putJson($this->updateUrl, [
        'mode' => 'off', 'revision' => 1,
    ])->assertOk()->assertJsonPath('feature.pilots', []);
    $this->getJson($classes)->assertForbidden();
    $this->actingAs($this->teacher)->getJson($classes)->assertForbidden();
});

test('binds a pilot to its school and does not give a new role', function () {
    $otherSchool = School::factory()->create();
    $otherYear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    $student = rolloutAccount($this->year, 'student');

    $this->actingAs($this->manager)->putJson($this->updateUrl, [
        'mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => [$student->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('pilot_user_ids');
    $this->putJson($this->updateUrl, [
        'mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => [$this->teacher->id],
    ])->assertOk();

    $this->teacher->update(['school_id' => $otherSchool->id, 'schoolyear_id' => $otherYear->id]);
    $this->actingAs($this->teacher->fresh())->getJson(route('admin.helpers.classes', ['schoolyear_id' => $otherYear->id]))
        ->assertForbidden();

    $this->actingAs($this->manager)->putJson($this->updateUrl, [
        'mode' => 'all', 'revision' => 1,
    ])->assertOk();
    $this->actingAs($student)->getJson(route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]))
        ->assertForbidden();
    $this->actingAs($this->teacher->fresh())->getJson(route('admin.helpers.classes', ['schoolyear_id' => $otherYear->id]))
        ->assertOk();
    $this->getJson(route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]))->assertNotFound();
});

test('restricts management and school-scoped account search to active super admins', function () {
    $otherSchool = School::factory()->create();
    $otherYear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    rolloutAccount($otherYear, 'teacher', ['first_name' => 'Pilot']);
    rolloutAccount($this->year, 'student', ['first_name' => 'Pilot']);
    rolloutAccount($this->year, 'teacher', ['first_name' => 'Pilot', 'is_active' => false]);
    $search = route('admin.featureRollouts.pilotUsers', ['school_id' => $this->school->id, 'search' => 'Pilot']);

    $this->getJson(route('admin.featureRollouts.index'))->assertUnauthorized();
    $this->actingAs($this->teacher)->get(route('admin.featureRollouts'))->assertForbidden();
    $this->getJson($search)->assertForbidden();
    $this->putJson($this->updateUrl, ['mode' => 'off', 'revision' => 0])->assertForbidden();

    $this->actingAs($this->manager)->getJson($search)->assertOk()
        ->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.id', $this->teacher->id)
        ->assertJsonMissingPath('users.0.email');
});

test('rejects unknown features, empty pilots and stale changes without overwriting other settings', function () {
    $this->actingAs($this->manager)->putJson(route('admin.featureRollouts.update', ['feature' => 'unknown']), [
        'mode' => 'off', 'revision' => 0,
    ])->assertNotFound();
    $this->putJson($this->updateUrl, ['mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => []])
        ->assertUnprocessable();
    $this->putJson($this->updateUrl, ['mode' => 'off', 'revision' => 0])->assertOk();
    $this->putJson($this->updateUrl, ['mode' => 'all', 'revision' => 0])->assertConflict();

    $this->postJson('/api/admin/school_tools/save_module_statuses', [
        'data' => ['id' => $this->tool->id, 'version_four_features' => ['matura' => true]],
    ])->assertOk();

    expect($this->tool->fresh()->version_four_features)->toMatchArray([
        'elections' => true,
        'matura' => true,
        'rollouts' => ['elections' => ['mode' => 'off', 'revision' => 1, 'accounts' => []]],
    ]);
});

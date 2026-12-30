<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\User;
use App\Models\UserLicence;
use App\Services\LicenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('a super admin grants a user licence without a school licence and can revoke it', function () {
    $this->travelTo(now()->setDate(2026, 12, 30));
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $teacher = Role::findOrCreate('teacher', 'web');
    $person = User::factory()->create(['school_id' => $school->id, 'is_active' => true, 'first_name' => 'Beispiel']);
    $otherPerson = User::factory()->create(['school_id' => $otherSchool->id, 'is_active' => true, 'first_name' => 'Beispiel']);
    $unlicensed = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $person->assignRole($teacher);
    $otherPerson->assignRole($teacher);
    $unlicensed->assignRole($teacher);
    $superAdmin = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $superAdmin->assignRole(Role::findOrCreate('super_admin', 'web'));
    $module = Licence::create(['name' => 'Lehrertool', 'long_name' => 'Unterricht']);

    $this->actingAs($superAdmin);
    $index = route('admin.user-licences.index');
    $this->getJson($index)->assertOk()->assertJsonCount(0, 'models');
    $model = $this->postJson($index, [
        'licence_id' => $module->id,
        'name' => 'Unterricht persönlich',
        'role_names' => ['teacher'],
    ])->assertCreated()->assertJsonPath('module_name', 'Lehrertool')->json('id');
    $listing = route('admin.user-licences.users', ['userLicence' => $model, 'school' => $school]);
    $target = route('admin.user-licences.grant', ['userLicence' => $model, 'school' => $school, 'user' => $person]);
    $other = route('admin.user-licences.grant', ['userLicence' => $model, 'school' => $school, 'user' => $otherPerson]);
    $dates = ['valid_from' => '2026-12-30', 'valid_until' => '2027-01-31'];
    $service = app(LicenceService::class);

    $this->getJson($listing)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($listing.'?search=Beispiel')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $person->id);
    $this->putJson($other, $dates)->assertNotFound();
    $this->putJson($target, [...$dates, 'valid_until' => '2026-12-29'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
    $this->putJson($target, $dates)->assertNoContent();
    $this->putJson($target, $dates)->assertNoContent();

    $this->getJson('/api/admin/licences')->assertOk()
        ->assertJsonPath('data.0.licence_type_locked', true)
        ->assertJsonPath('data.0.licence_type', null)
        ->assertJsonPath('data.0.licence_type_display', 'user');
    $this->putJson("/api/admin/licences/{$module->id}", [
        'id' => $module->id,
        'name' => $module->name,
        'start_day_month' => '01.09.',
        'licence_type' => 'school',
    ])->assertConflict();

    $this->assertDatabaseCount('user_licence_grants', 1);
    $this->assertDatabaseMissing('school_licences', ['school_id' => $school->id, 'licence_id' => $module->id]);
    $this->getJson($listing)->assertOk()->assertJsonPath('data.0.grant.valid_until', '2027-01-31');
    $this->actingAs($person)->postJson('/api/admin/schools/load_school_infos', ['school_id' => $school->id])
        ->assertOk()->assertJsonPath('personal_licences.0.name', 'Unterricht persönlich')->assertJsonCount(0, 'licences');
    $this->actingAs($unlicensed)->postJson('/api/admin/schools/load_school_infos', ['school_id' => $school->id])
        ->assertOk()->assertJsonCount(0, 'personal_licences');
    $this->actingAs($superAdmin);
    expect($service->toolAccessStatusForUser($person, $school, 'Lehrertool', ['teacher']))->toBe('active')
        ->and($service->toolAccessStatusesForUser($person, $school, ['Lehrertool' => ['teacher']]))->toBe(['Lehrertool' => 'active'])
        ->and($service->toolAccessStatusForUser($person, $school, 'Lehrertool', ['admin']))->toBe('missing')
        ->and($service->toolAccessStatusForUser($person, $otherSchool, 'Lehrertool', ['teacher']))->toBe('missing')
        ->and($service->toolAccessStatusForUser($unlicensed, $school, 'Lehrertool', ['teacher']))->toBe('missing')
        ->and($service->toolAccessStatusForUser(null, $school, 'Lehrertool'))->toBe('missing')
        ->and($service->licenceStatus($school, 'Lehrertool'))->toBe('missing');

    $this->travelTo(now()->setDate(2027, 2, 1));
    expect($service->toolAccessStatusForUser($person, $school, 'Lehrertool', ['teacher']))->toBe('expired')
        ->and($service->toolAccessStatusesForUser($person, $school, ['Lehrertool' => ['teacher']]))->toBe(['Lehrertool' => 'expired']);

    $this->deleteJson($target)->assertNoContent();
    $this->getJson($listing)->assertOk()->assertJsonCount(0, 'data');
    expect($service->toolAccessStatusForUser($person, $school, 'Lehrertool', ['teacher']))->toBe('missing');
});

test('only super admins can search accounts and edit direct user licences', function () {
    $school = School::factory()->create();
    $admin = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $module = Licence::create(['name' => 'Lehrertool']);
    $model = UserLicence::create(['licence_id' => $module->id, 'name' => 'Unterricht persönlich', 'role_names' => ['admin']]);
    $listing = route('admin.user-licences.users', ['userLicence' => $model, 'school' => $school, 'search' => 'Beispiel']);
    $grant = route('admin.user-licences.grant', ['userLicence' => $model, 'school' => $school, 'user' => $admin]);

    $this->getJson($listing)->assertUnauthorized();
    $this->actingAs($admin);
    $this->getJson($listing)->assertForbidden();
    $this->putJson($grant, ['valid_from' => '2026-12-30', 'valid_until' => '2027-01-31'])->assertForbidden();
    $this->putJson(route('admin.user-licences.update', $model), ['name' => 'Anders', 'role_names' => ['admin']])->assertForbidden();
    $this->deleteJson($grant)->assertForbidden();
    $this->assertDatabaseCount('user_licence_grants', 0);
});

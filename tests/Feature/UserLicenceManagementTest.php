<?php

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
    $module = moduleLicenceForTests('Lehrertool', ['name' => 'Lehrertool', 'long_name' => 'Unterricht']);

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
    $this->putJson("/api/admin/licences/{$module->id}", [
        'id' => $module->id,
        'name' => 'Neuer Modulname',
        'start_day_month' => '01.09.',
    ])->assertOk()->assertJsonPath('name', 'Neuer Modulname');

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
    $module = moduleLicenceForTests('Lehrertool');
    $model = UserLicence::create(['licence_id' => $module->id, 'name' => 'Unterricht persönlich', 'role_names' => ['admin']]);
    $listing = route('admin.user-licences.users', ['userLicence' => $model, 'school' => $school, 'search' => 'Beispiel']);
    $assignedUsers = route('admin.user-licences.assigned-users');
    $grant = route('admin.user-licences.grant', ['userLicence' => $model, 'school' => $school, 'user' => $admin]);
    $grantSelected = route('admin.user-licences.grant-selected', ['userLicence' => $model, 'school' => $school]);

    $this->getJson($listing)->assertUnauthorized();
    $this->getJson($assignedUsers)->assertUnauthorized();
    $this->postJson($grantSelected)->assertUnauthorized();
    $this->actingAs($admin);
    $this->getJson($listing)->assertForbidden();
    $this->getJson($assignedUsers)->assertForbidden();
    $this->postJson($grantSelected)->assertForbidden();
    $this->putJson($grant, ['valid_from' => '2026-12-30', 'valid_until' => '2027-01-31'])->assertForbidden();
    $this->putJson(route('admin.user-licences.update', $model), ['name' => 'Anders', 'role_names' => ['admin']])->assertForbidden();
    $this->deleteJson($grant)->assertForbidden();
    $this->assertDatabaseCount('user_licence_grants', 0);
});

test('a super admin can paginate distinct accounts with personal licence assignments across schools', function () {
    config(['schooltool.pagination' => 1]);
    $north = School::factory()->create(['long_name' => 'Schule Nord']);
    $south = School::factory()->create(['long_name' => 'Schule Süd']);
    $superAdmin = User::factory()->create(['school_id' => $north->id, 'is_active' => true]);
    $superAdmin->assignRole(Role::findOrCreate('super_admin', 'web'));
    $first = User::factory()->create(['school_id' => $north->id, 'first_name' => 'Alex', 'last_name' => 'Beispiel']);
    $second = User::factory()->create(['school_id' => $south->id, 'first_name' => 'Alex', 'last_name' => 'Beispiel']);
    $withoutPersonalAssignment = User::factory()->create(['school_id' => $north->id]);
    $module = moduleLicenceForTests('Lehrertool');
    $otherModule = moduleLicenceForTests('Restaurant');
    $model = $module->directUserLicences()->create(['name' => 'Unterricht persönlich', 'role_names' => ['teacher']]);
    $otherModel = $otherModule->directUserLicences()->create(['name' => 'Mensa persönlich', 'role_names' => ['teacher']]);
    $dates = ['valid_from' => '2025-01-01', 'valid_until' => '2025-12-31'];
    $model->grants()->create(['user_id' => $first->id, 'school_id' => $north->id, ...$dates]);
    $otherModel->grants()->create(['user_id' => $first->id, 'school_id' => $north->id, ...$dates]);
    $module->schoolUserLicences()->create([
        'user_id' => $second->id, 'school_id' => $south->id, 'assignment_type' => 'user', 'is_active' => true,
    ]);
    $module->schoolUserLicences()->create([
        'user_id' => $withoutPersonalAssignment->id, 'school_id' => $north->id, 'assignment_type' => 'admin', 'is_active' => true,
    ]);
    $otherModule->schoolUserLicences()->create([
        'user_id' => $withoutPersonalAssignment->id, 'school_id' => $north->id, 'assignment_type' => 'user', 'is_active' => false,
    ]);

    $this->actingAs($superAdmin);
    $this->getJson(route('admin.user-licences.assigned-users'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0', ['id' => $first->id, 'name' => 'Alex Beispiel', 'school_name' => 'Schule Nord'])
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2);
    $this->getJson(route('admin.user-licences.assigned-users', ['page' => 2]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0', ['id' => $second->id, 'name' => 'Alex Beispiel', 'school_name' => 'Schule Süd'])
        ->assertJsonPath('meta.current_page', 2);
});

test('a super admin sees existing grants and eligible accounts and can grant a selection without overwriting existing dates', function () {
    $school = School::factory()->create();
    $superAdmin = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $superAdmin->assignRole(Role::findOrCreate('super_admin', 'web'));
    $teacher = Role::findOrCreate('teacher', 'web');
    $module = moduleLicenceForTests('Lehrertool');
    $model = UserLicence::create(['licence_id' => $module->id, 'name' => 'Unterricht persönlich', 'role_names' => ['teacher']]);
    $existing = User::factory()->create(['school_id' => $school->id, 'is_active' => true, 'last_name' => 'Zulu']);
    $existing->assignRole($teacher);
    $first = User::factory()->create(['school_id' => $school->id, 'is_active' => true, 'last_name' => 'Alpha']);
    $first->assignRole($teacher);
    $second = User::factory()->create(['school_id' => $school->id, 'is_active' => null, 'last_name' => 'Beta']);
    $second->assignRole($teacher);
    $inactive = User::factory()->create(['school_id' => $school->id, 'is_active' => false]);
    $inactive->assignRole($teacher);
    $foreign = User::factory()->create(['school_id' => School::factory(), 'is_active' => true]);
    $foreign->assignRole($teacher);
    $model->grants()->create([
        'school_id' => $school->id, 'user_id' => $existing->id, 'valid_from' => '2025-01-01', 'valid_until' => '2025-12-31',
    ]);

    $this->actingAs($superAdmin);
    $parameters = ['userLicence' => $model, 'school' => $school];
    $this->getJson(route('admin.user-licences.users', [...$parameters, 'include_eligible' => 1]))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $existing->id)
        ->assertJsonPath('data.0.grant.valid_until', '2025-12-31')
        ->assertJsonPath('data.1.id', $first->id)
        ->assertJsonPath('data.1.grant', null)
        ->assertJsonPath('data.2.id', $second->id);

    $url = route('admin.user-licences.grant-selected', $parameters);
    $dates = ['valid_from' => '2027-01-01', 'valid_until' => '2027-12-31'];
    $this->postJson($url, [...$dates, 'user_ids' => [$first->id, $first->id]])->assertUnprocessable();
    $this->postJson($url, [...$dates, 'user_ids' => [$first->id, $inactive->id]])->assertUnprocessable();
    $this->postJson($url, [...$dates, 'user_ids' => [$first->id, $foreign->id]])->assertUnprocessable();
    $this->postJson($url, [...$dates, 'user_ids' => [$first->id, $superAdmin->id]])->assertUnprocessable();
    $this->assertDatabaseCount('user_licence_grants', 1);

    $selection = [...$dates, 'user_ids' => [$existing->id, $first->id, $second->id]];
    $this->postJson($url, $selection)->assertOk()->assertJsonPath('granted', 2);
    $this->postJson($url, $selection)->assertOk()->assertJsonPath('granted', 0);
    $this->assertDatabaseCount('user_licence_grants', 3);
    $this->assertDatabaseHas('user_licence_grants', [
        'user_licence_id' => $model->id, 'school_id' => $school->id, 'user_id' => $existing->id, 'valid_until' => '2025-12-31',
    ]);
    foreach ([$first, $second] as $account) {
        $this->assertDatabaseHas('user_licence_grants', [
            'user_licence_id' => $model->id, 'school_id' => $school->id, 'user_id' => $account->id, ...$dates,
        ]);
    }
});

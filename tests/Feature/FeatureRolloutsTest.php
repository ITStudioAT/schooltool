<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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
        'active_schoolyear_id' => $this->year->id,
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
        ->assertJsonFragment([
            'key' => 'elections', 'mode' => 'legacy', 'revision' => 0,
            'effective_mode' => 'super_admin', 'status_note' => null,
        ]);

    $classes = route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]);
    $this->getJson($classes)->assertOk();
    $this->actingAs($this->teacher)->getJson($classes)->assertForbidden();
    expect($this->tool->fresh()->version_four_features)->not->toHaveKey('rollouts');
});

test('lists all twelve functions as independent settings and saves a non-election rollout', function () {
    $data = $this->actingAs($this->manager)->getJson(route('admin.featureRollouts.index'))->assertOk()
        ->assertJsonCount(12, 'features')
        ->json('features');

    expect(array_column($data, 'key'))->toEqualCanonicalizing([
        'register', 'teaching', 'materials', 'restaurant', 'aba', 'students_timetables',
        'elections', 'matura', 'homepage', 'tutoring_dashboard', 'admin_design', 'sepp',
    ])->and(array_unique(array_column($data, 'mode')))->toBe(['legacy'])
        ->and(array_column($data, 'effective_mode', 'key'))->toMatchArray([
            'matura' => 'off',
            'homepage' => 'all',
            'elections' => 'super_admin',
        ]);

    $this->putJson(route('admin.featureRollouts.update', ['feature' => 'matura']), [
        'mode' => 'off', 'revision' => 0,
    ])->assertOk()->assertJsonPath('feature.mode', 'off')->assertJsonPath('feature.revision', 1);
    $this->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('helpers_features.elections', true)
        ->assertJsonPath('helpers_features.matura', false);
    $this->putJson(route('admin.featureRollouts.update', ['feature' => 'matura']), [
        'mode' => 'all', 'revision' => 1,
    ])->assertOk();
    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('helpers_features.matura', true);
});

test('reports module visibility separately when the admin area and public access differ', function () {
    $this->tool->update([
        'register_visible_admin' => true,
        'register_visible_user' => false,
        'register_user_test_mode' => false,
        'register_user_comming_soon' => true,
        'restaurant_visible_admin' => false,
        'restaurant_visible_user' => false,
        'restaurant_user_test_mode' => false,
        'restaurant_user_comming_soon' => true,
    ]);

    $data = $this->actingAs($this->manager)->getJson(route('admin.featureRollouts.index'))->assertOk()->json('features');
    $features = array_column($data, null, 'key');

    expect($features['register'])->toMatchArray([
        'mode' => 'legacy',
        'effective_mode' => 'all',
        'status_note' => 'Adminbereich: Für alle Berechtigten. Schüler und Öffentlichkeit: Aus.',
    ])->and($features['restaurant'])->toMatchArray(['mode' => 'legacy', 'effective_mode' => 'off']);
    expect($this->tool->fresh()->version_four_features)->not->toHaveKey('rollouts');

    $this->putJson(route('admin.featureRollouts.update', ['feature' => 'restaurant']), [
        'mode' => 'all', 'revision' => 0,
    ])->assertOk()
        ->assertJsonPath('feature.mode', 'all')
        ->assertJsonPath('feature.effective_mode', 'off');
});

test('offers both admin roles for licensed module releases without overriding selected roles', function () {
    enableSchoolToolModuleForTests($this->school, 'aba');
    grantSchoolToolLicenceForTests($this->school, 'ABA');
    $admin = rolloutAccount($this->year, 'admin');

    $features = $this->actingAs($this->manager)->getJson(route('admin.featureRollouts.index'))->assertOk()->json('features');
    $featuresByKey = array_column($features, null, 'key');

    foreach (['register', 'teaching', 'materials', 'restaurant', 'aba'] as $module) {
        expect(array_column($featuresByKey[$module]['role_options'], 'name'))->toContain('admin', 'super_admin');
    }

    $this->putJson(route('admin.featureRollouts.update', ['feature' => 'aba']), [
        'audience' => 'admin', 'mode' => 'all', 'revision' => 0, 'role_names' => ['super_admin'],
    ])->assertOk();
    $this->get('/admin/aba')->assertOk();

    $this->actingAs($admin);
    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.aba', false);
    $this->get('/admin/aba')->assertForbidden();
    $this->getJson('/api/admin/abas')->assertForbidden();
});

test('enforces the super admin mode on the protected feature and does not require pilot accounts', function () {
    $this->tool->update(['version_four_visible' => true]);
    $schoolAdmin = rolloutAccount($this->year, 'admin');
    $classes = route('admin.helpers.classes', ['schoolyear_id' => $this->year->id]);
    $payload = ['mode' => 'super_admin', 'revision' => 0, 'pilot_user_ids' => []];

    $this->actingAs($schoolAdmin)->getJson($classes)->assertOk();
    $this->putJson($this->updateUrl, $payload)->assertForbidden();

    $this->actingAs($this->manager)->putJson($this->updateUrl, $payload)->assertOk()
        ->assertJsonPath('feature.mode', 'super_admin')
        ->assertJsonPath('feature.effective_mode', 'super_admin')
        ->assertJsonPath('feature.revision', 1)
        ->assertJsonCount(0, 'feature.pilots');
    $this->getJson($classes)->assertOk();

    $this->actingAs($schoolAdmin)->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('helpers_features.elections', false);
    $this->getJson($classes)->assertForbidden();
});

test('restricts a public design to active super admins without closing the homepage', function () {
    $inactiveAdmin = rolloutAccount($this->year, 'super_admin', ['is_active' => false]);
    $this->actingAs($this->manager)->putJson(route('admin.featureRollouts.update', ['feature' => 'homepage']), [
        'mode' => 'super_admin', 'revision' => 0, 'pilot_user_ids' => [],
    ])->assertOk()->assertJsonPath('feature.effective_mode', 'super_admin');

    $url = '/api/homepage/login_schools';
    $this->getJson($url)->assertOk()->assertJsonPath('homepage_design_enabled', true);
    $this->actingAs($inactiveAdmin)->getJson($url)->assertOk()->assertJsonPath('homepage_design_enabled', false);
    Auth::forgetGuards();
    $this->getJson($url)->assertOk()->assertJsonPath('homepage_design_enabled', false);
});

test('restricts public registration by rollout without granting a missing school licence', function () {
    $licence = moduleLicenceForTests('Anmeldetool');
    $this->school->licences()->attach($licence, ['valid_until' => now()->addYear()]);
    $this->tool->update(['register_visible_user' => true]);
    $url = '/api/homepage/register/config?school='.$this->school->short_name;
    $update = route('admin.featureRollouts.update', ['feature' => 'register']);

    $this->getJson($url)->assertOk();
    $this->actingAs($this->manager)->putJson($update, ['mode' => 'off', 'revision' => 0])->assertOk();
    Auth::forgetGuards();
    $this->getJson($url)->assertForbidden();

    $this->actingAs($this->manager)->putJson($update, ['mode' => 'all', 'revision' => 1])->assertOk();
    Auth::forgetGuards();
    $this->getJson($url)->assertOk();
    $this->school->licences()->detach($licence);
    $this->getJson($url)->assertForbidden();

    $this->actingAs($this->manager)->putJson($update, ['mode' => 'super_admin', 'revision' => 2])
        ->assertOk()->assertJsonPath('feature.effective_mode', 'super_admin');
    $this->getJson($url)->assertForbidden();
    $this->school->licences()->attach($licence, ['valid_until' => now()->addYear()]);
    $this->getJson($url)->assertOk();
    Auth::forgetGuards();
    $this->getJson($url)->assertForbidden();
});

test('lets only an existing selected student sign in to a module pilot', function () {
    $licence = moduleLicenceForTests('Lehrertool');
    $this->school->licences()->attach($licence, ['valid_until' => now()->addYear()]);
    $this->tool->update(['teaching_visible_user' => true]);
    $pilot = rolloutAccount($this->year, 'student', ['first_name' => 'Pilotkonto', 'password' => Hash::make('test-password-123')]);
    $other = rolloutAccount($this->year, 'student', ['password' => Hash::make('test-password-123')]);
    $update = route('admin.featureRollouts.update', ['feature' => 'teaching']);
    $search = route('admin.featureRollouts.pilotUsers', ['feature' => 'teaching', 'school_id' => $this->school->id, 'search' => 'Pilotkonto']);

    $this->actingAs($this->manager)->getJson($search)->assertOk()->assertJsonPath('users.0.id', $pilot->id);
    $this->putJson($update, ['mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => [$pilot->id]])->assertOk()
        ->assertJsonPath('feature.effective_mode', 'pilot')
        ->assertJsonPath('feature.status_note', 'Adminbereich: Aus. Schüler und Öffentlichkeit: Pilot.');
    Auth::forgetGuards();

    $credentials = [
        'type' => 'login_with_password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->year->id,
        'password' => 'test-password-123',
    ];
    $this->postJson('/api/homepage/student/login_step_password', [...$credentials, 'email' => $other->email])
        ->assertOk()->assertJsonPath('status', 'password_not_valid');
    $this->assertGuest();
    $this->postJson('/api/homepage/student/login_step_password', [...$credentials, 'email' => $pilot->email])
        ->assertOk()->assertJsonPath('status', 'login_ok');
    $this->assertAuthenticatedAs($pilot);
});

test('uses the old homepage design for guests while the new design is in pilot', function () {
    $pilot = rolloutAccount($this->year, 'student');
    $this->actingAs($this->manager)->putJson(route('admin.featureRollouts.update', ['feature' => 'homepage']), [
        'mode' => 'pilot', 'revision' => 0, 'pilot_user_ids' => [$pilot->id],
    ])->assertOk();
    Auth::forgetGuards();

    $this->getJson('/api/homepage/login_schools')->assertOk()->assertJsonPath('homepage_design_enabled', false);
    $this->actingAs($pilot)->getJson('/api/homepage/login_schools')->assertOk()->assertJsonPath('homepage_design_enabled', true);
});

test('stores and enforces SEPP admin roles and public access independently', function () {
    $this->tool->update(['students_timetables_visible_admin' => true, 'students_timetables_visible_user' => true]);
    $licence = moduleLicenceForTests('StudentsTimetables', ['long_name' => 'SEPP']);
    $this->school->licences()->attach($licence, ['valid_until' => now()->addYear()]);
    $moderator = rolloutAccount($this->year, 'studentstimetables_moderator');
    $administrator = rolloutAccount($this->year, 'studentstimetables_admin');
    $student = rolloutAccount($this->year, 'studentstimetables_user');
    $moderator->assignRole('studentstimetables_user');
    $adminUrl = '/api/admin/students-timetables/school-hours';
    $publicUrl = '/api/homepage/students-timetables/user';
    $update = route('admin.featureRollouts.update', ['feature' => 'students_timetables']);

    $this->actingAs($student)->getJson($publicUrl)->assertOk();
    $this->actingAs($administrator)->getJson($adminUrl)->assertOk();

    $this->actingAs($this->manager)->putJson($update, [
        'audience' => 'admin', 'mode' => 'all', 'revision' => 0, 'role_names' => ['studentstimetables_moderator'],
    ])->assertOk()
        ->assertJsonPath('feature.audiences.0.role_names', ['studentstimetables_moderator'])
        ->assertJsonPath('feature.audiences.0.revision', 1)
        ->assertJsonPath('feature.audiences.1.mode', 'legacy');
    $this->actingAs($student)->getJson($publicUrl)->assertOk();
    $this->actingAs($this->manager)->putJson($update, [
        'audience' => 'public', 'mode' => 'off', 'revision' => 0,
    ])->assertOk()
        ->assertJsonPath('feature.audiences.0.mode', 'all')
        ->assertJsonPath('feature.audiences.1.mode', 'off')
        ->assertJsonPath('feature.audiences.1.revision', 1);
    $this->putJson($update, ['mode' => 'all', 'revision' => 0])->assertConflict();
    $this->putJson($update, ['audience' => 'public', 'mode' => 'all', 'revision' => 0])->assertConflict();

    $this->actingAs($moderator)->getJson($adminUrl)->assertOk();
    $this->getJson($publicUrl)->assertForbidden();
    $this->actingAs($administrator)->getJson($adminUrl)->assertForbidden();
    $this->actingAs($student)->getJson($publicUrl)->assertForbidden();
});

test('validates administrative role choices and requires both the pilot account and an allowed role', function () {
    $this->tool->update(['students_timetables_visible_admin' => true]);
    $licence = moduleLicenceForTests('StudentsTimetables', ['long_name' => 'SEPP']);
    $this->school->licences()->attach($licence, ['valid_until' => now()->addYear()]);
    $pilot = rolloutAccount($this->year, 'studentstimetables_admin');
    $other = rolloutAccount($this->year, 'studentstimetables_admin');
    $moderator = rolloutAccount($this->year, 'studentstimetables_moderator');
    $update = route('admin.featureRollouts.update', ['feature' => 'students_timetables']);
    $adminUrl = '/api/admin/students-timetables/school-hours';
    $payload = ['audience' => 'admin', 'mode' => 'pilot', 'revision' => 0];

    $this->actingAs($this->manager)->putJson($update, [
        ...$payload, 'pilot_user_ids' => [$pilot->id], 'role_names' => ['studentstimetables_user'],
    ])->assertUnprocessable()->assertJsonValidationErrors('role_names');
    $this->putJson($update, [
        ...$payload, 'pilot_user_ids' => [$moderator->id], 'role_names' => ['studentstimetables_admin'],
    ])->assertUnprocessable()->assertJsonValidationErrors('pilot_user_ids');
    $this->putJson($update, [
        ...$payload, 'pilot_user_ids' => [$pilot->id], 'role_names' => ['studentstimetables_admin'],
    ])->assertOk();
    $this->putJson(route('admin.featureRollouts.update', ['feature' => 'elections']), [
        'audience' => 'public', 'mode' => 'off', 'revision' => 0,
    ])->assertNotFound();

    $this->actingAs($pilot)->getJson($adminUrl)->assertOk();
    $this->actingAs($other)->getJson($adminUrl)->assertForbidden();
    $pilot->syncRoles(['studentstimetables_moderator']);
    $this->actingAs($pilot)->getJson($adminUrl)->assertForbidden();
});

test('explains a missing licence and recognizes an unlimited hyphenated registration licence', function () {
    $this->manager->assignRole(Role::findOrCreate('register_admin', 'web'));
    $this->tool->update(['register_visible_admin' => true, 'register_visible_user' => true]);
    $licence = moduleLicenceForTests('Anmeldetool', [
        'name' => 'Anmelde-Tool', 'long_name' => 'Anmeldetool', 'is_selectable' => true,
        'school_licence_enabled' => true, 'licence_model' => ['licence_type' => Licence::TYPE_SCHOOL],
    ]);
    $this->actingAs($this->manager)->putJson(route('admin.featureRollouts.update', ['feature' => 'register']), [
        'audience' => 'admin', 'mode' => 'all', 'revision' => 0, 'role_names' => ['register_admin'],
    ])->assertOk()->assertJsonPath('feature.audiences.0.effective_mode', 'all')
        ->assertJsonPath('feature.audiences.0.status_note', 'Für dein Konto an der ausgewählten Schule fehlt eine passende Anmeldetool-Lizenz.');
    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.register_system', false);

    $this->school->licences()->attach($licence, ['valid_until' => null]);
    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.register_system', true);
    $response = $this->getJson(route('admin.featureRollouts.index'))->assertOk()->json('features');
    expect(array_column($response, null, 'key')['register']['audiences'][0]['status_note'])->toBeNull();
    $this->getJson('/api/homepage/register/config?school='.$this->school->short_name)
        ->assertOk()
        ->assertJsonPath('licence.name', 'Anmelde-Tool')
        ->assertJsonPath('licence.tool_key', 'Anmeldetool');
});

test('does not use an alias assignment to bypass an existing canonical registration licence', function () {
    $this->manager->assignRole(Role::findOrCreate('register_admin', 'web'));
    $this->tool->update(['register_visible_admin' => true, 'register_visible_user' => true]);
    $alias = Licence::create(['name' => 'Anmelde-Tool', 'long_name' => 'Alias', 'is_selectable' => true]);
    moduleLicenceForTests('Anmeldetool');
    $this->school->licences()->attach($alias, ['valid_until' => null]);
    $school = '?school='.$this->school->short_name;

    $this->actingAs($this->manager)->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.register_system', false);
    $this->getJson('/api/homepage/register/config'.$school)->assertForbidden();
    $this->getJson('/api/homepage/config'.$school)->assertOk()->assertJsonMissing(['tool_key' => 'Anmeldetool']);
});

test('keeps the original assigned licence id when the model is renamed through licence management', function () {
    $this->manager->assignRole(Role::findOrCreate('register_admin', 'web'));
    $this->tool->update(['register_visible_admin' => true, 'register_visible_user' => true]);
    $original = moduleLicenceForTests('Anmeldetool', ['long_name' => 'Anmeldung']);
    $this->school->licences()->attach($original, ['valid_until' => null]);
    $registerConfig = '/api/homepage/register/config?school='.$this->school->short_name;
    $update = "/api/admin/licences/{$original->id}";
    $data = ['id' => $original->id, 'name' => 'Schulanmeldung', 'start_day_month' => '01.08.'];

    $this->actingAs($this->manager)->getJson($registerConfig)->assertOk()->assertJsonPath('licence.id', $original->id);
    $this->putJson($update, $data)->assertOk()->assertJsonPath('name', 'Schulanmeldung');
    $replacement = Licence::create(['name' => 'Anmeldetool', 'long_name' => 'Neues Modell']);
    $this->school->licences()->attach($replacement, ['valid_until' => null]);
    $this->putJson($update, [...$data, 'id' => $replacement->id])
        ->assertUnprocessable()->assertJsonValidationErrors('id');

    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.register_system', true);
    $this->getJson($registerConfig)->assertOk()
        ->assertJsonPath('licence.id', $original->id)
        ->assertJsonPath('licence.name', 'Schulanmeldung')
        ->assertJsonPath('licence.tool_key', 'Anmeldetool');
    $this->school->licences()->detach($original);
    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.register_system', false);
    $this->getJson($registerConfig)->assertForbidden();
});

test('hides public restaurant content in both the homepage overview and its direct menu endpoint', function () {
    $site = '?school='.$this->school->short_name;
    $this->getJson('/api/homepage/restaurant/menu-plans'.$site)->assertOk();
    $this->actingAs($this->manager)->putJson(route('admin.featureRollouts.update', ['feature' => 'restaurant']), [
        'mode' => 'off', 'revision' => 0,
    ])->assertOk();
    Auth::forgetGuards();

    $this->getJson('/api/homepage/config'.$site)->assertOk()
        ->assertJsonPath('restaurant_active', false)
        ->assertJsonPath('restaurant', []);
    $this->getJson('/api/homepage/restaurant/menu-plans'.$site)->assertForbidden();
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

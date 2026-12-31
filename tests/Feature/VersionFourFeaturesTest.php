<?php

use App\Models\LicenceModule;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\AdminNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function versionFourFeatureFixture(string $role = 'super_admin', array $features = []): array
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $tool = SchoolTool::factory()->create([
        'school_id' => $school->id,
        'version_four_visible' => false,
        'version_four_features' => $features,
        'register_visible_admin' => true,
    ]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    return [$user, $tool, $year];
}

test('saves a superadmin feature without changing other features or releasing version four', function (string $feature) {
    [$user, $tool] = versionFourFeatureFixture(features: ['elections' => false, 'matura' => true, 'homepage' => true]);

    $this->actingAs($user)->postJson('/api/admin/school_tools/save_module_statuses', ['data' => [
        'id' => $tool->id,
        'version_four_features' => [$feature => false],
        'register_visible_admin' => false,
    ]])->assertOk()
        ->assertJsonPath("version_four_features.{$feature}", false)
        ->assertJsonPath('version_four_features.elections', false)
        ->assertJsonPath('version_four_features.'.($feature === 'matura' ? 'homepage' : 'matura'), true)
        ->assertJsonPath('version_four_visible', false);

    expect($tool->fresh()->version_four_features)->toMatchArray([$feature => false, 'elections' => false]);
    $this->assertDatabaseHas('school_tools', ['id' => $tool->id, 'register_visible_admin' => true, 'version_four_visible' => false]);
})->with(['elections', 'matura', 'homepage']);

test('keeps the homepage available and the retired game inaccessible with a previously saved visibility flag', function () {
    [$superAdmin, $tool] = versionFourFeatureFixture(features: ['homepage' => true, 'inselpost' => true]);

    $this->get('/')->assertOk()->assertViewIs('homepage');
    $this->getJson('/api/homepage/login_schools')->assertOk()
        ->assertJsonPath('homepage_design_enabled', true)
        ->assertJsonMissingPath('inselpost_enabled');
    $this->get('/spiele/inselpost')->assertNotFound();
    $this->get('/student/games/number-systems')->assertOk();

    $this->actingAs($superAdmin)->postJson('/api/admin/school_tools/save_module_statuses', ['data' => [
        'id' => $tool->id,
        'version_four_features' => ['homepage' => false],
    ]])->assertOk()
        ->assertJsonPath('version_four_features.homepage', false)
        ->assertJsonMissingPath('version_four_features.inselpost');

    expect($tool->fresh()->version_four_features)->toMatchArray(['homepage' => false, 'inselpost' => true]);
});

test('returns 403 when an ordinary admin tries to change superadmin visibility', function (string $feature) {
    [$user, $tool] = versionFourFeatureFixture('admin');

    $this->actingAs($user)->postJson('/api/admin/school_tools/save_module_statuses', ['data' => [
        'id' => $tool->id,
        'version_four_features' => [$feature => true],
    ]])->assertForbidden();

    expect($tool->fresh()->version_four_features)->toBe([]);
    $this->getJson('/api/admin/school_tools/load_config')->assertOk()->assertJsonMissingPath('version_four_features');
})->with(['homepage', 'admin_design']);

test('applies the enabled admin layout only to super admins without changing navigation access', function (string $role) {
    [$superAdmin, $globalTool] = versionFourFeatureFixture(features: ['homepage' => false]);
    [$viewer, $otherTool] = versionFourFeatureFixture($role);

    $initial = $this->actingAs($viewer)->getJson('/api/admin/config')
        ->assertOk()->assertJsonPath('admin_tile_navigation_enabled', false);

    foreach ([true, false] as $enabled) {
        $this->actingAs($superAdmin)->postJson('/api/admin/school_tools/save_module_statuses', ['data' => [
            'id' => $globalTool->id,
            'version_four_features' => ['admin_design' => $enabled],
        ]])->assertOk()
            ->assertJsonPath('version_four_features.admin_design', $enabled)
            ->assertJsonPath('version_four_features.homepage', false)
            ->assertJsonPath('version_four_visible', false);

        $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('admin_tile_navigation_enabled', $enabled);

        $this->actingAs($viewer)->getJson('/api/admin/config')->assertOk()
            ->assertJsonPath('admin_tile_navigation_enabled', false)
            ->assertJsonPath('menu', $initial->json('menu'))
            ->assertJsonPath('capabilities', $initial->json('capabilities'));
    }

    expect($otherTool->fresh()->version_four_features)->toBe([]);
})->with(['admin', 'teacher']);

test('the tutoring switch controls the dashboard menu and direct page access', function () {
    [$superAdmin, $tool, $year] = versionFourFeatureFixture();
    $admin = User::factory()->create(['school_id' => $tool->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    grantSchoolToolLicenceForTests($admin->selectedSchool, LicenceModule::PEER_TUTORING);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $saveUrl = '/api/admin/school_tools/save_module_statuses';
    $pageUrl = route('admin.nachhilfe');

    $this->actingAs($admin)->getJson('/api/admin/config')
        ->assertOk()->assertJsonPath('capabilities.tutoring_dashboard', false)->assertJsonMissing(['title' => 'Nachhilfe-Tool']);
    $this->get($pageUrl)->assertForbidden();

    foreach ([true, false] as $enabled) {
        $this->actingAs($superAdmin)->postJson($saveUrl, ['data' => [
            'id' => $tool->id,
            'version_four_features' => ['tutoring_dashboard' => $enabled],
        ]])->assertOk()->assertJsonPath('version_four_features.tutoring_dashboard', $enabled);
        expect($tool->fresh()->version_four_features['tutoring_dashboard'])->toBe($enabled);

        $config = $this->actingAs($admin)->getJson('/api/admin/config')
            ->assertOk()->assertJsonPath('capabilities.tutoring_dashboard', $enabled);
        $page = $this->get($pageUrl);

        if ($enabled) {
            $config->assertJsonFragment(['title' => 'Nachhilfe-Tool', 'to' => '/admin/nachhilfe']);
            $page->assertOk()->assertViewIs('spa::admin');
        } else {
            $config->assertJsonMissing(['title' => 'Nachhilfe-Tool']);
            $page->assertForbidden();
        }
    }
});

test('only the tutoring dashboard roles can open the enabled tutoring page', function (string $role, bool $allowed) {
    [, $tool, $year] = versionFourFeatureFixture(features: ['tutoring_dashboard' => true]);
    $account = User::factory()->create(['school_id' => $tool->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    grantSchoolToolLicenceForTests($account->selectedSchool, LicenceModule::PEER_TUTORING);
    $account->assignRole($role === 'tutoring_admin' ? Role::findByName($role, 'web') : Role::findOrCreate($role, 'web'));

    $this->actingAs($account)->get('/admin')->assertOk();
    $config = $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.tutoring_dashboard', $allowed);
    $page = $this->get(route('admin.nachhilfe'));

    if ($allowed) {
        $config->assertJsonFragment(['title' => 'Nachhilfe-Tool', 'to' => '/admin/nachhilfe']);
        $page->assertOk();
    } else {
        $config->assertJsonMissing(['title' => 'Nachhilfe-Tool']);
        $page->assertForbidden();
    }
})->with([
    'tutoring admin' => ['tutoring_admin', true],
    'admin' => ['admin', true],
    'super admin' => ['super_admin', true],
    'teacher' => ['teacher', false],
]);

test('validates feature names and boolean values', function (array $features, string $error) {
    [$user, $tool] = versionFourFeatureFixture();

    $this->actingAs($user)->postJson('/api/admin/school_tools/save_module_statuses', ['data' => [
        'id' => $tool->id,
        'version_four_features' => $features,
    ]])->assertUnprocessable()->assertJsonValidationErrors($error);

    expect($tool->fresh()->version_four_features)->toBe([]);
})->with([
    [['unrecognised' => true], 'data.version_four_features'],
    [['homepage' => 'enabled'], 'data.version_four_features.homepage'],
    [['admin_design' => 'enabled'], 'data.version_four_features.admin_design'],
    [['inselpost' => true], 'data.version_four_features'],
    [[], 'data.version_four_features'],
]);

test('enforces each Helpers switch for superadmins in navigation and direct requests', function (bool $elections, bool $matura) {
    [$user, $tool, $year] = versionFourFeatureFixture(features: ['elections' => $elections, 'matura' => $matura]);
    $this->actingAs($user);

    $this->getJson(route('admin.helpers.classes', ['schoolyear_id' => $year->id]))->assertStatus($elections ? 200 : 403);
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))->assertStatus($matura ? 200 : 403);

    $navigation = app(AdminNavigationService::class);
    $menu = $navigation->dashboardMenu();
    expect($navigation->routeCapabilities($user, $menu)['helpers'])->toBe($elections || $matura);
})->with([[true, false], [false, true], [false, false], [true, true]]);

test('uses the stored homepage design for every visitor and both public entry endpoints', function (?string $role, bool $enabled) {
    [$user] = versionFourFeatureFixture($role ?? 'admin', ['homepage' => $enabled]);
    if ($role !== null) {
        $this->actingAs($user);
    }

    $this->getJson('/api/homepage/login_schools')->assertOk()->assertJsonPath('homepage_design_enabled', $enabled);
    $this->getJson('/api/homepage/student/config')->assertOk()->assertJsonPath('homepage_design_enabled', $enabled);
})->with([
    'guest, on' => [null, true],
    'guest, off' => [null, false],
    'teacher, on' => ['teacher', true],
    'teacher, off' => ['teacher', false],
    'superadmin, on' => ['super_admin', true],
    'superadmin, off' => ['super_admin', false],
]);

test('uses the stored homepage default when the setting is absent', function () {
    versionFourFeatureFixture();

    $this->getJson('/api/homepage/login_schools')->assertOk()->assertJsonPath('homepage_design_enabled', true);
    $this->getJson('/api/homepage/student/config')->assertOk()->assertJsonPath('homepage_design_enabled', true);
});

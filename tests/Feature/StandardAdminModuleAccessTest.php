<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('only admins and super admins can open the administration page from the dashboard', function (string $role, bool $allowed) {
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole(Role::findOrCreate($role, 'web'));
    $this->actingAs($user);

    $config = $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.administration', $allowed);
    $menuItem = collect($config->json('menu'))->firstWhere('to', '/admin/verwaltung');
    $page = $this->get('/admin/verwaltung?panel=webuntis');

    if ($allowed) {
        expect($menuItem)->toMatchArray(['title' => 'Verwaltung']);
        $page->assertOk()->assertViewIs('spa::admin');
    } else {
        expect($menuItem)->toBeNull();
        $page->assertForbidden();
    }
})->with([
    'school admin' => ['admin', true],
    'super admin' => ['super_admin', true],
    'teacher' => ['teacher', false],
]);

test('administrators can use licensed standard modules without specialist roles', function (string $role) {
    $school = School::factory()->create();
    $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $schoolyear->id, 'is_active' => true]);
    Role::findOrCreate('teacher', 'web');
    $user->assignRole(Role::findOrCreate($role, 'web'));

    $modules = [
        ['register', 'Anmeldetool', 'register_system', '/admin/register_system', '/api/admin/registers'],
        ['teaching', 'Lehrertool', 'teaching', '/admin/teaching', '/api/admin/teaching/courses'],
        ['materials', 'Materialientool', 'materials_v2', '/admin/materials-v2', '/api/admin/materials-v2/items'],
        ['restaurant', 'Restaurant', 'restaurant', '/admin/restaurant', '/api/admin/restaurant/settings'],
        ['aba', 'ABA', 'aba', '/admin/aba', '/api/admin/abas'],
    ];

    foreach ($modules as [$module, $tool]) {
        enableSchoolToolModuleForTests($school, $module);
        $licence = moduleLicenceForTests($tool, ['licence_model' => ['licence_type' => Licence::TYPE_SCHOOL]]);
        $school->licences()->attach($licence, ['valid_until' => now()->addMonth()]);
    }

    $this->actingAs($user);
    $config = $this->getJson('/api/admin/config')->assertOk();

    foreach ($modules as [, , $capability, $page, $endpoint]) {
        $config->assertJsonPath("capabilities.{$capability}", true);
        $this->get($page)->assertOk()->assertViewIs('spa::admin');
        $this->getJson($endpoint)->assertOk();
    }

    if ($role === 'admin') {
        $config->assertJsonPath('capabilities.licence_management', false);
        $this->get('/admin/lizenzverwaltung')->assertForbidden();
        $this->postJson('/api/admin/restaurant/synchronisation/preview')->assertForbidden();
    }
})->with(['admin', 'super_admin']);

test('the licence of another school does not unlock the ABA module for an administrator', function (string $role) {
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    enableSchoolToolModuleForTests($school, 'aba');
    enableSchoolToolModuleForTests($otherSchool, 'aba');
    grantSchoolToolLicenceForTests($otherSchool, 'ABA');
    $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $schoolyear->id, 'is_active' => true]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    $this->actingAs($user);

    $this->getJson('/api/admin/config')->assertOk()->assertJsonPath('capabilities.aba', false);
    $this->get('/admin/aba')->assertForbidden();
    $this->getJson('/api/admin/abas?school_id='.$otherSchool->id)->assertForbidden();
})->with(['admin', 'super_admin']);

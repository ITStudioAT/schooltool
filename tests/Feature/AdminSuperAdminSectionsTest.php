<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('only super admins see games, storage and licence management and can open their pages', function (string $role, bool $allowed) {
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create([
        'school_id' => $school->id,
        'version_four_features' => ['tutoring_dashboard' => true],
    ]);
    $user = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'is_active' => true,
    ]);
    $user->assignRole(Role::findOrCreate($role, 'web'));
    $this->actingAs($user);

    $config = $this->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('capabilities.games', $allowed)
        ->assertJsonPath('capabilities.storage', $allowed)
        ->assertJsonPath('capabilities.licence_management', $allowed);
    $licenceEntries = collect($config->json('menu'))->whereIn('to', ['/admin/lizenzverwaltung', '/admin/userlizenzen'])->values();
    expect($licenceEntries)->toHaveCount($allowed ? 1 : 0);

    if ($allowed) {
        $config->assertJsonFragment(['title' => 'Spiele', 'to' => '/admin/spiele'])
            ->assertJsonFragment(['title' => 'Speicher', 'to' => '/admin/speicher']);
        expect($licenceEntries->first())->toMatchArray([
            'title' => 'Lizenzen',
            'to' => '/admin/lizenzverwaltung',
            'active_paths' => ['/admin/lizenzverwaltung', '/admin/userlizenzen'],
        ]);
        $titles = array_column($config->json('menu'), 'title');
        expect(array_search('Speicher', $titles, true))->toBe(array_search('Spiele', $titles, true) + 1);
    } else {
        $config->assertJsonMissing(['title' => 'Spiele'])
            ->assertJsonMissing(['title' => 'Speicher']);
    }

    $this->get(route('admin.games'))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.games', ['any' => 'gezeitenlabor']))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.games', ['any' => 'orbitwache']))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.games', ['any' => 'signalpfade']))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.storage'))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.storage', ['any' => 'ovh-cloud']))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.licenceManagement', ['panel' => 'roles']))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.userLicenceManagement'))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.legacyUserLicenceManagement'))->assertStatus($allowed ? 200 : 403);
})->with([
    'super admin' => ['super_admin', true],
    'admin' => ['admin', false],
    'tutoring admin' => ['tutoring_admin', false],
    'teacher' => ['teacher', false],
]);

test('guests must sign in to open games, storage and licence management', function () {
    $this->get(route('admin.games'))->assertRedirect(route('login'));
    $this->get(route('admin.games', ['any' => 'gezeitenlabor']))->assertRedirect(route('login'));
    $this->get(route('admin.games', ['any' => 'orbitwache']))->assertRedirect(route('login'));
    $this->get(route('admin.games', ['any' => 'signalpfade']))->assertRedirect(route('login'));
    $this->get(route('admin.storage'))->assertRedirect(route('login'));
    $this->get(route('admin.storage', ['any' => 'ovh-cloud']))->assertRedirect(route('login'));
    $this->get(route('admin.licenceManagement'))->assertRedirect(route('login'));
    $this->get(route('admin.userLicenceManagement'))->assertRedirect(route('login'));
    $this->get(route('admin.legacyUserLicenceManagement'))->assertRedirect(route('login'));
});

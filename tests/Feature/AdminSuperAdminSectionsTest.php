<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('only super admins see games in the shared menu and can open the game pages', function (string $role, bool $allowed) {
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
        ->assertJsonPath('capabilities.games', $allowed);
    if ($allowed) {
        $config->assertJsonFragment(['title' => 'Spiele', 'to' => '/admin/spiele']);
    } else {
        $config->assertJsonMissing(['title' => 'Spiele']);
    }

    $this->get(route('admin.games'))->assertStatus($allowed ? 200 : 403);
    $this->get(route('admin.games', ['any' => 'gezeitenlabor']))->assertStatus($allowed ? 200 : 403);
})->with([
    'super admin' => ['super_admin', true],
    'admin' => ['admin', false],
    'tutoring admin' => ['tutoring_admin', false],
    'teacher' => ['teacher', false],
]);

test('guests must sign in to open games', function () {
    $this->get(route('admin.games'))->assertRedirect(route('login'));
    $this->get(route('admin.games', ['any' => 'gezeitenlabor']))->assertRedirect(route('login'));
});

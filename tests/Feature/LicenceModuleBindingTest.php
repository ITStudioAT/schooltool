<?php

use App\Models\Licence;
use App\Models\LicenceModule;
use App\Models\School;
use App\Models\User;
use App\Services\LicenceService;
use App\Services\RecordsCreateService;
use App\Services\SchoolToolModuleStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('renaming a module licence retains its ID for school access, bulk access and module settings', function (string $toolKey, string $moduleKey) {
    $school = School::factory()->create(['is_selectable' => true]);
    $other = School::factory()->create(['is_selectable' => true]);
    $manager = User::factory()->create(['school_id' => $school->id]);
    $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
    $original = moduleLicenceForTests($toolKey);
    $school->licences()->attach($original->id, ['valid_until' => null]);

    $this->actingAs($manager)->putJson("/api/admin/licences/{$original->id}", [
        'id' => $original->id,
        'name' => 'Umbenanntes Modell',
        'long_name' => 'Neuer Anzeigename',
        'start_day_month' => '01.08.',
    ])->assertOk()->assertJsonPath('name', 'Umbenanntes Modell');

    $replacement = Licence::create(['name' => $toolKey, 'is_selectable' => true]);
    $other->licences()->attach($replacement->id, ['valid_until' => null]);
    $service = app(LicenceService::class);

    expect($service->licenceStatus($school, $toolKey))->toBe('active')
        ->and($service->toolAccessStatusesForUser($manager, $school, [$toolKey => []]))->toBe([$toolKey => 'active'])
        ->and($service->toolAccessStatusForUser($manager, $other, $toolKey))->toBe('missing')
        ->and($service->selectableSchoolsForTool($toolKey)['schools']->modelKeys())->toBe([$school->id])
        ->and(collect(app(SchoolToolModuleStatusService::class)->configurableModuleRows())->keyBy('key')->get($moduleKey)['licence_id'])
        ->toBe($original->id);

    $school->licences()->updateExistingPivot($original->id, ['valid_until' => now()->subDay()]);
    expect($service->licenceStatus($school, $toolKey))->toBe('expired');
})->with([
    'registration' => ['Anmeldetool', 'register'],
    'teaching' => ['Lehrertool', 'teaching'],
    'materials' => ['Materialientool', 'materials'],
    'restaurant' => ['Restaurant', 'restaurant'],
    'ABA' => ['ABA', 'aba'],
    'SEPP' => ['StudentsTimetables', 'students_timetables'],
]);

test('the legacy backfill uses IDs, prefers explicit links and skips ambiguous modules', function () {
    $alias = Licence::create(['name' => 'Anmelde-Tool']);
    $explicit = Licence::create(['name' => 'Umbenannter Unterricht', 'licence_model' => ['tool_key' => 'Lehrertool']]);
    Licence::create(['name' => 'Lehrertool']);
    Licence::create(['name' => 'Restaurant A', 'licence_model' => ['tool_key' => 'Restaurant']]);
    Licence::create(['name' => 'Restaurant B', 'licence_model' => ['tool_key' => 'Restaurant']]);
    Licence::create(['name' => 'Restaurant']);
    $sepp = Licence::create(['name' => 'SEPP']);
    $materials = Licence::create(['name' => 'Materialien-Tool']);

    $migration = require database_path('migrations/2026_12_31_090224_backfill_licence_module_ids.php');
    $migration->up();
    $migration->up();

    expect(LicenceModule::query()->pluck('licence_id', 'module_key')->sortKeys()->all())->toBe([
        'Anmeldetool' => $alias->id,
        'Lehrertool' => $explicit->id,
        'Materialientool' => $materials->id,
        'StudentsTimetables' => $sepp->id,
    ]);
    expect(app(LicenceService::class)->findToolLicence('Restaurant'))->toBeNull();
});

test('the legacy backfill preserves the IDs of all six historical catalogue entries', function () {
    $models = collect([
        'Anmeldetool' => 'Anmelde-Tool',
        'Lehrertool' => 'Unterrichts-Tool',
        'Materialientool' => 'Materialien-Tool',
        'Restaurant' => 'Restaurant-Tool',
        'ABA' => 'ABA',
        'StudentsTimetables' => 'SEPP',
    ])->map(fn (string $name): int => Licence::create(['name' => $name])->id);

    $migration = require database_path('migrations/2026_12_31_090224_backfill_licence_module_ids.php');
    $migration->up();

    expect(LicenceModule::query()->pluck('licence_id', 'module_key')->sortKeys()->all())
        ->toBe($models->sortKeys()->all());
});

test('an operator can bind a renamed legacy row by ID without replacing any existing binding', function () {
    $original = Licence::create(['name' => 'Umbenannt']);
    $replacement = Licence::create(['name' => 'Materialientool']);
    $command = 'schooltool:bind-licence-module';

    expect(app(LicenceService::class)->findToolLicence('Materialientool'))->toBeNull();
    $this->artisan($command, ['module' => 'Materialientool', 'licence-id' => (string) $original->id])->assertSuccessful();
    $this->artisan($command, ['module' => 'Materialientool', 'licence-id' => (string) $original->id])->assertSuccessful();
    $this->artisan($command, ['module' => 'Materialientool', 'licence-id' => (string) $replacement->id])->assertFailed();
    $this->artisan($command, ['module' => 'ABA', 'licence-id' => (string) $original->id])->assertFailed();

    expect(app(LicenceService::class)->findToolLicence('Materialientool')?->id)->toBe($original->id)
        ->and(app(LicenceService::class)->findToolLicence('ABA'))->toBeNull();
});

test('a binding protects the licence from single and bulk deletion even without grants', function () {
    $manager = User::factory()->create(['school_id' => School::factory()->create()->id, 'is_active' => true]);
    $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
    $licence = moduleLicenceForTests('Materialientool');

    $this->actingAs($manager)->getJson('/api/admin/licences')
        ->assertOk()->assertJsonPath('data.0.id', $licence->id)->assertJsonPath('data.0.is_in_use', true);
    $this->deleteJson("/api/admin/licences/{$licence->id}")->assertConflict();
    $this->postJson('/api/admin/licences/delete_licences', [$licence->id])->assertConflict();
    $this->assertDatabaseHas('licence_modules', ['module_key' => 'Materialientool', 'licence_id' => $licence->id]);
});

test('initialisation does not recreate a renamed licence or change its settings', function () {
    $records = app(RecordsCreateService::class);
    $records->initRecords();
    $licence = app(LicenceService::class)->findToolLicence('Lehrertool');
    $licence->update(['name' => 'Unterricht neu', 'long_name' => 'Eigener Anzeigename']);

    $records->initRecords();

    $this->assertDatabaseCount('licences', 6);
    $this->assertDatabaseMissing('licences', ['name' => 'Lehrertool']);
    expect(app(LicenceService::class)->findToolLicence('Lehrertool')?->id)->toBe($licence->id)
        ->and($licence->refresh()->long_name)->toBe('Eigener Anzeigename');
});

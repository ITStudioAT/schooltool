<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\CloudwaysSchoolSynchronizationService;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create([
        'long_name' => 'Cloudways Testschule',
        'short_name' => 'CTS',
    ]);
    $schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->schoolyear = $schoolyear;

    $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $this->superAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $schoolyear->id,
    ]);
    $this->superAdmin->assignRole($superAdminRole);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $schoolyear->id,
    ]);
    $this->admin->assignRole($adminRole);
});

test('guest cannot preview a Cloudways school synchronization', function () {
    $this->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync/preview")
        ->assertUnauthorized();
});

test('non super admin cannot preview a Cloudways school synchronization', function () {
    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync/preview")
        ->assertForbidden();
});

test('super admin can preview a Cloudways school synchronization', function () {
    $preview = [
        'tables' => 2,
        'rows' => 25,
        'counts' => ['schoolyears' => 1, 'teaching_school_hours' => 24],
        'files_included' => false,
        'copy_plan' => str_repeat('a', 64),
    ];

    $this->mock(CloudwaysSchoolSynchronizationService::class)
        ->shouldReceive('preview')
        ->once()
        ->withArgs(fn (School $school, User $actor): bool => $school->is($this->school) && $actor->is($this->superAdmin))
        ->andReturn($preview);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync/preview")
        ->assertSuccessful()
        ->assertJsonPath('data.rows', 25)
        ->assertJsonPath('data.copy_plan', str_repeat('a', 64))
        ->assertJsonPath('data.files_included', false);
});

test('synchronization requires the exact school name as confirmation', function () {
    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync", [
            'confirmation' => 'wrong school',
            'copy_structure' => true,
            'copy_plan' => str_repeat('a', 64),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');
});

test('synchronization requires explicit consent and a recent copy plan', function () {
    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync", [
            'confirmation' => $this->school->long_name,
            'copy_structure' => false,
            'copy_personal_data' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['copy_plan', 'copy_structure', 'copy_personal_data']);
});

test('super admin can start an exact Cloudways school synchronization', function () {
    $result = [
        'tables' => 2,
        'rows' => 12,
        'counts' => ['schoolyears' => 1, 'teaching_holidays' => 11],
        'files_included' => false,
    ];

    $this->mock(CloudwaysSchoolSynchronizationService::class)
        ->shouldReceive('synchronize')
        ->once()
        ->withArgs(fn (School $school, User $actor, string $plan): bool => $school->is($this->school)
            && $actor->is($this->superAdmin) && $plan === str_repeat('a', 64))
        ->andReturn($result);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/admin/schools/{$this->school->id}/cloudways-sync", [
            'confirmation' => $this->school->long_name,
            'copy_structure' => true,
            'copy_plan' => str_repeat('a', 64),
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.rows', 12)
        ->assertJsonPath('data.files_included', false);
});

test('service refuses an incomplete Cloudways database configuration before connecting', function () {
    config([
        'database.connections.cloudways.host' => null,
        'database.connections.cloudways.database' => null,
        'database.connections.cloudways.username' => null,
        'database.connections.cloudways.password' => null,
    ]);

    expect(fn () => app(CloudwaysSchoolSynchronizationService::class)->preview($this->school, $this->superAdmin))
        ->toThrow(HttpException::class, 'nicht vollständig konfiguriert');
});

test('service refuses to synchronize when source and target identify the same database through local aliases', function () {
    $defaultConnection = config('database.default');
    $targetConfiguration = config("database.connections.{$defaultConnection}");
    $targetConfiguration['host'] = 'localhost';
    $targetConfiguration['username'] = $targetConfiguration['username'] ?: 'testing';
    $targetConfiguration['password'] = $targetConfiguration['password'] ?: 'testing';
    config(['database.connections.cloudways' => $targetConfiguration]);
    DB::purge('cloudways');

    expect(fn () => app(CloudwaysSchoolSynchronizationService::class)->preview($this->school, $this->superAdmin))
        ->toThrow(HttpException::class, 'dürfen nicht identisch sein');
});

test('preview and synchronization refuse a non-local write target before database access', function () {
    $defaultConnection = DB::getDefaultConnection();
    $targetConfiguration = config("database.connections.{$defaultConnection}");
    config([
        'database.connections.cloudways' => array_replace($targetConfiguration, [
            'url' => null,
            'host' => '127.0.0.1',
            'database' => 'source_connection_fixture',
            'username' => 'testing',
            'password' => 'testing',
        ]),
        'database.connections.non_local_fixture' => array_replace($targetConfiguration, [
            'url' => null,
            'host' => '192.0.2.1',
        ]),
    ]);
    $failIfConnected = static fn () => throw new RuntimeException('Unexpected fixture connection attempt.');
    DB::purge('cloudways');
    DB::connection('cloudways')->setPdo($failIfConnected);
    DB::connection('non_local_fixture')->setPdo($failIfConnected);
    DB::setDefaultConnection('non_local_fixture');

    try {
        $service = app(CloudwaysSchoolSynchronizationService::class);
        expect(fn () => $service->preview($this->school, $this->superAdmin))
            ->toThrow(HttpException::class, 'Die Zieldatenbank muss auf diesem Gerät erreichbar sein');
        expect(fn () => $service->synchronize($this->school, $this->superAdmin, str_repeat('a', 64)))
            ->toThrow(HttpException::class, 'Die Zieldatenbank muss auf diesem Gerät erreichbar sein');
    } finally {
        DB::setDefaultConnection($defaultConnection);
        DB::purge('non_local_fixture');
        DB::purge('cloudways');
    }
});

test('copy plan token is consumed only for its school and actor before database access', function () {
    $defaultConfig = config('database.connections.'.DB::getDefaultConnection());
    config(['database.connections.cloudways' => array_replace($defaultConfig, [
        'url' => null,
        'host' => '127.0.0.1',
        'database' => 'source_connection_fixture',
        'username' => 'testing',
        'password' => 'testing',
    ])]);
    $failIfConnected = static fn () => throw new RuntimeException('Unexpected fixture connection attempt.');
    DB::purge('cloudways');
    DB::connection('cloudways')->setPdo($failIfConnected);

    $service = app(CloudwaysSchoolSynchronizationService::class);
    $plan = str_repeat('a', 64);
    $key = "cloudways-school-sync-structure-plan:{$this->school->id}:{$this->superAdmin->id}:{$plan}";
    Cache::put($key, 'fixture-digest', 300);
    $otherSchool = School::factory()->create();

    try {
        expect(fn () => $service->synchronize($this->school, $this->admin, $plan))
            ->toThrow(HttpException::class, 'Die Vorschau ist abgelaufen');
        expect(fn () => $service->synchronize($otherSchool, $this->superAdmin, $plan))
            ->toThrow(HttpException::class, 'Die Vorschau ist abgelaufen');
        expect(Cache::has($key))->toBeTrue();

        try {
            $service->synchronize($this->school, $this->superAdmin, $plan);
            $this->fail('The unavailable fixture source unexpectedly synchronized.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBeIn([
                'Unexpected fixture connection attempt.',
                'Der schreibbare MySQL-Zielserver konnte diesem Gerät nicht zugeordnet werden.',
            ]);
        }
        expect(Cache::has($key))->toBeFalse();
        expect(fn () => $service->synchronize($this->school, $this->superAdmin, $plan))
            ->toThrow(HttpException::class, 'Die Vorschau ist abgelaufen');
    } finally {
        DB::purge('cloudways');
    }
});

test('copy plan fingerprint covers dates and times, not just row counts', function () {
    $digest = new ReflectionMethod(CloudwaysSchoolSynchronizationService::class, 'copyPlanDigest');
    $service = app(CloudwaysSchoolSynchronizationService::class);
    $friday = ['year' => '2030-09-01/2031-07-01', 'date' => '2030-10-04'];
    $monday = ['year' => '2030-09-01/2031-07-01', 'date' => '2030-10-07'];
    $changed = ['year' => '2030-09-01/2031-07-01', 'date' => '2030-10-08'];

    $first = $digest->invoke($service, ['teaching_holidays' => ['a' => $friday, 'b' => $monday]]);
    $reordered = $digest->invoke($service, ['teaching_holidays' => ['b' => $monday, 'a' => $friday]]);
    $second = $digest->invoke($service, ['teaching_holidays' => ['a' => $friday, 'b' => $changed]]);

    expect($first)->toBe($reordered)->not->toBe($second);
});

test('server identification rejects a redirected or read-only MySQL target', function (string $hostname, int $readOnly) {
    $target = Mockery::mock(Connection::class);
    $target->shouldReceive('selectOne')->once()->withArgs(fn (string $sql, array $bindings, bool $readPdo): bool => ! $readPdo)
        ->andReturn((object) ['hostname' => $hostname, 'is_read_only' => $readOnly]);
    $guard = new ReflectionMethod(CloudwaysSchoolSynchronizationService::class, 'assertLocalServer');

    expect(fn () => $guard->invoke(app(CloudwaysSchoolSynchronizationService::class), $target))
        ->toThrow(HttpException::class, 'Der schreibbare MySQL-Zielserver konnte diesem Gerät nicht zugeordnet werden.');
})->with([
    'different machine' => ['forwarded-mysql-fixture.invalid', 0],
    'read-only port' => [gethostname(), 1],
]);

test('school structure refuses an archived source', function () {
    $this->school->delete();

    $assertSource = new ReflectionMethod(CloudwaysSchoolSynchronizationService::class, 'assertSourceSchool');
    expect(fn () => $assertSource->invoke(app(CloudwaysSchoolSynchronizationService::class), DB::connection(), $this->school))
        ->toThrow(HttpException::class, 'Die Schule ist auf Cloudways archiviert.');
});

test('school structure appends calendar data without copying personal data, labels or source IDs', function () {
    $source = School::factory()->create();
    $existingYear = $this->schoolyear;
    $existingYear->update(['name' => 'Lokaler Name', 'from' => '2037-09-01', 'until' => '2038-07-01']);
    $remoteExisting = Schoolyear::factory()->create([
        'school_id' => $source->id, 'name' => 'Quell-Freitext', 'from' => '2037-09-01', 'until' => '2038-07-01',
    ]);
    $remoteNew = Schoolyear::factory()->create([
        'school_id' => $source->id, 'name' => 'Nicht übernehmen', 'concerns' => 'Schülerdaten im Freitext',
        'from' => '2038-09-01', 'until' => '2039-07-01', 'sem_2_start' => '2039-02-01', 'is_active' => true,
    ]);
    $remoteUser = User::factory()->create([
        'school_id' => $source->id, 'schoolyear_id' => $remoteNew->id, 'email' => 'sensitive-fixture@example.test',
    ]);
    $localToken = $this->superAdmin->createToken('test-fixture')->accessToken;
    $operatorPassword = $this->superAdmin->getAuthPassword();

    DB::table('teaching_school_hours')->insert([
        ['school_id' => $this->school->id, 'schoolyear_id' => $existingYear->id, 'hour' => 1, 'from' => '08:00:00', 'until' => '08:50:00'],
        ['school_id' => $source->id, 'schoolyear_id' => $remoteExisting->id, 'hour' => 1, 'from' => '08:30:00', 'until' => '09:20:00'],
        ['school_id' => $source->id, 'schoolyear_id' => $remoteNew->id, 'hour' => 2, 'from' => '09:30:00', 'until' => '10:20:00'],
    ]);
    DB::table('teaching_holidays')->insert([
        ['school_id' => $source->id, 'schoolyear_id' => $remoteNew->id, 'user_id' => null, 'scope' => 'school', 'date' => '2038-10-15', 'reason' => 'Interne Notiz'],
        ['school_id' => $source->id, 'schoolyear_id' => $remoteNew->id, 'user_id' => $remoteUser->id, 'scope' => 'user', 'date' => '2038-10-18', 'reason' => 'Persönliche Notiz'],
    ]);

    $service = app(CloudwaysSchoolSynchronizationService::class);
    $capture = new ReflectionMethod($service, 'captureStructure');
    $append = new ReflectionMethod($service, 'appendStructure');
    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $structure = $capture->invoke($service, $connection, $source->id);
        $sourceQueries = array_column($connection->getQueryLog(), 'query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect($sourceQueries)->toHaveCount(3);
    expect(implode(' ', $sourceQueries))->not->toMatch('/select \*|\b(?:users|reason|name|concerns|is_active)\b/i');
    expect($structure['teaching_holidays'])->toHaveCount(1);

    $added = $append->invoke($service, $connection, $this->school, $this->superAdmin, $structure);
    expect($added)->toBe(['schoolyears' => 1, 'teaching_school_hours' => 1, 'teaching_holidays' => 1]);
    expect($append->invoke($service, $connection, $this->school, $this->superAdmin, $structure))
        ->toBe(['schoolyears' => 0, 'teaching_school_hours' => 0, 'teaching_holidays' => 0]);

    $imported = Schoolyear::query()->where('school_id', $this->school->id)->where('from', '2038-09-01')->firstOrFail();
    expect($imported->id)->not->toBe($remoteNew->id)
        ->and($imported->name)->toBe('2038/39')
        ->and((bool) $imported->is_active)->toBeFalse()
        ->and($imported->concerns)->toBeNull()
        ->and($existingYear->fresh()->name)->toBe('Lokaler Name');
    $this->assertDatabaseHas('teaching_school_hours', [
        'school_id' => $this->school->id, 'schoolyear_id' => $imported->id, 'hour' => 2, 'from' => '09:30:00',
    ]);
    $this->assertDatabaseHas('teaching_school_hours', [
        'school_id' => $this->school->id, 'schoolyear_id' => $existingYear->id, 'hour' => 1, 'from' => '08:00:00',
    ]);
    $this->assertDatabaseHas('teaching_holidays', [
        'school_id' => $this->school->id, 'schoolyear_id' => $imported->id, 'date' => '2038-10-15',
        'reason' => null, 'user_id' => null,
    ]);
    $this->assertDatabaseMissing('teaching_holidays', ['school_id' => $this->school->id, 'date' => '2038-10-18']);
    $this->assertDatabaseMissing('users', ['school_id' => $this->school->id, 'email' => 'sensitive-fixture@example.test']);
    expect($this->superAdmin->fresh()->getAuthPassword())->toBe($operatorPassword)
        ->and($this->superAdmin->tokens()->whereKey($localToken->id)->exists())->toBeTrue();
});

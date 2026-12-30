<?php

use App\Models\Register;
use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\RegisterLiveSource;
use App\Services\RegisterSynchronisationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

class RegisterSynchronisationTestService extends RegisterSynchronisationService
{
    protected static function hasLocalTarget(): bool
    {
        // The integration fixture runs against an isolated MySQL database, also on Linux CI.
        return app()->environment('local');
    }
}

beforeEach(function (): void {
    app()->bind(RegisterSynchronisationService::class, RegisterSynchronisationTestService::class);
    app()['env'] = 'local';
    config(['app.url' => 'http://localhost', 'cache.stores.file' => ['driver' => 'array']]);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->school = School::factory()->create();
    $this->otherSchool = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id, 'from' => '2025-09-01', 'until' => '2026-08-31']);
    $this->old = Register::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $this->other = Register::factory()->create(['school_id' => $this->otherSchool->id]);
    enableSchoolToolModuleForTests($this->school, 'register');
    DB::table('school_tools')->where('school_id', $this->school->id)->update(['register_user_test_mode' => true]);
    foreach (['super_admin', 'register_admin', 'register_user', 'teacher'] as $name) {
        Role::findOrCreate($name, 'web');
    }
    $this->actor = User::factory()->create(['school_id' => $this->school->id]);
    $this->actor->assignRole('super_admin');
    $this->formerMember = User::factory()->create(['school_id' => $this->school->id, 'register_id' => $this->old->id]);
    $this->formerMember->assignRole(['teacher', 'register_user']);
    $this->sharedUser = User::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Lokaler Vorname', 'email' => 'gemeinsam@example.test', 'is_active' => true,
    ]);
    $this->sharedUser->assignRole('teacher');

    $snapshot = [
        'school' => $this->school->only(['id', 'short_name', 'long_name']),
        'tables' => [],
        'columns' => [],
        'schoolyears' => [
            ['id' => 93001, 'school_id' => $this->school->id, 'name' => '2025/26', 'from' => '2025-09-01', 'until' => '2026-08-31', 'sem_2_start' => null],
            ['id' => 93002, 'school_id' => $this->school->id, 'name' => '2024/25', 'from' => '2024-09-01', 'until' => '2025-08-31', 'sem_2_start' => null],
        ],
        'users' => [
            ['id' => 94001, 'school_id' => $this->school->id, 'register_id' => 92001, 'email' => 'neu@example.test', 'first_name' => 'Beispiel', 'last_name' => 'Neu', 'phone' => null, 'is_active' => true, 'register_user' => true],
            ['id' => 94002, 'school_id' => $this->school->id, 'register_id' => null, 'email' => 'gemeinsam@example.test', 'first_name' => 'Online-Vorname', 'last_name' => null, 'phone' => null, 'is_active' => false, 'register_user' => true],
            ['id' => 94003, 'school_id' => $this->school->id, 'register_id' => null, 'email' => 'buchung@example.test', 'first_name' => 'Beispiel', 'last_name' => 'Buchung', 'phone' => null, 'is_active' => true, 'register_user' => false],
        ],
        'settings' => [
            'register_visible_admin' => true, 'register_visible_user' => true, 'register_user_comming_soon' => true,
        ],
    ];
    $date = RegisterDate::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'register_id' => $this->old->id,
    ]);
    $booking = RegisterDateBooking::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'register_id' => $this->old->id,
        'register_date_id' => $date->id, 'user_id' => $this->formerMember->id,
    ]);
    foreach (['registers' => $this->old, 'register_dates' => $date, 'register_date_bookings' => $booking] as $table => $model) {
        $columns = Schema::getColumnListing($table);
        sort($columns, SORT_STRING);
        $snapshot['columns'][$table] = $columns;
        $snapshot['tables'][$table] = [(array) DB::table($table)->where('id', $model->id)->first($columns)];
    }
    $snapshot['tables']['registers'][0] = array_replace($snapshot['tables']['registers'][0], [
        'id' => 92001, 'name' => 'Online 2025', 'schoolyear_id' => 93001,
    ]);
    // Deliberately use the other school's local ID for an online row: foreign local IDs must never be overwritten.
    $snapshot['tables']['registers'][] = array_replace($snapshot['tables']['registers'][0], [
        'id' => $this->other->id, 'name' => 'Online 2024', 'schoolyear_id' => 93002,
    ]);
    $snapshot['tables']['register_dates'][0] = array_replace($snapshot['tables']['register_dates'][0], [
        'id' => 95001, 'register_id' => 92001, 'schoolyear_id' => 93001,
    ]);
    $snapshot['tables']['register_date_bookings'][0] = array_replace($snapshot['tables']['register_date_bookings'][0], [
        'id' => 96001, 'register_id' => 92001, 'register_date_id' => 95001, 'schoolyear_id' => 93001, 'user_id' => 94003,
    ]);
    $this->snapshot = $snapshot;
    $this->source = Mockery::mock(RegisterLiveSource::class);
    app()->instance(RegisterLiveSource::class, $this->source);
    $this->previewUrl = '/api/admin/registers/synchronisation/preview';
    $this->applyUrl = '/api/admin/registers/synchronisation/apply';
});

it('permits only a local super admin over loopback and never accesses the source otherwise', function (): void {
    $this->source->shouldNotReceive('snapshot');
    $this->postJson($this->previewUrl)->assertUnauthorized();
    $admin = User::factory()->create(['school_id' => $this->school->id]);
    $admin->assignRole('register_admin');
    $this->actingAs($admin, 'sanctum')->postJson($this->previewUrl)->assertForbidden();
    $this->postJson($this->applyUrl)->assertForbidden();

    $this->actingAs($this->actor, 'sanctum')->withHeader('X-Forwarded-For', '127.0.0.1')
        ->postJson($this->previewUrl)->assertForbidden();
    $this->flushHeaders();
    app()['env'] = 'production';
    $this->postJson($this->previewUrl)->assertForbidden();
    $this->postJson($this->applyUrl)->assertForbidden();
});

it('replaces all years, links or creates the necessary accounts, and cannot apply a preview twice', function (): void {
    $this->source->shouldReceive('snapshot')->twice()->withArgs(fn (School $school): bool => $school->is($this->school))
        ->andReturnUsing(fn (): array => $this->snapshot);
    $token = $this->actingAs($this->actor, 'sanctum')->postJson($this->previewUrl)->assertOk()
        ->assertJsonPath('data.local.registers', 1)->assertJsonPath('data.online.registers', 2)
        ->assertJsonPath('data.online.users', 2)->assertJsonMissingPath('data.users')->json('data.token');
    $this->assertModelExists($this->old);
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => false])->assertUnprocessable();
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => true])->assertOk();
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => true])->assertUnprocessable();

    $this->assertModelMissing($this->old);
    $this->assertModelExists($this->other);
    $current = Register::query()->where('school_id', $this->school->id)->where('name', 'Online 2025')->sole();
    expect($current->schoolyear_id)->toBe($this->year->id);
    $historical = Register::query()->where('school_id', $this->school->id)->where('name', 'Online 2024')->sole();
    $this->assertDatabaseHas('schoolyears', ['id' => $historical->schoolyear_id, 'school_id' => $this->school->id, 'from' => '2024-09-01']);
    $new = User::query()->where('school_id', $this->school->id)->where('email', 'neu@example.test')->sole();
    expect($new->hasRole('register_user'))->toBeTrue()
        ->and($new->register_id)->toBe($current->id)
        ->and($new->password)->toBeNull()
        ->and($new->email_verified_at)->toBeNull();
    $booker = User::query()->where('school_id', $this->school->id)->where('email', 'buchung@example.test')->sole();
    $this->assertDatabaseHas('register_date_bookings', [
        'school_id' => $this->school->id, 'register_id' => $current->id, 'register_date_id' => $current->dates()->sole()->id, 'user_id' => $booker->id,
    ]);
    expect($booker->hasRole('register_user'))->toBeFalse()
        ->and($this->formerMember->fresh()->getRoleNames()->all())->toBe(['teacher'])
        ->and($this->formerMember->fresh()->register_id)->toBeNull();
    $shared = $this->sharedUser->fresh();
    expect($shared->hasAllRoles(['teacher', 'register_user']))->toBeTrue()
        ->and($shared->isExplicitlyInactive())->toBeFalse()
        ->and($shared->first_name)->toBe('Lokaler Vorname')
        ->and($shared->password)->toBe($this->sharedUser->password);
    $this->assertDatabaseHas('school_tools', [
        'school_id' => $this->school->id, 'register_user_test_mode' => true, 'register_user_comming_soon' => true,
    ]);
});

it('rejects stale previews without changing local records', function (bool $onlineChanged): void {
    $this->source->shouldReceive('snapshot')->twice()->andReturnUsing(fn (): array => $this->snapshot);
    $token = $this->actingAs($this->actor, 'sanctum')->postJson($this->previewUrl)->assertOk()->json('data.token');
    if ($onlineChanged) {
        $this->snapshot['tables']['registers'][0]['name'] = 'Online geändert';
    } else {
        $this->old->update(['name' => 'Lokal geändert']);
    }
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => true])->assertUnprocessable();
    $this->assertModelExists($this->old);
    $this->assertDatabaseMissing('users', ['email' => 'neu@example.test']);
})->with(['online' => [true], 'local' => [false]]);

it('does not reactivate an existing locally disabled registration account', function (): void {
    $account = User::factory()->create(['school_id' => $this->school->id, 'email' => 'neu@example.test', 'is_active' => false]);
    $account->assignRole('register_user');
    $this->source->shouldReceive('snapshot')->twice()->andReturnUsing(fn (): array => $this->snapshot);
    $token = $this->actingAs($this->actor, 'sanctum')->postJson($this->previewUrl)->assertOk()->json('data.token');
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => true])->assertOk();

    $account = $account->fresh();
    expect($account->isExplicitlyInactive())->toBeTrue()
        ->and($account->hasRole('register_user'))->toBeTrue()
        ->and($account->register_id)->not->toBeNull();
});

it('rolls back data and membership changes if the final write fails', function (): void {
    $duplicate = $this->snapshot['tables']['register_date_bookings'][0];
    $this->snapshot['tables']['register_date_bookings'][] = array_replace($duplicate, ['id' => 96002]);
    $this->source->shouldReceive('snapshot')->twice()->andReturnUsing(fn (): array => $this->snapshot);
    $token = $this->actingAs($this->actor, 'sanctum')->postJson($this->previewUrl)->assertOk()->json('data.token');
    $this->postJson($this->applyUrl, ['token' => $token, 'confirmed' => true])->assertUnprocessable()
        ->assertJsonPath('message', 'Die lokale Datenbank hat die Synchronisation abgebrochen. Es wurden keine Daten übernommen.');

    $this->assertModelExists($this->old);
    $this->assertDatabaseHas('register_date_bookings', ['register_id' => $this->old->id, 'user_id' => $this->formerMember->id]);
    $this->assertDatabaseMissing('users', ['email' => 'neu@example.test']);
    expect($this->formerMember->fresh()->hasRole('register_user'))->toBeTrue();
});

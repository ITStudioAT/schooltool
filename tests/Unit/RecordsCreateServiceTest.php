<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\RecordsCreateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->service = new RecordsCreateService;
});

describe('initRecords', function () {
    it('creates initial school when database is empty', function () {
        expect(School::count())->toBe(0);

        $this->service->initRecords();

        expect(School::count())->toBe(1)
            ->and(School::first()->short_name)->toBe('CDGym')
            ->and(School::first()->long_name)->toBe('Christian-Doppler-Gymnasium Salzburg');
    });

    it('creates initial schoolyear for new school', function () {
        expect(Schoolyear::count())->toBe(0);

        $this->service->initRecords();

        expect(Schoolyear::count())->toBeGreaterThan(0);
    });

    it('creates admin roles', function () {
        $standardRoles = ['super_admin', 'admin', 'studentstimetables_admin'];
        expect(Role::query()->whereIn('name', $standardRoles)->exists())->toBeFalse();

        $this->service->initRecords();

        expect(Role::where('name', 'super_admin')->exists())->toBeTrue()
            ->and(Role::where('name', 'admin')->exists())->toBeTrue()
            ->and(Role::where('name', 'studentstimetables_admin')->exists())->toBeTrue();
    });

    it('creates school records without provisioning a super admin', function () {
        $this->service->initRecords();

        expect(User::query()->exists())->toBeFalse();
    });

    it('does not create duplicate school on multiple calls', function () {
        $this->service->initRecords();
        $firstSchoolId = School::first()->id;

        $this->service->initRecords();

        expect(School::count())->toBe(1)
            ->and(School::first()->id)->toBe($firstSchoolId);
    });

    it('processes all existing schools', function () {
        $school1 = School::factory()->create(['short_name' => 'School1']);
        $school2 = School::factory()->create(['short_name' => 'School2']);

        $this->service->initRecords();

        expect(Schoolyear::where('school_id', $school1->id)->exists())->toBeTrue()
            ->and(Schoolyear::where('school_id', $school2->id)->exists())->toBeTrue()
            ->and($school1->users()->exists())->toBeFalse()
            ->and($school2->users()->exists())->toBeFalse();
    });

    it('creates schoolyears from config for each school', function () {
        Config::set('schooltool.schoolyears', [
            ['name' => 'Test Year 1', 'from' => '2025-09-01', 'sem_2_start' => '2026-02-01', 'to' => '2026-06-30'],
            ['name' => 'Test Year 2', 'from' => '2026-09-01', 'sem_2_start' => '2027-02-01', 'to' => '2027-06-30'],
        ]);

        $this->service->initRecords();

        $school = School::first();

        expect(Schoolyear::where('school_id', $school->id)->where('name', 'Test Year 1')->exists())->toBeTrue()
            ->and(Schoolyear::where('school_id', $school->id)->where('name', 'Test Year 2')->exists())->toBeTrue();
    });

    it('keeps an existing blocked and unverified account unchanged', function () {
        $school = School::factory()->create();
        $account = User::factory()->unverified()->create(['school_id' => $school->id, 'is_active' => false, 'confirmed_at' => null]);
        $this->service->initRecords();

        $account->refresh();
        expect($account->isExplicitlyInactive())->toBeTrue()
            ->and($account->confirmed_at)->toBeNull()
            ->and($account->email_verified_at)->toBeNull();
    });

    it('creates Lehrertool licence', function () {
        $this->service->initRecords();

        expect(Licence::where('name', 'Lehrertool')->exists())->toBeTrue();
    });

    it('creates Materialientool licence', function () {
        $this->service->initRecords();

        expect(Licence::where('name', 'Materialientool')->exists())->toBeTrue();
    });

    it('does not duplicate Materialientool licence when init runs multiple times', function () {
        $this->service->initRecords();
        $this->service->initRecords();

        expect(Licence::where('name', 'Materialientool')->count())->toBe(1);
    });

    it('creates Restaurant licence', function () {
        $this->service->initRecords();

        expect(Licence::where('name', 'Restaurant')->exists())->toBeTrue();
    });

    it('does not duplicate Restaurant licence when init runs multiple times', function () {
        $this->service->initRecords();
        $this->service->initRecords();

        expect(Licence::where('name', 'Restaurant')->count())->toBe(1);
    });

    it('preserves existing structured licence role assignments when init runs again', function () {
        Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'materials_moderator', 'guard_name' => 'web']);

        $licence = Licence::create([
            'name' => 'Materialientool',
            'long_name' => 'Custom Materialientool',
            'price_per_year' => 200,
            'start_day_month' => '08-01',
            'end_day_month' => '07-31',
            'is_selectable' => true,
            'licence_schema_version' => 2,
            'school_licence_enabled' => true,
            'admin_licence_enabled' => true,
            'admin_role_names' => ['materials_admin'],
            'user_licence_enabled' => true,
            'user_role_names' => ['materials_moderator'],
        ]);

        $this->service->initRecords();

        $licence->refresh();

        expect($licence->licence_schema_version)->toBe(2)
            ->and($licence->admin_licence_enabled)->toBeTrue()
            ->and($licence->admin_role_names)->toBe(['materials_admin'])
            ->and($licence->user_licence_enabled)->toBeTrue()
            ->and($licence->user_role_names)->toBe(['materials_moderator']);
    });

    it('normalizes licence day month values from config before persisting', function () {
        Config::set('schooltool.licences', [
            [
                'name' => 'Config Licence',
                'long_name' => 'Config Licence Long Name',
                'price_per_year' => 200,
                'start_day_month' => '01.08.',
                'school_licence_enabled' => true,
                'admin_licence_enabled' => false,
                'admin_role_names' => null,
                'user_licence_enabled' => false,
                'user_role_names' => null,
            ],
        ]);

        $this->service->initRecords();

        $licence = Licence::where('name', 'Config Licence')->first();

        expect($licence)->not->toBeNull()
            ->and($licence->start_day_month)->toBe('08-01')
            ->and($licence->end_day_month)->toBe('07-31');
    });

    it('fails fast with a clear exception when licence config day month is invalid', function () {
        Config::set('schooltool.licences', [
            [
                'name' => 'Broken Licence',
                'long_name' => 'Broken Licence Long Name',
                'price_per_year' => 200,
                'start_day_month' => '01/08',
                'school_licence_enabled' => true,
                'admin_licence_enabled' => false,
                'admin_role_names' => null,
                'user_licence_enabled' => false,
                'user_role_names' => null,
            ],
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Licence [Broken Licence] has invalid start_day_month [01/08] in config(schooltool.licences).');

        $this->service->initRecords();
    });
});

describe('firstOrCreateSchool (private method behavior)', function () {
    it('creates school with correct attributes when none exists', function () {
        $this->service->initRecords();

        $school = School::first();

        expect($school->long_name)->toBe('Christian-Doppler-Gymnasium Salzburg')
            ->and($school->short_name)->toBe('CDGym')
            ->and($school->logo)->toBe('logo_1.png')
            ->and($school->is_selectable)->toBe(1);
    });

    it('returns existing school when one already exists', function () {
        $existingSchool = School::factory()->create([
            'long_name' => 'Existing School',
            'short_name' => 'ES',
        ]);

        $this->service->initRecords();

        expect(School::count())->toBe(1)
            ->and(School::first()->id)->toBe($existingSchool->id)
            ->and(School::first()->short_name)->toBe('ES');
    });
});

describe('firstOrCreateSchoolyear (private method behavior)', function () {
    it('creates schoolyear with default values', function () {
        $this->service->initRecords();

        $schoolyear = Schoolyear::first();

        expect($schoolyear)->not->toBeNull()
            ->and($schoolyear->name)->toBe('Schuljahr 2025/26')
            ->and($schoolyear->from)->toBe('2025-09-08')
            ->and($schoolyear->until)->toBe('2026-07-10')
            ->and($schoolyear->sem_2_start)->toBe('2026-02-16');
    });

    it('associates schoolyear with correct school', function () {
        $this->service->initRecords();

        $school = School::first();
        $schoolyear = Schoolyear::first();

        expect($schoolyear->school_id)->toBe($school->id);
    });

    it('does not create duplicate schoolyear for same school', function () {
        $school = School::factory()->create();

        Schoolyear::create([
            'school_id' => $school->id,
            'name' => 'Existing Year',
        ]);

        // Run initRecords which should not create duplicate
        $this->service->initRecords();

        expect(Schoolyear::where('school_id', $school->id)->count())->toBeGreaterThan(0);
    });
});

describe('checkOrCreateAdminRoles (private method behavior)', function () {
    it('creates super_admin role', function () {
        expect(Role::where('name', 'super_admin')->exists())->toBeFalse();

        $this->service->initRecords();

        $role = Role::where('name', 'super_admin')->first();

        expect($role)->not->toBeNull()
            ->and($role->guard_name)->toBe('web');
    });

    it('creates admin role', function () {
        expect(Role::where('name', 'admin')->exists())->toBeFalse();

        $this->service->initRecords();

        $role = Role::where('name', 'admin')->first();

        expect($role)->not->toBeNull()
            ->and($role->guard_name)->toBe('web');
    });

    it('creates studentstimetables_admin role', function () {
        expect(Role::where('name', 'studentstimetables_admin')->exists())->toBeFalse();

        $this->service->initRecords();

        $role = Role::where('name', 'studentstimetables_admin')->first();

        expect($role)->not->toBeNull()
            ->and($role->guard_name)->toBe('web');
    });

    it('restores a missing tutoring admin role and retains assignments on repeated initialization', function () {
        $migratedRole = Role::findByName('tutoring_admin', 'web');
        expect((bool) $migratedRole->is_admin)->toBeTrue();
        $migratedRole->delete();
        expect(Role::query()->where('name', 'tutoring_admin')->exists())->toBeFalse();

        $this->service->initRecords();

        $role = Role::findByName('tutoring_admin', 'web');
        expect($role->guard_name)->toBe('web')
            ->and((bool) $role->is_admin)->toBeTrue();
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->service->initRecords();

        expect(Role::query()->where('name', 'tutoring_admin')->count())->toBe(1)
            ->and(Role::findByName('tutoring_admin', 'web')->getKey())->toBe($role->getKey())
            ->and((bool) $role->refresh()->is_admin)->toBeTrue()
            ->and($user->fresh()->hasRole('tutoring_admin'))->toBeTrue();
    });

    it('does not duplicate roles on multiple calls', function () {
        $this->service->initRecords();
        $this->service->initRecords();

        expect(Role::where('name', 'super_admin')->count())->toBe(1)
            ->and(Role::where('name', 'admin')->count())->toBe(1)
            ->and(Role::where('name', 'studentstimetables_admin')->count())->toBe(1);
    });
});

describe('explicit first local superadmin setup', function () {
    it('sets only a named account with a new hashed password and unverified address', function () {
        config(['schooltool.sa_pw' => 'unused-shared-fixture']);
        $this->service->initRecords();
        $school = School::firstOrFail();
        $password = 'Named-Operator-Test-Secret!';
        $user = $this->service->bootstrapLocalSuperAdmin($school->id, [
            'first_name' => 'Named', 'last_name' => 'Operator', 'email' => 'named-operator@example.test',
        ], $password);

        expect($user->first_name)->toBe('Named')
            ->and($user->last_name)->toBe('Operator')
            ->and($user->email)->toBe('named-operator@example.test')
            ->and($user->hasRole('super_admin'))->toBeTrue()
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->hasEnabledTwoFactorAuthentication())->toBeFalse()
            ->and(Hash::check($password, $user->getAuthPassword()))->toBeTrue()
            ->and(Hash::check('unused-shared-fixture', $user->getAuthPassword()))->toBeFalse();
    });

    it('rejects elevating an existing identity via local setup or routine maintenance', function () {
        $school = School::factory()->create();
        $uncertified = User::factory()->unverified()->create(['school_id' => $school->id, 'email' => 'kron@naturwelt.at']);
        $this->service->initRecords();

        expect(fn () => $this->service->bootstrapLocalSuperAdmin($school->id, [
            'first_name' => 'Named', 'last_name' => 'Operator', 'email' => $uncertified->email,
        ], 'Named-Operator-Test-Secret!'))->toThrow(DomainException::class, 'Die E-Mail-Adresse ist bereits einem Konto dieser Schule zugeordnet.');
        expect($uncertified->fresh()->hasRole('super_admin'))->toBeFalse()
            ->and($uncertified->fresh()->email_verified_at)->toBeNull();
    });

    it('never provisions a second superadmin even for a different school', function () {
        $initial = School::factory()->create();
        $second = School::factory()->create();
        $this->service->initRecords();
        $this->service->bootstrapLocalSuperAdmin($initial->id, [
            'first_name' => 'First', 'last_name' => 'Operator', 'email' => 'first@example.test',
        ], 'Named-Operator-Test-Secret!');

        expect(fn () => $this->service->bootstrapLocalSuperAdmin($second->id, [
            'first_name' => 'Second', 'last_name' => 'Operator', 'email' => 'second@example.test',
        ], 'Second-Operator-Test-Secret!'))->toThrow(DomainException::class, 'Es gibt bereits ein Superadmin-Konto.');
        expect($second->users()->exists())->toBeFalse();
    });

    it('requires an interactive local command to provision an operator', function () {
        $this->service->initRecords();
        $school = School::firstOrFail();
        $this->artisan('records:create', ['--bootstrap-super-admin' => (string) $school->id, '--no-interaction' => true])
            ->expectsOutputToContain('interaktive lokale Konsole')
            ->assertFailed();
        expect(User::query()->exists())->toBeFalse();
    });

    it('blocks manual provisioning in production before writing an account', function () {
        $this->service->initRecords();
        $school = School::firstOrFail();
        $environment = $this->app['env'];
        $this->app->instance('env', 'production');
        try {
            expect(fn () => $this->service->bootstrapLocalSuperAdmin($school->id, [
                'first_name' => 'First', 'last_name' => 'Operator', 'email' => 'operator@example.test',
            ], 'Named-Operator-Test-Secret!'))->toThrow(DomainException::class, 'Die manuelle Ersteinrichtung ist nur auf einem lokalen System möglich.');
        } finally {
            $this->app->instance('env', $environment);
        }
        expect(User::query()->exists())->toBeFalse();
    });

    it('provisions an operator only after showing the exact school and mailbox for confirmation', function () {
        $this->service->initRecords();
        $school = School::firstOrFail();
        $password = 'Named-Operator-Test-Secret!';
        $this->artisan('records:create', ['--bootstrap-super-admin' => (string) $school->id])
            ->expectsQuestion('E-Mail-Adresse des ersten Superadmins', 'verified-after-setup@example.test')
            ->expectsQuestion('Vorname', 'First')
            ->expectsQuestion('Nachname', 'Operator')
            ->expectsConfirmation("Erstes Superadmin-Konto für verified-after-setup@example.test in {$school->long_name} (Nr. {$school->id}) anlegen?", 'yes')
            ->expectsQuestion('Passwort aus dem Passwortmanager eingeben', $password)
            ->expectsQuestion('Passwort wiederholen', $password)
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $user = $school->users()->sole();
        expect($user->email)->toBe('verified-after-setup@example.test')
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->hasRole('super_admin'))->toBeTrue()
            ->and(Hash::check($password, $user->getAuthPassword()))->toBeTrue();
    });

    it('does not provision an operator after mismatched hidden password inputs', function () {
        $this->service->initRecords();
        $school = School::firstOrFail();
        $email = 'operator@example.test';

        $this->artisan('records:create', ['--bootstrap-super-admin' => (string) $school->id])
            ->expectsQuestion('E-Mail-Adresse des ersten Superadmins', $email)
            ->expectsQuestion('Vorname', 'First')
            ->expectsQuestion('Nachname', 'Operator')
            ->expectsConfirmation("Erstes Superadmin-Konto für {$email} in {$school->long_name} (Nr. {$school->id}) anlegen?", 'yes')
            ->expectsQuestion('Passwort aus dem Passwortmanager eingeben', 'Named-Operator-Test-Secret!')
            ->expectsQuestion('Passwort wiederholen', 'Other-Operator-Test-Secret!')
            ->expectsOutputToContain('stimmen nicht überein')
            ->assertFailed();

        expect(User::query()->exists())->toBeFalse();
    });
});

describe('checkOrCreateSchoolyears (private method behavior)', function () {
    it('creates multiple schoolyears from config', function () {
        Config::set('schooltool.schoolyears', [
            ['name' => 'Year 1', 'from' => '2025-09-01', 'sem_2_start' => '2026-02-01', 'to' => '2026-06-30'],
            ['name' => 'Year 2', 'from' => '2026-09-01', 'sem_2_start' => '2027-02-01', 'to' => '2027-06-30'],
            ['name' => 'Year 3', 'from' => '2027-09-01', 'sem_2_start' => '2028-02-01', 'to' => '2028-06-30'],
        ]);

        $this->service->initRecords();

        $school = School::first();

        expect(Schoolyear::where('school_id', $school->id)->count())->toBeGreaterThanOrEqual(3);
    });

    it('sets correct dates from config', function () {
        Config::set('schooltool.schoolyears', [
            ['name' => 'Custom Year', 'from' => '2030-09-01', 'sem_2_start' => '2031-02-15', 'to' => '2031-07-15'],
        ]);

        $this->service->initRecords();

        $schoolyear = Schoolyear::where('name', 'Custom Year')->first();

        expect($schoolyear)->not->toBeNull()
            ->and($schoolyear->from)->toBe('2030-09-01')
            ->and($schoolyear->sem_2_start)->toBe('2031-02-15')
            ->and($schoolyear->until)->toBe('2031-07-15');
    });

    it('does not duplicate schoolyears on multiple calls', function () {
        Config::set('schooltool.schoolyears', [
            ['name' => 'Unique Year', 'from' => '2025-09-01', 'sem_2_start' => '2026-02-01', 'to' => '2026-06-30'],
        ]);

        $this->service->initRecords();
        $firstCount = Schoolyear::where('name', 'Unique Year')->count();

        $this->service->initRecords();
        $secondCount = Schoolyear::where('name', 'Unique Year')->count();

        expect($firstCount)->toBe($secondCount);
    });
});

describe('integration scenarios', function () {
    it('handles complete initialization from a newly migrated database', function () {
        User::query()->delete();
        $standardRoles = ['super_admin', 'admin', 'studentstimetables_admin'];
        $migratedRoles = Role::query()->pluck('name')->all();

        expect(School::count())->toBe(0)
            ->and(Schoolyear::count())->toBe(0)
            ->and(array_intersect($migratedRoles, $standardRoles))->toBe([])
            ->and(User::count())->toBe(0);

        $this->service->initRecords();

        expect(School::count())->toBeGreaterThan(0)
            ->and(Schoolyear::count())->toBeGreaterThan(0)
            ->and(Role::query()->pluck('name')->all())->toEqualCanonicalizing([...$migratedRoles, ...$standardRoles])
            ->and(User::count())->toBe(0);
    });

    it('is idempotent when called multiple times', function () {
        $this->service->initRecords();

        $schoolCount = School::count();
        $roleCount = Role::count();

        $this->service->initRecords();
        $this->service->initRecords();

        expect(School::count())->toBe($schoolCount)
            ->and(Role::count())->toBe($roleCount);
    });

    it('associates the explicitly provisioned operator with the selected school and year', function () {
        $this->service->initRecords();
        $school = School::firstOrFail();

        $user = $this->service->bootstrapLocalSuperAdmin($school->id, [
            'email' => 'operator@example.test', 'first_name' => 'Local', 'last_name' => 'Operator',
        ], 'Named-Operator-Test-Secret!');

        expect($user)->not->toBeNull()
            ->and($user->school_id)->toBe($school->id)
            ->and($user->schoolyear_id)->not->toBeNull()
            ->and($user->hasRole('super_admin'))->toBeTrue()
            ->and(School::find($user->school_id))->not->toBeNull()
            ->and(Schoolyear::find($user->schoolyear_id))->not->toBeNull();
    });

    it('handles partial existing data correctly', function () {
        $existingSchool = School::factory()->create(['short_name' => 'Existing']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->service->initRecords();

        expect(School::where('short_name', 'Existing')->exists())->toBeTrue()
            ->and(Schoolyear::where('school_id', $existingSchool->id)->exists())->toBeTrue()
            ->and($existingSchool->users()->exists())->toBeFalse();
    });

    it('maintains data integrity across multiple schools', function () {
        School::factory()->count(3)->create();

        $this->service->initRecords();

        $schools = School::all();

        foreach ($schools as $school) {
            expect(Schoolyear::where('school_id', $school->id)->exists())->toBeTrue()
                ->and($school->users()->exists())->toBeFalse();
        }
    });
});

describe('edge cases', function () {
    it('handles empty schoolyears config', function () {
        Config::set('schooltool.schoolyears', []);

        $this->service->initRecords();

        // Should still create initial schoolyear
        expect(Schoolyear::count())->toBeGreaterThan(0);
    });

    it('seeds without using an environment password', function () {
        Config::set('schooltool.sa_pw');

        $this->service->initRecords();

        expect(User::query()->exists())->toBeFalse();
    });

    it('preserves existing school attributes', function () {
        $school = School::factory()->create([
            'long_name' => 'My Custom School',
            'short_name' => 'MCS',
            'logo' => 'custom.png',
        ]);

        $this->service->initRecords();

        $school->refresh();

        expect($school->short_name)->toBe('MCS')
            ->and($school->long_name)->toBe('My Custom School')
            ->and($school->logo)->toBe('custom.png');
    });

    it('initializes a missing year without creating an account', function () {
        $school = School::factory()->create();

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $this->service->initRecords();

        expect($school->schoolyears()->exists())->toBeTrue()
            ->and($school->users()->exists())->toBeFalse();
    });
});

describe('checkOrCreateSchoolTool', function () {
    it('creates a SchoolTool when none exists for the school', function () {
        $school = School::factory()->create();

        $initialCount = SchoolTool::count();

        $schoolTool = $this->service->checkOrCreateSchoolTool($school);

        expect(SchoolTool::count())->toBe($initialCount + 1)
            ->and($schoolTool)->toBeInstanceOf(SchoolTool::class)
            ->and($schoolTool->school_id)->toBe($school->id)
            ->and($schoolTool->getAttributes())->not->toHaveKey('tutoring_confirmer_email');
    });

    it('returns existing SchoolTool when one already exists', function () {
        $school = School::factory()->create();

        $existingSchoolTool = SchoolTool::create([
            'school_id' => $school->id,
            'register_visible_admin' => true,
            'register_visible_user' => false,
        ]);

        $schoolTool = $this->service->checkOrCreateSchoolTool($school);

        expect($schoolTool->id)->toBe($existingSchoolTool->id)
            ->and((bool) $schoolTool->register_visible_admin)->toBeTrue()
            ->and((bool) $schoolTool->register_visible_user)->toBeFalse();
    });

    it('does not create duplicate SchoolTools for same school', function () {
        $school = School::factory()->create();

        $firstCall = $this->service->checkOrCreateSchoolTool($school);
        $secondCall = $this->service->checkOrCreateSchoolTool($school);

        expect($firstCall->id)->toBe($secondCall->id)
            ->and(SchoolTool::where('school_id', $school->id)->count())->toBe(1);
    });

    it('creates separate SchoolTools for different schools', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();

        $schoolTool1 = $this->service->checkOrCreateSchoolTool($school1);
        $schoolTool2 = $this->service->checkOrCreateSchoolTool($school2);

        expect($schoolTool1->id)->not->toBe($schoolTool2->id)
            ->and($schoolTool1->school_id)->toBe($school1->id)
            ->and($schoolTool2->school_id)->toBe($school2->id);
    });
});

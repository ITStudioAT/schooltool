<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\SchoolService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = new SchoolService;

    config([
        'schooltool.sa_last_name' => 'Admin',
        'schooltool.sa_first_name' => 'Super',
        'schooltool.sa_email' => 'superadmin@example.com',
        'schooltool.sa_pw' => bcrypt('password123'),
    ]);

    // Create roles
    Role::firstOrCreate(['name' => 'super_admin']);
    Role::firstOrCreate(['name' => 'admin']);
    Role::firstOrCreate(['name' => 'register_admin']);
    Role::firstOrCreate(['name' => 'teaching_admin']);
    Role::firstOrCreate(['name' => 'materials_admin']);
    Role::firstOrCreate(['name' => 'teacher']);

    // Create a dummy school and user with ID 1 to ensure they are protected from deletion
    $this->dummySchool = School::factory()->create(['id' => 1]);
    $dummySchoolyear = Schoolyear::factory()->create(['school_id' => $this->dummySchool->id]);
    User::factory()->create([
        'id' => 1,
        'school_id' => $this->dummySchool->id,
        'schoolyear_id' => $dummySchoolyear->id,
    ]);
});

describe('create', function () {
    it('creates a school with super admin and default schoolyear', function () {
        Storage::fake('public');

        $data = [
            'short_name' => 'TS',
            'long_name' => 'Test School',
            'is_selectable' => true,
        ];

        $school = $this->service->create($data);

        expect($school)->toBeInstanceOf(School::class)
            ->short_name->toBe('TS')
            ->long_name->toBe('Test School')
            ->is_selectable->toBeTrue();

        // Verify schoolyear(s) were created and one active schoolyear exists
        expect($school->schoolyears()->count())->toBeGreaterThan(0);
        $schoolyear = $school->schoolyears()->where('is_active', true)->first();
        expect($schoolyear)->not->toBeNull()
            ->and((string) $schoolyear->name)->not->toBe('');

        // Verify super admin was created
        $user = $school->users()->first();
        expect($user)->not->toBeNull()
            ->last_name->toBe(config('schooltool.sa_last_name'))
            ->first_name->toBe(config('schooltool.sa_first_name'))
            ->email->toBe(config('schooltool.sa_email'))
            ->email_verified_at->toBeNull()
            ->confirmed_at->not->toBeNull();

        expect($user->hasRole('super_admin'))->toBeTrue();

        // Verify folders were created for the school
        expect(Storage::exists("{$school->id}/temp"))->toBeTrue()
            ->and(Storage::exists("{$school->id}/excel"))->toBeTrue()
            ->and(Storage::exists("{$school->id}/pdf"))->toBeTrue();
    });

    it('creates a school and moves logo when upload_file is provided', function () {
        Storage::fake('public');

        // Create a test image in temp location
        $tempPath = 'temp/1/test-logo.jpg';
        Storage::disk('public')->put($tempPath, 'test image content');

        $data = [
            'short_name' => 'TS',
            'long_name' => 'Test School',
            'is_selectable' => true,
            'upload_file' => '/storage/'.$tempPath,
        ];

        File::shouldReceive('ensureDirectoryExists')->once();
        File::shouldReceive('copy')->once()->andReturn(true);

        $school = $this->service->create($data);

        expect($school)->toBeInstanceOf(School::class);

        // Verify folders were created for the school
        expect(Storage::exists("{$school->id}/temp"))->toBeTrue()
            ->and(Storage::exists("{$school->id}/excel"))->toBeTrue()
            ->and(Storage::exists("{$school->id}/pdf"))->toBeTrue();
    });
});

describe('update', function () {
    it('updates school data', function () {
        $school = School::factory()->create([
            'short_name' => 'OLD',
            'long_name' => 'Old School',
        ]);

        $data = [
            'short_name' => 'NEW',
            'long_name' => 'New School',
        ];

        $updatedSchool = $this->service->update($school, $data);

        expect($updatedSchool->short_name)->toBe('NEW')
            ->and($updatedSchool->long_name)->toBe('New School');
    });

    it('updates school and moves logo when upload_file is provided', function () {
        $school = School::factory()->create();

        Storage::fake('public');
        $tempPath = 'temp/1/updated-logo.jpg';
        Storage::disk('public')->put($tempPath, 'test image content');

        File::shouldReceive('ensureDirectoryExists')->once();
        File::shouldReceive('copy')->once()->andReturn(true);

        $data = [
            'short_name' => 'UPDATED',
            'upload_file' => '/storage/'.$tempPath,
        ];

        $updatedSchool = $this->service->update($school, $data);

        expect($updatedSchool->short_name)->toBe('UPDATED');
    });
});

describe('schoolInfos', function () {
    it('returns licences and admins for a school', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        // Create licences manually since no factory exists
        $licence1 = Licence::create([
            'name' => 'Licence A',
            'long_name' => 'Licence A Long Name',
            'is_selectable' => true,
        ]);
        $licence2 = Licence::create([
            'name' => 'Licence B',
            'long_name' => 'Licence B Long Name',
            'is_selectable' => true,
        ]);
        $school->licences()->attach([$licence1->id, $licence2->id]);

        // Create admin users
        $admin = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
            'last_name' => 'Admin',
        ]);
        $admin->assignRole('admin');

        $superAdmin = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
            'last_name' => 'Super',
        ]);
        $superAdmin->assignRole('super_admin');

        // Create a regular user (should not be in result)
        $regularUser = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
        ]);

        $result = $this->service->schoolInfos($school->id);

        expect($result)->toBeArray()
            ->toHaveKey('licences')
            ->toHaveKey('admins');

        expect($result['licences'])->toHaveCount(2);
        expect($result['admins'])->toBeEmpty();

        $this->actingAs($admin);

        expect($this->service->schoolInfos($school->id)['admins'])->toHaveCount(2);
    });
});

describe('loadSwitchableSchools', function () {
    it('returns all schools where user has accounts', function () {
        $school1 = School::factory()->create(['long_name' => 'School A']);
        $school2 = School::factory()->create(['long_name' => 'School B']);
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);
        $schoolyear2 = Schoolyear::factory()->create(['school_id' => $school2->id]);

        // Create user in both schools with same email
        $user1 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
        ]);

        $user2 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school2->id,
            'schoolyear_id' => $schoolyear2->id,
        ]);

        $schools = $this->service->loadSwitchableSchools($user1);

        expect($schools)->toHaveCount(2);
        expect($schools->pluck('id'))->toContain($school1->id, $school2->id);
    });

    it('returns unique schools sorted by long_name', function () {
        $school1 = School::factory()->create(['long_name' => 'Zebra School']);
        $school2 = School::factory()->create(['long_name' => 'Alpha School']);
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);
        $schoolyear2 = Schoolyear::factory()->create(['school_id' => $school2->id]);

        $user1 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
        ]);

        $user2 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school2->id,
            'schoolyear_id' => $schoolyear2->id,
        ]);

        $schools = $this->service->loadSwitchableSchools($user1);

        expect($schools->first()->long_name)->toBe('Alpha School');
        expect($schools->last()->long_name)->toBe('Zebra School');
    });
});

describe('switchSchool', function () {
    it('requires an active approved and verified account in both schools', function () {
        $source = User::factory()->create(['email' => 'switch@example.test', 'is_active' => true]);
        $targetSchool = School::factory()->create();
        $target = User::factory()->create([
            'school_id' => $targetSchool->id,
            'email' => $source->email,
            'email_verified_at' => null,
            'is_active' => true,
        ]);
        $this->actingAs($source, 'web');

        expect(fn () => $this->service->switchSchool($source, $targetSchool->id))
            ->toThrow(HttpException::class, 'Der Schulwechsel setzt in beiden Schulen ein aktives Konto mit bestätigter E-Mail-Adresse voraus.');
        $target->markEmailAsVerified();
        expect($this->service->switchSchool($source, $targetSchool->id)->id)->toBe($target->id);
    });

    it('switches user to different school', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);
        $schoolyear2 = Schoolyear::factory()->create(['school_id' => $school2->id]);

        $user1 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
            'is_active' => true,
        ]);

        $user2 = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school2->id,
            'schoolyear_id' => $schoolyear2->id,
            'is_active' => true,
        ]);

        // Act as the user for actual authentication
        $this->actingAs($user1);

        $result = $this->service->switchSchool($user1, $school2->id);

        expect($result->id)->toBe($user2->id)
            ->and($result->school_id)->toBe($school2->id);
    });

    it('requires direct authentication when a super admin switches to a school with the same email', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);
        $schoolyear2 = Schoolyear::factory()->create(['school_id' => $school2->id]);

        $user1 = User::factory()->create([
            'email' => 'super@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
        ]);
        $user1->assignRole('super_admin');

        $user2 = User::factory()->create([
            'email' => 'super@example.com',
            'school_id' => $school2->id,
            'schoolyear_id' => $schoolyear2->id,
        ]);

        $this->actingAs($user1);

        expect(fn () => $this->service->switchSchool($user1, $school2->id))
            ->toThrow(HttpException::class, 'Bitte melden Sie sich direkt bei der Zielschule an.');

        $this->assertAuthenticatedAs($user1, 'web');
        expect($user2->fresh()->hasRole('super_admin'))->toBeFalse();
    });

    it('rejects school switches selecting a different account', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);
        $schoolyear2 = Schoolyear::factory()->create(['school_id' => $school2->id]);

        $user1 = User::factory()->create([
            'email' => 'super@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
        ]);
        $user1->assignRole('super_admin');

        $targetUser = User::factory()->create([
            'email' => 'other@example.com',
            'school_id' => $school2->id,
            'schoolyear_id' => $schoolyear2->id,
        ]);

        $this->actingAs($user1);

        expect(fn () => $this->service->switchSchool($user1, $school2->id, $targetUser->email))
            ->toThrow(HttpException::class, 'Andere Konten können Sie über „Account öffnen“ aufrufen.');
        $this->assertAuthenticatedAs($user1, 'web');
    });

    it('throws exception when user does not exist in target school', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();
        $schoolyear1 = Schoolyear::factory()->create(['school_id' => $school1->id]);

        $user = User::factory()->create([
            'email' => 'user@example.com',
            'school_id' => $school1->id,
            'schoolyear_id' => $schoolyear1->id,
        ]);

        $this->service->switchSchool($user, $school2->id);
    })->throws(Exception::class, 'Wechsel zu der Schule nicht möglich.');
});

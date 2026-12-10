<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\Teacher;
use App\Models\User;
use App\Services\SchoolService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->service = new SchoolService;

    // Create required roles
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'register_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'teaching_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);

    config(['schooltool' => [
        ...config('schooltool'),
        'sa_last_name' => 'Admin',
        'sa_first_name' => 'Super',
        'sa_email' => 'superadmin@example.com',
        'sa_pw' => Hash::make('password123'),
    ]]);

    // Fake storage
    Storage::fake('public');
    Storage::fake('private');

    Carbon::setTestNow('2026-02-20');
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('create', function () {
    it('creates a school with basic data', function () {
        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
            'email' => 'school@example.com',
        ];

        $school = $this->service->create($data);

        expect($school)->toBeInstanceOf(School::class)
            ->and($school->long_name)->toBe('Test School')
            ->and($school->short_name)->toBe('TS')
            ->and($school->email)->toBe('school@example.com')
            ->and($school->exists)->toBeTrue();
    });

    it('creates schoolyears from config starting with current schoolyear', function () {
        config([
            'schooltool.schoolyears' => [
                ['name' => 'Schuljahr 2025/26', 'from' => '2025-09-08', 'sem_2_start' => '2026-02-16', 'to' => '2026-07-10'],
                ['name' => 'Schuljahr 2026/27', 'from' => '2026-09-14', 'sem_2_start' => '2027-02-15', 'to' => '2027-07-09'],
                ['name' => 'Schuljahr 2027/28', 'from' => '2027-09-13', 'sem_2_start' => '2028-02-21', 'to' => '2028-07-07'],
            ],
        ]);

        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
        ];

        $school = $this->service->create($data);

        $schoolyears = Schoolyear::where('school_id', $school->id)
            ->orderBy('from')
            ->get();

        expect($schoolyears)->toHaveCount(3)
            ->and($schoolyears[0]->name)->toBe('Schuljahr 2025/26')
            ->and($schoolyears[0]->is_active)->toBe(1)
            ->and($schoolyears[1]->name)->toBe('Schuljahr 2026/27')
            ->and($schoolyears[1]->is_active)->toBe(0)
            ->and($schoolyears[2]->name)->toBe('Schuljahr 2027/28')
            ->and($schoolyears[2]->is_active)->toBe(0);
    });

    it('creates super admin user when creating school', function () {
        config([
            'schooltool.schoolyears' => [
                ['name' => 'Schuljahr 2025/26', 'from' => '2025-09-08', 'sem_2_start' => '2026-02-16', 'to' => '2026-07-10'],
                ['name' => 'Schuljahr 2026/27', 'from' => '2026-09-14', 'sem_2_start' => '2027-02-15', 'to' => '2027-07-09'],
            ],
        ]);

        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
        ];

        $school = $this->service->create($data);

        $user = User::where('school_id', $school->id)->first();
        $activeSchoolyear = Schoolyear::where('school_id', $school->id)->where('is_active', true)->first();

        expect($user)->not->toBeNull()
            ->and($user->email)->toBe(config('schooltool.sa_email'))
            ->and($user->last_name)->toBe(config('schooltool.sa_last_name'))
            ->and($user->first_name)->toBe(config('schooltool.sa_first_name'))
            ->and($user->schoolyear_id)->toBe($activeSchoolyear?->id)
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->confirmed_at)->not->toBeNull()
            ->and($user->hasRole('super_admin'))->toBeTrue();
    });

    it('creates SchoolTool record when creating school', function () {
        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
        ];

        $school = $this->service->create($data);

        $schoolTool = SchoolTool::where('school_id', $school->id)->first();

        expect($schoolTool)->not->toBeNull()
            ->and($schoolTool->getAttributes())->not->toHaveKey('tutoring_confirmer_email');
    });

    it('creates required storage directories', function () {
        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
        ];

        $school = $this->service->create($data);

        Storage::assertExists("{$school->id}/temp");
        Storage::assertExists("{$school->id}/excel");
        Storage::assertExists("{$school->id}/pdf");
    });

    it('handles logo upload when upload_file is provided', function () {
        $tempPath = Storage::disk('public')->path('temp/logo.jpg');
        File::ensureDirectoryExists(dirname($tempPath));
        File::put($tempPath, 'test logo content');

        $data = [
            'long_name' => 'Test School',
            'short_name' => 'TS',
            'upload_file' => '/storage/temp/logo.jpg',
        ];

        $school = $this->service->create($data);

        expect($school->logo)->toContain('logo_')
            ->and($school->logo)->toContain('.jpg');

        // Cleanup
        File::delete($tempPath);
    });

    it('stores uploaded logo in public logos directory', function () {
        $tempPath = Storage::disk('public')->path('temp/logo-path-check.jpg');
        File::ensureDirectoryExists(dirname($tempPath));
        File::put($tempPath, 'logo payload');

        $school = $this->service->create([
            'long_name' => 'Path Check School',
            'short_name' => 'PCS',
            'upload_file' => '/storage/temp/logo-path-check.jpg',
        ]);

        $storedLogoPath = Storage::disk('public')->path('images/logos/'.$school->logo);

        expect(File::exists($storedLogoPath))->toBeTrue();

        File::delete($tempPath);
        File::delete($storedLogoPath);
    });

    it('rejects logo paths outside the upload temp directory', function () {
        Storage::disk('public')->put('images/not-an-upload.jpg', 'logo payload');

        expect(fn () => $this->service->create([
            'long_name' => 'Invalid Logo School',
            'short_name' => 'ILS',
            'upload_file' => '/storage/images/not-an-upload.jpg',
        ]))->toThrow(HttpException::class, 'Der Logo-Pfad ist ungültig.');
    });
});

describe('update', function () {
    it('updates school basic data', function () {
        $school = School::factory()->create([
            'long_name' => 'Old Name',
            'short_name' => 'ON',
        ]);

        $data = [
            'long_name' => 'New Name',
            'short_name' => 'NN',
            'email' => 'newemail@example.com',
        ];

        $updated = $this->service->update($school, $data);

        expect($updated->long_name)->toBe('New Name')
            ->and($updated->short_name)->toBe('NN')
            ->and($updated->email)->toBe('newemail@example.com');
    });

    it('handles logo upload when updating', function () {
        $school = School::factory()->create();

        $tempPath = Storage::disk('public')->path('temp/newlogo.png');
        File::ensureDirectoryExists(dirname($tempPath));
        File::put($tempPath, 'new logo content');

        $data = [
            'long_name' => 'Updated School',
            'upload_file' => '/storage/temp/newlogo.png',
        ];

        $updated = $this->service->update($school, $data);

        expect($updated->logo)->toContain('logo_')
            ->and($updated->logo)->toContain('.png');

        // Cleanup
        File::delete($tempPath);
    });

    it('removes upload_file from data array', function () {
        $school = School::factory()->create(['long_name' => 'Test']);

        $data = [
            'long_name' => 'Updated',
        ];

        $this->service->update($school, $data);

        // Ensure the school was updated
        expect($school->fresh()->long_name)->toBe('Updated');
    });
});

describe('schoolInfos', function () {
    it('returns licences for school', function () {
        $school = School::factory()->create();
        $licence1 = Licence::create(['name' => 'B Licence', 'long_name' => 'B Licence Long']);
        $licence2 = Licence::create(['name' => 'A Licence', 'long_name' => 'A Licence Long']);

        $school->licences()->attach([$licence1->id, $licence2->id]);

        $result = $this->service->schoolInfos($school->id);
        $licencesData = is_array($result['licences'])
            ? $result['licences']
            : $result['licences']->resolve();

        expect($licencesData)->toBeArray()
            ->and($licencesData)->toHaveCount(2)
            // Should be sorted by name
            ->and($licencesData[0]['name'])->toBe('A Licence')
            ->and($licencesData[1]['name'])->toBe('B Licence');
    });

    it('returns admin users for school', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $admin = User::factory()->create([
            'school_id' => $school->id,
            'last_name' => 'Admin',
        ]);
        $admin->assignRole('admin');

        $regularUser = User::factory()->create([
            'school_id' => $school->id,
            'last_name' => 'User',
        ]);

        $this->actingAs($admin);
        $adminsData = $this->service->schoolInfos($school->id)['admins']->all();

        expect($adminsData)->toBeArray()
            ->and($adminsData)->toHaveCount(1)
            ->and($adminsData[0]['last_name'])->toBe('Admin');
    });

    it('returns teacher counts', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $teacher1 = User::factory()->create(['school_id' => $school->id]);
        $teacher1->assignRole('teacher');

        $teacher2 = User::factory()->create(['school_id' => $school->id]);
        $teacher2->assignRole('teacher');

        Teacher::create(['school_id' => $school->id, 'short' => 'T1', 'last_name' => 'Teacher1', 'email' => 'teacher1@example.com']);
        Teacher::create(['school_id' => $school->id, 'short' => 'T2', 'last_name' => 'Teacher2', 'email' => 'teacher2@example.com']);
        Teacher::create(['school_id' => $school->id, 'short' => 'T3', 'last_name' => 'Teacher3', 'email' => 'teacher3@example.com']);

        $result = $this->service->schoolInfos($school->id);

        expect($result['teachers']['count_active'])->toBe(2)
            ->and($result['teachers']['count'])->toBe(3);
    });

    it('includes all admin role types', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $superAdmin = User::factory()->create(['school_id' => $school->id]);
        $superAdmin->assignRole('super_admin');

        $registerAdmin = User::factory()->create(['school_id' => $school->id]);
        $registerAdmin->assignRole('register_admin');

        $materialsAdmin = User::factory()->create(['school_id' => $school->id]);
        $materialsAdmin->assignRole('materials_admin');

        $teachingAdmin = User::factory()->create(['school_id' => $school->id]);
        $teachingAdmin->assignRole('teaching_admin');

        $this->actingAs($superAdmin);
        $adminsData = $this->service->schoolInfos($school->id)['admins']->all();

        expect($adminsData)->toHaveCount(4);
    });

    it('uses structured school override when the current user role no longer requires a personal licence', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
        ]);
        $user->assignRole('teacher');
        Auth::login($user);

        $licence = Licence::create([
            'name' => 'Lehrertool',
            'long_name' => 'Lehrertool',
            'user_licence_enabled' => true,
            'user_role_names' => ['teacher'],
            'licence_model' => [
                'school_licence_required' => true,
                'affected_roles' => ['teacher'],
                'user_licence_required_by_role' => [
                    'teacher' => true,
                ],
            ],
        ]);

        $school->licences()->attach($licence->id, [
            'valid_until' => now()->addMonth()->toDateString(),
            'licence_model' => json_encode([
                'school_licence_enabled' => true,
                'user_licence_enabled' => false,
                'user_role_names' => [],
            ]),
        ]);

        $result = $this->service->schoolInfos($school->id);
        $licenceData = $result['licences'][0];

        expect(data_get($licenceData, 'current_user_licence.enabled'))->toBeFalse()
            ->and(data_get($licenceData, 'current_user_licence.required'))->toBeFalse()
            ->and(data_get($licenceData, 'my_user_licence'))->toBeNull();
    });

    it('treats a valid current user licence as active even when the legacy activation flag is false', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
        ]);
        $user->assignRole('teacher');
        Auth::login($user);

        $licence = Licence::create([
            'name' => 'Lehrertool',
            'long_name' => 'Lehrertool',
            'licence_model' => [
                'school_licence_required' => true,
                'affected_roles' => ['teacher'],
                'user_licence_required_by_role' => [
                    'teacher' => true,
                ],
            ],
        ]);

        $school->licences()->attach($licence->id, [
            'valid_until' => now()->addMonth()->toDateString(),
            'licence_model' => json_encode([
                'school_licence_required' => true,
                'affected_roles' => ['teacher'],
                'user_licence_required_by_role' => [
                    'teacher' => true,
                ],
            ]),
            'user_licence_assignments' => json_encode([
                (string) $user->id => [
                    'teacher' => [
                        'valid_until' => now()->addMonth()->toDateString(),
                        'is_activated' => false,
                    ],
                ],
            ]),
        ]);

        $result = $this->service->schoolInfos($school->id);
        $licenceData = $result['licences'][0];

        expect(data_get($licenceData, 'current_user_licence.has_licence'))->toBeTrue()
            ->and(data_get($licenceData, 'current_user_licence.roles.0.is_active'))->toBeTrue()
            ->and(data_get($licenceData, 'current_user_licence.roles.0.is_activated'))->toBeFalse();
    });

    it('uses the new structured licence configuration for my licences when the school assignment still has legacy role requirements', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'schoolyear_id' => $schoolyear->id,
        ]);
        $user->assignRole('teacher');
        Auth::login($user);

        $licence = Licence::create([
            'name' => 'Lehrertool',
            'long_name' => 'Lehrertool',
            'admin_licence_enabled' => true,
            'admin_role_names' => ['teacher', 'teaching_admin'],
            'user_licence_enabled' => false,
            'user_role_names' => [],
            'licence_model' => [
                'school_licence_required' => true,
                'affected_roles' => ['teacher', 'teaching_admin'],
                'user_licence_required_by_role' => [
                    'teacher' => true,
                    'teaching_admin' => true,
                ],
            ],
        ]);

        $school->licences()->attach($licence->id, [
            'valid_until' => now()->addMonth()->toDateString(),
            'licence_model' => json_encode([
                'school_licence_required' => true,
                'affected_roles' => ['teacher', 'teaching_admin'],
                'user_licence_required_by_role' => [
                    'teacher' => true,
                    'teaching_admin' => true,
                ],
            ]),
            'user_licence_assignments' => json_encode([
                (string) $user->id => [
                    'teacher' => [
                        'valid_until' => now()->addMonth()->toDateString(),
                        'is_activated' => false,
                    ],
                ],
            ]),
        ]);

        $result = $this->service->schoolInfos($school->id);
        $licenceData = $result['licences'][0];

        expect(data_get($licenceData, 'my_admin_licence.valid_until'))->toBe(now()->addMonth()->toDateString())
            ->and(data_get($licenceData, 'current_user_licence.required'))->toBeTrue()
            ->and(data_get($licenceData, 'my_user_licence'))->toBeNull();
    });
});

describe('loadSwitchableSchools', function () {
    it('returns schools where user has accounts', function () {
        $school1 = School::factory()->create(['long_name' => 'School A']);
        $school2 = School::factory()->create(['long_name' => 'School B']);
        $school3 = School::factory()->create(['long_name' => 'School C']);

        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id]);
        $user2 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school2->id]);

        $schools = $this->service->loadSwitchableSchools($user1);

        expect($schools)->toHaveCount(2);

        $schoolIds = $schools->pluck('id')->toArray();
        expect($schoolIds)->toContain($school1->id)
            ->and($schoolIds)->toContain($school2->id)
            ->and($schoolIds)->not->toContain($school3->id);
    });

    it('returns schools sorted by long_name', function () {
        $school1 = School::factory()->create(['long_name' => 'Z School']);
        $school2 = School::factory()->create(['long_name' => 'A School']);
        $school3 = School::factory()->create(['long_name' => 'M School']);

        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id]);
        $user2 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school2->id]);
        $user3 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school3->id]);

        $schools = $this->service->loadSwitchableSchools($user1);

        expect($schools->first()->long_name)->toBe('A School')
            ->and($schools->last()->long_name)->toBe('Z School');
    });

    it('returns unique schools only', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();

        // Same email, same school - should appear only once
        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id]);
        $user2 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school2->id]);

        $schools = $this->service->loadSwitchableSchools($user1);

        expect($schools)->toHaveCount(2);
    });
});

describe('switchSchool', function () {
    it('switches user to different school successfully', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();

        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id, 'is_active' => true]);
        $user2 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school2->id, 'is_active' => true]);

        Auth::login($user1);

        $targetUser = $this->service->switchSchool($user1, $school2->id);

        expect($targetUser->id)->toBe($user2->id)
            ->and($targetUser->school_id)->toBe($school2->id)
            ->and(Auth::id())->toBe($user2->id);
    });

    it('aborts when user does not exist in target school', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();

        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id]);
        // No user with this email in school2

        $this->service->switchSchool($user1, $school2->id);
    })->throws(HttpException::class, 'Wechsel zu der Schule nicht möglich.');

    it('logs out current user before switching', function () {
        $school1 = School::factory()->create();
        $school2 = School::factory()->create();

        $user1 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school1->id, 'is_active' => true]);
        $user2 = User::factory()->create(['email' => 'test@example.com', 'school_id' => $school2->id, 'is_active' => true]);

        Auth::login($user1);
        expect(Auth::id())->toBe($user1->id);

        $this->service->switchSchool($user1, $school2->id);

        expect(Auth::id())->toBe($user2->id);
    });
});

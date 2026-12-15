<?php

use App\Enums\AdminEmailCodePurpose;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    request()->setLaravelSession(app('session.store'));
    $this->service = new AdminService;
    Notification::fake();
});

describe('school-scoped self registration', function () {
    it('sends equivalent mailbox challenges without creating an account', function () {
        $school = School::factory()->create(['is_selectable' => true]);
        $existing = User::factory()->create(['school_id' => $school->id]);
        $newAddress = 'new-admin@example.test';

        $this->service->beginRegistration($school->id, $existing->email, 'browser-for-existing');
        $this->service->beginRegistration($school->id, $newAddress, 'browser-for-new');

        Notification::assertSentTimes(StandardEmail::class, 2);
        expect(User::query()->where('email', $newAddress)->exists())->toBeFalse();
    });

    it('preserves existing accounts after mailbox verification', function () {
        $school = School::factory()->create(['is_selectable' => true]);
        $existing = User::factory()->create(['school_id' => $school->id]);
        $session = 'validated-registration-session';
        $this->service->beginRegistration($school->id, $existing->email, $session);

        $this->service->completeRegistration([
            'email' => $existing->email,
            'school_id' => $school->id,
            'token_2fa' => lastAdminEmailCode(),
            'last_name' => 'New Last Name',
            'password' => 'Example-phrase-for-a-local-test',
        ], $session);

        expect($existing->fresh()->password)->toBe($existing->password)
            ->and($existing->fresh()->last_name)->toBe($existing->last_name);
    });
});

describe('login', function () {
    it('logs in user and regenerates session', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
        ];

        $result = $this->service->login($data);

        expect($result)->toBeInstanceOf(User::class)
            ->and($result->email)->toBe('test@example.com')
            ->and(Auth::check())->toBeTrue();
    });

    it('returns the authenticated user', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
        ];

        $result = $this->service->login($data);

        expect($result->id)->toBe($user->id);
    });

    it('does not authenticate an inactive user', function () {
        $school = School::factory()->create();
        User::factory()->create([
            'email' => 'inactive@example.com',
            'school_id' => $school->id,
            'is_active' => false,
        ]);

        $this->service->login([
            'email' => 'inactive@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
        ]);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('sets the teacher schoolyear after password and authenticator verification', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create([
            'school_id' => $school->id,
        ]);
        SchoolTool::factory()->create([
            'school_id' => $school->id,
            'active_schoolyear_id' => $schoolyear->id,
        ]);

        $role = Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'teacher@example.com',
            'school_id' => $school->id,
            'schoolyear_id' => null,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'teacher@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
        ];

        $secret = enrollTestAuthenticator($user);
        expect(fn () => $this->service->login($data))->toThrow(HttpException::class, 'Bitte melden Sie sich über die Admin-Anmeldung mit Ihrer Authenticator-App an.');
        expect($user->fresh()->schoolyear_id)->toBeNull();

        $response = $this->withHeader('Origin', config('app.url'))->postJson('/api/admin/login_step_2', ['data' => $data + [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'password' => 'password',
        ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
        carryAdminSessionCookie($this, $response);
        $this->postJson('/api/admin/two-factor-challenge', [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');

        $user->refresh();
        expect($user->schoolyear_id)->toBe($schoolyear->id);
    });
});

describe('login2Fa', function () {
    it('logs in user with valid 2FA token', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'second-factor@example.test',
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, session()->getId());
        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
            'token_2fa' => $code,
        ];

        $result = $this->service->login2Fa($data);

        expect($result)->toBeInstanceOf(User::class)
            ->and(Auth::check())->toBeTrue();
    });

    it('clears 2FA token after successful login', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'second-factor@example.test',
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, session()->getId());
        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
            'token_2fa' => $code,
        ];

        $this->service->login2Fa($data);

        $user->refresh();

        expect($user->token_2fa)->toBeNull()
            ->and($user->token_2fa_expires_at)->toBeNull();
    });

    it('aborts when token is invalid', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'second-factor@example.test',
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, session()->getId());
        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
            'token_2fa' => 'wrongtoken',
        ];

        $this->service->login2Fa($data);
    })->throws(HttpException::class, 'Der Token ist ungültig oder abgelaufen.');

    it('aborts when token is expired', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'second-factor@example.test',
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, session()->getId());
        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
            'token_2fa' => $code,
        ];

        $this->travel(AdminEmailCodes::LIFETIME_MINUTES + 1)->minutes();
        $this->service->login2Fa($data);
    })->throws(HttpException::class, 'Der Token ist ungültig oder abgelaufen.');

    it('accepts a teacher’s chosen email factor after the own password', function () {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create([
            'school_id' => $school->id,
        ]);
        SchoolTool::factory()->create([
            'school_id' => $school->id,
            'active_schoolyear_id' => $schoolyear->id,
        ]);

        $role = Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'teacher2fa@example.com',
            'school_id' => $school->id,
            'schoolyear_id' => null,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'second-factor@example.test',
        ]);
        $user->assignRole($role);

        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, session()->getId());
        $data = [
            'email' => 'teacher2fa@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
            'token_2fa' => $code,
        ];

        $this->service->login2Fa($data);
        $this->assertAuthenticatedAs($user, 'web');
        expect($user->fresh()->schoolyear_id)->toBe($schoolyear->id);
    });
});

describe('loginSchools', function () {
    it('returns the same public schools for accounts with multiple schools', function () {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $school1 = School::factory()->create(['long_name' => 'School A', 'is_selectable' => true]);
        $school2 = School::factory()->create(['long_name' => 'School B', 'is_selectable' => true]);

        $user1 = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school1->id,
        ]);
        $user1->assignRole('admin');

        $user2 = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school2->id,
        ]);
        $user2->assignRole('admin');

        $result = collect($this->service->loginSchools())->pluck('id');
        expect($result)->toContain($school1->id, $school2->id);
    });

    it('includes public schools when they have only one account', function () {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $school = School::factory()->create(['long_name' => 'School A', 'is_selectable' => true]);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);
        $user->assignRole('admin');

        $entry = collect($this->service->loginSchools())->firstWhere('id', $school->id);
        expect($entry)->toBe(['id' => $school->id, 'long_name' => 'School A']);
    });

    it('includes public schools independent of account roles', function () {
        Role::firstOrCreate(['name' => 'studentstimetables_moderator', 'guard_name' => 'web']);

        $school = School::factory()->create(['long_name' => 'School A', 'is_selectable' => true]);
        $user = User::factory()->create([
            'email' => 'moderator@example.com',
            'school_id' => $school->id,
        ]);
        $user->assignRole('studentstimetables_moderator');

        expect(collect($this->service->loginSchools())->pluck('id'))->toContain($school->id);
    });

    it('never exposes a nonselectable school in the directory', function () {
        Role::firstOrCreate(['name' => 'studentstimetables_moderator', 'guard_name' => 'web']);

        $school = School::factory()->create(['long_name' => 'School A', 'is_selectable' => false]);
        $user = User::factory()->create([
            'email' => 'inactive-moderator@example.com',
            'school_id' => $school->id,
            'is_active' => false,
        ]);
        $user->assignRole('studentstimetables_moderator');

        expect(collect($this->service->loginSchools())->pluck('id'))->not->toContain($school->id);
    });

    it('orders schools alphabetically by long_name', function () {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $schoolZ = School::factory()->create(['long_name' => 'Z School', 'is_selectable' => true]);
        $schoolA = School::factory()->create(['long_name' => 'A School', 'is_selectable' => true]);
        $schoolM = School::factory()->create(['long_name' => 'M School', 'is_selectable' => true]);

        $userZ = User::factory()->create(['email' => 'test@example.com', 'school_id' => $schoolZ->id]);
        $userZ->assignRole('admin');

        $userA = User::factory()->create(['email' => 'test@example.com', 'school_id' => $schoolA->id]);
        $userA->assignRole('admin');

        $userM = User::factory()->create(['email' => 'test@example.com', 'school_id' => $schoolM->id]);
        $userM->assignRole('admin');

        $result = collect($this->service->loginSchools())->whereIn('id', [$schoolZ->id, $schoolA->id, $schoolM->id]);
        expect($result->pluck('long_name')->values()->all())->toBe(['A School', 'M School', 'Z School']);
    });
});

describe('passwordUnkownSendToken', function () {
    it('sends token to user without returning account-linked school information', function () {
        $school = School::factory()->create(['long_name' => 'Test School']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'is_active' => true,
            'confirmed_at' => now(),
        ]);
        $user->assignRole(Role::findOrCreate('teacher', 'web'));
        enrollTestAuthenticator($user);

        config(['schooltool.token_expire_time' => 10]);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ];

        $result = $this->service->passwordUnkownSendToken($data);

        expect($result)->toBe($data + ['step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN']);

        expect(app(AdminEmailCodes::class)->verify($user, AdminEmailCodePurpose::EmailLogin, $user->email, lastAdminEmailCode(), session()->getId(), consume: false))->toBeTrue();
    });

    it('returns the same response without sending mail when the account does not exist', function () {
        $school = School::factory()->create();

        $data = [
            'email' => 'nonexistent@example.com',
            'school_id' => $school->id,
        ];

        expect($this->service->passwordUnkownSendToken($data))->toBe($data + ['step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN']);
        Notification::assertNothingSent();
    });
});

describe('loginWithEmailCode', function () {
    it('validates the mailbox code and starts the teacher authenticator challenge', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);

        $user->assignRole(Role::findOrCreate('teacher', 'web'));
        enrollTestAuthenticator($user);
        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::EmailLogin, $user->email, session()->getId());
        $data = [
            'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'token_2fa' => $code,
        ];

        $result = $this->service->loginWithEmailCode($data);

        expect($result)->toMatchArray(['step' => 'LOGIN_ENTER_TWO_FACTOR', 'auth' => false]);
        $this->assertGuest('web');
    });

    it('aborts when token is wrong', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);

        $user->assignRole(Role::findOrCreate('teacher', 'web'));
        enrollTestAuthenticator($user);
        app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::EmailLogin, $user->email, session()->getId());
        $data = [
            'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'token_2fa' => 'wrongtoken',
        ];

        $this->service->loginWithEmailCode($data);
    })->throws(HttpException::class, 'Token falsch oder abgelaufen');

    it('aborts when token is expired', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);

        $user->assignRole(Role::findOrCreate('teacher', 'web'));
        enrollTestAuthenticator($user);
        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::EmailLogin, $user->email, session()->getId());
        $data = [
            'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN',
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'token_2fa' => $code,
        ];

        $this->travel(AdminEmailCodes::LIFETIME_MINUTES + 1)->minutes();
        $this->service->loginWithEmailCode($data);
    })->throws(HttpException::class, 'Token falsch oder abgelaufen');

    it('aborts when user not found', function () {
        $school = School::factory()->create();

        $data = [
            'email' => 'nonexistent@example.com',
            'school_id' => $school->id,
            'token_2fa' => '123456',
        ];

        $this->service->loginWithEmailCode($data);
    })->throws(HttpException::class, 'Token falsch oder abgelaufen');
});

describe('setInitialPasswordWithCode', function () {
    it('sets the first user password with the code from the same browser session', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => null,
        ]);

        $this->actingAs($user, 'web');
        $request = request();
        $request->setLaravelSession(session()->driver());
        $context = $this->service->passwordSetupContext($request, 'NewPassword123!');
        $code = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::ProfilePassword, $user->email, $context);
        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'token_2fa' => $code,
            'password' => 'NewPassword123!',
        ];

        $result = $this->service->setInitialPasswordWithCode($request, $user, $data);

        $user->refresh();

        expect(Hash::check('NewPassword123!', $user->password))->toBeTrue()
            ->and($user->token_2fa)->toBeNull()
            ->and($user->token_2fa_expires_at)->toBeNull()
            ->and($result->is($user))->toBeTrue();
    });

});

describe('check2Fa', function () {
    it('requires 2FA for user with 2FA enabled', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'login_second_factor_enabled' => true,
            'is_2fa' => true,
            'email_2fa' => 'test2fa@example.com',
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        config(['schooltool.token_expire_time' => 10]);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id, 'long_name' => 'Test School', 'logo' => 'logo.png'],
            'password' => 'password',
        ];

        $result = $this->service->check2Fa($data);

        expect($result['step'])->toBe('LOGIN_ENTER_TOKEN');

        expect(app(AdminEmailCodes::class)->verify($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, lastAdminEmailCode(), session()->getId(), consume: false))->toBeTrue();
    });

    it('skips 2FA for user without 2FA enabled', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'is_2fa' => false,
        ])->assignRole(Role::findOrCreate('admin', 'web'));

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password',
        ];

        $result = $this->service->check2Fa($data);

        expect($result['step'])->toBe('LOGIN_SUCCESS');
    });
});

describe('setToken2Fa', function () {
    it('generates and saves 2FA token', function () {
        $school = School::factory()->create(['long_name' => 'Test School', 'logo' => 'logo.png']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);

        config(['schooltool.token_expire_time' => 10, 'schooltool.noreply_email' => 'noreply@test.com']);

        $data = [
            'school' => [
                'long_name' => $school->long_name,
                'logo' => $school->logo,
            ],
        ];

        $this->service->setToken2Fa($user, $data, 'Test Subject');

        $user->refresh();

        expect($user->token_2fa)->not->toBeNull()
            ->and($user->token_2fa)->toBeNumeric()
            ->and($user->token_2fa)->toBeGreaterThanOrEqual(100000)
            ->and($user->token_2fa)->toBeLessThanOrEqual(999999)
            ->and($user->token_2fa_expires_at)->not->toBeNull();
    });

    it('sends notification email', function () {
        $school = School::factory()->create(['long_name' => 'Test School', 'logo' => 'logo.png']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
        ]);

        config(['schooltool.token_expire_time' => 10, 'schooltool.noreply_email' => 'noreply@test.com']);

        $data = [
            'school' => [
                'long_name' => $school->long_name,
                'logo' => $school->logo,
            ],
        ];

        $this->service->setToken2Fa($user, $data, 'Test Subject');

        Notification::assertSentOnDemand(StandardEmail::class);
    });
});

describe('checkLogin', function () {
    it('validates successful login with correct credentials', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray()
            ->and($result['email'])->toBe('test@example.com');
    });

    it('aborts when user does not exist', function () {
        $school = School::factory()->create();

        $data = [
            'email' => 'nonexistent@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $this->service->checkLogin($data);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('aborts when user is not confirmed', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'confirmed_at' => null,
            'is_active' => 1,
        ]);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $this->service->checkLogin($data);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('aborts when user is not active', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'confirmed_at' => now(),
            'is_active' => 0,
        ]);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $this->service->checkLogin($data);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('aborts when user lacks required roles', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $this->service->checkLogin($data);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('aborts when password is incorrect', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('correctpassword'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'wrongpassword',
        ];

        $this->service->checkLogin($data);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('rejects an inactive same-school super admin password', function () {
        $school = School::factory()->create();
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('target-password'),
            'confirmed_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole($adminRole);

        $superAdmin = User::factory()->create([
            'school_id' => $school->id,
            'password' => Hash::make('inactive-super-admin-password'),
            'confirmed_at' => now(),
            'is_active' => false,
        ]);
        $superAdmin->assignRole($superAdminRole);

        $this->service->checkLogin([
            'email' => $user->email,
            'school' => ['id' => $school->id],
            'password' => 'inactive-super-admin-password',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ]);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('rejects a super admin password from another school', function () {
        $school = School::factory()->create();
        $otherSchool = School::factory()->create();
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $superAdminRole = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('target-password'),
            'confirmed_at' => now(),
            'is_active' => true,
        ]);
        $user->assignRole($adminRole);

        $superAdmin = User::factory()->create([
            'school_id' => $otherSchool->id,
            'password' => Hash::make('other-school-super-admin-password'),
            'confirmed_at' => now(),
            'is_active' => true,
        ]);
        $superAdmin->assignRole($superAdminRole);

        $this->service->checkLogin([
            'email' => $user->email,
            'school' => ['id' => $school->id],
            'password' => 'other-school-super-admin-password',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ]);
    })->throws(HttpException::class, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

    it('accepts admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts super_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts register_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'register_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts teaching_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'teaching_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts materials_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts lunch_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'lunch_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts studentstimetables_admin role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'studentstimetables_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });

    it('accepts studentstimetables_moderator role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'studentstimetables_moderator', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school' => ['id' => $school->id],
            'password' => 'password123',
        ];

        $result = $this->service->checkLogin($data);

        expect($result)->toBeArray();
    });
});

describe('checkUserLogin', function () {
    it('validates user login with password step', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class)
            ->and($result->email)->toBe('test@example.com');
    });

    it('validates user login with token step', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
            'token_2fa' => '123456',
            'token_2fa_expires_at' => now()->addMinutes(10),
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'token_2fa' => '123456',
            'step' => 'LOGIN_ENTER_TOKEN',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('aborts when user does not exist', function () {
        $school = School::factory()->create();

        $data = [
            'email' => 'nonexistent@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $this->service->checkUserLogin($data);
    })->throws(HttpException::class, 'Login funktioniert mit dieser E-Mail-Adresse nicht.');

    it('aborts when user is not confirmed', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'confirmed_at' => null,
            'is_active' => 1,
        ]);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $this->service->checkUserLogin($data);
    })->throws(HttpException::class, 'Benutzer ist noch nicht bestätigt.');

    it('aborts when user is not active', function () {
        $school = School::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'confirmed_at' => now(),
            'is_active' => 0,
        ]);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $this->service->checkUserLogin($data);
    })->throws(HttpException::class, 'Benutzer ist gesperrt.');

    it('aborts when password is incorrect for password step', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('correctpassword'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'wrongpassword',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $this->service->checkUserLogin($data);
    })->throws(HttpException::class, 'Login funktioniert mit diesem Kennwort nicht.');

    it('aborts when token is invalid for token step', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
            'token_2fa' => '123456',
            'token_2fa_expires_at' => now()->addMinutes(10),
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'token_2fa' => 'wrongtoken',
            'step' => 'LOGIN_ENTER_TOKEN',
        ];

        $this->service->checkUserLogin($data);
    })->throws(HttpException::class, 'Login funktioniert nicht. Code falsch oder Zeit abgelaufen.');

    it('accepts user role for login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('accepts admin role for user login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('accepts teaching_admin role for user login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'teaching_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('accepts materials_admin role for user login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('accepts studentstimetables_admin role for user login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'studentstimetables_admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });

    it('accepts studentstimetables_moderator role for user login', function () {
        $school = School::factory()->create();
        $role = Role::firstOrCreate(['name' => 'studentstimetables_moderator', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => Hash::make('password123'),
            'confirmed_at' => now(),
            'is_active' => 1,
        ]);
        $user->assignRole($role);

        $data = [
            'email' => 'test@example.com',
            'school_id' => $school->id,
            'password' => 'password123',
            'step' => 'LOGIN_ENTER_PASSWORD',
        ];

        $result = $this->service->checkUserLogin($data);

        expect($result)->toBeInstanceOf(User::class);
    });
});

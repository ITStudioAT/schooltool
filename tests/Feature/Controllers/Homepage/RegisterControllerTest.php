<?php

use App\Models\Licence;
use App\Models\Register;
use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(RefreshDatabase::class);

function registerCodeForTest(TestCase $test, Register $register, string $email): string
{
    $start = $test->withHeader('Origin', config('app.url'))
        ->postJson('/api/homepage/register/check_email', ['data' => [
            'step' => 'EMAIL',
            'school_id' => $register->school_id,
            'register_id' => $register->id,
            'email' => $email,
        ]])->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN');
    carryAdminSessionCookie($test, $start);

    return lastAdminEmailCode();
}

beforeEach(function () {
    // Create roles
    Role::firstOrCreate(['name' => 'register_user', 'guard_name' => 'web']);

    // Create test school
    $this->school = School::factory()->create([
        'short_name' => 'TEST',
        'long_name' => 'Test School',
        'is_selectable' => true,
        'logo' => 'test-logo.png',
    ]);

    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);

    // Create Anmeldetool licence
    $this->licence = Licence::create(['name' => 'Anmeldetool']);
    $this->school->licences()->attach($this->licence->id);

    // Create active register
    $this->register = Register::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'name' => 'Test Register',
        'is_active' => true,
    ]);

    // Create register date
    $this->registerDate = RegisterDate::create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'register_id' => $this->register->id,
        'supervisor' => 'Test Supervisor',
        'date' => now()->addDays(7),
        'from' => '09:00',
        'to' => '12:00',
        'max_registrations' => 10,
    ]);

    // Create test user
    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'register_id' => $this->register->id,
        'email' => 'test@school.com',
        'first_name' => 'Test',
        'last_name' => 'User',
        'email_verified_at' => now(),
        'confirmed_at' => now(),
    ]);
    $this->user->assignRole('register_user');

    Notification::fake();
});

it('limits new registration mail per school and preserves the login of a verified account', function () {
    $this->freezeTime();
    config([
        'schooltool.public_registration_code_limit' => 2,
        'schooltool.public_registration_mail_limits.school_per_hour' => 3,
    ]);

    $requestCode = fn (string $email) => $this->withHeader('Origin', config('app.url'))
        ->postJson('/api/homepage/register/check_email', ['data' => [
            'step' => 'EMAIL',
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => $email,
        ]]);

    $requestCode('first@example.test')->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN');
    $requestCode('second@example.test')->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN');
    $requestCode('third@example.test')->assertTooManyRequests();
    Notification::assertCount(2);

    $requestCode($this->user->email)->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN');
    Notification::assertCount(3);

    $this->travel(1)->minute();
    $requestCode('third@example.test')->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN');
    $requestCode('fourth@example.test')->assertTooManyRequests()->assertHeader('Retry-After', '3540');
    Notification::assertCount(4);
});

it('does not open a registration session or send mail for a foreign or closed registration', function () {
    $foreign = Register::factory()->create([
        'school_id' => School::factory()->create()->id,
        'is_active' => true,
    ]);
    $closed = Register::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'is_active' => false,
    ]);
    $email = 'new-contact@example.test';

    foreach ([$foreign, $closed] as $register) {
        $this->postJson('/api/homepage/register/check_email', ['data' => [
            'step' => 'EMAIL',
            'school_id' => $this->school->id,
            'register_id' => $register->id,
            'email' => $email,
        ]])->assertNotFound();
    }

    $this->assertDatabaseMissing('users', ['email' => $email]);
    Notification::assertNothingSent();
});

it('sanitizes existing descriptions before exposing them on the public homepage', function () {
    DB::table('registers')->where('id', $this->register->id)
        ->update(['description_on_website' => '<p>Termin <strong>vor Ort</strong></p><iframe title="Test"></iframe>']);

    $this->getJson('/api/homepage/register/config?school='.$this->school->short_name)
        ->assertOk()->assertJsonPath('registers.0.description_on_website', '<p>Termin <strong>vor Ort</strong></p>');
});

it('keeps a staff booking login out of the admin area and revokes it on account suspension', function () {
    $user = $this->user;
    $user->assignRole(Role::findOrCreate('admin', 'web'));
    $user->forceFill([
        'two_factor_secret' => encrypt(Str::random(32)),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->withHeader('Origin', config('app.url'));

    $start = $this->postJson('/api/homepage/register/check_email', ['data' => [
        'step' => 'EMAIL', 'school_id' => $user->school_id, 'register_id' => $this->register->id, 'email' => $user->email,
    ]])->assertOk()->assertJsonPath('step', 'EMAIL_TOKEN')->assertJsonMissingPath('user_id');
    carryAdminSessionCookie($this, $start);

    $response = $this->postJson('/api/homepage/register/confirm_email', ['data' => [
        'step' => 'EMAIL_TOKEN',
        'school_id' => $user->school_id,
        'register_id' => $this->register->id,
        'email' => $user->email,
        'token_2fa' => lastAdminEmailCode(),
    ]])->assertOk()->assertJsonPath('step', 'OK')->assertJsonMissingPath('token_2fa');
    $response->assertCookieMissing(Auth::guard('web')->getRecallerName());
    carryAdminSessionCookie($this, $response);
    Auth::forgetGuards();
    Auth::shouldUse('web');

    $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
    $this->getJson('/api/homepage/register/load_register_and_user')->assertOk()
        ->assertJsonPath('config.user.id', $user->id);
    $this->postJson('/api/homepage/register/book', ['data' => [
        'register_id' => $this->register->id,
        'register_date_id' => $this->registerDate->id,
        'student_first_name' => 'Test',
        'student_last_name' => 'Buchung',
    ]])->assertOk();
    $booking = RegisterDateBooking::query()->where('user_id', $user->id)->firstOrFail();
    $this->postJson('/api/homepage/register/delete_booking', ['booking_id' => $booking->id])->assertOk();

    $user->forceFill(['is_active' => false])->save();
    $user->forceFill(['is_active' => true])->save();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/homepage/register/load_register_and_user')->assertUnauthorized();
});

it('returns only safe formatted descriptions from legacy storage in both public responses', function () {
    $allowed = '<p>Bitte <strong>Unterlagen</strong> mitnehmen.</p>';
    DB::table('registers')->where('id', $this->register->id)->update([
        'description_on_website' => $allowed.'<script>ignored</script>',
    ]);

    $this->getJson("/api/homepage/register/config?school={$this->school->short_name}")
        ->assertOk()->assertJsonPath('registers.0.description_on_website', $allowed);
    $this->actingAs($this->user)->getJson('/api/homepage/register/load_register_and_user')
        ->assertOk()->assertJsonPath('register.description_on_website', $allowed);
});

describe('config', function () {
    it('returns configuration for unauthenticated user with valid school', function () {
        $response = $this->getJson("/api/homepage/register/config?school={$this->school->short_name}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'logo',
                'version',
                'copyright',
                'title',
                'isSchoolValid',
                'school',
                'isLicenceValid',
                'licence',
                'registers',
                'health' => ['queue_working'],
            ])
            ->assertJsonPath('isSchoolValid', true)
            ->assertJsonPath('isLicenceValid', true)
            ->assertJsonPath('title', 'Anmeldetool');
    });

    it('returns configuration for authenticated user', function () {
        $response = $this->actingAs($this->user)->getJson('/api/homepage/register/config');

        $response->assertStatus(200)
            ->assertJsonPath('isSchoolValid', true)
            ->assertJsonPath('school.short_name', 'TEST');
    });

    it('prefers requested school over authenticated user school', function () {
        $otherSchool = School::factory()->create([
            'short_name' => 'BGZ',
            'long_name' => 'BG Zaunergasse',
            'is_selectable' => true,
            'logo' => 'bgz-logo.png',
        ]);

        $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
        $otherSchool->licences()->attach($this->licence->id);

        Register::factory()->create([
            'school_id' => $otherSchool->id,
            'schoolyear_id' => $otherSchoolyear->id,
            'name' => 'BGZ Register',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/homepage/register/config?school=BGZ');

        $response->assertSuccessful()
            ->assertJsonPath('school.short_name', 'BGZ')
            ->assertJsonPath('school.long_name', 'BG Zaunergasse')
            ->assertJsonPath('registers.0.name', 'BGZ Register');
    });

    it('returns active registers for school', function () {
        // Create inactive register
        $inactiveRegister = Register::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'name' => 'Inactive Register',
            'is_active' => false,
        ]);

        $response = $this->getJson("/api/homepage/register/config?school={$this->school->short_name}");

        $response->assertStatus(200)
            ->assertJsonCount(1, 'registers'); // Only active register

        expect($response->json('registers')[0]['name'])->toBe('Test Register');
    });

    it('orders registers by name', function () {
        Register::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'name' => 'AAA Register',
            'is_active' => true,
        ]);

        $response = $this->getJson("/api/homepage/register/config?school={$this->school->short_name}");

        $response->assertStatus(200)
            ->assertJsonCount(2, 'registers');

        $registers = $response->json('registers');
        expect($registers[0]['name'])->toBe('AAA Register')
            ->and($registers[1]['name'])->toBe('Test Register');
    });

    it('returns config with isLicenceValid false when school does not have Anmeldetool licence', function () {
        $this->school->licences()->detach($this->licence->id);

        $response = $this->getJson("/api/homepage/register/config?school={$this->school->short_name}");

        $response->assertForbidden();
    });
});

describe('checkEmail', function () {
    it('sends a code for a new email without creating a user', function () {
        $data = [
            'data' => [
                'step' => 'EMAIL',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'newuser@school.com',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/check_email', $data);

        $response->assertStatus(200)
            ->assertJsonPath('step', 'EMAIL_TOKEN')->assertJsonMissingPath('user_id');

        $this->assertDatabaseMissing('users', [
            'email' => 'newuser@school.com',
            'school_id' => $this->school->id,
        ]);

        Notification::assertSentOnDemand(StandardEmail::class);
    });

    it('sends token for existing user', function () {
        $data = [
            'data' => [
                'step' => 'EMAIL',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => $this->user->email,
            ],
        ];

        $response = $this->postJson('/api/homepage/register/check_email', $data);

        $response->assertStatus(200)
            ->assertJsonPath('step', 'EMAIL_TOKEN')->assertJsonMissingPath('user_id');

        Notification::assertSentOnDemand(StandardEmail::class);
        expect($this->user->fresh()->token_2fa)->toBeNull();
    });

    it('validates required fields', function () {
        $response = $this->postJson('/api/homepage/register/check_email', [
            'data' => [
                'school_id' => $this->school->id,
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['data.step', 'data.register_id', 'data.email']);
    });

    it('validates email format', function () {
        $data = [
            'data' => [
                'step' => 'EMAIL',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'invalid-email',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/check_email', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['data.email']);
    });

    it('validates step value', function () {
        $data = [
            'data' => [
                'step' => 'INVALID',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'test@school.com',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/check_email', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['data.step']);
    });
});

describe('confirmEmail', function () {
    it('confirms email with valid token', function () {
        $email = 'confirm@school.com';
        $code = registerCodeForTest($this, $this->register, $email);

        $data = [
            'data' => [
                'step' => 'EMAIL_TOKEN',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => $email,
                'token_2fa' => $code,
            ],
        ];

        $response = $this->postJson('/api/homepage/register/confirm_email', $data);

        $response->assertStatus(200)
            ->assertJsonPath('step', 'ENTER_USER_DATA')
            ->assertJsonMissingPath('user_id')
            ->assertJsonMissingPath('token_2fa');

        $this->assertDatabaseMissing('users', ['email' => $email, 'school_id' => $this->school->id]);
    });

    it('returns 401 with expired token', function () {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => 'expired@school.com',
            'token_2fa' => '654321',
            'token_2fa_expires_at' => now()->subMinutes(10),
        ]);

        $data = [
            'data' => [
                'step' => 'EMAIL_TOKEN',
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'expired@school.com',
                'token_2fa' => '654321',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/confirm_email', $data);

        $response->assertStatus(401);
    });

    it('returns 401 with wrong token', function () {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => 'wrong@school.com',
            'token_2fa' => '111111',
            'token_2fa_expires_at' => now()->addMinutes(10),
        ]);

        $data = [
            'data' => [
                'step' => 'EMAIL_TOKEN',
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'wrong@school.com',
                'token_2fa' => '999999',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/confirm_email', $data);

        $response->assertStatus(401);
    });

    it('returns the same response for missing accounts and invalid codes', function () {
        $data = [
            'data' => [
                'step' => 'EMAIL_TOKEN',
                'user_id' => 99999,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'nonexistent@school.com',
                'token_2fa' => '123456',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/confirm_email', $data);

        $response->assertUnauthorized()->assertJsonPath('message', 'Das Token ist falsch oder abgelaufen');
    });
});

describe('saveUserData', function () {
    it('saves user data and logs in with valid token', function () {
        $email = 'savedata@school.com';
        $code = registerCodeForTest($this, $this->register, $email);

        $data = [
            'data' => [
                'step' => 'ENTER_USER_DATA',
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => $email,
                'token_2fa' => $code,
                'last_name' => 'NewLast',
                'first_name' => 'NewFirst',
                'phone' => '1234567890',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/save_user_data', $data);

        $response->assertStatus(200)
            ->assertJsonPath('step', 'OK');

        $user = User::query()->where('school_id', $this->school->id)->where('email', $email)->firstOrFail();
        expect($user->last_name)->toBe('NewLast')
            ->and($user->first_name)->toBe('NewFirst')
            ->and($user->phone)->toBe('1234567890')
            ->and($user->confirmed_at)->not->toBeNull()
            ->and($user->hasCurrentMailboxProof())->toBeTrue()
            ->and($user->register_id)->toBe($this->register->id)
            ->and($user->password)->toBeNull()
            ->and($user->hasRole('register_user'))->toBeTrue();
        $this->assertAuthenticatedAs($user, 'register');
        $this->assertGuest('web');
    });

    it('does not overwrite an account created after a registration code was requested', function () {
        $email = 'new-account@example.test';
        $code = registerCodeForTest($this, $this->register, $email);
        $existing = User::factory()->create([
            'school_id' => $this->school->id,
            'email' => $email,
            'last_name' => 'Bestand',
        ]);

        $this->postJson('/api/homepage/register/save_user_data', ['data' => [
            'step' => 'ENTER_USER_DATA',
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => $email,
            'token_2fa' => $code,
            'last_name' => 'Neuanmeldung',
        ]])->assertConflict();

        expect($existing->fresh()->last_name)->toBe('Bestand')
            ->and($existing->fresh()->hasRole('register_user'))->toBeFalse();
        $this->assertGuest('register');
    });

    it('returns 401 with invalid token', function () {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => 'invalid@school.com',
            'token_2fa' => '111111',
            'token_2fa_expires_at' => now()->addMinutes(10),
        ]);

        $data = [
            'data' => [
                'step' => 'ENTER_USER_DATA',
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'invalid@school.com',
                'token_2fa' => '999999',
                'last_name' => 'Test',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/save_user_data', $data);

        $response->assertStatus(401);
    });
});

describe('loginToken', function () {
    it('logs an existing registration user into the registration portal with its email code', function () {
        $user = $this->user;
        $code = registerCodeForTest($this, $this->register, $user->email);

        $this->postJson('/api/homepage/register/login_token', ['data' => [
            'step' => 'LOGIN_TOKEN',
            'user_id' => $user->id,
            'school_id' => $this->school->id,
            'register_id' => $this->register->id,
            'email' => $user->email,
            'token_2fa' => $code,
        ]])->assertOk()->assertJsonPath('step', 'OK');

        $this->assertAuthenticatedAs($user, 'register');
        $this->assertGuest('web');
    });

    it('requires the chosen factor in the same browser for a protected registration account', function () {
        $user = $this->user;
        $secret = enrollTestAuthenticator($user);
        $data = ['step' => 'LOGIN_TOKEN', 'user_id' => $user->id, 'school_id' => $user->school_id,
            'register_id' => $this->register->id, 'email' => $user->email];
        $url = '/api/homepage/register/login_token';
        $code = registerCodeForTest($this, $this->register, $user->email);
        $this->postJson($url, ['data' => $data + ['token_2fa' => $code]])->assertStatus(423);
        $this->assertGuest('register');

        $identity = ['school_id' => $user->school_id, 'email' => $user->email];
        $start = $this->postJson('/api/homepage/login_step_password', $identity + ['password' => 'password'])
            ->assertOk()->assertJsonPath('authenticator', true);
        carryAdminSessionCookie($this, $start);
        $verified = $this->postJson('/api/homepage/login_step_2fa', $identity + [
            'token_2fa' => (new Google2FA)->getCurrentOtp($secret),
        ])->assertOk();
        carryAdminSessionCookie($this, $verified);
        $this->travel(2)->minutes();
        $code = registerCodeForTest($this, $this->register, $user->email);
        $this->postJson($url, ['data' => $data + ['token_2fa' => $code]])->assertOk();
        $this->assertAuthenticatedAs($user, 'register');
    });

    it('logs in user with valid token', function () {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'email' => 'login@school.com',
        ]);

        $data = [
            'data' => [
                'step' => 'LOGIN_TOKEN',
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'login@school.com',
                'token_2fa' => registerCodeForTest($this, $this->register, $user->email),
            ],
        ];

        $response = $this->postJson('/api/homepage/register/login_token', $data);

        $response->assertStatus(200)
            ->assertJsonPath('step', 'OK');

        $user->refresh();
        expect($user->register_id)->toBe($this->register->id)
            ->and($user->hasRole('register_user'))->toBeTrue();
    });

    it('returns 401 with expired token', function () {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'email' => 'expired@school.com',
            'token_2fa' => '654321',
            'token_2fa_expires_at' => now()->subMinutes(10),
        ]);

        $data = [
            'data' => [
                'step' => 'LOGIN_TOKEN',
                'user_id' => $user->id,
                'school_id' => $this->school->id,
                'register_id' => $this->register->id,
                'email' => 'expired@school.com',
                'token_2fa' => '654321',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/login_token', $data);

        $response->assertStatus(401);
    });
});

describe('loadRegisterAndUser', function () {
    it('returns 401 when user is not authenticated', function () {
        $response = $this->getJson('/api/homepage/register/load_register_and_user');

        $response->assertUnauthorized();
    });

    it('returns 403 when user does not have register_user role', function () {
        $userWithoutRole = User::factory()->create([
            'school_id' => $this->school->id,
        ]);

        $response = $this->actingAs($userWithoutRole)->getJson('/api/homepage/register/load_register_and_user');

        $response->assertForbidden();
    });

    it('loads register and user data for authenticated register user', function () {
        $response = $this->actingAs($this->user)->getJson('/api/homepage/register/load_register_and_user');

        $response->assertStatus(200);
    });
});

it('sends supervisor names only when the register permits them', function (bool $showSupervisor) {
    $this->register->update(['show_supervisor' => $showSupervisor]);

    $this->actingAs($this->user)->getJson('/api/homepage/register/load_register_and_user')->assertOk()
        ->assertJsonPath('register_dates.0.supervisor', $showSupervisor ? $this->registerDate->supervisor : null)
        ->assertJsonPath('register_dates.0.id', $this->registerDate->id);
})->with([false, true]);

describe('book', function () {
    it('returns 401 when user is not authenticated', function () {
        $data = [
            'data' => [
                'register_id' => $this->register->id,
                'register_date_id' => $this->registerDate->id,
                'student_last_name' => 'Student',
                'student_first_name' => 'Test',
            ],
        ];

        $response = $this->postJson('/api/homepage/register/book', $data);

        $response->assertUnauthorized();
    });

    it('returns 403 when user does not have register_user role', function () {
        $userWithoutRole = User::factory()->create([
            'school_id' => $this->school->id,
        ]);

        $data = [
            'data' => [
                'register_id' => $this->register->id,
                'register_date_id' => $this->registerDate->id,
                'student_last_name' => 'Student',
            ],
        ];

        $response = $this->actingAs($userWithoutRole)->postJson('/api/homepage/register/book', $data);

        $response->assertForbidden();
    });

    it('creates booking for authenticated register user', function () {
        $data = [
            'data' => [
                'register_id' => $this->register->id,
                'register_date_id' => $this->registerDate->id,
                'student_last_name' => 'Student',
                'student_first_name' => 'Test',
                'student_birthdate' => '2010-01-01',
                'note' => 'Test note',
            ],
        ];

        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/book', $data);

        $response->assertStatus(200);

        // Check booking was created
        $this->assertDatabaseHas('register_date_bookings', [
            'user_id' => $this->user->id,
            'register_date_id' => $this->registerDate->id,
            'student_last_name' => 'Student',
        ]);
    });

    it('creates booking with siblings for authenticated register user', function () {
        $this->register->update(['allow_siblings' => true]);
        $data = [
            'data' => [
                'register_id' => $this->register->id,
                'register_date_id' => $this->registerDate->id,
                'student_last_name' => 'Muster',
                'student_first_name' => 'Max',
                'student_birthdate' => '2010-01-01',
                'note' => 'Geschwister Test',
                'siblings' => [
                    ['last_name' => 'Muster', 'first_name' => 'Maria', 'birthdate' => '2012-05-15'],
                    ['last_name' => 'Muster', 'first_name' => 'Anna', 'birthdate' => null],
                ],
            ],
        ];

        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/book', $data);

        $response->assertStatus(200);

        $booking = RegisterDateBooking::where('user_id', $this->user->id)
            ->where('student_last_name', 'Muster')
            ->first();

        expect($booking)->not->toBeNull()
            ->and($booking->siblings)->toHaveCount(2)
            ->and($booking->siblings[0]['last_name'])->toBe('Muster')
            ->and($booking->siblings[0]['first_name'])->toBe('Maria')
            ->and($booking->siblings[1]['first_name'])->toBe('Anna');
    });

    it('limits bookings per account across separate dates on the same form', function () {
        $this->register->update(['max_bookings_per_user' => 1]);
        $secondDate = $this->registerDate->replicate();
        $secondDate->date = now()->addWeeks(2)->toDateString();
        $secondDate->save();
        $data = [
            'register_id' => $this->register->id,
            'register_date_id' => $this->registerDate->id,
            'student_last_name' => 'First',
        ];

        $this->actingAs($this->user)->postJson('/api/homepage/register/book', ['data' => $data])->assertOk();
        $this->postJson('/api/homepage/register/book', ['data' => array_replace($data, [
            'register_date_id' => $secondDate->id,
            'student_last_name' => 'Second',
        ])])->assertForbidden()
            ->assertJsonPath('message', 'Für dieses Konto ist die maximale Anzahl an Buchungen erreicht.');
        $this->assertDatabaseMissing('register_date_bookings', [
            'user_id' => $this->user->id, 'register_date_id' => $secondDate->id,
        ]);
    });

    it('validates sibling last_name is required', function () {
        $data = [
            'data' => [
                'register_id' => $this->register->id,
                'register_date_id' => $this->registerDate->id,
                'student_last_name' => 'Student',
                'siblings' => [
                    ['first_name' => 'Maria'],
                ],
            ],
        ];

        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/book', $data);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['data.siblings.0.last_name']);
    });

    it('validates required fields', function () {
        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/book', [
            'data' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['data.register_id', 'data.register_date_id', 'data.student_last_name']);
    });
});

describe('deleteBooking', function () {
    it('returns 401 when user is not authenticated', function () {
        $booking = RegisterDateBooking::create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'register_id' => $this->register->id,
            'register_date_id' => $this->registerDate->id,
            'user_id' => $this->user->id,
            'student_last_name' => 'Test',
            'student_first_name' => 'Student',
        ]);

        $response = $this->postJson('/api/homepage/register/delete_booking', [
            'booking_id' => $booking->id,
        ]);

        $response->assertUnauthorized();
    });

    it('returns 403 when user does not have register_user role', function () {
        $userWithoutRole = User::factory()->create([
            'school_id' => $this->school->id,
        ]);

        $booking = RegisterDateBooking::create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'register_id' => $this->register->id,
            'register_date_id' => $this->registerDate->id,
            'user_id' => $userWithoutRole->id,
            'student_last_name' => 'Test',
            'student_first_name' => 'Student',
        ]);

        $response = $this->actingAs($userWithoutRole)->postJson('/api/homepage/register/delete_booking', [
            'booking_id' => $booking->id,
        ]);

        $response->assertStatus(403);
    });

    it('deletes booking for authenticated register user', function () {
        $booking = RegisterDateBooking::create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'register_id' => $this->register->id,
            'register_date_id' => $this->registerDate->id,
            'user_id' => $this->user->id,
            'student_last_name' => 'ToDelete',
            'student_first_name' => 'Test',
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/delete_booking', [
            'booking_id' => $booking->id,
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseMissing('register_date_bookings', [
            'id' => $booking->id,
        ]);
    });

    it('does not delete another users booking', function () {
        $otherUser = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'register_id' => $this->register->id,
        ]);
        $booking = RegisterDateBooking::create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'register_id' => $this->register->id,
            'register_date_id' => $this->registerDate->id,
            'user_id' => $otherUser->id,
            'student_last_name' => 'Other',
            'student_first_name' => 'Student',
        ]);

        $this->actingAs($this->user)
            ->postJson('/api/homepage/register/delete_booking', [
                'booking_id' => $booking->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('register_date_bookings', [
            'id' => $booking->id,
            'user_id' => $otherUser->id,
        ]);
    });

    it('validates booking_id is required', function () {
        $response = $this->actingAs($this->user)->postJson('/api/homepage/register/delete_booking', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['booking_id']);
    });
});

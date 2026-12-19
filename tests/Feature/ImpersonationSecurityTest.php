<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ImpersonationSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Psr\Log\LoggerInterface;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withCredentials()->withHeader('Origin', config('app.url'));
    $school = School::factory()->create();
    enableSchoolToolModuleForTests($school, 'students_timetables');
    grantSchoolToolLicenceForTests($school, 'StudentsTimetables');
    $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $this->password = Str::password(24);
    $this->factor = Str::random(24);
    $this->actor = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $schoolyear->id,
        'password' => Hash::make($this->password),
        'confirmed_at' => now(),
        'is_active' => true,
        'login_second_factor_enabled' => true,
        'two_factor_secret' => encrypt(Str::random(32)),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => encrypt(json_encode([$this->factor], JSON_THROW_ON_ERROR)),
    ]);
    $this->actor->assignRole(Role::findOrCreate('super_admin', 'web'));
    $this->target = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
});

it('allows the super admin to use their own password and MFA before the separate takeover', function () {
    $auditLog = Mockery::spy(LoggerInterface::class);
    Log::spy();
    Log::shouldReceive('channel')->with('security')->andReturn($auditLog);

    $credentials = [
        'email' => $this->actor->email,
        'school' => ['id' => $this->actor->school_id],
        'step' => 'LOGIN_ENTER_PASSWORD',
        'password' => $this->password,
    ];
    $this->postJson('/api/admin/login_step_2', ['data' => $credentials])
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    $this->assertGuest('web');

    $this->postJson('/api/admin/two-factor-challenge', ['recovery_code' => Str::random(24)])->assertUnprocessable();
    $this->assertGuest('web');
    $response = $this->postJson('/api/admin/two-factor-challenge', ['recovery_code' => $this->factor])
        ->assertOk()->assertJsonPath('auth', true);
    $this->assertAuthenticatedAs($this->actor, 'web');
    $cookie = $response->getCookie(config('session.cookie'), false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    $response = $this->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id, 'return_url' => '/admin/settings'])
        ->assertOk();
    $cookie = $response->getCookie(config('session.cookie'), false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/impersonation/status')->assertOk()
        ->assertJsonPath('is_impersonating', true)
        ->assertJsonPath('impersonator.id', $this->actor->id)
        ->assertJsonPath('current_user.id', $this->target->id);
    $this->travel(9)->minutes();
    $response = $this->postJson('/api/admin/impersonation/stop')->assertOk()->assertJsonPath('redirect', '/admin/settings');
    $cookie = $response->getCookie(config('session.cookie'), false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/impersonation/status')->assertOk()->assertJsonPath('current_user.id', $this->actor->id);
    $this->assertAuthenticatedAs($this->actor, 'web');
    foreach (['impersonation_started', 'impersonation_ended'] as $event) {
        $auditLog->shouldHaveReceived('notice')->with('Security event', [
            'security_event' => $event,
            'actor_id' => $this->actor->id,
            'target_id' => $this->target->id,
        ])->once();
    }

    $this->travel(1)->minutes();
    $this->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id])
        ->assertStatus(428)
        ->assertJsonPath('code', 'impersonation_mfa_required')
        ->assertJsonPath('requires_password', false);
    $this->assertAuthenticatedAs($this->actor, 'web');
});

it('uses a fresh own password for a marked takeover when login MFA is off', function () {
    $this->actor->forceFill(['login_second_factor_enabled' => false])->save();
    $this->target->assignRole(Role::findOrCreate('teacher', 'web'));
    $credentials = [
        'email' => $this->actor->email, 'school' => ['id' => $this->actor->school_id],
        'step' => 'LOGIN_ENTER_PASSWORD', 'password' => $this->password,
    ];
    $this->postJson('/api/admin/login_step_2', ['data' => ['email' => $this->target->email] + $credentials])->assertUnauthorized();
    $this->assertGuest('web');
    $login = $this->postJson('/api/admin/login_step_2', ['data' => $credentials])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    $payload = ['user_id' => $this->target->id];
    carryAdminSessionCookie($this, $this->postJson('/api/admin/impersonation/start', $payload)->assertOk());
    Auth::forgetGuards();
    $this->getJson('/api/admin/impersonation/status')->assertOk()->assertJsonPath('is_impersonating', true)
        ->assertJsonPath('impersonator.id', $this->actor->id)->assertJsonPath('current_user.id', $this->target->id);
    carryAdminSessionCookie($this, $this->postJson('/api/admin/impersonation/stop')->assertOk());
    Auth::forgetGuards();
    $this->travel(10)->minutes();
    $this->postJson('/api/admin/impersonation/start', $payload)->assertStatus(428)->assertJsonPath('requires_password', true);
});

it('requires a current MFA proof for the actor for either takeover entry point', function () {
    $this->actingAs($this->actor, 'web');
    $this->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id])
        ->assertStatus(428)->assertJsonPath('requires_password', true);
    $this->postJson('/api/admin/students-timetables/robot/students/impersonate', [])
        ->assertStatus(428)->assertJsonPath('requires_password', true);

    $this->assertAuthenticatedAs($this->actor, 'web');
});

it('returns from the public SEPP login page to the original account', function (bool $expired) {
    $this->withoutVite();
    $this->target->assignRole(Role::findOrCreate('studentstimetables_user', 'web'));
    $this->actor->forceFill(['login_second_factor_enabled' => false])->save();
    carryAdminSessionCookie($this, $this->postJson('/api/admin/login_step_2', ['data' => [
        'email' => $this->actor->email,
        'school' => ['id' => $this->actor->school_id],
        'step' => 'LOGIN_ENTER_PASSWORD',
        'password' => $this->password,
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));

    $returnUrl = '/admin/settings?panel=users#accounts';
    carryAdminSessionCookie($this, $this->postJson('/api/admin/impersonation/start', [
        'user_id' => $this->target->id,
        'return_url' => $returnUrl,
    ])->assertOk());
    Auth::forgetGuards();
    $seppUrl = '/homepage/students-timetables';
    $this->get($seppUrl)->assertOk();
    $this->withHeader('Referer', url($seppUrl))->getJson('/api/admin/impersonation/status')
        ->assertOk()->assertJsonPath('impersonator.id', $this->actor->id)
        ->assertJsonPath('current_user.id', $this->target->id);

    if ($expired) {
        $this->travel(15)->minutes();
    }

    $stop = $this->postJson('/api/admin/impersonation/stop');
    if ($expired) {
        $stop->assertConflict()->assertHeader('X-Schooltool-Impersonation-Ended', '1');
    } else {
        $stop->assertOk();
    }
    $stop->assertJsonPath('redirect', $returnUrl);
    carryAdminSessionCookie($this, $stop);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson('/api/admin/impersonation/status')->assertOk()
        ->assertJsonPath('is_impersonating', false)->assertJsonPath('current_user.id', $this->actor->id);
})->with(['active' => false, 'expired' => true]);

it('returns guests to the entry for the requested area', function (string $path, string $entry) {
    $this->get($path)->assertRedirect($entry);
    $this->get($path, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertConflict()->assertHeader('X-Inertia-Location', $entry);
})->with([
    'admin' => ['/admin/teaching/settings', '/admin/login'],
    'student' => ['/student/overview', '/'],
    'SEPP' => ['/students-timetables/overview', '/'],
]);

it('marks missing API authentication while keeping the unauthorized response', function (string $path) {
    $this->getJson($path)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.'])
        ->assertHeader('X-Schooltool-Login-Required', '1');
})->with(['/api/admin/health/status', '/api/homepage/students-timetables/overview']);

it('opens the requested account immediately after a valid code renews an expired confirmation', function () {
    $this->actingAs($this->actor, 'web');
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $this->actor);
    $this->travel(10)->minutes();
    $this->mock(TwoFactorAuthenticationProvider::class, function ($provider) {
        $provider->shouldReceive('verify')->once()->withArgs(fn ($secret, $code) => $code === '100000')->andReturn(false);
        $provider->shouldReceive('verify')->once()->withArgs(fn ($secret, $code) => $code === '200000')->andReturn(true);
    });

    $target = ['user_id' => $this->target->id];
    $this->postJson('/api/admin/impersonation/start', $target)
        ->assertStatus(428)->assertJsonPath('requires_password', false);
    $this->postJson('/api/admin/impersonation/start', $target + ['code' => '100000'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->assertAuthenticatedAs($this->actor, 'web');

    $this->postJson('/api/admin/impersonation/start', $target + ['code' => '200000'])
        ->assertOk()->assertJsonMissingPath('code')->assertJsonMissingPath('password');
    $this->assertAuthenticatedAs($this->target, 'web');
});

it('renews an older verified session with only the authenticator code', function () {
    $this->actor->forceFill(['two_factor_confirmed_at' => now()->subHour()])->save();
    $this->actingAs($this->actor, 'web')->withSession([
        'password_hash_web' => Auth::guard('web')->hashPasswordForCookie($this->actor->getAuthPassword()),
        'impersonation.verified_mfa' => ['actor_id' => $this->actor->id, 'expires_at' => now()->subMinute()->timestamp],
    ]);
    $this->mock(TwoFactorAuthenticationProvider::class, function ($provider) {
        $provider->shouldReceive('verify')->once()->withArgs(fn ($secret, $code) => $code === '020001')->andReturn(true);
    });

    $target = ['user_id' => $this->target->id];
    $this->postJson('/api/admin/impersonation/start', $target)
        ->assertStatus(428)->assertJsonPath('requires_password', false);
    $this->postJson('/api/admin/impersonation/start', $target + ['code' => '020001'])->assertOk();
    $this->assertAuthenticatedAs($this->target, 'web');
});

it('requires the current account password and code when the session has no matching MFA proof', function () {
    $this->actingAs($this->actor, 'web');
    $this->mock(TwoFactorAuthenticationProvider::class, function ($provider) {
        $provider->shouldReceive('verify')->once()->andReturn(true);
    });

    $target = ['user_id' => $this->target->id, 'code' => '200000'];
    $this->postJson('/api/admin/impersonation/start', $target)
        ->assertStatus(428)->assertJsonPath('requires_password', true);
    $this->postJson('/api/admin/impersonation/start', $target + ['password' => Str::password(24)])
        ->assertUnprocessable();
    $this->assertAuthenticatedAs($this->actor, 'web');

    $this->postJson('/api/admin/impersonation/start', $target + ['password' => $this->password])
        ->assertOk()->assertJsonMissingPath('password')->assertJsonMissingPath('code');
    $this->assertAuthenticatedAs($this->target, 'web');
});

it('requires a new confirmation after the authenticator changes', function () {
    $this->actingAs($this->actor, 'web');
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $this->actor);
    $this->actor->forceFill(['two_factor_secret' => encrypt(Str::random(32)), 'two_factor_confirmed_at' => now()])->save();

    $this->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id])->assertStatus(428);
    $this->assertAuthenticatedAs($this->actor, 'web');
});

it('rejects an MFA proof issued to another super admin', function () {
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $this->actor);
    $other = User::factory()->create([
        'school_id' => $this->actor->school_id,
        'is_active' => true,
        'two_factor_secret' => encrypt(Str::random(32)),
        'two_factor_confirmed_at' => now(),
    ]);
    $other->assignRole('super_admin');

    $this->actingAs($other, 'web')
        ->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id])->assertStatus(428);

    $this->assertAuthenticatedAs($other, 'web');
});

it('ends an expired takeover before another protected request can run', function () {
    $this->actingAs($this->actor, 'web');
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $this->actor);
    $cookieName = config('session.cookie');
    $this->withCookie($cookieName, session()->getId());
    $response = $this->postJson('/api/admin/impersonation/start', ['user_id' => $this->target->id])->assertOk();
    $cookie = $response->getCookie($cookieName, false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    Auth::forgetGuards();
    Auth::shouldUse('web');

    $this->travel(15)->minutes();
    $this->getJson('/api/admin/impersonation/status')->assertConflict()->assertJsonPath('redirect', '/admin');
    $this->assertAuthenticatedAs($this->actor, 'web');
});

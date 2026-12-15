<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\HopperAuthentication;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(RefreshDatabase::class);

const PERSONAL_AUTHENTICATOR = '/api/admin/personal-authenticator';
const PERSONAL_FIRST_SECRET = 'JBSWY3DPEHPK3PXP';
const PERSONAL_SECOND_SECRET = 'F52UMI2XTGOFEGYN';

beforeEach(function (): void {
    $this->withHeader('Origin', config('app.url'));
    $this->otp = new class extends Google2FA
    {
        public int $step = 60_000_000;

        public function getTimestamp(): int
        {
            return $this->step;
        }
    };
    app()->instance(Google2FA::class, $this->otp);
    $this->first = personalAuthenticatorAccount(PERSONAL_FIRST_SECRET, 'first@example.test', 'kept-password', 'super_admin');
    $this->second = personalAuthenticatorAccount(PERSONAL_SECOND_SECRET, 'second@example.test', 'second-password', 'admin');
    $this->proof = [
        'target_id' => $this->second->id,
        'password' => 'kept-password',
        'target_password' => 'second-password',
        'code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET),
        'target_code' => $this->otp->getCurrentOtp(PERSONAL_SECOND_SECRET),
    ];
});

function personalAuthenticatorAccount(string $secret, string $email, string $password, string $role): User
{
    $school = School::factory()->create(['is_selectable' => true]);
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'email' => $email,
        'email_verified_at' => now(),
        'is_2fa' => false,
        'password' => Hash::make($password),
        'is_active' => true,
        'confirmed_at' => now(),
    ])->assignRole(Role::findOrCreate($role, 'web'));
    $user->forceFill([
        'login_second_factor_enabled' => true,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_recovery_codes' => UserAuthenticator::newRecoveryCodes(),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $user->refresh();
}

function carryPersonalAuthenticatorSession(TestCase $test, TestResponse $response): void
{
    carryAdminSessionCookie($test, $response);
    Auth::forgetGuards();
    Auth::shouldUse('web');
}

function beginPersonalAuthenticatorLogin(TestCase $test, User $account, string $password): TestResponse
{
    return $test->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $account->email,
        'school' => ['id' => $account->school_id],
        'password' => $password,
    ]]);
}

function connectPersonalAuthenticators(TestCase $test): void
{
    app(HopperAuthentication::class)->rememberVerifiedLink($test->first, $test->second);
    $test->actingAs($test->first->refresh(), 'web');
    carryPersonalAuthenticatorSession($test, $test->postJson(PERSONAL_AUTHENTICATOR, $test->proof)->assertNoContent());
    $test->first->refresh();
    $test->second->refresh();
}

test('keeps the existing app entry for direct logins to both school accounts and preserves Hopp reauthentication', function (): void {
    $keptSecret = $this->first->two_factor_secret;
    $keptCodes = $this->first->recoveryCodes();
    connectPersonalAuthenticators($this);

    expect($this->first->shared_authenticator_id)->not->toBeNull()->toBe($this->second->shared_authenticator_id)
        ->and($this->first->two_factor_secret)->toBeNull()
        ->and($this->second->two_factor_secret)->toBeNull()
        ->and($this->first->authenticator()->two_factor_secret)->toBe($keptSecret)
        ->and($this->second->recoveryCodes())->toBe($keptCodes)
        ->and($this->first->hasRole('super_admin'))->toBeTrue()
        ->and($this->second->hasRole('super_admin'))->toBeFalse();
    $this->assertDatabaseCount('shared_authenticators', 1);
    $this->assertDatabaseHas('admin_user_change_audits', [
        'event' => 'personal_authenticator_connected', 'actor_id' => $this->first->id, 'target_id' => $this->second->id,
    ]);

    $this->otp->step += 3;
    carryPersonalAuthenticatorSession($this, beginPersonalAuthenticatorLogin($this, $this->first, 'kept-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    carryPersonalAuthenticatorSession($this, $this->postJson('/api/admin/two-factor-challenge', [
        'code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET),
    ])->assertOk());
    $this->assertAuthenticatedAs($this->first, 'web');
    $this->getJson(PERSONAL_AUTHENTICATOR)->assertOk()->assertJsonPath('linked_count', 1)->assertJsonCount(0, 'candidates');
    carryPersonalAuthenticatorSession($this, $this->postJson('/api/admin/hopper_accounts/switch', [
        'target_user_id' => $this->second->id,
    ])->assertAccepted()->assertJsonPath('reauthentication_required', true));
    $this->assertGuest('web');
    carryPersonalAuthenticatorSession($this, beginPersonalAuthenticatorLogin($this, $this->second, 'second-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    $challenge = '/api/admin/two-factor-challenge';
    $this->postJson($challenge, ['code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET)])->assertUnprocessable();
    $this->otp->step += 3;
    $this->postJson($challenge, ['code' => $this->otp->getCurrentOtp(PERSONAL_SECOND_SECRET)])->assertUnprocessable();
    carryPersonalAuthenticatorSession($this, $this->postJson($challenge, ['code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET)])->assertOk());
    $this->assertAuthenticatedAs($this->second, 'web');
    $this->getJson('/api/admin/two-factor-authentication')->assertOk()->assertJsonPath('enabled', true);
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $this->first->id])->assertNoContent();
    $this->assertAuthenticatedAs($this->first, 'web');
});

test('requires a direct verified pair and both fresh independent secrets', function (): void {
    $this->postJson(PERSONAL_AUTHENTICATOR, $this->proof)->assertUnauthorized();
    $third = personalAuthenticatorAccount(PERSONAL_SECOND_SECRET, $this->first->email, 'second-password', 'admin');
    app(HopperAuthentication::class)->rememberVerifiedLink($this->first, $this->second);
    app(HopperAuthentication::class)->rememberVerifiedLink($this->second, $third);
    $this->actingAs($this->first->refresh(), 'web');
    $this->getJson(PERSONAL_AUTHENTICATOR)->assertOk()->assertJsonCount(1, 'candidates')
        ->assertJsonPath('candidates.0.id', $this->second->id)->assertJsonMissingPath('candidates.0.secret');
    $this->postJson(PERSONAL_AUTHENTICATOR, ['target_id' => $third->id] + $this->proof)->assertConflict();
    $this->postJson(PERSONAL_AUTHENTICATOR, ['target_password' => 'kept-password'] + $this->proof)
        ->assertUnprocessable()->assertJsonValidationErrors('target_password');
    $this->postJson(PERSONAL_AUTHENTICATOR, ['target_code' => $this->proof['code']] + $this->proof)
        ->assertUnprocessable()->assertJsonValidationErrors('target_code');
    $this->second->forceFill(['is_active' => false])->save();
    $this->postJson(PERSONAL_AUTHENTICATOR, $this->proof)->assertConflict();
    $this->assertDatabaseCount('shared_authenticators', 0);
    expect($this->first->fresh()->two_factor_secret)->not->toBeNull()
        ->and($this->second->fresh()->two_factor_secret)->not->toBeNull();
});

test('shares recovery codes, limits attempts per account and rejects a different installation', function (): void {
    $code = $this->first->recoveryCodes()[0];
    connectPersonalAuthenticators($this);
    $verifier = app(UserAuthenticator::class);

    $installationUrl = config('app.url');
    config(['app.url' => 'https://other-installation.example.test']);
    expect(fn () => $verifier->consumeRecoveryCode($this->second, $code))
        ->toThrow(HttpException::class, 'anderen Schooltool-Installation');
    config(['app.url' => $installationUrl]);

    expect($verifier->consumeRecoveryCode($this->first, $code))->not->toBeNull()
        ->and($verifier->consumeRecoveryCode($this->second, $code))->toBeNull();
    foreach (range(1, 5) as $attempt) {
        expect($verifier->verify($this->first, '000000'))->toBeFalse();
    }
    expect(fn () => $verifier->verify($this->first, '000000'))
        ->toThrow(HttpException::class, 'Zu viele Authenticator-Versuche');
    expect($verifier->verify($this->second, '000000'))->toBeFalse();
});

test('requires the new factor before separating and leaves the other account protected by the existing entry', function (): void {
    connectPersonalAuthenticators($this);
    $this->otp->step += 3;
    $this->actingAs($this->second, 'web');
    $this->postJson(PERSONAL_AUTHENTICATOR.'/confirm', ['code' => '111111'])->assertConflict();
    $started = $this->postJson(PERSONAL_AUTHENTICATOR.'/setup', [
        'operation' => 'separate', 'password' => 'second-password',
        'code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET),
    ])->assertOk();
    carryAdminSessionCookie($this, $started);
    expect($this->second->fresh()->shared_authenticator_id)->toBe($this->first->shared_authenticator_id);
    $this->postJson(PERSONAL_AUTHENTICATOR.'/confirm', [
        'code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET),
    ])->assertUnprocessable();
    $key = $started->json('manual_key');
    carryPersonalAuthenticatorSession($this, $this->postJson(PERSONAL_AUTHENTICATOR.'/confirm', [
        'code' => $this->otp->getCurrentOtp($key),
    ])->assertNoContent());
    $this->assertGuest('web');
    expect($this->second->fresh()->shared_authenticator_id)->toBeNull()
        ->and($this->second->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($this->first->fresh()->authenticator()->two_factor_secret)->toBe($this->first->authenticator()->two_factor_secret);
    $this->otp->step += 3;
    carryPersonalAuthenticatorSession($this, beginPersonalAuthenticatorLogin($this, $this->second, 'second-password')
        ->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    $this->postJson('/api/admin/two-factor-challenge', ['code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET)])->assertUnprocessable();
    $this->postJson('/api/admin/two-factor-challenge', ['code' => $this->otp->getCurrentOtp($key)])->assertOk();
    $this->assertAuthenticatedAs($this->second, 'web');
});

test('a linked account can recover its password only with its current shared authenticator', function (): void {
    Notification::fake();
    connectPersonalAuthenticators($this);
    $this->otp->step += 3;
    $this->actingAs($this->first, 'web');
    $context = ['school_id' => $this->second->school_id];
    $proof = $this->postJson('/api/admin/users/confirm-security', [
        'purpose' => ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY,
        'target_id' => $this->second->id,
        'context' => $context,
        'password' => 'kept-password',
        'code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET),
    ])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $proof);
    $this->postJson("/api/admin/users20/{$this->second->id}/recovery", $context)->assertOk();
    $mail = Notification::sent(new AnonymousNotifiable, StandardEmail::class)->firstOrFail();
    $payload = [
        'token' => $mail->data['token'],
        'password' => 'Recovered-Synthetic-Password-27!',
        'password_confirmation' => 'Recovered-Synthetic-Password-27!',
    ];
    $url = "/admin/kontowiederherstellung/{$this->second->id}";
    $this->otp->step += 3;
    $this->postJson($url, $payload + ['authenticator_code' => $this->otp->getCurrentOtp(PERSONAL_SECOND_SECRET)])->assertUnprocessable();
    $this->postJson($url, $payload + ['authenticator_code' => $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET)])->assertOk();
    expect(Hash::check($payload['password'], $this->second->fresh()->password))->toBeTrue()
        ->and(Hash::check('kept-password', $this->first->fresh()->password))->toBeTrue()
        ->and($this->second->fresh()->shared_authenticator_id)->toBe($this->first->shared_authenticator_id)
        ->and(app(HopperAuthentication::class)->verifiedLink($this->first->fresh(), $this->second->fresh()))->toBeFalse();
});

test('replacing the shared app with an unused recovery code changes the factor for both accounts', function (): void {
    connectPersonalAuthenticators($this);
    $this->actingAs($this->first, 'web');
    $codes = $this->first->recoveryCodes();
    $started = $this->postJson(PERSONAL_AUTHENTICATOR.'/setup', [
        'operation' => 'replace', 'password' => 'kept-password', 'recovery_code' => $codes[0],
    ])->assertOk();
    carryAdminSessionCookie($this, $started);
    $this->assertDatabaseCount('shared_authenticators', 1);
    expect($this->second->fresh()->recoveryCodes())->not->toContain($codes[0]);
    $this->otp->step += 3;
    $key = $started->json('manual_key');
    carryPersonalAuthenticatorSession($this, $this->postJson(PERSONAL_AUTHENTICATOR.'/confirm', [
        'code' => $this->otp->getCurrentOtp($key),
    ])->assertNoContent());
    $this->assertGuest('web');

    $first = $this->first->fresh();
    $second = $this->second->fresh();
    expect($first->shared_authenticator_id)->toBe($second->shared_authenticator_id)
        ->and($first->recoveryCodes())->toBe($second->recoveryCodes())
        ->and(array_intersect($codes, $second->recoveryCodes()))->toBe([]);
    $this->otp->step += 3;
    $authenticator = app(UserAuthenticator::class);
    expect($authenticator->verify($this->second, $this->otp->getCurrentOtp(PERSONAL_FIRST_SECRET)))->toBeFalse()
        ->and($authenticator->verify($second, $this->otp->getCurrentOtp($key)))->toBeTrue();
});

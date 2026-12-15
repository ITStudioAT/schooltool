<?php

use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\SharedAuthenticator;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(RefreshDatabase::class);

const RECOVERY_OPERATOR_SECRET = 'JBSWY3DPEHPK3PXP';
const RECOVERY_TARGET_SECRET = 'F52UMI2XTGOFEGYN';

beforeEach(function (): void {
    Notification::fake();
    $this->withHeader('Origin', config('app.url'));
    $this->otp = new class extends Google2FA
    {
        public int $step = 60_100_000;

        public function getTimestamp(): int
        {
            return $this->step;
        }
    };
    app()->instance(Google2FA::class, $this->otp);
    $this->home = School::factory()->create(['is_selectable' => true]);
    $this->other = School::factory()->create(['is_selectable' => true]);
    $this->operator = authenticatorRecoveryAccount($this->home, 'super_admin', RECOVERY_OPERATOR_SECRET);
    $this->target = authenticatorRecoveryAccount($this->other, 'super_admin', RECOVERY_TARGET_SECRET, 'test-target-password');
    $this->issueUrl = "/api/admin/users20/{$this->target->id}/authenticator-recovery";
    $this->formUrl = "/admin/authenticator-neueinrichtung/{$this->target->id}";
    $this->context = ['school_id' => $this->other->id, 'owner_confirmed' => true, 'reason' => 'Antrag wegen verlorenem App-Eintrag geprüft'];
});

function authenticatorRecoveryAccount(School $school, string $role, string $secret, string $password = 'password'): User
{
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);

    return User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'password' => Hash::make($password),
        'is_2fa' => false,
        'login_second_factor_enabled' => true,
        'is_active' => true,
        'auth_session_version' => (string) Str::uuid(),
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
        'two_factor_recovery_codes' => UserAuthenticator::newRecoveryCodes(),
    ])->assignRole(Role::findOrCreate($role, 'web'));
}

function authenticatorRecoveryConfirmation(TestCase $test, ?string $code, array $context, int $account): TestResponse
{
    return $test->postJson('/api/admin/users/confirm-security', [
        'purpose' => ProfileSecurityConfirmation::MANAGED_AUTHENTICATOR_RECOVERY,
        'target_id' => $account,
        'password' => 'password',
        'code' => $code,
        'context' => $context,
    ]);
}

function issueAuthenticatorRecovery(TestCase $test): StandardEmail
{
    $test->actingAs($test->operator, 'web');
    carryAdminSessionCookie($test, authenticatorRecoveryConfirmation(
        $test, $test->otp->getCurrentOtp(RECOVERY_OPERATOR_SECRET), $test->context, $test->target->id,
    )->assertOk()->assertJsonPath('confirmed', true));
    $test->postJson($test->issueUrl, ['context' => $test->context])->assertOk()->assertExactJson([
        'message' => 'Die E-Mail zur Authenticator-Neueinrichtung wurde angefordert.',
    ]);

    return Notification::sent(new AnonymousNotifiable, StandardEmail::class)->sole();
}

function newAuthenticatorRecoveryBrowser(TestCase $test): void
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $test->withUnencryptedCookie(config('session.cookie'), Str::random(40));
}

test('a superadmin grants fresh enrollment to an unrelated account and only the new code completes ordinary login', function (bool $shared) {
    $peer = authenticatorRecoveryAccount($this->other, 'admin', RECOVERY_OPERATOR_SECRET);
    $originalPeerVersion = $peer->auth_session_version;
    if ($shared) {
        $factor = new SharedAuthenticator;
        $factor->forceFill([
            'installation' => SharedAuthenticator::installation(),
            'two_factor_secret' => $this->target->two_factor_secret,
            'two_factor_recovery_codes' => $this->target->two_factor_recovery_codes,
            'two_factor_confirmed_at' => now(),
        ])->save();
        foreach ([$this->target, $peer] as $account) {
            $account->forceFill([
                'shared_authenticator_id' => $factor->id, 'two_factor_secret' => null,
                'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
            ])->save();
        }
    }

    $oldSecret = $this->target->authenticator()->two_factor_secret;
    $oldCodes = $this->target->recoveryCodes();
    $oldVersion = $this->target->auth_session_version;
    $oldPassword = $this->target->password;
    $oldOperatorVersion = $this->operator->auth_session_version;
    $this->target->createToken('synthetic session');
    $this->actingAs($this->operator, 'web');
    $this->getJson("/api/admin/users20/{$this->target->id}?school_id={$this->other->id}")
        ->assertOk()->assertJsonPath('can_recover_authenticator', true);
    $this->postJson($this->issueUrl, ['context' => $this->context])->assertStatus(428);
    authenticatorRecoveryConfirmation($this, null, $this->context, $this->target->id)
        ->assertOk()->assertExactJson(['confirmed' => false, 'factor' => 'authenticator']);
    Notification::assertNothingSent();
    $mail = issueAuthenticatorRecovery($this);
    $this->postJson($this->issueUrl, ['context' => $this->context])->assertStatus(428);
    Notification::assertSentOnDemand(StandardEmail::class,
        fn (StandardEmail $message, array $channels, AnonymousNotifiable $recipient) => $recipient->routeNotificationFor('mail') === $this->target->email);
    expect((string) $mail->toMail(new AnonymousNotifiable)->render())->toContain($mail->data['url']);
    $proof = ['token' => $mail->data['token'], 'password' => 'test-target-password'];
    $this->post($this->formUrl, $proof)->assertForbidden();
    $this->assertAuthenticatedAs($this->operator, 'web');

    Auth::guard('web')->logoutCurrentDevice();
    newAuthenticatorRecoveryBrowser($this);
    $this->get($this->formUrl)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertDontSee('QR-Code für den neuen Authenticator');
    $this->post($this->formUrl, [...$proof, 'token' => str_repeat('z', 48)])->assertUnprocessable();
    $this->post($this->formUrl, [...$proof, 'password' => 'password'])->assertUnprocessable();
    $this->post($this->formUrl.'/bestaetigen', ['code' => '111111'])->assertUnprocessable();
    $start = $this->post($this->formUrl, $proof)->assertStatus(303)->assertRedirect($this->formUrl);
    carryAdminSessionCookie($this, $start);
    $browserCookie = $start->getCookie(config('session.cookie'), false);
    $setup = $this->get($this->formUrl)->assertOk()->assertSee('QR-Code für den neuen Authenticator')->viewData('setup');
    expect($setup['manual_key'])->not->toBe(RECOVERY_TARGET_SECRET);
    $this->assertGuest('web');
    expect($this->target->fresh()->authenticator()->two_factor_secret)->toBe($oldSecret)
        ->and($this->target->fresh()->auth_session_version)->toBe($oldVersion)
        ->and($this->target->tokens()->count())->toBe(1);

    $code = $this->otp->getCurrentOtp($setup['manual_key']);
    newAuthenticatorRecoveryBrowser($this);
    $this->get($this->formUrl)->assertOk()->assertDontSee('QR-Code für den neuen Authenticator');
    $this->post($this->formUrl, $proof)->assertUnprocessable();
    $this->post($this->formUrl.'/bestaetigen', ['code' => $code])->assertUnprocessable();
    $this->withUnencryptedCookie($browserCookie->getName(), $browserCookie->getValue());
    $wrongCode = $code === '111111' ? '222222' : '111111';
    $this->post($this->formUrl.'/bestaetigen', ['code' => $wrongCode])->assertUnprocessable();
    expect($this->target->fresh()->recoveryCodes())->toBe($oldCodes);
    carryAdminSessionCookie($this, $this->post($this->formUrl.'/bestaetigen', ['code' => $code])
        ->assertOk()->assertSee('Der neue Authenticator ist aktiviert.'));
    $this->assertGuest('web');
    $this->post($this->formUrl.'/bestaetigen', ['code' => $code])->assertUnprocessable();
    $this->target->refresh();
    expect($this->target->password)->toBe($oldPassword)
        ->and($this->target->shared_authenticator_id)->toBeNull()
        ->and($this->target->auth_session_version)->not->toBe($oldVersion)
        ->and($this->target->remember_token)->toBeNull()
        ->and($this->target->tokens()->count())->toBe(0)
        ->and($this->target->recoveryCodes())->not->toBe($oldCodes)
        ->and($peer->fresh()->auth_session_version)->toBe($originalPeerVersion)
        ->and($this->operator->fresh()->auth_session_version)->toBe($oldOperatorVersion);
    if ($shared) {
        expect($peer->fresh()->shared_authenticator_id)->toBe($factor->id)
            ->and($peer->fresh()->recoveryCodes())->toBe($oldCodes)
            ->and($factor->fresh()->two_factor_secret)->toBe($oldSecret);
    }
    $audits = AdminUserChangeAudit::where('school_id', $this->other->id)->where('actor_id', $this->operator->id)
        ->where('target_id', $this->target->id)->orderBy('id')->get();
    expect($audits->pluck('event')->all())->toBe(['authenticator_recovery_requested', 'authenticator_recovery_completed'])
        ->and($audits->first()->after)->toBe(['reason' => $this->context['reason'], 'owner_confirmed' => true])
        ->and($audits->last()->after)->toBe(['detached_from_shared_factor' => $shared]);

    $this->otp->step += 3;
    carryAdminSessionCookie($this, $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD', 'email' => $this->target->email, 'school' => ['id' => $this->other->id],
        'password' => 'test-target-password',
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    $this->assertGuest('web');
    $challenge = '/api/admin/two-factor-challenge';
    $this->postJson($challenge, ['recovery_code' => $oldCodes[0]])->assertUnprocessable();
    $this->postJson($challenge, ['code' => $this->otp->getCurrentOtp(RECOVERY_TARGET_SECRET)])->assertUnprocessable();
    $this->postJson($challenge, ['code' => $this->otp->getCurrentOtp($setup['manual_key'])])->assertOk();
    $this->assertAuthenticatedAs($this->target, 'web');
})->with(['standalone' => false, 'shared' => true]);

test('only superadmins can authorize and issue a grant even at the target account school', function () {
    $this->postJson($this->issueUrl, ['context' => $this->context])->assertUnauthorized();
    $schoolAdmin = authenticatorRecoveryAccount($this->other, 'admin', RECOVERY_OPERATOR_SECRET);
    $this->actingAs($schoolAdmin, 'web');
    $this->postJson($this->issueUrl, ['context' => $this->context])->assertForbidden();
    authenticatorRecoveryConfirmation($this, null, $this->context, $this->target->id)->assertForbidden();
    Notification::assertNothingSent();
});

test('a superadmin confirmation binds the selected school, owner attestation and reason', function () {
    $this->actingAs($this->operator, 'web');
    authenticatorRecoveryConfirmation($this, null, [...$this->context, 'owner_confirmed' => false], $this->target->id)
        ->assertUnprocessable()->assertJsonValidationErrors('context.owner_confirmed');
    authenticatorRecoveryConfirmation($this, null, $this->context, $this->target->id)
        ->assertOk()->assertJsonPath('factor', 'authenticator');
    carryAdminSessionCookie($this, authenticatorRecoveryConfirmation(
        $this, $this->otp->getCurrentOtp(RECOVERY_OPERATOR_SECRET), $this->context, $this->target->id,
    )->assertOk()->assertJsonPath('confirmed', true));
    $this->postJson($this->issueUrl, ['context' => [...$this->context, 'school_id' => $this->home->id]])->assertNotFound();
    $this->postJson($this->issueUrl, ['context' => [...$this->context, 'reason' => 'Andere Begründung']])->assertStatus(428);
    Notification::assertNothingSent();
});

test('a superadmin identity reached through impersonation cannot authorize or issue a grant', function () {
    $proxy = authenticatorRecoveryAccount($this->home, 'super_admin', RECOVERY_TARGET_SECRET);
    carryAdminSessionCookie($this, $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD', 'email' => $this->operator->email, 'school' => ['id' => $this->home->id],
        'password' => 'password',
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR'));
    carryAdminSessionCookie($this, $this->postJson('/api/admin/two-factor-challenge', [
        'code' => $this->otp->getCurrentOtp(RECOVERY_OPERATOR_SECRET),
    ])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    Auth::forgetGuards();
    carryAdminSessionCookie($this, $this->postJson('/api/admin/impersonation/start', ['user_id' => $proxy->id])->assertOk());
    Auth::forgetGuards();
    $this->getJson('/api/admin/impersonation/status')->assertOk()
        ->assertJsonPath('is_impersonating', true)->assertJsonPath('current_user.id', $proxy->id);
    authenticatorRecoveryConfirmation($this, null, $this->context, $this->target->id)->assertForbidden();
    $this->postJson($this->issueUrl, ['context' => $this->context])->assertForbidden();
    Notification::assertNothingSent();
});

test('expires a grant when its target, granting authorization or installation changes', function (string $change) {
    $mail = issueAuthenticatorRecovery($this);
    Auth::guard('web')->logoutCurrentDevice();
    newAuthenticatorRecoveryBrowser($this);
    match ($change) {
        'expired' => $this->travel(16)->minutes(),
        'mailbox' => $this->target->forceFill(['email' => 'different@example.test', 'email_verified_at' => now()])->save(),
        'password' => $this->target->setPassword('changed-password'),
        'issuer' => $this->operator->syncRoles([Role::findOrCreate('admin', 'web')]),
        'installation' => config(['app.url' => 'https://other-installation.example.test']),
    };
    $this->post($this->formUrl, ['token' => $mail->data['token'], 'password' => 'test-target-password'])->assertUnprocessable()
        ->assertDontSee('QR-Code für den neuen Authenticator');
    expect($this->target->fresh()->two_factor_secret)->toBe($this->target->two_factor_secret);
})->with(['expired', 'mailbox', 'password', 'issuer', 'installation']);

test('bounds password attempts per emailed grant', function () {
    $mail = issueAuthenticatorRecovery($this);
    Auth::guard('web')->logoutCurrentDevice();
    newAuthenticatorRecoveryBrowser($this);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post($this->formUrl, ['token' => $mail->data['token'], 'password' => 'invalid'])->assertUnprocessable();
    }
    $this->post($this->formUrl, ['token' => $mail->data['token'], 'password' => 'test-target-password'])->assertUnprocessable();
    expect($this->target->fresh()->two_factor_secret)->toBe($this->target->two_factor_secret);
});

test('a failed completion audit rolls back the factor, sessions and grant consumption together', function () {
    $mail = issueAuthenticatorRecovery($this);
    Auth::guard('web')->logoutCurrentDevice();
    newAuthenticatorRecoveryBrowser($this);
    $this->target->createToken('test session');
    $version = $this->target->auth_session_version;
    carryAdminSessionCookie($this, $this->post($this->formUrl, [
        'token' => $mail->data['token'], 'password' => 'test-target-password',
    ])->assertStatus(303));
    $key = $this->get($this->formUrl)->assertOk()->viewData('setup')['manual_key'];

    $fail = true;
    AdminUserChangeAudit::creating(function (AdminUserChangeAudit $audit) use (&$fail): void {
        if ($fail && $audit->event === 'authenticator_recovery_completed') {
            throw new RuntimeException('Synthetic audit write failure.');
        }
    });
    $this->withoutExceptionHandling();
    try {
        expect(fn () => $this->post($this->formUrl.'/bestaetigen', ['code' => $this->otp->getCurrentOtp($key)]))
            ->toThrow(RuntimeException::class, 'Synthetic audit write failure.');
    } finally {
        $fail = false;
        $this->withExceptionHandling();
    }

    expect($this->target->fresh()->auth_session_version)->toBe($version)
        ->and($this->target->fresh()->two_factor_secret)->toBe($this->target->two_factor_secret)
        ->and($this->target->tokens()->count())->toBe(1);
    $this->otp->step += 3;
    $this->post($this->formUrl.'/bestaetigen', ['code' => $this->otp->getCurrentOtp($key)])
        ->assertOk()->assertSee('Der neue Authenticator ist aktiviert.');
});

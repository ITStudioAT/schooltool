<?php

use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    $this->home = School::factory()->create();
    $this->other = School::factory()->create(['is_selectable' => false]);
    $this->actor = managedRecoveryAccount($this->home, 'super_admin');
    $this->target = managedRecoveryAccount($this->other, 'super_admin');
    $this->issueUrl = "/api/admin/users20/{$this->target->id}/recovery";
    $this->formUrl = "/admin/kontowiederherstellung/{$this->target->id}";
    $this->schoolContext = ['school_id' => $this->other->id];
});

function managedRecoveryAccount(School $school, string $role, array $attributes = []): User
{
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);

    return User::factory()->create($attributes + [
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'is_active' => true,
    ])->assignRole(Role::findOrCreate($role, 'web'));
}

function managedRecoveryMail(): StandardEmail
{
    return Notification::sent(new AnonymousNotifiable, StandardEmail::class)
        ->firstOrFail(fn (StandardEmail $mail) => $mail->data['markdown'] === 'mails.admin.managedAccountRecovery');
}

function managedRecoveryPayload(string $token): array
{
    return ['token' => $token, 'password' => 'Neues-Synthetisches-Kennwort-73!', 'password_confirmation' => 'Neues-Synthetisches-Kennwort-73!'];
}

test('a superadmin manages the selected school without changing the signed-in school', function () {
    $this->actingAs($this->actor, 'web');
    $this->getJson('/api/admin/users20/schools')
        ->assertOk()->assertJsonPath('current_school_id', $this->home->id)
        ->assertJsonFragment(['id' => $this->other->id]);
    $this->getJson("/api/admin/users20/load_users?school_id={$this->other->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->target->id);
    $this->getJson("/api/admin/users20/{$this->target->id}")->assertNotFound();
    $this->getJson("/api/admin/users20/{$this->target->id}?school_id={$this->other->id}")
        ->assertOk()->assertJsonPath('can_recover_account', true)->assertJsonMissingPath('password');
    $this->getJson('/api/admin/users20/load_users')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->actor->id);

    Role::findOrCreate('teacher', 'web');
    $payload = ['email' => 'new-user@example.test', 'last_name' => 'Testkonto', 'roles' => [['name' => 'teacher', 'checked' => true]]];
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: ['action' => 'create', 'email' => $payload['email'], 'roles' => $payload['roles']] + $this->schoolContext);
    $this->postJson('/api/admin/users20/store', $payload)->assertStatus(428);
    $this->postJson('/api/admin/users20/store', $payload + $this->schoolContext)->assertOk();
    $new = User::where('school_id', $this->other->id)->where('email', $payload['email'])->firstOrFail();
    expect($new->hasRole('teacher'))->toBeTrue();

    $this->postJson('/api/admin/users20/update', [
        'id' => $this->target->id, 'email' => $this->target->email, 'last_name' => 'Geändert',
    ] + $this->schoolContext)->assertOk();
    $this->postJson('/api/admin/users20/update', [
        'id' => $this->target->id, 'email' => 'replacement@example.test', 'last_name' => 'Geändert',
    ] + $this->schoolContext)->assertForbidden();
    expect($this->target->fresh()->last_name)->toBe('Geändert');
    $this->assertAuthenticatedAs($this->actor, 'web');
    expect(Auth::guard('web')->user()->school_id)->toBe($this->home->id);
});

test('approval, status and deletion use the selected school and preserve protected accounts', function () {
    $this->actingAs($this->actor, 'web');
    $pending = managedRecoveryAccount($this->other, 'user', ['confirmed_at' => null]);
    $deletable = managedRecoveryAccount($this->other, 'user');
    $approval = ['field' => 'confirmed_at', 'reason' => 'Synthetische Prüfung'] + $this->schoolContext;
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_APPROVAL,
        context: ['ids' => [$pending->id]] + $approval);
    $this->postJson('/api/admin/users20/mark_account_status', ['user_ids' => [$pending->id]] + $approval)->assertOk();
    expect($pending->fresh()->confirmed_at)->not->toBeNull();
    $this->assertDatabaseHas('admin_user_change_audits', ['event' => 'account_approved', 'school_id' => $this->other->id, 'actor_id' => $this->actor->id]);

    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS,
        context: ['ids' => [$pending->id], 'active' => false] + $this->schoolContext);
    $this->postJson('/api/admin/users20/toggle_is_active', ['user_id' => $pending->id, 'is_active' => false] + $this->schoolContext)
        ->assertOk();
    expect((bool) $pending->fresh()->is_active)->toBeFalse();
    $this->postJson('/api/admin/users20/toggle_is_active', ['user_id' => $this->target->id, 'is_active' => false] + $this->schoolContext)
        ->assertForbidden();
    $this->postJson('/api/admin/users20/delete_users', ['data' => [$this->target->id]] + $this->schoolContext)->assertForbidden();

    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
        context: ['ids' => [$deletable->id]] + $this->schoolContext);
    $this->postJson('/api/admin/users20/delete_users', ['data' => [$deletable->id]] + $this->schoolContext)->assertNoContent();
    expect($deletable->fresh())->toBeNull();
});

test('a school admin cannot manage another school or recover a superadmin account', function () {
    $this->postJson($this->issueUrl, $this->schoolContext)->assertUnauthorized();
    $admin = managedRecoveryAccount($this->home, 'admin');
    $foreign = managedRecoveryAccount($this->other, 'user');
    $this->actingAs($admin, 'web');
    $this->getJson('/api/admin/users20/schools')->assertForbidden();
    $this->getJson("/api/admin/users20/load_users?school_id={$this->other->id}")->assertForbidden();
    $this->getJson("/api/admin/users20/{$foreign->id}")->assertNotFound();
    $this->getJson("/api/admin/users20/999999999?school_id={$this->other->id}")->assertForbidden();
    $this->postJson('/api/admin/users20/update', ['id' => $foreign->id, 'last_name' => 'Überschrieben', 'email' => $foreign->email] + $this->schoolContext)
        ->assertForbidden();
    $this->postJson('/api/admin/users20/store', ['last_name' => 'Fremd', 'email' => 'third@example.test'] + $this->schoolContext)->assertForbidden();
    $this->postJson('/api/admin/users20/delete_users', ['data' => [$foreign->id]])->assertNotFound();
    $this->postJson('/api/admin/users20/toggle_is_active', ['user_id' => $foreign->id, 'is_active' => false])->assertForbidden();
    $this->postJson($this->issueUrl, $this->schoolContext)->assertForbidden();
    $this->postJson($this->issueUrl)->assertNotFound();
    $this->postJson("/api/admin/users20/{$this->actor->id}/recovery")->assertForbidden();
    Notification::assertNothingSent();
});

test('a superadmin can issue a school- and target-bound first-password invitation for a specialist', function () {
    $specialist = managedRecoveryAccount($this->other, 'teaching_admin', ['password' => null]);
    $different = managedRecoveryAccount($this->other, 'teaching_admin', ['password' => null]);
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION,
        context: ['user_id' => $specialist->id] + $this->schoolContext);
    $this->postJson("/api/admin/users20/{$different->id}/specialist-invitation", $this->schoolContext)->assertStatus(428);
    $this->postJson("/api/admin/users20/{$specialist->id}/specialist-invitation", $this->schoolContext)
        ->assertOk()->assertJsonStructure(['token']);
    $this->postJson("/api/admin/users20/{$specialist->id}/specialist-invitation", $this->schoolContext)->assertStatus(428);
    Notification::assertNothingSent();
});

test('a superadmin sends recovery to the existing mailbox and an unenrolled target completes normal authenticator enrollment', function () {
    $this->actingAs($this->actor, 'web');
    $before = $this->target->password;
    $oldSession = $this->target->auth_session_version;
    $this->target->createToken('test session token');
    $this->postJson($this->issueUrl, $this->schoolContext)->assertStatus(428);
    Notification::assertNothingSent();
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY,
        $this->target->id, $this->schoolContext);

    $different = managedRecoveryAccount($this->other, 'admin');
    $this->postJson("/api/admin/users20/{$different->id}/recovery", $this->schoolContext)->assertStatus(428);
    $this->postJson($this->issueUrl, $this->schoolContext)->assertOk()->assertExactJson([
        'message' => 'Die E-Mail zur Wiederherstellung wurde angefordert.',
    ]);
    $this->postJson($this->issueUrl, $this->schoolContext)->assertStatus(428);
    Notification::assertSentOnDemandTimes(StandardEmail::class, 1);
    Notification::assertSentOnDemand(StandardEmail::class,
        fn (StandardEmail $mail, array $channels, AnonymousNotifiable $recipient) => $recipient->routeNotificationFor('mail') === $this->target->email);
    $mail = managedRecoveryMail();
    expect($mail->data['url'])->toStartWith(config('app.url').$this->formUrl.'#')
        ->and($this->target->fresh()->password)->toBe($before);
    expect((string) $mail->toMail(new AnonymousNotifiable)->render())
        ->toContain('Neues Kennwort setzen', $mail->data['url']);
    $this->get($this->formUrl)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee($mail->data['token']);
    $payload = managedRecoveryPayload($mail->data['token']);
    $this->post("/admin/kontowiederherstellung/{$different->id}", $payload)->assertUnprocessable();
    $this->post($this->formUrl, $payload)->assertOk()->assertSee('Ihr neues Kennwort wurde gespeichert.');
    $this->assertAuthenticatedAs($this->actor, 'web');
    $this->post($this->formUrl, $payload)->assertUnprocessable();
    $this->target->refresh();
    expect(Hash::check($payload['password'], $this->target->password))->toBeTrue()
        ->and($this->target->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($this->target->auth_session_version)->not->toBe($oldSession)
        ->and($this->target->remember_token)->toBeNull()
        ->and($this->target->tokens()->count())->toBe(0);
    $audits = AdminUserChangeAudit::where('school_id', $this->other->id)->where('actor_id', $this->actor->id)->where('target_id', $this->target->id)
        ->orderBy('id')->get();
    expect($audits->pluck('event')->all())->toBe(['account_recovery_requested', 'account_recovery_completed'])
        ->and($audits->pluck('after')->all())->toBe([[], []]);

    Auth::guard('web')->logout();
    $this->flushSession();
    Auth::forgetGuards();
    $this->withCookies([]);
    $credentials = [
        'step' => 'LOGIN_ENTER_PASSWORD', 'email' => $this->target->email, 'password' => $payload['password'],
        'school' => ['id' => $this->other->id],
    ];
    $candidate = $this->postJson('/api/admin/login_step_2', ['data' => $credentials])
        ->assertOk()->assertJsonPath('authenticator_enrollment', true);
    $this->assertGuest('web');
    carryAdminSessionCookie($this, $candidate);
    $enrollment = $this->postJson('/api/admin/login_step_3', ['data' => [
        ...$credentials, 'step' => 'LOGIN_ENTER_TOKEN', 'token_2fa' => lastAdminEmailCode(),
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENROLL_AUTHENTICATOR');
    $this->assertGuest('web');
    carryAdminSessionCookie($this, $enrollment);
    $this->postJson('/api/admin/authenticator-enrollment', ['code' => (new Google2FA)->getCurrentOtp($enrollment->json('manual_key'))])
        ->assertOk();
    $this->assertAuthenticatedAs($this->target, 'web');
});

test('recovery requires the target’s configured authenticator and preserves it when rotating credentials', function () {
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $encrypted = Fortify::currentEncrypter()->encrypt($secret);
    $this->target->forceFill(['two_factor_secret' => $encrypted, 'two_factor_confirmed_at' => now()])->save();
    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY,
        $this->target->id, $this->schoolContext);
    $this->postJson($this->issueUrl, $this->schoolContext)->assertOk();
    $payload = managedRecoveryPayload(managedRecoveryMail()->data['token']);
    $this->post($this->formUrl, $payload)->assertUnprocessable();
    expect(Hash::check('password', $this->target->fresh()->password))->toBeTrue();
    $this->post($this->formUrl, $payload + ['authenticator_code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk();
    expect($this->target->fresh()->two_factor_secret)->toBe($encrypted)
        ->and($this->target->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

test('a school admin can recover a local account only with its current verified mailbox and an unexpired grant', function (bool $expire) {
    $admin = managedRecoveryAccount($this->home, 'admin');
    $target = managedRecoveryAccount($this->home, 'teacher');
    $target->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($admin, 'web');
    $this->postJson("/api/admin/users20/{$target->id}/recovery")->assertConflict();
    Notification::assertNothingSent();
    $target->verifyCurrentMailbox($target->email);
    confirmSensitiveAdminAction($this, $admin, ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY, $target->id);
    $this->postJson("/api/admin/users20/{$target->id}/recovery")->assertOk();
    $payload = managedRecoveryPayload(managedRecoveryMail()->data['token']);
    if ($expire) {
        $this->travel(16)->minutes();
    } else {
        $target->forceFill(['email' => 'different-mailbox@example.test', 'email_verified_at' => now()])->save();
    }
    $this->post("/admin/kontowiederherstellung/{$target->id}", $payload)->assertUnprocessable();
    expect(Hash::check('password', $target->fresh()->password))->toBeTrue();
})->with([true, false]);

test('an administrator can grant a single browser quota to an account without a verified mailbox or authenticator', function (): void {
    $target = managedRecoveryAccount($this->other, 'user', ['email_verified_at' => null]);
    $url = "/api/admin/users20/{$target->id}/recovery";
    $mode = $this->schoolContext + ['mode' => 'password-throttle'];
    $this->actingAs($this->actor, 'web')->postJson($url, $mode)->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->actor, ProfileSecurityConfirmation::MANAGED_PASSWORD_THROTTLE_RECOVERY,
        $target->id, $this->schoolContext);
    $token = $this->postJson($url, $mode)->assertOk()->json('token');
    expect($token)->toHaveLength(32);
    $this->postJson($url, $mode)->assertStatus(428);
    Auth::guard('web')->logout();

    $payload = ['school_id' => $this->other->id, 'email' => $target->email, 'token' => $token, 'method' => 'support'];
    $this->post(route('password-throttle.verify'), ['email' => $this->target->email] + $payload)->assertUnprocessable();
    $this->post(route('password-throttle.verify'), $payload)->assertOk()
        ->assertSessionHas('login.password_throttle_proof.user_id', $target->id);
    $this->assertGuest('web');
    $this->post(route('password-throttle.verify'), $payload)->assertUnprocessable();
    $this->assertDatabaseHas('admin_user_change_audits', ['event' => 'password_throttle_recovery_redeemed', 'target_id' => $target->id]);
    Notification::assertNothingSent();
});

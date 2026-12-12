<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
});

it('binds the Fortify password reset contract to the shared action', function (): void {
    expect(app(ResetsUserPasswords::class))->toBeInstanceOf(ResetUserPassword::class);
});

it('validates hashes and announces password resets through the shared action', function (): void {
    $authSessionVersion = (string) Str::uuid();
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'password' => Hash::make('old-password'),
        'remember_token' => 'old-token',
        'auth_session_version' => $authSessionVersion,
        'token_2fa' => '123456',
        'token_2fa_expires_at' => now()->addMinutes(10),
        'token_2fa_2' => '654321',
        'token_2fa_2_expires_at' => now()->addMinutes(10),
    ]);
    $user->createToken('compromised-client');

    expect(fn () => app(ResetUserPassword::class)->reset($user, [
        'password' => 'short',
        'password_confirmation' => 'short',
    ]))->toThrow(ValidationException::class);

    Event::fake([PasswordReset::class]);

    app(ResetUserPassword::class)->reset($user, [
        'password' => 'Test-phrase-new-54',
        'password_confirmation' => 'Test-phrase-new-54',
    ]);

    $user->refresh();

    expect(Hash::check('Test-phrase-new-54', $user->password))->toBeTrue();
    expect($user->remember_token)->toBeNull()
        ->and($user->auth_session_version)->not->toBe($authSessionVersion)
        ->and($user->token_2fa)->toBeNull()
        ->and($user->token_2fa_expires_at)->toBeNull()
        ->and($user->token_2fa_2)->toBeNull()
        ->and($user->token_2fa_2_expires_at)->toBeNull();
    expect($user->tokens()->exists())->toBeFalse();

    Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event): bool => $event->user->is($user));
});

it('uses the shared reset action only for the school account with a confirmed password change', function (): void {
    $sameEmail = 'shared@example.test';
    $target = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $sameEmail,
        'password' => Hash::make('old-password'),
        'is_2fa' => false,
    ]);
    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    $other = User::factory()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'email' => $sameEmail,
        'password' => Hash::make('other-password'),
    ]);

    Notification::fake();
    $target->assignRole(Role::findOrCreate('studentstimetables_moderator', 'web'));
    $this->actingAs($target, 'web')->postJson('/api/admin/users/confirm-security', [
        'purpose' => 'password',
        'password' => 'old-password',
    ])->assertOk()->assertJsonPath('confirmed', true);
    $this->postJson('/api/admin/users/save_password', [
        'password' => 'Station-profile-Winter-309',
        'password_repeat' => 'Station-profile-Winter-309',
    ])->assertOk()->assertJsonPath('step', 'PASSWORD_CHANGED');

    expect(Hash::check('Station-profile-Winter-309', $target->refresh()->password))->toBeTrue()
        ->and($target->token_2fa)->toBeNull()
        ->and(Hash::check('other-password', $other->refresh()->password))->toBeTrue();
});

it('clears stale verification fields when a user is marked verified', function (): void {
    $user = User::factory()->unverified()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'uuid' => fake()->uuid(),
        'uuid_at' => now(),
    ]);

    expect($user)->toBeInstanceOf(MustVerifyEmail::class)
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->emailVerified())->toBeTrue();

    $user->refresh();

    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->uuid)->toBeNull()
        ->and($user->uuid_at)->toBeNull();
});

it('verifies only the account identified by the one-use token across schools', function (): void {
    $email = 'duplicate@example.test';
    $first = User::factory()->unverified()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => $email,
    ]);
    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    $second = User::factory()->unverified()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'email' => $email,
    ]);

    $this->postJson('/api/admin/users/email_verification', [
        'token' => $second->issueEmailVerificationToken(),
    ])->assertOk();

    expect($first->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($second->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('invalidates a verification token after the login address changes', function (): void {
    $user = User::factory()->unverified()->create(['school_id' => $this->school->id]);
    $token = $user->issueEmailVerificationToken();
    $user->update(['email' => 'changed@example.test']);

    $this->postJson('/api/admin/users/email_verification', ['token' => $token])->assertForbidden();

    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
});

it('records mailbox proof from a fresh single-use link and clears it when the address changes', function (): void {
    $user = User::factory()->create(['school_id' => $this->school->id]);
    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->hasCurrentMailboxProof())->toBeFalse();

    $token = $user->issueEmailVerificationToken();
    $this->postJson('/api/admin/users/email_verification', ['token' => $token])->assertOk();
    expect($user->refresh()->hasCurrentMailboxProof())->toBeTrue();
    $this->postJson('/api/admin/users/email_verification', ['token' => $token])->assertForbidden();

    $previous = $user->email;
    $user->update(['email' => 'different-address@example.test']);
    $user->update(['email' => $previous]);
    expect($user->refresh()->hasCurrentMailboxProof())->toBeFalse();
});

it('sends an email confirmation link without a query string or a cleartext database token', function (): void {
    Notification::fake();
    $user = User::factory()->unverified()->create(['school_id' => $this->school->id]);
    $user->sendVerificationEmail();

    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use ($user): bool {
        $url = parse_url($notification->data['url']);
        parse_str($url['fragment'], $parameters);
        $token = $parameters['token'];
        $user->refresh();

        return $url['path'] === '/admin/email_verification'
            && ! isset($url['query'])
            && ! str_contains($notification->data['url'], $user->email)
            && $user->matchesEmailVerificationToken($token)
            && $user->uuid !== $token;
    });
});

it('keeps stock Fortify password routes disabled for multi school compatibility', function (): void {
    $uris = collect(Route::getRoutes())->map->uri();

    expect($uris)->not->toContain('forgot-password')
        ->not->toContain('reset-password/{token}')
        ->not->toContain('reset-password');
});

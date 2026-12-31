<?php

use App\Models\Licence;
use App\Models\LicenceModule;
use App\Models\PersonalTeachingBackup;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\ImpersonationSession;
use App\Services\PersonalTeachingBackupRecoveryService;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

function lastAdminEmailCode(): string
{
    $notification = Notification::sent(new AnonymousNotifiable, StandardEmail::class)->last();
    expect($notification)->toBeInstanceOf(StandardEmail::class);

    return (string) $notification->data['token_2fa'];
}

function carryAdminSessionCookie(TestCase $test, TestResponse $response): void
{
    $cookie = $response->getCookie(config('session.cookie'), false);
    expect($cookie)->not->toBeNull();
    $test->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
}

function enrollTestAuthenticator(User $actor): string
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $actor->forceFill([
        'login_second_factor_enabled' => true,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $secret;
}

/** @param array<string, mixed>|null $context */
function confirmSensitiveAdminAction(TestCase $test, User $actor, string $purpose, ?int $targetId = null, ?array $context = null, string $password = 'password'): void
{
    $secret = enrollTestAuthenticator($actor);
    $test->withHeader('Origin', config('app.url'))->actingAs($actor, 'sanctum')->actingAs($actor, 'web');
    $response = $test->postJson('/api/admin/users/confirm-security', [
        'purpose' => $purpose,
        'target_id' => $targetId,
        'context' => $context,
        'password' => $password,
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($test, $response);
}

function confirmPersonalTeachingBackupRestore(TestCase $test, User $actor, int $backupId, string $password = 'password'): void
{
    $backup = PersonalTeachingBackup::query()->findOrFail($backupId);
    $context = app(PersonalTeachingBackupRecoveryService::class)->restoreContext($backup);

    confirmSensitiveAdminAction($test, $actor, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, $backupId, $context, $password);
}

function startAdminEmailLogin(TestCase $test, User $user): string
{
    $response = $test->postJson('/api/admin/password_unknown_step_school', ['data' => [
        'step' => 'PASSWORD_UNKNOWN_SELECT_SCHOOL',
        'email' => $user->email,
        'school_id' => $user->school_id,
    ]])->assertOk()->assertJsonPath('step', 'PASSWORD_UNKNOWN_ENTER_TOKEN');
    carryAdminSessionCookie($test, $response);

    return lastAdminEmailCode();
}

function verifyRestaurantLookup(TestCase $test, array $payload): TestResponse
{
    $test->withHeader('Origin', config('app.url'));
    $response = $test->postJson('/api/homepage/restaurant/check_email', $payload);
    if ($response->status() !== 200 || $response->json('status') !== 'VERIFY_EMAIL') {
        return $response;
    }

    $response->assertJsonMissingPath('matched_users')->assertJsonMissingPath('registration_source');
    carryAdminSessionCookie($test, $response);
    $payload['data']['code'] = lastAdminEmailCode();
    $response = $test->postJson('/api/homepage/restaurant/check_email', $payload);
    carryAdminSessionCookie($test, $response);

    return $response;
}

function verifiedRestaurantPost(TestCase $test, string $url, array $payload): TestResponse
{
    $response = $test->withHeader('Origin', config('app.url'))->withSession([
        'restaurant.verified_lookup' => [
            'school_id' => (int) $payload['data']['school_id'],
            'email' => strtolower(trim($payload['data']['email'])),
            'expires_at' => now()->addMinutes(15)->timestamp,
        ],
    ])->postJson($url, $payload);
    if ($response->getCookie(config('session.cookie'), false) !== null) {
        carryAdminSessionCookie($test, $response);
    }

    return $response;
}

/**
 * Enable a licensed module explicitly for feature tests exercising its routes.
 */
function enableSchoolToolModuleForTests(School $school, string $module): void
{
    SchoolTool::query()->updateOrCreate(
        ['school_id' => $school->id],
        [
            "{$module}_visible_admin" => true,
            "{$module}_visible_user" => true,
        ],
    );
}

function confirmImpersonationMfaForTests(User $actor): void
{
    $actor->forceFill([
        'is_active' => true,
        'login_second_factor_enabled' => true,
        'two_factor_secret' => encrypt(Str::random(32)),
        'two_factor_confirmed_at' => now(),
    ])->save();
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $actor);
}

/**
 * Attach an active legacy school licence for route-level feature tests.
 */
function grantSchoolToolLicenceForTests(School $school, string $licenceName): void
{
    $licence = moduleLicenceForTests($licenceName);

    $school->licences()->syncWithoutDetaching([
        $licence->id => ['valid_until' => now()->addYear()->toDateString()],
    ]);
}

function moduleLicenceForTests(string $moduleKey, array $attributes = []): Licence
{
    $binding = LicenceModule::query()->find($moduleKey);
    if ($binding) {
        return $binding->licence;
    }

    $licence = Licence::query()->create([
        'name' => $moduleKey,
        'long_name' => $moduleKey,
        'is_selectable' => true,
        ...$attributes,
    ]);
    $licence->moduleBinding()->create(['module_key' => $moduleKey]);

    return $licence;
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

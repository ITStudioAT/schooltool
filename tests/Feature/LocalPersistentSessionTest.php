<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    $this->sessionDirectory = storage_path('framework/testing/local-session-'.Str::uuid());
    File::ensureDirectoryExists($this->sessionDirectory);
    config([
        'session.driver' => 'file',
        'session.files' => $this->sessionDirectory,
        'session.lifetime' => 120,
        'spa.local_persistent_session' => true,
    ]);
    $this->withServerVariables(['SERVER_ADDR' => '127.0.0.1', 'REMOTE_ADDR' => '127.0.0.1'])
        ->withHeader('Origin', config('app.url'));
    $this->freezeSecond();
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $this->account = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id])
        ->assignRole(Role::findOrCreate('studentstimetables_moderator', 'web'));
});

afterEach(function (): void {
    foreach (File::files($this->sessionDirectory) as $file) {
        File::delete($file->getPathname());
    }
    rmdir($this->sessionDirectory);
});

function signInForLocalSessionTest(TestCase $test, User $account): TestResponse
{
    $secret = enrollTestAuthenticator($account);
    $challenge = $test->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $account->email,
        'password' => 'password',
        'school' => ['id' => $account->school_id],
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
    carryAdminSessionCookie($test, $challenge);
    $test->assertGuest('web');

    $login = $test->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
    carryAdminSessionCookie($test, $login);
    Auth::forgetGuards();

    return $login;
}

it('keeps a confirmed loopback session past the normal idle and absolute limits and renews its cookie', function (): void {
    $login = signInForLocalSessionTest($this, $this->account);
    $cookieName = config('session.cookie');
    expect($login->getCookie($cookieName, false)?->getExpiresTime())->toBe(now()->addDays(400)->timestamp);

    $this->travel(8)->days();
    $response = $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
    $this->assertAuthenticatedAs($this->account, 'web');
    expect($response->getCookie($cookieName, false)?->getExpiresTime())->toBe(now()->addDays(400)->timestamp);
    carryAdminSessionCookie($this, $response);
    Auth::forgetGuards();
    $this->postJson('/api/admin/users/save_password', [
        'password' => 'Fresh-local-test-password-25',
        'password_repeat' => 'Fresh-local-test-password-25',
    ])->assertStatus(428);

    $this->postJson('/api/admin/execute_logout')->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
});

it('still revokes a persistent local session when the account authentication changes', function (): void {
    signInForLocalSessionTest($this, $this->account);
    $this->travel(8)->days();
    $this->account->forceFill(['auth_session_version' => (string) Str::uuid()])->save();
    $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
});

it('uses the ordinary expiry when a session leaves the opted-in loopback preview', function (string $boundary): void {
    signInForLocalSessionTest($this, $this->account);
    $previousEnvironment = app()->environment();

    match ($boundary) {
        'opt-out' => config(['spa.local_persistent_session' => false]),
        'public listener' => $this->withServerVariables(['SERVER_ADDR' => '0.0.0.0', 'REMOTE_ADDR' => '127.0.0.1']),
        'proxy' => $this->withHeader('X-Forwarded-For', '192.0.2.1'),
        'production', 'staging' => app()->instance('env', $boundary),
    };

    try {
        $this->travel(30)->minutes();
        $response = $this->getJson('/api/admin/navigation/profile_menu')->assertUnauthorized();
        expect($response->getCookie(config('session.cookie'), false)?->getExpiresTime())->toBe(now()->addMinutes(120)->timestamp);
    } finally {
        app()->instance('env', $previousEnvironment);
    }
})->with(['opt-out', 'public listener', 'proxy', 'production', 'staging']);

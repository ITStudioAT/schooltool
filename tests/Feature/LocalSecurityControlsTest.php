<?php

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\UploadMalwareScanner;
use App\Services\UserAuthenticator;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process as NativeProcess;

uses(RefreshDatabase::class);

it('assigns the password limits to the account resolved by the school database', function (): void {
    $account = User::factory()->create(['email' => 'example.member@example.test']);
    $request = fn (string $address): Request => Request::create('/api/homepage/login_step_password', 'POST', [
        'email' => $address,
        'school_id' => $account->school_id,
    ]);
    $limiter = app(RateLimiter::class)->limiter('account-password');

    expect(array_column($limiter($request('Example.Member@example.test')), 'key'))
        ->toBe(['account-password-short:user:'.$account->id, 'account-password-long:user:'.$account->id]);
});

it('keeps the public code quota of another browser available', function (): void {
    $user = User::factory()->create();
    $codes = app(AdminEmailCodes::class);
    $purpose = AdminEmailCodePurpose::TeachingStudentLogin;
    for ($index = 0; $index < 5; $index++) {
        $codes->issue($user, $purpose, $user->email, 'test browser one');
    }

    expect(fn () => $codes->issue($user, $purpose, $user->email, 'test browser one'))
        ->toThrow(HttpException::class, 'Bitte warten Sie, bevor Sie einen neuen Code anfordern.');
    $code = $codes->issue($user, $purpose, $user->email, 'test browser two');
    expect($codes->verify($user, $purpose, $user->email, $code, 'test browser two'))->toBeTrue();
});

it('consumes personal authenticator proof once per factor', function (): void {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('synthetic secret'),
        'two_factor_confirmed_at' => now(),
    ]);
    $provider = Mockery::mock(TwoFactorAuthenticationProvider::class);
    $provider->shouldReceive('verify')->with('synthetic secret', '123456')->andReturnTrue();
    $authenticator = new UserAuthenticator($provider);

    expect($authenticator->verify($user, '123456'))->toBeTrue()
        ->and($authenticator->verify($user, '123456'))->toBeFalse();
});

it('only accepts an upload when the configured scanner reports it clean', function (int $exitCode, ?string $exception): void {
    config(['schooltool.upload_scanner' => 'synthetic-scanner']);
    Process::fake(['*' => Process::result(exitCode: $exitCode)]);
    $file = tempnam(sys_get_temp_dir(), 'schooltool-scan-test-');
    file_put_contents($file, 'Synthetic upload fixture');
    try {
        $scan = fn () => app(UploadMalwareScanner::class)->assertClean($file);
        if ($exception === null) {
            $scan();
        } else {
            expect($scan)->toThrow($exception);
        }
        Process::assertRanTimes(fn ($process): bool => in_array('synthetic-scanner', (array) $process->command, true));
    } finally {
        unlink($file);
    }
})->with([[0, null], [1, ValidationException::class], [2, HttpException::class]]);

it('requires secure cookies and encrypted session storage in production', function (): void {
    $process = new NativeProcess([PHP_BINARY, '-r', <<<'PHP'
require 'vendor/autoload.php';
new Illuminate\Foundation\Application(getcwd());
$config = require 'config/session.php';
echo json_encode([$config['secure'], $config['encrypt']], JSON_THROW_ON_ERROR);
PHP], base_path(), ['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_ENCRYPT' => 'false']);

    expect($process->mustRun()->getOutput())->toBe('[true,true]');
});

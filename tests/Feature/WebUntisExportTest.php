<?php

use App\Http\Middleware\EnforceImpersonationSession;
use App\Models\User;
use App\Services\WebUntisExportService;
use Illuminate\Support\Facades\Storage;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

function signInForLocalWebUntisExport(TestCase $test, bool $isAdmin = true, bool $isImpersonating = false): void
{
    $account = Mockery::mock(User::class)->makePartial();
    $account->forceFill(['id' => 101, 'school_id' => 202, 'email' => 'example@example.test']);
    $account->shouldReceive('hasAdminShellAccess')->andReturnTrue();
    $account->shouldReceive('hasAnyRole')->andReturn($isAdmin);
    $test->actingAs($account, 'web');
    $test->withSession(['_token' => 'synthetic-request-token']);
    $test->withHeader('X-CSRF-TOKEN', 'synthetic-request-token');
    $impersonation = Mockery::mock(ImpersonateManager::class);
    $impersonation->shouldReceive('isImpersonating')->andReturn($isImpersonating);
    app()->instance(ImpersonateManager::class, $impersonation);
}

it('requires a signed-in web session', function () {
    $this->postJson('http://localhost/admin/verwaltung/webuntis-export')->assertUnauthorized();
});

it('never runs outside the local environment or for a non-local request', function (
    string $environment, string $address, string $host, bool $forwarded = false,
) {
    $this->app->instance('env', $environment);
    signInForLocalWebUntisExport($this);
    $this->mock(WebUntisExportService::class)->shouldNotReceive('run');

    if ($forwarded) {
        $this->withHeader('X-Forwarded-For', '127.0.0.1');
    }
    $this->withServerVariables(['REMOTE_ADDR' => $address])
        ->postJson("http://{$host}/admin/verwaltung/webuntis-export")
        ->assertNotFound();
})->with([
    ['testing', '127.0.0.1', 'localhost'],
    ['local', '192.0.2.2', 'localhost'],
    ['local', '127.0.0.1', 'example.test'],
    ['local', '127.0.0.1', 'localhost', true],
]);

it('rejects disallowed roles, impersonation, and accounts without the local binding', function (
    bool $isAdmin, bool $isImpersonating,
) {
    $this->app->instance('env', 'local');
    $this->withoutMiddleware(EnforceImpersonationSession::class);
    signInForLocalWebUntisExport($this, $isAdmin, $isImpersonating);
    $export = $this->mock(WebUntisExportService::class);
    if ($isAdmin && ! $isImpersonating) {
        $export->shouldReceive('allows')->once()->with(101, 202, 'example@example.test')->andReturnFalse();
    } else {
        $export->shouldNotReceive('allows');
    }
    $export->shouldNotReceive('run');

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->postJson('http://localhost/admin/verwaltung/webuntis-export')
        ->assertForbidden();
})->with([[false, false], [true, true], [true, false]]);

it('returns the current CSV with the archive status and keeps the response private', function (bool $archived, string $archiveStatus) {
    $this->app->instance('env', 'local');
    signInForLocalWebUntisExport($this);
    $csv = "Name;Status\nBeispiel;offen\n";
    $export = $this->mock(WebUntisExportService::class);
    $export->shouldReceive('allows')->once()->with(101, 202, 'example@example.test')->andReturnTrue();
    $export->shouldReceive('run')->once()->andReturn(['csv' => $csv, 'archived' => $archived]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '::1'])
        ->postJson('http://localhost:8000/admin/verwaltung/webuntis-export')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="webuntis-fehlzeiten.csv"')
        ->assertHeader('X-WebUntis-Archive', $archiveStatus)
        ->assertContent($csv);

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
})->with([[true, 'saved'], [false, 'unconfirmed']]);

it('does not accept an unbound identity or a changed school context', function () {
    $files = Storage::fake('local');
    $export = Mockery::mock(WebUntisExportService::class)
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $export->shouldReceive('installationDirectory')->andReturn($files->path(''));

    expect($export->allows(101, 202, 'example@example.test'))->toBeFalse();

    $files->put('account.sha256', hash('sha256', "schooltool-local-webuntis-v1\n101\n202\nexample@example.test"));

    expect($export->allows(101, 202, 'example@example.test'))->toBeTrue()
        ->and($export->allows(102, 202, 'another@example.test'))->toBeFalse()
        ->and($export->allows(101, 203, 'example@example.test'))->toBeFalse();
});

it('rejects a second export before starting another process', function () {
    $files = Storage::fake('local');
    $export = Mockery::mock(WebUntisExportService::class)
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $export->shouldReceive('installationDirectory')->andReturn($files->path(''));

    $lock = fopen($files->path('export.lock'), 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();

    try {
        $export->run();
        $this->fail('A locked export must not run.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(409);
    } finally {
        fclose($lock);
    }
});

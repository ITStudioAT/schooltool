<?php

use App\Http\Middleware\EnforceImpersonationSession;
use App\Models\User;
use App\Services\LocalOutlookPilot;
use Lab404\Impersonate\Services\ImpersonateManager;
use Tests\TestCase;

function signInForOutlookPilot(TestCase $test, bool $isAdmin = true, bool $impersonating = false): User
{
    $account = Mockery::mock(User::class)->makePartial();
    $account->forceFill(['id' => 130, 'school_id' => 40, 'email' => 'sample@example.test']);
    $account->shouldReceive('hasAdminShellAccess')->andReturnTrue();
    $account->shouldReceive('hasAnyRole')->andReturn($isAdmin);
    $test->actingAs($account, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    app()->instance('env', 'local');
    $impersonation = Mockery::mock(ImpersonateManager::class);
    $impersonation->shouldReceive('isImpersonating')->andReturn($impersonating);
    app()->instance(ImpersonateManager::class, $impersonation);
    $test->withSession(['_token' => 'synthetic-request-token']);
    $test->withHeader('X-CSRF-TOKEN', 'synthetic-request-token');

    return $account;
}

it('saves up to three school mailboxes against the authenticated user', function () {
    $account = signInForOutlookPilot($this);
    $addresses = ['example@cdgym.at', null, 'example@bildung.gv.at'];
    $this->mock(LocalOutlookPilot::class)->shouldReceive('save')->once()->with($account, $addresses)->andReturn($addresses);

    $this->putJson('http://localhost:8000/admin/verwaltung/outlook', [
        'accounts' => ['EXAMPLE@CDGYM.AT', null, 'example@bildung.gv.at'],
    ])->assertOk()->assertJsonPath('accounts', $addresses);
});

it('rejects excess slots, duplicate mailboxes and other domains', function (array $accounts, string $field) {
    signInForOutlookPilot($this);
    $this->mock(LocalOutlookPilot::class)->shouldNotReceive('save');

    $this->putJson('http://localhost:8000/admin/verwaltung/outlook', ['accounts' => $accounts])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['a@cdgym.at', 'b@cdgym.at', 'c@cdgym.at', 'd@cdgym.at'], 'accounts'],
    [['sample@cdgym.at', 'SAMPLE@cdgym.at'], 'accounts.1'],
    [['sample@cdgym.at.example.test'], 'accounts.0'],
]);

it('starts the requested mailbox operation for the authenticated user and returns an uncached response', function () {
    $account = signInForOutlookPilot($this);
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldReceive('run')->once()->with($account, 1, 'connect')->andReturn(['status' => 'opened']);
    $outlook->shouldReceive('run')->once()->with($account, 2, 'subjects')->andReturn([
        'status' => 'ready', 'subjects' => ['Synthetic subject'],
    ]);

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/connect')
        ->assertOk()->assertJsonPath('status', 'opened');
    $response = $this->postJson('http://localhost:8000/admin/verwaltung/outlook/2/subjects')
        ->assertOk()->assertExactJson(['status' => 'ready', 'subjects' => ['Synthetic subject']]);

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('returns each saved mailbox result from a single authorized request', function () {
    $account = signInForOutlookPilot($this);
    $results = [
        ['slot' => 1, 'status' => 'ready', 'subjects' => ['Synthetic subject']],
        ['slot' => 3, 'status' => 'login_required'],
    ];
    $this->mock(LocalOutlookPilot::class)->shouldReceive('subjectsForAll')->once()->with($account)->andReturn($results);

    $response = $this->postJson('http://localhost:8000/admin/verwaltung/outlook/subjects');
    $response->assertOk()->assertExactJson(['results' => $results]);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('rejects users without administration permission and impersonated sessions', function (bool $isAdmin, bool $impersonating) {
    $this->withoutMiddleware(EnforceImpersonationSession::class);
    signInForOutlookPilot($this, $isAdmin, $impersonating);
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldNotReceive('run');
    $outlook->shouldNotReceive('subjectsForAll');

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects')->assertForbidden();
    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/subjects')->assertForbidden();
})->with([[false, false], [true, true]]);

it('rejects forwarded and production requests', function () {
    signInForOutlookPilot($this);
    $this->mock(LocalOutlookPilot::class)->shouldNotReceive('run');

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects', [], ['X-Forwarded-For' => '127.0.0.1'])
        ->assertNotFound();

    app()->instance('env', 'production');
    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects')->assertNotFound();
});

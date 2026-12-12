<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

uses(TestCase::class);

test('app service provider registration does not depend on debugbar', function () {
    $provider = new AppServiceProvider(app());
    $provider->register();

    expect(app()->getProvider(AppServiceProvider::class))->toBeInstanceOf(AppServiceProvider::class)
        ->and(config('app.aliases'))->not->toHaveKey('Debugbar');
});

test('app service provider forces https in production', function () {
    config([
        'app.env' => 'production',
        'app.url' => 'http://example.test',
    ]);

    URL::forceScheme('http');

    $provider = new AppServiceProvider(app());
    $provider->boot();

    expect(URL::to('/status'))->toStartWith('https://');
});

test('app service provider registers rate limiters', function () {
    config([
        'app.env' => 'testing',
        'spa.api_throttle' => 120,
        'spa.web_throttle' => 80,
        'spa.global_throttle' => 1000,
    ]);

    $provider = new AppServiceProvider(app());
    $provider->boot();

    $apiLimiter = RateLimiter::limiter('api');
    $webLimiter = RateLimiter::limiter('web');
    $globalLimiter = RateLimiter::limiter('global');
    $authenticationLimiter = RateLimiter::limiter('authentication');
    $sepaFlowLimiter = RateLimiter::limiter('sepa-flow');

    $user = User::factory()->make(['id' => 123]);
    $requestWithUser = Request::create('/api/test');
    $requestWithUser->setUserResolver(fn () => $user);

    $apiLimit = $apiLimiter($requestWithUser);
    $webLimit = $webLimiter($requestWithUser);

    expect($apiLimit->maxAttempts)->toBe(120)
        ->and($apiLimit->key)->toBe($user->id)
        ->and($webLimit->maxAttempts)->toBe(80)
        ->and($webLimit->key)->toBe($user->id);

    $requestWithIp = Request::create('/web/test');
    $requestWithIp->server->set('REMOTE_ADDR', '127.0.0.1');
    $requestWithIp->setUserResolver(fn () => null);

    $apiIpLimit = $apiLimiter($requestWithIp);
    $globalLimit = $globalLimiter($requestWithIp);

    $authenticationRequest = Request::create('/api/admin/login_step_email', 'POST', [
        'data' => ['email' => 'User@Example.Test'],
    ]);
    $authenticationRequest->server->set('REMOTE_ADDR', '127.0.0.1');
    $authenticationLimits = $authenticationLimiter($authenticationRequest);
    $authenticationRequest->setLaravelSession(app('session.store'));
    $browserAuthenticationLimits = $authenticationLimiter($authenticationRequest);
    $flowUuid = 'c59a0bcb-bf68-4f69-be03-de2eb074d03f';
    $sepaRequest = Request::create('/api/homepage/restaurant/sepa/store', 'POST', [
        'data' => ['flow_uuid' => $flowUuid],
    ]);
    $sepaRequest->server->set('REMOTE_ADDR', '127.0.0.1');
    $sepaLimits = $sepaFlowLimiter($sepaRequest);
    $sepaRequest->server->set('REMOTE_ADDR', '192.0.2.21');
    $sepaLimitsFromAnotherIp = $sepaFlowLimiter($sepaRequest);
    $invalidSepaRequest = Request::create('/api/homepage/restaurant/sepa/store', 'POST', ['data' => ['flow_uuid' => 'not-a-uuid']]);

    expect($apiIpLimit->key)->toBe('127.0.0.1')
        ->and($globalLimit->maxAttempts)->toBe(1000)
        ->and($globalLimit->key)->toBe('127.0.0.1')
        ->and($authenticationLimits)->toHaveCount(2)
        ->and($authenticationLimits[0]->maxAttempts)->toBe(240)
        ->and($authenticationLimits[0]->key)->toBe('authentication-endpoint-ip:api/admin/login_step_email|127.0.0.1')
        ->and($authenticationLimits[1]->maxAttempts)->toBe(10)
        ->and($authenticationLimits[1]->key)->toBe('authentication:api/admin/login_step_email|user@example.test|127.0.0.1')
        ->and($browserAuthenticationLimits)->toHaveCount(3)
        ->and($browserAuthenticationLimits[2]->maxAttempts)->toBe(20)
        ->and($browserAuthenticationLimits[2]->key)->toBe('authentication-browser:'.hash('sha256', $authenticationRequest->session()->getId()))
        ->and($sepaLimits[0]->maxAttempts)->toBe(10)
        ->and($sepaLimits[0]->key)->toContain($flowUuid)
        ->and($sepaLimits[1]->maxAttempts)->toBe(30)
        ->and($sepaLimits[2]->maxAttempts)->toBe(12)
        ->and($sepaLimitsFromAnotherIp[2]->key)->toBe($sepaLimits[2]->key)
        ->and($sepaFlowLimiter($invalidSepaRequest))->toHaveCount(2);
});

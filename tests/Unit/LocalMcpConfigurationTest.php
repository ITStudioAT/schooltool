<?php

use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\ClientManager;
use Laravel\Mcp\Exceptions\ClientException;
use Tests\TestCase;

uses(TestCase::class);

it('leaves Laravel MCP vendor example clients unregistered', function (string $name): void {
    Http::fake();
    Http::preventStrayRequests();

    expect(config('mcp.clients'))->toBe([])
        ->and(fn () => app(ClientManager::class)->client($name))->toThrow(ClientException::class, 'has not been registered');
    Http::assertNothingSent();
})->with(['github', 'linear', 'playwright']);

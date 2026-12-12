<?php

use App\ABA\Services\FetchSourceContent;
use App\Support\RemoteUrlGuard;
use Illuminate\Support\Facades\Http;

it('skips an external source without HTTPS before resolving its host', function (): void {
    $this->mock(RemoteUrlGuard::class)->shouldNotReceive('resolve');
    Http::fake();

    $result = app(FetchSourceContent::class)->fetch([
        'source_id' => 'synthetic', 'url' => 'http://fixture.example/source', 'enabled' => true, 'fetch_strategy' => 'html',
    ]);

    expect($result['skipped'])->toBeTrue()
        ->and($result['content'])->toBeNull();
    Http::assertNothingSent();
});

it('only processes uncompressed external source responses', function (?string $encoding, bool $accepted): void {
    $url = 'https://fixture.example/source';
    $this->mock(RemoteUrlGuard::class)->shouldReceive('resolve')->once()->with($url)
        ->andReturn(['url' => $url, 'host' => 'fixture.example', 'port' => 443, 'ip' => '192.0.2.1']);
    Http::preventStrayRequests();
    Http::fake([$url => Http::response('Synthetic source', 200, $encoding === null ? [] : ['Content-Encoding' => $encoding])]);

    $result = app(FetchSourceContent::class)->fetch([
        'source_id' => 'synthetic', 'url' => $url, 'enabled' => true, 'fetch_strategy' => 'html',
    ]);

    expect($result['skipped'])->toBe(! $accepted)
        ->and($result['content'])->toBe($accepted ? 'Synthetic source' : null);
    Http::assertSent(fn ($request): bool => $request->hasHeader('Accept-Encoding', 'identity'));
})->with([[null, true], ['identity', true], ['gzip', false]]);

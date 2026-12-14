<?php

use App\Models\RestaurantIngredientIcon;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Psr\Log\LoggerInterface;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('sends an enforced nonce policy and HSTS on Schooltool application shells', function (string $path) {
    $response = $this->get('https://localhost'.$path)->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain("frame-ancestors 'self'", "form-action 'self'", "script-src 'self'", 'report-uri /api/security/csp-report', 'report-to schooltool-csp');
    preg_match("/'nonce-([^']+)'/", $policy, $match);
    expect($match[1] ?? '')->not->toBeEmpty();
    preg_match_all('/<script\b[^>]*>/', $response->getContent(), $tags);
    expect($tags[0])->not->toBeEmpty();
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain('nonce="'.$match[1].'"');
    }

    $response->assertSee('Schooltool wird geladen')
        ->assertSee('Schooltool konnte diese Seite nicht vollständig laden.')
        ->assertSee('Seite neu laden');

    expect($response->getCookie(config('session.cookie'), false)->getDomain())->toBeNull();
})->with(['/', '/admin/login', '/admin/unknown_password', '/homepage/restaurant', '/student', '/students-timetables', '/multiple-choice']);

it('gives the authenticated administration shell a fresh nonce and also enforces CSP on the application shell', function () {
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole(Role::findOrCreate('teacher', 'web'));
    $this->actingAs($user, 'web');

    $first = $this->get('/admin/profile')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
    $second = $this->get('/admin/profile')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
    $firstPolicy = $first->headers->get('Content-Security-Policy');
    $secondPolicy = $second->headers->get('Content-Security-Policy');

    preg_match("/'nonce-([^']+)'/", $firstPolicy, $firstMatch);
    preg_match("/'nonce-([^']+)'/", $secondPolicy, $secondMatch);
    expect($firstMatch[1] ?? '')->not->toBeEmpty();
    expect($secondMatch[1] ?? '')->not->toBeEmpty()->not->toBe($firstMatch[1]);
    $first->assertSee('nonce="'.$firstMatch[1].'"', false);
    $second->assertSee('nonce="'.$secondMatch[1].'"', false);

    $app = $this->get('/application')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
    expect($app->headers->get('Content-Security-Policy'))->toContain("script-src 'self' 'nonce-");
});

it('issues no HSTS header on plain HTTP', function () {
    $this->get('http://localhost/')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
});

it('generates production links from the configured application origin', function () {
    config(['app.env' => 'production', 'app.url' => 'https://canonical.example']);
    URL::setRequest(Request::create('https://incoming.example/'));

    (new AppServiceProvider(app()))->boot();

    expect(URL::route('security.csp-report'))->toBe('https://canonical.example/api/security/csp-report');
});

it('overrides public caching for authenticated pages and file responses', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $disk->put('private-cache-fixture.csv', "name\nSynthetic fixture");
    Route::get('/authenticated-binary-fixture', fn () => response()->download($disk->path('private-cache-fixture.csv'), 'sample.csv', [
        'Cache-Control' => 'public, max-age=600',
        'Expires' => 'Wed, 01 Jan 2030 00:00:00 GMT',
        'CDN-Cache-Control' => 'public, max-age=600',
        'Surrogate-Control' => 'max-age=600',
    ]))->middleware('auth:sanctum');
    Route::get('/authenticated-stream-fixture', fn () => response()->streamDownload(static fn () => print 'Synthetic fixture', 'stream.txt', [
        'Cache-Control' => 'private, no-store, s-maxage=600',
    ]))->middleware(Authenticate::class.':web');

    $this->getJson('/authenticated-binary-fixture')->assertUnauthorized();
    $user = User::factory()->create(['is_active' => true]);
    $this->actingAs($user, 'web');

    $file = $this->get('/authenticated-binary-fixture')->assertOk()->assertDownload('sample.csv')
        ->assertHeaderMissing('Expires')->assertHeaderMissing('CDN-Cache-Control')->assertHeaderMissing('Surrogate-Control');
    $stream = $this->get('/authenticated-stream-fixture')->assertOk()->assertDownload('stream.txt');
    $head = $this->call('HEAD', '/authenticated-binary-fixture')->assertOk();
    Route::get('/authenticated-html-fixture', fn () => response('<main>Synthetic fixture</main>', 200, [
        'Cache-Control' => 'public, max-age=600',
        'CDN-Cache-Control' => 'public, max-age=600',
    ]))->middleware(Authenticate::class.':web');
    $html = $this->get('/authenticated-html-fixture')->assertOk()->assertHeaderMissing('CDN-Cache-Control');
    foreach ([$file, $stream, $head, $html] as $response) {
        $response->assertHeader('Cache-Control', 'max-age=0, no-store, private');
    }
});

it('preserves established private no-store headers on authenticated downloads and removes shared cache overrides', function () {
    Route::get('/private-stream-fixture', fn () => response()->streamDownload(static fn () => print 'Synthetic fixture', 'stream.txt', [
        'Cache-Control' => 'no-store, private',
        'Expires' => 'Wed, 01 Jan 2030 00:00:00 GMT',
        'CDN-Cache-Control' => 'public, max-age=600',
        'Surrogate-Control' => 'max-age=600',
    ]))->middleware(Authenticate::class.':web');

    $this->actingAs(User::factory()->create(['is_active' => true]), 'web');
    $this->get('/private-stream-fixture')->assertOk()->assertDownload('stream.txt')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('Expires')->assertHeaderMissing('CDN-Cache-Control')->assertHeaderMissing('Surrogate-Control');
});

it('leaves explicit public asset caching available to guests and signed-in browsers', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $disk->put('public-cache-fixture.txt', 'Synthetic public asset');
    Route::get('/public-binary-fixture', fn () => response()->file($disk->path('public-cache-fixture.txt'), [
        'Cache-Control' => 'public, max-age=300',
    ]));

    $guest = $this->get('/public-binary-fixture')->assertOk();
    $this->actingAs(User::factory()->create(['is_active' => true]), 'web');
    $signedIn = $this->get('/public-binary-fixture')->assertOk();
    foreach ([$guest, $signedIn] as $response) {
        expect($response->headers->get('Cache-Control'))->toContain('public', 'max-age=300')->not->toContain('no-store', 'private');
    }
});

it('advertises telemetry for HTML still in report-only mode and enforces a script policy for the health page', function () {
    Route::get('/legacy-csp-fixture', fn () => response('<main>Legacy page</main>'));
    $legacy = $this->get('https://localhost/legacy-csp-fixture')->assertOk()
        ->assertHeader('Reporting-Endpoints', 'schooltool-csp="https://localhost/api/security/csp-report"');
    expect($legacy->headers->get('Content-Security-Policy-Report-Only'))
        ->toContain("script-src 'self'", 'report-uri /api/security/csp-report', 'report-to schooltool-csp');
    expect($legacy->headers->get('Content-Security-Policy'))->not->toContain('script-src');

    $health = $this->get('/up')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
    expect($health->headers->get('Content-Security-Policy'))->toContain("script-src 'self' 'nonce-");
});

it('accepts both browser report formats, records only categories and suppresses duplicate events', function () {
    $logger = Mockery::mock(LoggerInterface::class);
    Log::shouldReceive('channel')->twice()->with('csp')->andReturn($logger);
    $logger->shouldReceive('notice')->once()->with('Browser security policy violation.', [
        'surface' => 'admin',
        'directive' => 'script-src-elem',
        'blocked_type' => 'network',
        'disposition' => 'report',
    ]);
    $logger->shouldReceive('notice')->once()->with('Browser security policy violation.', [
        'surface' => 'teaching',
        'directive' => 'script-src',
        'blocked_type' => 'inline',
        'disposition' => 'enforce',
    ]);

    $document = 'https://localhost/admin/profile?private=excluded';
    $blocked = 'https://scripts.example.test/private?token=excluded';
    $legacy = json_encode(['csp-report' => [
        'document-uri' => $document, 'effective-directive' => 'script-src-elem', 'blocked-uri' => $blocked,
        'disposition' => 'report', 'script-sample' => 'must never be stored', 'referrer' => $document,
    ]], JSON_THROW_ON_ERROR);
    $modern = json_encode([[
        'type' => 'csp-violation', 'url' => $document,
        'body' => ['effectiveDirective' => 'script-src-elem', 'blockedURL' => $blocked, 'disposition' => 'report'],
    ], [
        'type' => 'csp-violation',
        'body' => [
            'documentURL' => 'https://localhost/teaching/entry-notifications/50/confirm?signature=excluded',
            'effectiveDirective' => 'script-src', 'blockedURL' => 'inline', 'disposition' => 'enforce',
        ],
    ]], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/security/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $legacy)
        ->assertNoContent()->assertHeaderMissing('Set-Cookie');
    $this->call('POST', '/api/security/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], $modern)
        ->assertNoContent()->assertHeaderMissing('Set-Cookie');
});

it('bounds anonymous telemetry body size and requests per network address', function () {
    Log::shouldReceive('channel')->with('csp')->never();
    $uri = '/api/security/csp-report';
    $headers = ['CONTENT_TYPE' => 'application/reports+json', 'REMOTE_ADDR' => '192.0.2.10'];
    $this->postJson($uri, ['type' => 'invalid'])->assertStatus(415);
    $this->call('POST', $uri, [], [], [], $headers, str_repeat(' ', 16_385))->assertStatus(413);

    for ($attempt = 0; $attempt < 19; $attempt++) {
        $this->call('POST', $uri, [], [], [], $headers, '[]')->assertNoContent();
    }

    $this->call('POST', $uri, [], [], [], $headers, '[]')->assertTooManyRequests();
});

it('serves an ingredient SVG only through a sandboxed image response', function () {
    Storage::fake('local');
    Storage::fake('public');
    $path = 'restaurant/ingredient-icons/sample.svg';
    Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"><title>Sample</title></svg>');
    $icon = RestaurantIngredientIcon::factory()->create(['image_path' => $path]);

    $response = $this->get($icon->imageUrl())->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    expect($response->headers->get('Cache-Control'))->toContain('public', 'max-age=300')->not->toContain('no-store');
    Storage::disk('public')->assertMissing($path);
});

it('moves the existing public ingredient SVG bytes to private storage', function () {
    Storage::fake('local');
    Storage::fake('public');
    $path = 'restaurant/ingredient-icons/existing.svg';
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><title>Existing icon</title></svg>';
    Storage::disk('public')->put($path, $svg);
    Storage::disk('public')->put('restaurant/foods/menu.png', 'unrelated asset');

    $migration = require database_path('migrations/2026_12_10_000002_move_restaurant_ingredient_svg_files_out_of_public_storage.php');
    $migration->up();
    $migration->up();

    expect(Storage::disk('local')->get($path))->toBe($svg);
    Storage::disk('public')->assertMissing($path)->assertExists('restaurant/foods/menu.png');
});

<?php

use App\Models\RestaurantIngredientIcon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('sends an enforced nonce policy and HSTS on Schooltool application shells', function (string $path) {
    $response = $this->get('https://localhost'.$path)->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain("frame-ancestors 'self'", "script-src 'self'");
    preg_match("/'nonce-([^']+)'/", $policy, $match);
    expect($match[1] ?? '')->not->toBeEmpty();
    preg_match_all('/<script\b[^>]*>/', $response->getContent(), $tags);
    expect($tags[0])->not->toBeEmpty();
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain('nonce="'.$match[1].'"');
    }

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

it('serves an ingredient SVG only through a sandboxed image response', function () {
    Storage::fake('local');
    Storage::fake('public');
    $path = 'restaurant/ingredient-icons/sample.svg';
    Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"><title>Sample</title></svg>');
    $icon = RestaurantIngredientIcon::factory()->create(['image_path' => $path]);

    $this->get($icon->imageUrl())->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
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

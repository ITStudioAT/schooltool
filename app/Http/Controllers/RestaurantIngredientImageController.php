<?php

namespace App\Http\Controllers;

use App\Models\RestaurantIngredientIcon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RestaurantIngredientImageController extends Controller
{
    public function __invoke(RestaurantIngredientIcon $icon): StreamedResponse
    {
        $path = (string) $icon->image_path;
        abort_unless(preg_match('~\Arestaurant/(?:ingredient-icons|ingredient_icons)/[^/\\\\]+\.svg\z~i', $path), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, headers: [
            'Content-Type' => 'image/svg+xml',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}

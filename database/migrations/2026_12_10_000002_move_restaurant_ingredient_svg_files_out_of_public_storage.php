<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');

        foreach (['restaurant/ingredient-icons', 'restaurant/ingredient_icons'] as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                if (! str_ends_with(strtolower($path), '.svg')) {
                    continue;
                }

                $contents = $public->get($path);
                if ($contents === null || (! $private->exists($path) && ! $private->put($path, $contents))
                    || $private->get($path) !== $contents || ! $public->delete($path)) {
                    throw new RuntimeException('An ingredient icon could not be moved to private storage.');
                }
            }
        }
    }

    public function down(): void
    {
        // Keep SVG files private on rollback.
    }
};

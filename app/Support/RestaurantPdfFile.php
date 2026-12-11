<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

final class RestaurantPdfFile
{
    public static function write(string $name, Closure $render): string
    {
        $directory = storage_path('app/private/pdf/restaurant-internal');
        File::ensureDirectoryExists($directory, 0700);
        $path = $directory.DIRECTORY_SEPARATOR.substr($name, 0, min(strlen($name) - 4, 180)).'-'.Str::uuid().'.pdf';

        try {
            $render($path);
        } catch (Throwable $exception) {
            File::delete($path);

            throw $exception;
        }

        return $path;
    }

    public static function downloadName(string $path): string
    {
        return preg_replace('/-[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}(?=\.pdf\z)/', '', basename($path));
    }
}

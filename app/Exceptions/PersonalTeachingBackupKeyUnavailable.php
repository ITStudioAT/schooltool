<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

final class PersonalTeachingBackupKeyUnavailable extends RuntimeException implements ShouldntReport
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Der Schlüssel für persönliche Unterrichtssicherungen ist nicht verfügbar.'], 503);
    }
}

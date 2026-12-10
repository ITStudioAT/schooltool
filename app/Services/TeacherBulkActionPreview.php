<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;

final class TeacherBulkActionPreview
{
    public static function fingerprint(User $actor, string $operation, array $selection): string
    {
        return hash_hmac('sha256', json_encode([
            $operation,
            $actor->id,
            $actor->school_id,
            $selection,
        ], JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    public static function assertMatches(string $expected, string $submitted): void
    {
        abort_unless(hash_equals($expected, $submitted), 409, 'Die Auswahl hat sich geändert. Rufen Sie die Vorschau erneut auf.');
    }
}

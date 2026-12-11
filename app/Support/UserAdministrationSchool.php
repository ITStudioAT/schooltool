<?php

namespace App\Support;

use App\Models\School;
use App\Models\User;
use Illuminate\Http\Request;

final class UserAdministrationSchool
{
    public static function resolve(Request $request, User $actor, string $field = 'school_id'): int
    {
        $validated = $request->validate([$field => ['nullable', 'integer', 'min:1']]);
        $schoolId = (int) (data_get($validated, $field) ?? $actor->school_id);
        abort_unless($actor->hasAnyRole(['admin', 'super_admin']), 403);
        if ($schoolId === (int) $actor->school_id && $schoolId > 0) {
            return $schoolId;
        }

        abort_unless($actor->hasRole('super_admin'), 403, 'Sie können nur Ihre eigene Schule verwalten.');

        return (int) School::query()->findOrFail($schoolId)->getKey();
    }

    /** @return array{school_id?: int} */
    public static function context(User $actor, int $schoolId): array
    {
        return $schoolId === (int) $actor->school_id ? [] : ['school_id' => $schoolId];
    }
}

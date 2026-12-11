<?php

namespace App\Services\StudentsTimetables;

use App\Models\User;

final class QueuedImportAuthorization
{
    public const ROLES = ['super_admin', 'admin', 'studentstimetables_admin'];

    /** @return array{user_id: int, session_version: ?string}|null */
    public static function for(?User $user): ?array
    {
        return $user === null ? null : ['user_id' => (int) $user->id, 'session_version' => $user->auth_session_version];
    }

    public static function allows(?array $authorization, int $schoolId): bool
    {
        if ($authorization === null) {
            return false;
        }

        $user = User::query()->where('school_id', $schoolId)->find($authorization['user_id']);

        return $user !== null && ! $user->isExplicitlyInactive()
            && $user->auth_session_version === $authorization['session_version']
            && $user->hasAnyRole(self::ROLES);
    }
}

<?php

namespace App\Services\Teaching;

use App\Models\User;
use App\Services\AccessScopeService;

final class DatabaseLabPilot
{
    public function __construct(private readonly AccessScopeService $accessScopes) {}

    public function destinationFor(?User $user, bool $isImpersonating): ?string
    {
        $pilotAdminId = filter_var(config('schooltool.database_lab_pilot.admin_user_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($isImpersonating || $user === null || $pilotAdminId === false || (int) $user->getKey() !== $pilotAdminId
            || ! $user->hasAnyRole($this->accessScopes->roleNamesForScope('admin_or_super_admin_access'))) {
            return null;
        }

        $url = config('schooltool.database_lab_pilot.phpmyadmin_url');
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $url;
    }
}

<?php

namespace App\Policies;

use App\Models\TeachingBackup;
use App\Models\User;

class TeachingBackupPolicy
{
    public const DELETE_PERMISSION = 'teaching.backups.delete';

    public const RESTORE_PERMISSION = 'teaching.backups.restore';

    public function download(User $user, TeachingBackup $backup): bool
    {
        return $this->matchesScope($user, $backup) && $user->hasAnyRole(['admin', 'teaching_admin']);
    }

    public function delete(User $user, TeachingBackup $backup): bool
    {
        return $this->matchesScope($user, $backup) && $this->mayDelete($user);
    }

    public function restore(User $user, TeachingBackup $backup): bool
    {
        return $this->matchesScope($user, $backup) && $this->mayRestore($user);
    }

    public function mayDelete(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin'])
            || ($user->hasRole('teaching_admin') && $user->checkPermissionTo(self::DELETE_PERMISSION));
    }

    public function mayRestore(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin'])
            || ($user->hasRole('teaching_admin') && $user->checkPermissionTo(self::RESTORE_PERMISSION));
    }

    private function matchesScope(User $user, TeachingBackup $backup): bool
    {
        return $user->school_id !== null && $user->schoolyear_id !== null
            && (int) $backup->school_id === (int) $user->school_id
            && (int) $backup->schoolyear_id === (int) $user->schoolyear_id;
    }
}

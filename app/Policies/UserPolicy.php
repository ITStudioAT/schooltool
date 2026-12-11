<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'user']);
    }

    public function view(User $user, User $targetUser): bool
    {
        if ((int) $user->id === (int) $targetUser->id) {
            return true;
        }

        return $user->hasAnyRole(['admin', 'register_admin', 'teacher'])
            && (int) $user->school_id === (int) $targetUser->school_id;
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function update(User $user, User $targetUser, ?string $email = null): bool
    {
        return $this->canManage($user, $targetUser)
            && ($email === null || $email === $targetUser->email || ! $targetUser->hasRole('super_admin'));
    }

    public function updateTimetableLoginEmail(User $actor, User $target): bool
    {
        if (! $actor->school_id || (int) $actor->school_id !== (int) $target->school_id || $target->hasRole('super_admin')) {
            return false;
        }

        if ($actor->hasAnyRole(['admin', 'super_admin'])) {
            return $this->update($actor, $target);
        }

        return $actor->hasRole('studentstimetables_admin')
            && ! $target->requiresAuthenticator()
            && ! $target->hasAnyRole(['materials_moderator', 'tutoring_admin', 'aba_teacher', 'Director'])
            && ! $target->roles->contains(fn (Role $role): bool => $role->is_admin
                && ! in_array($role->name, ['teacher', 'studentstimetables_moderator'], true));
    }

    public function delete(User $user, User $targetUser): bool
    {
        return $user->isNot($targetUser)
            && ! $targetUser->hasRole('super_admin')
            && $this->canManage($user, $targetUser);
    }

    public function updateManagedAccount(User $actor, User $target, int $schoolId, ?string $email = null): bool
    {
        if ((int) $target->school_id !== $schoolId) {
            return false;
        }
        if (! $actor->hasRole('super_admin')) {
            return $this->update($actor, $target, $email);
        }

        return $email === null || $email === $target->email || ! $target->hasRole('super_admin');
    }

    public function deleteManagedAccount(User $actor, User $target, int $schoolId): bool
    {
        return $actor->isNot($target) && ! $target->hasRole('super_admin')
            && $this->updateManagedAccount($actor, $target, $schoolId);
    }

    private function canManage(User $user, User $targetUser): bool
    {
        if (! $user->hasAnyRole(['admin', 'super_admin'])) {
            return false;
        }

        if ((int) $user->school_id !== (int) $targetUser->school_id) {
            return false;
        }

        return ! $targetUser->hasRole('super_admin')
            || $user->hasRole('super_admin');
    }
}

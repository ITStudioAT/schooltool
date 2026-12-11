<?php

namespace App\Services;

use App\Models\Register;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RegisterUserService
{
    public function deleteRegisterUsers(int $school_id, int $register_id): int
    {
        return DB::transaction(function () use ($school_id, $register_id): int {
            $register = Register::where('school_id', $school_id)->lockForUpdate()->findOrFail($register_id);
            $users = $this->deletableUsers($register)->with('roles')->orderBy('id')->lockForUpdate()->get();

            foreach ($users as $user) {
                if ($user->roles->count() === 1) {
                    $user->delete();
                } else {
                    $user->removeRole('register_user');
                }
            }

            return $users->count();
        });
    }

    public function deletableUsers(Register $register): Builder
    {
        return User::query()->where('school_id', $register->school_id)
            ->where('register_id', $register->id)
            ->role('register_user')
            ->whereDoesntHave('registerDateBookings');
    }
}

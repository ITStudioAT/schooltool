<?php

namespace App\Services;

use App\Models\McAttempt;
use App\Models\User;
use App\Rules\PasswordHashLength;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CredentialRotationService
{
    public function replacePassword(User $user, string $password): void
    {
        Validator::validate(['password' => $password], ['password' => [new PasswordHashLength]]);

        DB::transaction(function () use ($user, $password): void {
            $user->forceFill([
                'password' => Hash::make($password),
                'auth_session_version' => (string) Str::uuid(),
                'remember_token' => null,
                'token_2fa' => null,
                'token_2fa_expires_at' => null,
                'token_2fa_2' => null,
                'token_2fa_2_expires_at' => null,
            ])->save();

            $user->tokens()->delete();

            McAttempt::query()->where('student_id', $user->id)
                ->whereNotNull('access_token_hash')
                ->where(fn ($query) => $query->whereNull('access_link_expires_at')->orWhere('access_link_expires_at', '>', now()))
                ->update(['access_link_expires_at' => now()]);
        });
    }
}

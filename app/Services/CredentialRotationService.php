<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CredentialRotationService
{
    public function replacePassword(User $user, string $password): void
    {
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
        });
    }
}

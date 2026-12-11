<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ModulePasswordChange
{
    private const SESSION_KEY = 'auth.initial_module_password';

    public function allowInitialPassword(User $user): void
    {
        if (blank($user->getAuthPassword())) {
            session()->put(self::SESSION_KEY, ['account' => $this->binding($user), 'expires_at' => now()->addMinutes(10)->timestamp]);
        }
    }

    public function change(User $user, string $nextPassword, ?string $currentPassword): void
    {
        DB::transaction(function () use ($user, $nextPassword, $currentPassword): void {
            $account = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless(! $account->isExplicitlyInactive() && $this->binding($account) === $this->binding($user),
                403, 'Bitte melden Sie sich erneut an.');
            $hash = $account->getAuthPassword();
            if (filled($hash)) {
                if ($currentPassword === null || ! Hash::check($currentPassword, $hash)) {
                    throw ValidationException::withMessages(['current_password' => 'Das aktuelle Kennwort ist erforderlich und muss übereinstimmen.']);
                }
            } else {
                $proof = session()->get(self::SESSION_KEY, []);
                abort_unless(($proof['account'] ?? null) === $this->binding($account) && ($proof['expires_at'] ?? 0) > now()->timestamp,
                    403, 'Melden Sie sich mit einem neuen E-Mail-Code an, um Ihr erstes Kennwort zu setzen.');
            }

            $account->setPassword($nextPassword);
        });
        session()->forget(self::SESSION_KEY);
    }

    private function binding(User $user): array
    {
        return [$user->id, $user->school_id, $user->email, $user->auth_session_version];
    }
}

<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Http\Request;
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

    public function changeWithEmailCode(Request $request, User $user, string $nextPassword, ?string $code): string
    {
        $security = app(ProfileSecurityConfirmation::class);
        $security->ensureBrowserIdentity($request, $user);
        $admin = app(AdminService::class);
        $context = $admin->passwordSetupContext($request, $nextPassword);
        $purpose = AdminEmailCodePurpose::StudentPasswordChange;

        $status = DB::transaction(function () use ($request, $user, $nextPassword, $code, $security, $admin, $context, $purpose): ?string {
            $account = User::query()->lockForUpdate()->findOrFail($user->id);
            $security->ensureBrowserIdentity($request, $account);
            abort_unless($this->binding($account) === $this->binding($user), 403, 'Bitte melden Sie sich erneut an.');

            if ($code === null) {
                abort_if(blank($account->email), 422, 'Für das Konto ist keine E-Mail-Adresse hinterlegt.');
                $admin->sendEmailCode($account, $purpose, $account->email, 'Code für Kennwortänderung', $context, portalMail: true);

                return 'code_sent';
            }

            if (! app(AdminEmailCodes::class)->verify($account, $purpose, $account->email, $code, $context)) {
                return null;
            }

            $account->setPassword($nextPassword);

            return 'success';
        });

        if ($status === null) {
            throw ValidationException::withMessages(['code' => 'Der Code ist falsch oder abgelaufen.']);
        }

        return $status;
    }

    private function binding(User $user): array
    {
        return [$user->id, $user->school_id, $user->email, $user->auth_session_version];
    }
}

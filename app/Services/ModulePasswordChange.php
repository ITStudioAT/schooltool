<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ModulePasswordChange
{
    public function changeWithEmailCode(
        Request $request,
        User $user,
        string $nextPassword,
        ?string $code,
        AdminEmailCodePurpose $purpose = AdminEmailCodePurpose::StudentPasswordChange,
    ): string {
        $security = app(ProfileSecurityConfirmation::class);
        $security->ensureBrowserIdentity($request, $user);
        $admin = app(AdminService::class);
        $context = $admin->passwordSetupContext($request, $nextPassword);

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

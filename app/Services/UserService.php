<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Enums\TwoFaResult;
use App\Models\RegisterDateBooking;
use App\Models\Role;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

class UserService
{
    public function delete(User $actor, array $ids): void
    {
        $ids = array_unique(array_map('intval', $ids));

        DB::transaction(function () use ($actor, $ids): void {
            $users = User::where('school_id', $actor->school_id)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($users->count() === count($ids), 404);

            $gate = Gate::forUser($actor);
            foreach ($users as $user) {
                $gate->authorize('delete', $user);
            }

            foreach ($users as $user) {
                if (! $user->hasDependencies()) {
                    $user->syncRoles([]);
                    $user->delete();
                }
            }
        });
    }

    public function store(int $schoolId, array $data): User
    {
        $emailExists = User::where('school_id', $schoolId)
            ->where('email', $data['email'])
            ->exists();

        if ($emailExists) {
            abort(409, 'E-Mail existiert bereits');
        }

        $userRoles = $data['roles'] ?? [];
        unset($data['roles']);

        $data['school_id'] = $schoolId;
        $data['password'] = null;

        $user = User::create($data);
        $user->email_verified_at = now();
        $user->is_active = true;
        $user->confirmed_at = now();
        $user->save();

        foreach ($userRoles as $role) {
            if ($role['name'] === 'super_admin') {
                continue;
            }
            if ($role['checked'] ?? false) {
                $user->assignRole($role['name']);
            }
        }

        return $user;
    }

    public function update(array $data, ?User $actingUser = null): User
    {
        return DB::transaction(function () use ($data, $actingUser): User {
            $user = User::query()
                ->when($actingUser !== null, fn ($query) => $query->where('school_id', $actingUser->school_id))
                ->lockForUpdate()
                ->findOrFail($data['id']);
            if ($actingUser !== null) {
                Gate::forUser($actingUser)->authorize('update', [$user, $data['email']]);
            }

            $canManageSuperAdminRole = $this->canManageSuperAdminRole($actingUser);

            $emailTaken = User::whereNot('id', $user->id)
                ->where('school_id', $user->school_id)
                ->where('email', $data['email'])
                ->exists();

            if ($emailTaken) {
                abort(409, 'E-Mail existiert bereits');
            }

            $userRoles = $data['roles'] ?? [];
            unset($data['roles']);

            $user->update($data);

            foreach ($userRoles as $role) {
                if ($role['name'] === 'super_admin') {
                    if ($canManageSuperAdminRole && $actingUser?->isNot($user) && ($role['checked'] ?? false)) {
                        $user->assignRole('super_admin');
                    }

                    continue;
                }

                if ($role['checked']) {
                    $user->assignRole($role['name']);

                    continue;
                }
                if ($role['name'] === 'admin' && $actingUser?->is($user)) {
                    continue;
                }
                if ($role['name'] === 'register_user' && RegisterDateBooking::where('user_id', $user->id)->exists()) {
                    continue;
                }
                $user->removeRole($role['name']);
            }

            return $user;
        });
    }

    public function setSchoolyearToNull(Schoolyear $schoolyear): bool
    {
        User::where('school_id', $schoolyear->school_id)
            ->where('schoolyear_id', $schoolyear->id)
            ->update([
                'schoolyear_id' => null,
                'register_id' => null,
            ]);

        return true;
    }

    public function setNewSchoolyear($user, Schoolyear $schoolyear): void
    {
        $user->schoolyear_id = $schoolyear->id;
        $user->register_id = null;
        $user->save();
    }

    public function allUsersInfos(): array
    {
        return [
            ['title' => 'Gesamt', 'content' => User::count()],
            ['title' => 'Aktiv', 'content' => User::where('is_active', 1)->count()],
            ['title' => 'Mit 2-FA-Authentifizierung', 'content' => User::where('is_2fa', 1)->count()],
            ['title' => 'Mit bestätigter E-Mail', 'content' => User::whereNotNull('email_verified_at')->count()],
            ['title' => 'Bestätigte', 'content' => User::whereNotNull('confirmed_at')->count()],
            ['title' => 'Nicht bestätigte', 'content' => User::whereNull('confirmed_at')->count()],
        ];
    }

    public function sendVerificationEmail(array|int $parIds, ?User $actor = null): void
    {
        foreach ($this->managedUsers((array) $parIds, $actor) as $user) {
            $user->sendVerificationEmail();
        }
    }

    public function resendUnverifiedEmail(string $email): void
    {
        $email = mb_strtolower($email);
        RateLimiter::attempt('resend-verification:'.hash('sha256', $email), 1, function () use ($email): void {
            $users = User::where('email', $email)->whereNull('email_verified_at')->get();
            foreach ($users as $user) {
                if (! $user->isExplicitlyInactive()) {
                    $user->sendVerificationEmail();
                }
            }
        }, 60);
    }

    public function confirm(array|int $parIds, ?User $actor = null): void
    {
        $users = $this->managedUsers((array) $parIds, $actor);

        if ($users->whereNull('confirmed_at')->isEmpty()) {
            abort(422, 'Alle Benutzer sind bereits bestätigt!');
        }

        foreach ($users as $user) {
            $user->sendVerificationEmail();
        }
    }

    private function managedUsers(array $ids, ?User $actor, bool $lock = false): Collection
    {
        $ids = array_unique(array_map('intval', $ids));
        $users = User::query()->whereIn('id', $ids)
            ->when($actor !== null, fn ($query) => $query->where('school_id', $actor->school_id))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
        abort_unless($users->count() === count($ids), 404);

        if ($actor !== null) {
            $gate = Gate::forUser($actor);
            foreach ($users as $user) {
                $gate->authorize('update', $user);
            }
        }

        return $users;
    }

    public function setNewUserRoles(array $userIds, array $roleIds, ?User $actingUser = null): void
    {
        $canManageSuperAdminRole = $this->canManageSuperAdminRole($actingUser);

        foreach ($roleIds as &$roleId) {
            $role = Role::findOrFail($roleId['id']);
            $roleId['name'] = $role->name;
        }
        unset($roleId);

        DB::transaction(function () use ($userIds, $roleIds, $actingUser, $canManageSuperAdminRole): void {
            foreach ($this->managedUsers($userIds, $actingUser, lock: true) as $user) {
                foreach ($roleIds as $roleId) {
                    if ($roleId['name'] === 'super_admin' && (! $canManageSuperAdminRole || $actingUser?->is($user))) {
                        continue;
                    }

                    if ($roleId['role_check'] === 1) {
                        $user->assignRole($roleId['name']);
                    } elseif ($roleId['role_check'] === 2) {
                        $user->removeRole($roleId['name']);
                    }
                }
            }
        });
    }

    private function canManageSuperAdminRole(?User $actingUser): bool
    {
        return (bool) $actingUser?->hasRole('super_admin');
    }

    public function check2Fa($user, bool $is2fa, ?string $email2fa): TwoFaResult
    {
        if (! $is2fa) {
            return TwoFaResult::TWO_FA_DELETE;
        }

        if ($email2fa === $user->email) {
            return TwoFaResult::TWO_FA_EMAIL_AND_2FA_EMAIL_MUST_NOT_BE_EQUAL;
        }

        if ($user->email_2fa === $email2fa && $user->email_2fa_verified_at) {
            return TwoFaResult::TWO_FA_OK;
        }

        if ($user->email_2fa === $email2fa && ! $user->email_2fa_verified_at) {
            return TwoFaResult::TWO_FA_EMAIL_MUST_BE_VERIFIED;
        }

        if (! $email2fa) {
            return TwoFaResult::TWO_FA_ERROR;
        }

        return TwoFaResult::TWO_FA_EMAIL_IS_NEW;
    }

    public function check2FaStep2(TwoFaResult $result, User $user, ?string $email2fa): void
    {
        match ($result) {
            TwoFaResult::TWO_FA_DELETE => $user->forceFill([
                'is_2fa' => false,
                'email_2fa' => null,
                'email_2fa_verified_at' => null,
            ])->save(),
            TwoFaResult::TWO_FA_OK => $user->forceFill([
                'is_2fa' => true,
            ])->save(),
            TwoFaResult::TWO_FA_EMAIL_MUST_BE_VERIFIED,
            TwoFaResult::TWO_FA_EMAIL_IS_NEW => $this->send2FaCode($user, $email2fa),
            default => null,
        };
    }

    public function update2Fa(User $user, string $email2fa): TwoFaResult
    {
        $user->forceFill([
            'is_2fa' => true,
            'email_2fa' => $email2fa,
            'email_2fa_verified_at' => now(),
        ])->save();

        return TwoFaResult::TWO_FA_SET;
    }

    private function send2FaCode(User $user, string $email2fa): void
    {
        $token2fa = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::ProfileTwoFactorEmail, $email2fa);

        $mail = [
            'from_address' => config('mail.from.address'),
            'from_name' => config('mail.from.name'),
            'logo' => asset('/storage/images/'.config('schooltool.logo')),
            'subject' => 'Code zum Bestätigen der E-Mail',
            'markdown' => 'mails.admin.sendCode',
            'token_2fa' => $token2fa,
            'token-expire-time' => AdminEmailCodes::LIFETIME_MINUTES,
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email2fa))->notify(new StandardEmail($mail));
    }

    public function isEmailInSchoolAvailable(int $schoolId, string $email): bool
    {
        return User::where('school_id', $schoolId)->where('email', $email)->doesntExist();
    }

    public function sendEmailVerification($user, string $email): void
    {
        $this->sendCode($user, 'E-Mail-Adresse bestätigen', $email);
    }

    public function checkEmailVerification($user, string $token): bool
    {
        return $user->consumeToken2Fa($token);
    }

    public function setPasswordOrSendCode($user, array $data): array
    {
        $status = $data['status'] ?? null;
        $isConfirmingPassword = in_array($status, ['CONFIRM_PASSWORD', 'RE_CONFIRM_PASSWORD'], true);

        if ($isConfirmingPassword) {
            $tokenValid = $user->consumeToken2Fa($data['token_2fa']);

            if ($tokenValid) {
                $user->password = Hash::make($data['password']);
                $user->save();
                Auth::guard('web')->login($user, true);
                session()->regenerate();
                $data['status'] = 'OK';
            } else {
                $this->sendCode($user, 'Code für neues Kennwort', $user->email);
                unset($data['token_2fa']);
                $data['status'] = 'RE_CONFIRM_PASSWORD';
            }
        } else {
            $this->sendCode($user, 'Code für neues Kennwort', $user->email);
            $data['status'] = 'CONFIRM_PASSWORD';
        }

        return $data;
    }

    public function sendCode($user, string $subject, string $email): void
    {
        $token2fa = random_int(100000, 999999);
        $user->token_2fa = $token2fa;
        $user->token_2fa_expires_at = now()->addMinutes(config('schooltool.token_expire_time'));
        $user->save();

        $school = School::findOrFail($user->school_id);

        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => $subject,
            'markdown' => 'mails.homepage.sendCode',
            'token_2fa' => $token2fa,
            'token-expire-time' => config('schooltool.token_expire_time'),
        ];

        $notification = new StandardEmail($mail);

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify($notification);
    }

    public static function logout(): void
    {
        if (Auth::check()) {
            Auth::guard('web')->logout();
            session()->invalidate();
            session()->regenerateToken();
        }
    }
}

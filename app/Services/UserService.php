<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Enums\TwoFaResult;
use App\Models\AdminUserChangeAudit;
use App\Models\RegisterDateBooking;
use App\Models\Role;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Support\UserAdministrationChange;
use App\Support\UserAdministrationSchool;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

class UserService
{
    /** @var array<string, list<array{string, string}>> */
    private array $userForeignKeys = [];

    public function delete(User $actor, array $ids, ?Request $request = null, ?int $managementSchoolId = null): void
    {
        $ids = array_unique(array_map('intval', $ids));

        DB::transaction(function () use ($actor, $ids, $request, $managementSchoolId): void {
            $schoolId = $managementSchoolId ?? (int) $actor->school_id;
            $users = User::where('school_id', $schoolId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($users->count() === count($ids), 404);

            $gate = Gate::forUser($actor);
            foreach ($users as $user) {
                $gate->authorize('deleteManagedAccount', [$user, $schoolId]);
            }
            if ($request) {
                app(ProfileSecurityConfirmation::class)->assertConfirmed($request, $actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
                    consume: true, context: self::accountSelection($ids) + UserAdministrationSchool::context($actor, $schoolId));
            }

            foreach ($users as $user) {
                if (! $user->hasDependencies()) {
                    $this->recordDeletion($actor, $user);
                    $user->syncRoles([]);
                    $user->delete();
                }
            }
        });
    }

    public static function accountSelection(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return ['ids' => $ids];
    }

    public function recordDeletion(User $actor, User $target): void
    {
        abort_if($this->hasDeletionDependencies($target), 409, 'Das Konto hat noch verknüpfte Datensätze.');
        $this->recordAdministration($actor, $target, $this->securityState($target), ['deleted' => true]);
        $target->tokens()->delete();
    }

    public function hasDeletionDependencies(User $user): bool
    {
        if ($user->hasDependencies() || $user->permissions()->exists() || $user->teachingCourseStudents()->exists()
            || $user->teachingSchemas()->exists() || TeachingCourse::where('user_id', $user->id)->exists()) {
            return true;
        }

        $connection = $user->getConnection();
        $references = $this->userForeignKeys[$connection->getName()] ??= $this->findUserForeignKeys($user);
        foreach ($references as [$table, $column]) {
            if ($connection->table($table)->where($column, $user->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{string, string}> */
    private function findUserForeignKeys(User $user): array
    {
        $connection = $user->getConnection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $database = $connection->getDatabaseName();
            $rows = $connection->select(
                'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_SCHEMA = ?
                    AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
                [$database, $database, $user->getTable(), $user->getKeyName()],
            );

            return array_map(fn (object $row): array => [$row->TABLE_NAME, $row->COLUMN_NAME], $rows);
        }

        $schema = $connection->getSchemaBuilder();
        $references = [];
        foreach ($schema->getTables() as $table) {
            foreach ($schema->getForeignKeys($table['name']) as $foreignKey) {
                if ($foreignKey['foreign_table'] === $user->getTable() && $foreignKey['foreign_columns'] === [$user->getKeyName()]) {
                    $references[] = [$table['name'], $foreignKey['columns'][0]];
                }
            }
        }

        return $references;
    }

    public function store(int $schoolId, array $data, ?User $actor = null, ?Request $request = null): User
    {
        return DB::transaction(function () use ($schoolId, $data, $actor, $request): User {
            $emailExists = User::where('school_id', $schoolId)
                ->where('email', $data['email'])
                ->exists();

            if ($emailExists) {
                abort(409, 'E-Mail existiert bereits');
            }

            $assignedRoles = collect($data['roles'] ?? [])
                ->filter(fn (array $role): bool => $role['name'] !== 'super_admin' && ($role['checked'] ?? false))
                ->pluck('name')->all();
            if ($actor && $request && $assignedRoles !== []) {
                $context = UserAdministrationChange::account('create', $data['email'], $data['roles'] ?? [])
                    + UserAdministrationSchool::context($actor, $schoolId);
                $this->confirmAdministration($actor, $request, $context);
            }
            unset($data['roles']);

            $data['school_id'] = $schoolId;
            $data['password'] = null;

            $user = User::create($data);
            $user->is_active = true;
            $user->confirmed_at = now();
            $user->save();

            if ($assignedRoles !== []) {
                $user->assignRole($assignedRoles);
                $this->recordAdministration($actor, $user, ['email' => null, 'roles' => []]);
            }

            return $user;
        });
    }

    public function update(array $data, ?User $actingUser = null, ?Request $request = null, ?int $managementSchoolId = null): User
    {
        return DB::transaction(function () use ($data, $actingUser, $request, $managementSchoolId): User {
            $schoolId = $managementSchoolId ?? $actingUser?->school_id;
            $user = User::query()
                ->when($actingUser !== null, fn ($query) => $query->where('school_id', $schoolId))
                ->lockForUpdate()
                ->findOrFail($data['id']);
            if ($actingUser !== null) {
                if ($managementSchoolId !== null) {
                    Gate::forUser($actingUser)->authorize('updateManagedAccount', [$user, $managementSchoolId, $data['email']]);
                } else {
                    Gate::forUser($actingUser)->authorize('update', [$user, $data['email']]);
                }
            }

            $emailTaken = User::whereNot('id', $user->id)
                ->where('school_id', $user->school_id)
                ->where('email', $data['email'])
                ->exists();

            if ($emailTaken) {
                abort(409, 'E-Mail existiert bereits');
            }

            $userRoles = $data['roles'] ?? [];
            unset($data['roles']);

            $before = $this->securityState($user);
            $nextRoles = $this->editableRoles($user, $before['roles'], $userRoles, $actingUser);
            $emailChanged = $data['email'] !== $user->email;
            if ($request && $actingUser && ($emailChanged || $nextRoles !== $before['roles'])) {
                $context = UserAdministrationChange::account('update', $data['email'], $userRoles, $user->id)
                    + UserAdministrationSchool::context($actingUser, (int) $schoolId);
                $this->confirmAdministration($actingUser, $request, $context);
            }

            $user->update($data);
            $this->applyRoleChanges($user, $before['roles'], $nextRoles);
            if ($emailChanged || $nextRoles !== $before['roles']) {
                $this->finishAdministration($actingUser, $user, $before, $emailChanged);
            }

            return $user;
        });
    }

    public function updateManagedProfile(User $user, array $data, User $actor, Request $request, bool $updateAccountStatus = false): User
    {
        return DB::transaction(function () use ($user, $data, $actor, $request, $updateAccountStatus): User {
            $users = User::query()->where('school_id', $actor->school_id)->whereIn('id', [$actor->id, $user->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actor->id) ?? abort(403);
            $target = $users->get($user->id) ?? abort(404);
            Gate::forUser($actor)->authorize('update', [$target, $data['email']]);
            $emailChanged = $data['email'] !== $target->email;
            $before = $this->securityState($target);
            $active = $updateAccountStatus && array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null;
            $statusChanged = $active !== null && $active !== $before['is_active'];
            if ($statusChanged) {
                abort_if(! $active && ($target->is($actor) || $target->hasAnyRole(['admin', 'super_admin'])),
                    403, 'Dieses Konto kann nicht deaktiviert werden.');
                abort_if($emailChanged, 422, 'Ändern Sie den Kontostatus und die Login-Adresse separat.');
                app(ProfileSecurityConfirmation::class)->assertConfirmed($request, $actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS,
                    consume: true, context: self::accountSelection([$target->id]) + ['active' => $active]);
            }
            if ($emailChanged) {
                $this->confirmAdministration($actor, $request, UserAdministrationChange::account('profile', $data['email'], id: $target->id));
            }

            $target->fill(Arr::except($data, ['id', 'is_active']));
            if ($statusChanged) {
                $target->forceFill(['is_active' => $active]);
            }
            $target->save();
            if ($emailChanged || $statusChanged) {
                $this->finishAdministration($actor, $target, $before, emailChanged: $emailChanged);
            }

            return $target;
        });
    }

    private function editableRoles(User $user, array $existing, array $changes, ?User $actor): array
    {
        $roles = array_fill_keys($existing, true);
        foreach ($changes as $role) {
            $name = $role['name'];
            $checked = $role['checked'] ?? false;
            if ($name === 'super_admin' && (! $checked || ! $this->canManageSuperAdminRole($actor) || $actor?->is($user))) {
                continue;
            }
            if (! $checked && (($name === 'admin' && $actor?->is($user))
                || ($name === 'register_user' && RegisterDateBooking::where('user_id', $user->id)->exists()))) {
                continue;
            }
            if ($checked) {
                $roles[$name] = true;
            } else {
                unset($roles[$name]);
            }
        }

        $names = array_keys($roles);
        sort($names);

        return $names;
    }

    private function applyRoleChanges(User $user, array $before, array $after): void
    {
        foreach (array_diff($before, $after) as $role) {
            $user->removeRole($role);
        }
        $added = array_values(array_diff($after, $before));
        if ($added !== []) {
            $user->assignRole($added);
        }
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

    public function resendUnverifiedEmail(int $schoolId, string $email): void
    {
        $email = mb_strtolower(trim($email));
        try {
            $user = User::query()->where('school_id', $schoolId)->where('email', $email)->first();
            $user?->sendVerificationEmail(
                keepActiveLink: true,
                reserveResend: fn (): bool => $this->reserveVerificationResend($schoolId, $email),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function reserveVerificationResend(int $schoolId, string $email): bool
    {
        $key = 'resend-verification:'.$schoolId.':'.hash('sha256', $email);
        $schoolKey = 'resend-verification:school:'.$schoolId;
        $cache = Cache::store('database');

        return $cache->lock($schoolKey.':lock', 5)->get(function () use ($cache, $schoolKey, $key): bool {
            $limiter = new CacheRateLimiter($cache);
            if ($limiter->tooManyAttempts($key, 1) || $limiter->tooManyAttempts($schoolKey, 20)) {
                return false;
            }

            $limiter->hit($key, 60);
            $limiter->hit($schoolKey, 60);

            return true;
        }) === true;
    }

    public function resendUnverifiedEmailForUser(int $id, int $schoolId, string $email): void
    {
        RateLimiter::attempt('resend-admin-verification:'.$id, 1, function () use ($id, $schoolId, $email): void {
            $user = User::query()->where('school_id', $schoolId)->where('email', $email)->whereNull('email_verified_at')->find($id);
            if ($user && $user->email === $email && ! $user->isExplicitlyInactive()) {
                $user->sendVerificationEmail();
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

    public function setNewUserRoles(array $userIds, array $roleIds, ?User $actingUser = null, ?Request $request = null): void
    {
        $canManageSuperAdminRole = $this->canManageSuperAdminRole($actingUser);

        foreach ($roleIds as &$roleId) {
            $role = Role::findOrFail($roleId['id']);
            $roleId['name'] = $role->name;
        }
        unset($roleId);

        DB::transaction(function () use ($userIds, $roleIds, $actingUser, $canManageSuperAdminRole, $request): void {
            $confirmed = false;
            foreach ($this->managedUsers($userIds, $actingUser, lock: true) as $user) {
                $before = $this->securityState($user);
                $roles = array_fill_keys($before['roles'], true);
                foreach ($roleIds as $roleId) {
                    if ($roleId['name'] === 'super_admin' && (! $canManageSuperAdminRole || $actingUser?->is($user))) {
                        continue;
                    }

                    if ((int) $roleId['role_check'] === 1) {
                        $roles[$roleId['name']] = true;
                    } elseif ((int) $roleId['role_check'] === 2) {
                        unset($roles[$roleId['name']]);
                    }
                }
                $after = array_keys($roles);
                sort($after);
                if ($after === $before['roles']) {
                    continue;
                }
                if (! $confirmed && $actingUser && $request) {
                    $this->confirmAdministration($actingUser, $request, UserAdministrationChange::bulkRoles($userIds, $roleIds));
                    $confirmed = true;
                }
                $this->applyRoleChanges($user, $before['roles'], $after);
                $this->finishAdministration($actingUser, $user, $before, emailChanged: false);
            }
        });
    }

    public function syncManagedRoles(int $id, array $roles, User $actor, Request $request): void
    {
        DB::transaction(function () use ($id, $roles, $actor, $request): void {
            $context = UserAdministrationChange::roles($id, $roles);
            $user = $this->managedUsers([$id], $actor, lock: true)->first();
            $before = $this->securityState($user);
            if ($user->hasRole('super_admin')) {
                $roles[] = 'super_admin';
            }
            $roles = array_values(array_unique($roles));
            sort($roles);
            if ($roles === $before['roles']) {
                return;
            }

            $this->confirmAdministration($actor, $request, $context);
            $this->applyRoleChanges($user, $before['roles'], $roles);
            $this->finishAdministration($actor, $user, $before, emailChanged: false);
        });
    }

    private function confirmAdministration(User $actor, Request $request, array $context): void
    {
        app(ProfileSecurityConfirmation::class)->assertConfirmed($request, $actor, ProfileSecurityConfirmation::USER_ADMINISTRATION, consume: true, context: $context);
    }

    /** @return array{email: ?string, roles: list<string>, is_active: ?bool} */
    public function securityState(User $user): array
    {
        return [
            'email' => $user->email,
            'roles' => $user->roles()->pluck('name')->sort()->values()->all(),
            'is_active' => $user->is_active === null ? null : (bool) $user->is_active,
        ];
    }

    public function finishAdministration(
        ?User $actor,
        User $target,
        array $before,
        bool $emailChanged,
        string $event = 'account_changed',
        array $eventContext = [],
    ): void {
        if ($actor === null) {
            return;
        }

        if ($emailChanged) {
            $this->revokeAfterEmailChange($target);
        } else {
            $target->forceFill(['auth_session_version' => (string) Str::uuid(), 'remember_token' => null])->save();
            $target->tokens()->delete();
        }
        $this->recordSecurityEvent($actor, $event, $target->id, $before + $eventContext,
            $this->securityState($target) + $eventContext, $target->school_id);
    }

    public function revokeAfterEmailChange(User $user, bool $verified = false): void
    {
        $user->forceFill([
            'email_verified_at' => $verified ? now() : null,
            'auth_session_version' => (string) Str::uuid(),
            'remember_token' => null,
            'uuid' => null,
            'uuid_at' => null,
            'token_2fa' => null,
            'token_2fa_expires_at' => null,
            'token_2fa_2' => null,
            'token_2fa_2_expires_at' => null,
        ])->save();
        if ($verified) {
            $user->verifyCurrentMailbox($user->email);
        }
        $user->tokens()->delete();
    }

    public function recordAdministration(?User $actor, User $target, array $before, ?array $after = null): void
    {
        if ($actor === null) {
            return;
        }

        $this->recordSecurityEvent($actor, 'account_changed', $target->id, $before, $after ?? $this->securityState($target), $target->school_id);
    }

    public function recordSecurityEvent(User $actor, string $event, int $targetId, array $before, array $after, ?int $schoolId = null): void
    {
        AdminUserChangeAudit::create([
            'school_id' => $schoolId ?? $actor->school_id,
            'actor_id' => $actor->id,
            'target_id' => $targetId,
            'event' => $event,
            'before' => $before,
            'after' => $after,
        ]);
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

    public function saveLoginSecondFactorChoice(User $user, bool $enabled): void
    {
        $previous = (bool) $user->login_second_factor_enabled;
        $user->login_second_factor_enabled = $enabled;
        if ($previous !== $enabled) {
            $user->forceFill(['auth_session_version' => (string) Str::uuid(), 'remember_token' => null]);
        }
        $user->save();
        if ($previous !== $enabled) {
            $user->tokens()->delete();
            $this->recordSecurityEvent($user, 'login_second_factor_changed', $user->id, ['enabled' => $previous], ['enabled' => $enabled]);
        }
    }

    public function check2FaStep2(TwoFaResult $result, User $user, ?string $email2fa): void
    {
        match ($result) {
            TwoFaResult::TWO_FA_DELETE => $this->saveLoginSecondFactorChoice($user->forceFill([
                'is_2fa' => false, 'email_2fa' => null, 'email_2fa_verified_at' => null,
            ]), $user->usesLoginAuthenticator()),
            TwoFaResult::TWO_FA_OK => $this->saveLoginSecondFactorChoice($user->forceFill(['is_2fa' => true]), true),
            TwoFaResult::TWO_FA_EMAIL_MUST_BE_VERIFIED,
            TwoFaResult::TWO_FA_EMAIL_IS_NEW => $this->send2FaCode($user, $email2fa),
            default => null,
        };
    }

    public function update2Fa(User $user, string $email2fa): TwoFaResult
    {
        $this->saveLoginSecondFactorChoice($user->forceFill([
            'is_2fa' => true, 'email_2fa' => $email2fa, 'email_2fa_verified_at' => now(),
        ]), true);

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
                $user->setPassword($data['password']);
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

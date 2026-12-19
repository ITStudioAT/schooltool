<?php

namespace App\Services;

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AdminEmailCodePurpose;
use App\Http\Resources\Admin\SchoolResource;
use App\Models\AdminUserChangeAudit;
use App\Models\School;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\StudentsTimetables\SeppUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminService
{
    private const ADMIN_LOGIN_ROLES = [
        'super_admin',
        'admin',
        'register_admin',
        'teaching_admin',
        'materials_admin',
        'teacher',
        'lunch_admin',
        'studentstimetables_admin',
        'studentstimetables_moderator',
    ];

    private const USER_LOGIN_ROLES = [
        'super_admin',
        'admin',
        'user',
        'register_admin',
        'teaching_admin',
        'materials_admin',
        'teacher',
        'lunch_admin',
        'studentstimetables_admin',
        'studentstimetables_moderator',
    ];

    public function beginRegistration(int $schoolId, string $address, string $sessionId): void
    {
        abort_unless(School::selectables()->whereKey($schoolId)->exists(), 422, 'Bitte wählen Sie eine Schule.');
        $recipient = $this->registrationRecipient($schoolId, $address);
        $this->sendEmailCode($recipient, AdminEmailCodePurpose::Registration, $recipient->email, 'Code zum Registrieren', $sessionId);
    }

    public function verifyRegistration(int $schoolId, string $address, string $code, string $sessionId, bool $consume = false): void
    {
        $recipient = $this->registrationRecipient($schoolId, $address);
        abort_unless(app(AdminEmailCodes::class)->verify(
            $recipient, AdminEmailCodePurpose::Registration, $recipient->email, $code, $sessionId, consume: $consume,
        ), 401, 'Registrieren funktioniert nicht. Code falsch oder Zeit abgelaufen.');
    }

    public function completeRegistration(array $data, string $sessionId): void
    {
        $recipient = $this->registrationRecipient((int) $data['school_id'], $data['email']);
        $this->verifyRegistration($recipient->school_id, $recipient->email, $data['token_2fa'], $sessionId, consume: true);

        DB::transaction(function () use ($recipient, $data): void {
            School::selectables()->lockForUpdate()->findOrFail($recipient->school_id);
            $account = User::query()->createOrFirst([
                'school_id' => $recipient->school_id,
                'email' => $recipient->email,
            ], ['register_as' => 'admin']);

            if (! $account->wasRecentlyCreated && (! $account->register_started_at || $account->register_as !== 'admin'
                || ! $account->isExplicitlyInactive() || $account->confirmed_at || $account->getAuthPassword() || $account->roles()->exists())) {
                return;
            }

            $account->first_name = $data['first_name'] ?? null;
            $account->last_name = $data['last_name'];
            $account->is_active = false;
            $account->register_started_at = null;
            $account->save();
            $account->setPassword($data['password']);
            $account->verifyCurrentMailbox($recipient->email);
        });
    }

    private function registrationRecipient(int $schoolId, string $address): User
    {
        return new User(['school_id' => $schoolId, 'email' => mb_strtolower(trim($address))]);
    }

    public function login(array $data): User
    {
        $user = $this->verifiedPasswordAccount($data);

        abort_if($user->usesLoginEmailFactor(), 423, 'Bitte bestätigen Sie den zweiten Faktor für diese Anmeldung.');

        return $this->completeLogin($user, $this->resolveRemember($data), adminPasswordVerified: true);
    }

    public function login2Fa(array $data): User
    {
        $user = $this->verifiedPasswordAccount($data);

        abort_if($user->usesLoginAuthenticator(), 423, 'Bitte verwenden Sie die Zwei-Faktor-App für diese Anmeldung.');

        abort_unless($user->usesLoginEmailFactor() && filled($user->email_2fa) && app(AdminEmailCodes::class)->verify(
            $user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, $data['token_2fa'], session()->getId(),
        ), 423, 'Der Token ist ungültig oder abgelaufen.');

        return $this->completeLogin($user, $this->resolveRemember($data), adminPasswordVerified: true, emailFactorVerified: true);
    }

    public function passwordEmailStep(array $data): array
    {
        return ['step' => 'LOGIN_SUCCESS', 'auth' => true, 'user' => $this->login2Fa($data)];
    }

    /** @return array<int, array{id: int, long_name: string}> */
    public function loginSchools(): array
    {
        return School::selectables()->get(['id', 'long_name'])->toArray();
    }

    public function passwordUnkownSendToken(array $data): array
    {
        app(Timebox::class)->call(function () use ($data): void {
            $user = $this->mailboxLoginCandidate($data['email'], $data['school_id']);
            if (! $user) {
                return;
            }

            try {
                $this->sendEmailCode($user, AdminEmailCodePurpose::EmailLogin, $user->email, 'Code für Login', session()->getId());
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 429) {
                    report($exception);
                }
            } catch (Throwable $exception) {
                Log::warning('An admin login code could not be queued.', ['exception_type' => $exception::class]);
            }
        }, 400_000);

        return ['email' => $data['email'], 'school_id' => $data['school_id'], 'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN'];
    }

    public function loginWithEmailCode(array $data): array
    {
        $secondFactor = ($data['step'] ?? '') === 'PASSWORD_UNKNOWN_ENTER_TOKEN_2';
        $sessionId = session()->getId();
        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($data, $secondFactor, $sessionId): ?User {
            $candidate = DB::transaction(fn (): ?User => $this->confirmMailboxLoginCode($data, $secondFactor, $sessionId));
            if ($candidate !== null) {
                $timebox->returnEarly();
            }

            return $candidate;
        }, 400_000);
        abort_unless($user, 401, 'Token falsch oder abgelaufen');

        if (! $secondFactor && $user->usesLoginEmailFactor()) {
            abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
            $this->sendEmailCode($user, AdminEmailCodePurpose::EmailLoginSecondFactor, $user->email_2fa, 'Code für Login', $sessionId);

            return [
                'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN_2',
                'school' => new SchoolResource($user->selectedSchool),
                'school_id' => $user->school_id,
                'email' => $user->email,
            ];
        }

        if ($user->usesLoginAuthenticator()) {
            $this->startTwoFactorChallenge($user);

            return ['step' => 'LOGIN_ENTER_TWO_FACTOR', 'auth' => false]
                + (app(AdminPasskeys::class)->required($user) ? ['passkey_required' => true] : []);
        }

        $this->completeLogin($user, mailboxVerified: true, emailFactorVerified: $secondFactor);

        return ['step' => 'LOGIN_SUCCESS', 'auth' => true, 'redirect_url' => '/admin'];
    }

    private function confirmMailboxLoginCode(array $data, bool $secondFactor, string $sessionId): ?User
    {
        $candidate = $this->mailboxLoginCandidate($data['email'], $data['school_id'], lock: true);
        if (! $candidate) {
            return null;
        }

        $codes = app(AdminEmailCodes::class);
        $valid = $secondFactor
            ? $candidate->is_2fa && filled($candidate->email_2fa) && $codes->verify(
                $candidate, AdminEmailCodePurpose::EmailLoginSecondFactor, $candidate->email_2fa, $data['token_2fa_2'], $sessionId,
            )
            : $codes->verify($candidate, AdminEmailCodePurpose::EmailLogin, $candidate->email, $data['token_2fa'], $sessionId);
        if (! $valid) {
            return null;
        }

        if (! $secondFactor && ! $candidate->hasCurrentMailboxProof()) {
            $candidate->emailVerified();
        }

        return $candidate;
    }

    private function mailboxLoginCandidate(string $email, int $schoolId, bool $lock = false): ?User
    {
        $candidate = $this->adminLoginCandidate($email, $schoolId, lock: $lock);
        if ($candidate?->requiresAuthenticator() && ! $candidate->hasEnabledTwoFactorAuthentication()
            && ($candidate->login_second_factor_enabled || blank($candidate->getAuthPassword()))) {
            return null;
        }

        return $candidate;
    }

    public function passwordSetupContext(Request $request, string $password): string
    {
        return $request->session()->getId().':'.$password;
    }

    public function profilePasswordRequiresConfirmation(User $user): bool
    {
        return (bool) $user->login_second_factor_enabled || app(AdminPasskeys::class)->required($user);
    }

    public function setPasswordWithCode(Request $request, User $user, array $data, bool $fromProfile = false): User
    {
        $security = app(ProfileSecurityConfirmation::class);
        $security->ensureBrowserIdentity($request, $user);

        $account = DB::transaction(function () use ($request, $user, $data, $fromProfile, $security): ?User {
            $account = User::whereKey($user->id)->where('school_id', $user->school_id)->lockForUpdate()->firstOrFail();
            $security->ensureBrowserIdentity($request, $account);
            $this->validateUserCanLogin($account);
            $hasPassword = $account->getAuthPassword() !== null;
            abort_if($hasPassword ? (! $fromProfile || $this->profilePasswordRequiresConfirmation($account)) : $account->requiresAuthenticator(), 428,
                'Verwenden Sie für die Kennwortänderung die Sicherheitsbestätigung im Profil.');

            if (! app(AdminEmailCodes::class)->verify(
                $account, $hasPassword ? AdminEmailCodePurpose::ProfilePasswordChange : AdminEmailCodePurpose::ProfilePassword, $account->email,
                $data['token_2fa'], $this->passwordSetupContext($request, $data['password']),
            )) {
                return null;
            }

            app(ResetUserPassword::class)->reset($account, [
                'password' => $data['password'],
                'password_confirmation' => $data['password'],
            ]);

            return $account;
        });

        abort_unless($account, 401, 'Kennwort speichern funktioniert nicht. Code falsch oder abgelaufen.');

        return $account;
    }

    public function finishPasswordChange(User $user): void
    {
        if ($user->needsAuthenticatorSession()) {
            Auth::guard('web')->logout();
            session()->invalidate();
            session()->regenerateToken();

            return;
        }

        $this->completeLogin($user);
    }

    public function check2Fa(array $data): array
    {
        $user = $this->verifiedPasswordAccount($data);

        if ($user->usesLoginAuthenticator()) {
            $this->startTwoFactorChallenge($user, $this->resolveRemember($data));
            $data['step'] = 'LOGIN_ENTER_TWO_FACTOR';
            if (app(AdminPasskeys::class)->required($user)) {
                $data['passkey_required'] = true;
            }
        } elseif ($user->usesLoginEmailFactor()) {
            abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
            $this->sendEmailCode($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, 'Code für Login', session()->getId());
            $data['step'] = 'LOGIN_ENTER_TOKEN';
        } else {
            $this->completeLogin($user, $this->resolveRemember($data), adminPasswordVerified: true);
            $data['step'] = 'LOGIN_SUCCESS';
        }

        return $data;
    }

    public function completeLogin(User $user, bool $remember = false, bool $authenticatorVerified = false, bool $adminPasswordVerified = false, bool $mailboxVerified = false, bool $emailFactorVerified = false): User
    {
        $this->validateUserCanLogin($user);
        $privileged = $user->needsAuthenticatorSession();
        $adminPasswordSession = $privileged && ($adminPasswordVerified || $mailboxVerified) && $user->allowsAdminPasswordSession()
            && (! $user->usesLoginEmailFactor() || $emailFactorVerified);
        abort_if($privileged && ! $adminPasswordSession && (! $authenticatorVerified || ! $user->hasEnabledTwoFactorAuthentication()), 423,
            'Bitte melden Sie sich über die Admin-Anmeldung mit Ihrer Authenticator-App an.');
        if (! $user->schoolyear_id) {
            app(SchoolyearService::class)->ensureActualSchoolyearForUser($user);
        }

        $user->login_at = now();
        $user->login_ip = request()->ip();
        if ($privileged) {
            $user->setRememberToken(null);
        }
        $user->save();

        Auth::guard('web')->login($user, $remember && ! $privileged);
        session()->regenerate();
        if ($authenticatorVerified) {
            app(ImpersonationSession::class)->rememberMfa(request()->session(), $user);
        } elseif ($adminPasswordSession) {
            app(ImpersonationSession::class)->rememberAdminPasswordSession(request()->session(), $user, $adminPasswordVerified);
        }
        if (request()->is('api/admin/*')) {
            app(HopperAuthentication::class)->recordDirectLogin(request()->session(), $user);
        }

        app(SeppUsage::class)->recordSchooltoolLogin($user, request());

        return $user;
    }

    public function setToken2FaSendingTo2FaEmail($user, array $data, string $subject): void
    {
        $token = random_int(100000, 999999);
        $user->token_2fa = $token;
        $user->token_2fa_expires_at = now()->addMinutes(config('schooltool.token_expire_time'));
        $user->save();

        $this->sendTokenEmail($user->email_2fa, $data['school']['long_name'], $subject, $token);
    }

    public function setToken2Fa($user, array $data, string $subject): void
    {
        $token = random_int(100000, 999999);
        $user->token_2fa = $token;
        $user->token_2fa_expires_at = now()->addMinutes(config('schooltool.token_expire_time'));
        $user->save();

        $this->sendTokenEmail($user->email, $data['school']['long_name'], $subject, $token);
    }

    public function sendEmailCode(
        User $user,
        AdminEmailCodePurpose $purpose,
        string $address,
        string $subject,
        ?string $context = null,
        bool $portalMail = false,
        ?string $replacesContext = null,
    ): void {
        $code = app(AdminEmailCodes::class)->issue($user, $purpose, $address, $context, $replacesContext);
        $school = $user->selectedSchool;
        $this->sendTokenEmail($address, $school->long_name, $subject, $code, AdminEmailCodes::LIFETIME_MINUTES, $portalMail ? $school : null);
    }

    private function findUserByEmailAndSchool(string $email, int $schoolId): User
    {
        $user = User::where('email', $email)->where('school_id', $schoolId)->first();

        if (! $user) {
            abort(404, 'Kein Benutzer gefunden');
        }

        return $user;
    }

    private function sendTokenEmail(string $email, string $fromName, string $subject, int|string $token, ?int $minutes = null, ?School $portalSchool = null): void
    {

        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $fromName,
            'logo' => asset('/storage/images/'.($portalSchool?->logo ?? config('schooltool.logo'))),
            'subject' => $subject,
            'markdown' => $portalSchool ? 'mails.homepage.sendCode' : 'mails.admin.sendCode',
            'token_2fa' => $token,
            'token-expire-time' => $minutes ?? config('schooltool.token_expire_time'),
        ];

        $notification = new StandardEmail($mail);

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify($notification);
    }

    public function checkLogin(array $data): array
    {
        $this->verifiedPasswordAccount($data);

        return $data;
    }

    private function verifiedPasswordAccount(array $data): User
    {
        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($data): ?User {
            $candidate = $this->adminLoginCandidate($data['email'], $data['school']['id'], passwordLogin: true);
            if (! $candidate || ! $candidate->hasAdminShellAccess() || ! $candidate->getAuthPassword() || ! isset($data['password'])
                || ! Hash::check($data['password'], $candidate->getAuthPassword())) {
                return null;
            }

            $timebox->returnEarly();

            return $candidate;
        }, 400_000);
        abort_unless($user, 401, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

        return $user;
    }

    public function checkUserLogin(array $data): User
    {
        $user = User::where('email', $data['email'])
            ->where('school_id', $data['school_id'])
            ->first();

        if (! $user) {
            abort(401, 'Login funktioniert mit dieser E-Mail-Adresse nicht.');
        }

        $this->validateUserCanLogin($user);

        if (! $user->hasAnyRole(self::USER_LOGIN_ROLES)) {
            abort(423, 'Login aufgrund der Berechtigungen nicht möglich.');
        }

        if (in_array($data['step'], ['LOGIN_ENTER_PASSWORD', 'LOGIN_ENTER_TOKEN'], true)) {
            if (! Hash::check($data['password'], $user->password)) {
                abort(401, 'Login funktioniert mit diesem Kennwort nicht.');
            }
        }

        if ($data['step'] === 'LOGIN_ENTER_TOKEN') {
            if (! $user->checkToken2Fa($data['token_2fa'])) {
                abort(401, 'Login funktioniert nicht. Code falsch oder Zeit abgelaufen.');
            }
        }

        return $user;
    }

    private function startTwoFactorChallenge(User $user, bool $remember = false): void
    {
        session()->put([
            'login.id' => $user->getKey(),
            'login.remember' => $remember,
            'login.two_factor_started_at' => now()->timestamp,
            'login.two_factor_credentials' => app(ImpersonationSession::class)->credentialFingerprint($user),
            'login.context' => 'admin',
        ]);

        event(new TwoFactorAuthenticationChallenged($user));
    }

    private function adminLoginCandidate(string $email, int $schoolId, bool $lock = false, bool $passwordLogin = false): ?User
    {
        return User::where('email', $email)
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->whereNotNull('confirmed_at')
            ->unless($passwordLogin, fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->whereIn('name', self::ADMIN_LOGIN_ROLES)))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    private function validateUserCanLogin($user): void
    {
        if (! $user->confirmed_at) {
            abort(423, 'Benutzer ist noch nicht bestätigt.');
        }

        if (! $user->email_verified_at && AdminUserChangeAudit::query()
            ->where('target_id', $user->id)->where('school_id', $user->school_id)->where('event', 'school_admin_created')->exists()) {
            abort(423, 'Bitte bestätigen Sie zuerst die E-Mail-Adresse Ihres neuen Schulkontos.');
        }

        if (! $user->is_active) {
            abort(423, 'Benutzer ist gesperrt.');
        }
    }

    private function resolveRemember(array $data): bool
    {
        return filter_var($data['remember'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public function informUserToBeBlockedOrNot($user)
    {

        $school = $user->selectedSchool;

        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/logos'.$school->logo),
            'subject' => $user->is_active ? 'Benutzerkonto wurde freigeschaltet' : 'Benutzerkonto wurde gesperrt',
            'markdown' => $user->is_active ? 'mails.admin.informStudentIsNotBlocked' : 'mails.admin.informStudentIsBlocked',
            'full_name' => $user->last_name.' '.$user->first_name,
            'email' => $user->email,
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($user->email))->notify(new StandardEmail($mail));
    }
}

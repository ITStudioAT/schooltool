<?php

namespace App\Services;

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AdminEmailCodePurpose;
use App\Http\Resources\Admin\SchoolResource;
use App\Models\School;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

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

    public function checkRegister(array $data): ?User
    {
        $user = User::where('email', $data['email'])->first();

        if (! $user) {
            return null;
        }

        if (! $user->register_started_at) {
            abort(401, 'Registrieren funktioniert mit dieser E-Mail-Adresse nicht.');
        }

        if ($data['step'] === 'REGISTER_ENTER_FIELDS') {
            if (! $data['last_name']) {
                abort(401, 'Registrieren funktioniert nicht. Nachname darf nicht leer sein.');
            }
            if ($data['password'] !== $data['password_repeat']) {
                abort(401, 'Kennwort zurücksetzen funktioniert nicht. Kennwort und Wiederholung Kennwort sind nicht identisch');
            }
        }

        if (in_array($data['step'], ['REGISTER_ENTER_TOKEN', 'REGISTER_ENTER_FIELDS'], true)) {
            abort_unless(app(AdminEmailCodes::class)->verify(
                $user,
                AdminEmailCodePurpose::Registration,
                $user->email,
                $data['token_2fa'],
                consume: $data['step'] === 'REGISTER_ENTER_FIELDS',
            ), 401, 'Registrieren funktioniert nicht. Code falsch oder Zeit abgelaufen.');
        }

        return $user;
    }

    public function createRegisterUser(array $data): User
    {
        $user = User::create([
            'school_id' => $data['school_id'] ?? 1,
            'email' => $data['email'],
            'password' => null,
            'register_as' => 'admin',
        ]);

        $user->register_started_at = now();
        $user->is_active = false;
        $user->save();

        return $user;
    }

    public function updateRegisterUser($user, array $data): User
    {
        $user->update([
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'] ?? null,
            'password' => Hash::make($data['password']),
        ]);

        $mustBeConfirmed = config('spa.registered_admin_must_be_confirmed');
        $user->register_started_at = null;
        $user->confirmed_at = $mustBeConfirmed ? null : now();
        $user->is_active = $mustBeConfirmed ? 0 : 1;
        $user->save();

        return $user;
    }

    public function login(array $data): User
    {
        $user = User::where('email', $data['email'])
            ->where('school_id', $data['school']['id'])
            ->first();

        return $this->completeLogin($user, $this->resolveRemember($data));
    }

    public function login2Fa(array $data): User
    {
        $user = User::where('email', $data['email'])
            ->where('school_id', $data['school']['id'])
            ->first();

        abort_if($user->hasEnabledTwoFactorAuthentication(), 423, 'Bitte verwenden Sie die Zwei-Faktor-App für diese Anmeldung.');

        abort_unless($user->is_2fa && filled($user->email_2fa) && app(AdminEmailCodes::class)->verify(
            $user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, $data['token_2fa'], session()->getId(),
        ), 423, 'Der Token ist ungültig oder abgelaufen.');

        return $this->completeLogin($user, $this->resolveRemember($data));
    }

    public function passwordEmailStep(array $data, PrivilegedAuthenticatorEnrollment $enrollment): array
    {
        $user = $this->findUserByEmailAndSchool($data['email'], $data['school']['id']);
        if ($user->requiresAuthenticator()) {
            return $enrollment->begin($user, $data['token_2fa']);
        }

        return ['step' => 'LOGIN_SUCCESS', 'auth' => true, 'user' => $this->login2Fa($data)];
    }

    public function checkEmail(array $data): array
    {
        $users = User::where('email', $data['email'])
            ->where('is_active', true)
            ->whereHas('roles', function ($query) {
                $query->whereIn('name', self::ADMIN_LOGIN_ROLES);
            })
            ->get();

        $data['users_count'] = $users->count();

        if ($data['users_count'] >= 1) {
            $schoolIds = $users->pluck('school_id');
            $schools = School::whereIn('id', $schoolIds)->orderBy('long_name')->get();

            if ($schools->count() === 1) {
                $data['school_id'] = $schools->first()->id;
                $data['school'] = new SchoolResource($schools->first());
                $data['step'] = 'LOGIN_ENTER_PASSWORD';
            } else {
                $data['school'] = null;
                $data['schools'] = SchoolResource::collection($schools);
                $data['step'] = 'LOGIN_SELECT_SCHOOL';
            }
        }

        return $data;
    }

    public function passwordUnkownSendToken(array $data): array
    {
        $user = $this->findUserByEmailAndSchool($data['email'], $data['school_id']);
        $this->validateAdminCanLogin($user);
        abort_if($user->requiresAuthenticator() && ! $user->hasEnabledTwoFactorAuthentication(), 423,
            'Bitte melden Sie sich mit Ihrem Kennwort an, um Ihre Authenticator-App einzurichten.');
        $data['school'] = $user->selectedSchool;
        $this->sendEmailCode($user, AdminEmailCodePurpose::EmailLogin, $user->email, 'Code für Login', session()->getId());

        return $data;
    }

    public function loginWithEmailCode(array $data): array
    {
        $user = $this->findUserByEmailAndSchool($data['email'], $data['school_id']);
        $this->validateAdminCanLogin($user);
        abort_if($user->requiresAuthenticator() && ! $user->hasEnabledTwoFactorAuthentication(), 423,
            'Bitte melden Sie sich mit Ihrem Kennwort an, um Ihre Authenticator-App einzurichten.');
        $codes = app(AdminEmailCodes::class);
        $sessionId = session()->getId();

        if ($data['step'] === 'PASSWORD_UNKNOWN_ENTER_TOKEN_2') {
            abort_unless($user->is_2fa && filled($user->email_2fa) && $codes->verify(
                $user, AdminEmailCodePurpose::EmailLoginSecondFactor, $user->email_2fa, $data['token_2fa_2'], $sessionId,
            ), 401, 'Token falsch oder abgelaufen');
        } else {
            abort_unless($codes->verify($user, AdminEmailCodePurpose::EmailLogin, $user->email, $data['token_2fa'], $sessionId),
                401, 'Token falsch oder abgelaufen');

            if ($user->is_2fa) {
                abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
                $this->sendEmailCode($user, AdminEmailCodePurpose::EmailLoginSecondFactor, $user->email_2fa, 'Code für Login', $sessionId);

                return [
                    'step' => 'PASSWORD_UNKNOWN_ENTER_TOKEN_2',
                    'school' => new SchoolResource($user->selectedSchool),
                    'school_id' => $user->school_id,
                    'email' => $user->email,
                ];
            }
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->startTwoFactorChallenge($user);

            return ['step' => 'LOGIN_ENTER_TWO_FACTOR', 'auth' => false];
        }

        $this->completeLogin($user);

        return ['step' => 'LOGIN_SUCCESS', 'auth' => true, 'redirect_url' => '/admin'];
    }

    public function updatePasswordWithCode(User $user, array $data): User
    {
        $account = DB::transaction(function () use ($user, $data): ?User {
            $account = User::whereKey($user->id)->where('school_id', $user->school_id)->lockForUpdate()->firstOrFail();
            $this->validateUserCanLogin($account);
            if (! app(AdminEmailCodes::class)->verify(
                $account, AdminEmailCodePurpose::ProfilePassword, $account->email, $data['token_2fa'], $data['password'],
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
        if ($user->requiresAuthenticator()) {
            Auth::guard('web')->logout();
            session()->invalidate();
            session()->regenerateToken();

            return;
        }

        $this->completeLogin($user);
    }

    public function check2Fa(array $data): array
    {
        $user = User::where('email', $data['email'])
            ->where('school_id', $data['school']['id'])
            ->first();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->startTwoFactorChallenge($user, $this->resolveRemember($data));
            $data['step'] = 'LOGIN_ENTER_TWO_FACTOR';
        } elseif ($user->requiresAuthenticator()) {
            abort_if(Auth::guard('web')->check(), 409, 'Bitte melden Sie sich zuerst ab.');
            $address = app(PrivilegedAuthenticatorEnrollment::class)->verifiedAddress($user);
            $this->sendEmailCode($user, AdminEmailCodePurpose::AuthenticatorEnrollment, $address,
                'Code für die Einrichtung der Authenticator-App', session()->getId());
            $data['step'] = 'LOGIN_ENTER_TOKEN';
            $data['authenticator_enrollment'] = true;
        } elseif ($user->is_2fa) {
            abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
            $this->sendEmailCode($user, AdminEmailCodePurpose::PasswordLogin, $user->email_2fa, 'Code für Login', session()->getId());
            $data['step'] = 'LOGIN_ENTER_TOKEN';
        } else {
            $data['step'] = 'LOGIN_SUCCESS';
        }

        return $data;
    }

    public function completeLogin(User $user, bool $remember = false, bool $authenticatorVerified = false): User
    {
        $this->validateUserCanLogin($user);
        $privileged = $user->requiresAuthenticator();
        abort_if($privileged && (! $authenticatorVerified || ! $user->hasEnabledTwoFactorAuthentication()), 423,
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
        }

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

    public function sendEmailCode(User $user, AdminEmailCodePurpose $purpose, string $address, string $subject, ?string $context = null, bool $portalMail = false): void
    {
        $code = app(AdminEmailCodes::class)->issue($user, $purpose, $address, $context);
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
        $user = User::where('email', $data['email'])
            ->where('school_id', $data['school']['id'])
            ->first();

        if (! $user) {
            abort(401, 'Login funktioniert mit dieser E-Mail-Adresse nicht.');
        }

        $this->validateUserCanLogin($user);

        if (! $user->hasAnyRole(self::ADMIN_LOGIN_ROLES)) {
            abort(423, 'Login aufgrund fehlender Berechtigungen nicht möglich.');
        }

        if (! Hash::check($data['password'], $user->password)) {
            abort(401, 'Login funktioniert mit diesem Kennwort nicht.');
        }

        return $data;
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

    public function sendRegisterToken(User $user, string $email): void
    {
        $token2fa = app(AdminEmailCodes::class)->issue($user, AdminEmailCodePurpose::Registration, $email);

        $mail = [
            'from_address' => config('mail.from.address'),
            'from_name' => config('mail.from.name'),
            'subject' => 'Code zum Registrieren',
            'markdown' => 'spa::mails.admin.sendCode',
            'token_2fa' => $token2fa,
            'token-expire-time' => AdminEmailCodes::LIFETIME_MINUTES,
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify(new StandardEmail($mail));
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

    private function validateAdminCanLogin(User $user): void
    {
        $this->validateUserCanLogin($user);

        if (! $user->hasAnyRole(self::ADMIN_LOGIN_ROLES)) {
            abort(423, 'Login aufgrund der Berechtigungen nicht möglich.');
        }
    }

    private function validateUserCanLogin($user): void
    {
        if (! $user->confirmed_at) {
            abort(423, 'Benutzer ist noch nicht bestätigt.');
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

<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Middleware\RestrictModuleSession;
use App\Http\Middleware\RestrictRestaurantParentSession;
use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\StandardEmail;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class RestaurantHomepageAuthService
{
    private const PARENT_CHALLENGE_SESSION_KEY = 'restaurant.parent_login_challenge';

    private const PASSWORD_CHALLENGE_SESSION_KEY = 'restaurant.password_challenge';

    public function __construct(
        public Import116Service $import116Service,
        public RestaurantSepaMandateService $restaurantSepaMandateService,
        public TeacherListService $teacherListService,
        private readonly AdminEmailCodes $codes,
        private readonly AdminService $admin,
        private readonly PrivilegedAuthenticatorEnrollment $authenticatorEnrollment,
    ) {}

    /**
     * @param  array{school_id:int|string, email:string, code?:?string, login_after_verification?:bool}  $data
     * @return array<string, mixed>
     */
    public function verifyEmailForAccountLookup(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $email = $this->normalizeEmail($data['email']);
        abort_unless(request()->hasSession(), 419, 'Bitte öffnen Sie die Restaurant-Anmeldung erneut.');
        $session = request()->session();
        $code = $data['code'] ?? null;
        if ($code === null) {
            $school = School::query()->findOrFail($schoolId);
            $this->codes->reservePublicRegistrationDelivery($schoolId, $email);
            $directUser = $this->findDirectRestaurantUser($schoolId, $email);
            $session->forget(['restaurant.verified_lookup', 'restaurant.lookup_challenge', self::PASSWORD_CHALLENGE_SESSION_KEY]);
            if ($directUser && $this->requiresPasswordFactor($directUser)) {
                return ['status' => 'VERIFY_EMAIL', 'email' => $email];
            }

            $code = (string) random_int(100000, 999999);
            $session->put('restaurant.lookup_challenge', [
                'school_id' => $schoolId,
                'email' => $email,
                'digest' => Hash::make($code),
                'direct_account' => $directUser ? $this->directLoginFingerprint($directUser) : null,
                'expires_at' => now()->addMinutes(10)->timestamp,
                'attempts' => 0,
            ]);
            Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify(new StandardEmail([
                'from_address' => config('schooltool.noreply_email'),
                'from_name' => $school->long_name,
                'logo' => asset('/storage/images/'.$school->logo),
                'subject' => 'E-Mail für Schooltool Restaurant bestätigen',
                'markdown' => 'mails.homepage.sendCode',
                'token_2fa' => $code,
                'token-expire-time' => 10,
            ]));

            return ['status' => 'VERIFY_EMAIL', 'email' => $email];
        }

        $challenge = $session->get('restaurant.lookup_challenge', []);
        abort_unless(($challenge['school_id'] ?? null) === $schoolId && ($challenge['email'] ?? null) === $email
            && ($challenge['expires_at'] ?? 0) > now()->timestamp && ($challenge['attempts'] ?? 5) < 5, 422,
            'Der Code ist falsch oder abgelaufen.');
        $session->increment('restaurant.lookup_challenge.attempts');
        abort_unless(Hash::check($code, $challenge['digest']), 422, 'Der Code ist falsch oder abgelaufen.');

        $session->forget('restaurant.lookup_challenge');
        $directUser = $this->findDirectRestaurantUser($schoolId, $email);
        $directAccount = $challenge['direct_account'] ?? null;
        if (($data['login_after_verification'] ?? false) && $directUser && is_string($directAccount)
            && hash_equals($directAccount, $this->directLoginFingerprint($directUser))) {
            abort_if($directUser->isExplicitlyInactive(), 403, 'Die Anmeldung ist für dieses Mittagskonto nicht möglich.');
            $this->ensureCodeLoginAllowed($directUser);

            return $this->completeRestaurantLogin($directUser, $schoolId, $email, mailboxVerified: true);
        }

        $session->regenerate(true);
        $session->put('restaurant.verified_lookup', [
            'school_id' => $schoolId, 'email' => $email, 'expires_at' => now()->addMinutes(15)->timestamp,
        ]);

        return $this->checkEmail($schoolId, $email, $directUser);
    }

    public function assertVerifiedLookup(array $data): void
    {
        $proof = request()->hasSession() ? request()->session()->get('restaurant.verified_lookup', []) : [];
        abort_unless(($proof['school_id'] ?? null) === (int) $data['school_id']
            && ($proof['email'] ?? null) === $this->normalizeEmail($data['email'])
            && ($proof['expires_at'] ?? 0) > now()->timestamp, 428, 'Bitte bestätigen Sie zuerst Ihre E-Mail-Adresse.');
    }

    private function findDirectRestaurantUser(int $schoolId, string $email): ?User
    {
        return User::query()
            ->bySchoolAndRole($schoolId, 'lunch_user')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->orderBy('id')
            ->first();
    }

    private function directLoginFingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $user->getKey(),
            $user->getAuthPassword(),
            $user->auth_session_version,
        ], JSON_THROW_ON_ERROR));
    }

    private function requiresPasswordFactor(User $user): bool
    {
        return $user->is_2fa || $user->hasEnabledTwoFactorAuthentication() || $user->requiresAuthenticator();
    }

    private function ensureCodeLoginAllowed(User $user): void
    {
        abort_if($this->requiresPasswordFactor($user), 423, 'Bitte melden Sie sich zuerst mit Ihrem Kennwort an.');
    }

    /** @return array<string, mixed> */
    private function checkEmail(int $schoolId, string $normalizedEmail, ?User $directUser): array
    {
        if ($directUser) {
            $directUser->setAttribute(
                'matched_children',
                $this->childLabelsFromParentImports($this->parentImportsForEmail($schoolId, $normalizedEmail))
            );

            return [
                'status' => 'USER_FOUND',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'match_source' => 'user',
                'matched_users_count' => 1,
                'matched_users' => [$this->serializeMatchedUser($directUser)],
                'available_auth_methods' => ['code', 'password'],
            ];
        }

        $pendingUser = User::query()
            ->bySchoolAndRole($schoolId, 'lunch_candidate')
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->orderBy('id')
            ->first();

        if ($pendingUser) {
            if ($this->userCanSkipRestaurantConfirmation($pendingUser)) {
                return [
                    'status' => 'REGISTER_REQUIRED',
                    'school_id' => $schoolId,
                    'email' => $normalizedEmail,
                    'match_source' => 'existing_user',
                    'registration_source' => 'existing_user',
                    'existing_user' => $this->serializeMatchedUser($pendingUser),
                ];
            }

            return [
                'status' => 'PENDING_CONFIRMATION',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'match_source' => 'pending_candidate',
                'registration_source' => 'existing_user',
                'pending_confirmation_type' => $pendingUser->email_verified_at ? 'restaurant' : 'email',
                'message' => $pendingUser->email_verified_at
                    ? 'Diese E-Mail-Adresse ist bereits registriert. Die Freischaltung für das Restaurant ist noch ausständig.'
                    : 'Diese E-Mail-Adresse ist bereits registriert. Die E-Mail-Bestätigung ist noch ausständig.',
            ];
        }

        $matchedUsers = $this->matchedUsersFromParentEmail($schoolId, $normalizedEmail);

        if ($matchedUsers->isNotEmpty()) {
            return [
                'status' => 'USER_FOUND',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'match_source' => 'parent',
                'matched_users_count' => $matchedUsers->count(),
                'matched_users' => $matchedUsers
                    ->map(fn (User $user): array => $this->serializeMatchedUser($user))
                    ->values()
                    ->all(),
                'available_auth_methods' => ['code', 'password'],
            ];
        }

        $context = $this->resolveRegistrationContext($schoolId, $normalizedEmail);

        return [
            'status' => 'REGISTER_REQUIRED',
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'match_source' => $context['registration_source'],
            'registration_source' => $context['registration_source'],
            ...$this->registrationContextPayload($context, $normalizedEmail),
        ];
    }

    /**
     * @param  array{school_id:int|string, email:string, first_name?:?string, last_name?:?string, password?:?string, confirmation_token?:?string}  $data
     * @return array<string, mixed>
     */
    public function register(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $normalizedEmail = $this->normalizeEmail($data['email']);
        $normalizedFirstName = $this->normalizeNullableString($data['first_name'] ?? null);
        $normalizedLastName = $this->normalizeNullableString($data['last_name'] ?? null);
        $confirmationToken = $this->normalizeNullableString($data['confirmation_token'] ?? null);
        $password = $this->normalizeOptionalPassword($data['password'] ?? null);
        $context = $this->resolveRegistrationContext($schoolId, $normalizedEmail);

        return DB::transaction(function () use ($context, $schoolId, $normalizedEmail, $normalizedFirstName, $normalizedLastName, $confirmationToken, $password): array {
            $registrationSource = (string) $context['registration_source'];

            if ($confirmationToken !== null && $registrationSource !== 'new_user') {
                throw ValidationException::withMessages([
                    'data.email' => 'Die Registrierung muss neu gestartet werden.',
                ]);
            }

            if ($registrationSource === 'new_user') {
                if ($confirmationToken === null) {
                    $this->sendManualRegistrationCode($schoolId, $normalizedEmail);

                    return [
                        'status' => 'CONFIRM_EMAIL',
                        'school_id' => $schoolId,
                        'email' => $normalizedEmail,
                        'registration_source' => $registrationSource,
                        'requires_email_confirmation' => true,
                        'message' => 'Wir haben einen 6-stelligen Code an Ihre E-Mail-Adresse gesendet. Bitte bestaetigen Sie zuerst Ihre E-Mail-Adresse.',
                    ];
                }

                $this->ensureManualNameInput($normalizedFirstName, $normalizedLastName);
                $this->ensureManualRegistrationConfirmed($schoolId, $normalizedEmail, $confirmationToken);

                $user = $this->registerManualUser($schoolId, $normalizedEmail, $normalizedFirstName, $normalizedLastName, $password);
                $loggedIn = $this->completeVerifiedManualRestaurantRegistration($user, $schoolId);
                $this->forgetManualRegistration($schoolId, $normalizedEmail);

                if ($sepaResponse = $this->sepaRequiredResponse(
                    $user,
                    $schoolId,
                    $normalizedEmail,
                    'new_user',
                    $loggedIn
                        ? 'Das Mittagskonto wurde erfolgreich registriert. Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.'
                        : 'Das Mittagskonto wurde angelegt. Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.'
                )) {
                    return $sepaResponse;
                }

                return [
                    'status' => 'REGISTERED',
                    'school_id' => $schoolId,
                    'email' => $normalizedEmail,
                    'user_id' => (int) $user->id,
                    'registration_source' => $registrationSource,
                    'requires_email_confirmation' => false,
                    'logged_in' => $loggedIn,
                    'message' => $loggedIn
                        ? 'Das Mittagskonto wurde erfolgreich registriert. Sie sind jetzt angemeldet.'
                        : 'Das Mittagskonto wurde angelegt und wartet jetzt auf die Freischaltung.',
                ];
            }

            $user = match ($registrationSource) {
                'existing_user' => $this->registerExistingUser($context),
                'teacher_list' => $this->registerTeacherUser($schoolId, $normalizedEmail),
                'import116_student' => $this->registerImportStudentUser($context, $normalizedEmail),
                'import116_parent' => $this->registerImportParentUser($schoolId, $normalizedEmail, $context, $normalizedFirstName, $normalizedLastName),
                'new_user' => $this->registerManualUser($schoolId, $normalizedEmail, $normalizedFirstName, $normalizedLastName),
                default => throw ValidationException::withMessages([
                    'data.email' => 'Die E-Mail-Adresse kann nicht verarbeitet werden.',
                ]),
            };
            abort_if($user->isExplicitlyInactive(), 423, 'Dieses Benutzerkonto ist gesperrt.');

            if ($registrationSource === 'existing_user' && $user->hasRole('lunch_candidate') && ! $user->hasRole('lunch_user')) {
                if ($this->newUsersMustConfirmEmail($schoolId) && ! $this->userCanSkipRestaurantConfirmation($user)) {
                    $this->preparePendingRestaurantUser($user);
                    if ($user->hasVerifiedEmail()) {
                        $this->notifyPendingRestaurantConfirmation($user);

                        return [
                            'status' => 'PENDING_CONFIRMATION',
                            'school_id' => $schoolId,
                            'email' => $normalizedEmail,
                            'user_id' => (int) $user->id,
                            'registration_source' => $registrationSource,
                            'requires_email_confirmation' => false,
                            'message' => 'Die E-Mail-Adresse ist bestätigt. Die Freischaltung für das Restaurant steht noch aus.',
                        ];
                    }
                    $this->sendPendingRegistrationCode($user);

                    return [
                        'status' => 'CONFIRM_EMAIL',
                        'school_id' => $schoolId,
                        'email' => $normalizedEmail,
                        'user_id' => (int) $user->id,
                        'registration_source' => $registrationSource,
                        'requires_email_confirmation' => true,
                        'message' => 'Die Registrierung wartet bereits auf Ihre E-Mail-Bestaetigung. Wir haben einen neuen Code gesendet.',
                    ];
                }

                $this->activateRestaurantUser($user);

                if ($sepaResponse = $this->sepaRequiredResponse(
                    $user,
                    $schoolId,
                    $normalizedEmail,
                    $registrationSource,
                    'Das bestehende Benutzerkonto wurde fuer das Restaurant freigeschaltet. Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.'
                )) {
                    return $sepaResponse;
                }

                return [
                    'status' => 'REGISTERED',
                    'school_id' => $schoolId,
                    'email' => $normalizedEmail,
                    'user_id' => (int) $user->id,
                    'registration_source' => $registrationSource,
                    'requires_email_confirmation' => false,
                    'message' => 'Das bestehende Benutzerkonto wurde fuer das Restaurant freigeschaltet.',
                ];
            }

            if ($registrationSource === 'existing_user') {
                $this->confirmRestaurantUser($user);

                if ($sepaResponse = $this->sepaRequiredResponse(
                    $user,
                    $schoolId,
                    $normalizedEmail,
                    $registrationSource,
                    'Das bestehende Benutzerkonto wurde fuer das Restaurant freigeschaltet. Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.'
                )) {
                    return $sepaResponse;
                }

                return [
                    'status' => 'REGISTERED',
                    'school_id' => $schoolId,
                    'email' => $normalizedEmail,
                    'user_id' => (int) $user->id,
                    'registration_source' => $registrationSource,
                    'requires_email_confirmation' => false,
                    'message' => 'Das bestehende Benutzerkonto wurde fuer das Restaurant freigeschaltet.',
                ];
            }

            if ($this->newUsersMustConfirmEmail($schoolId) && ! in_array($registrationSource, ['teacher_list', 'import116_student', 'import116_parent'], true)) {
                $this->preparePendingRestaurantUser($user);
                $this->sendPendingRegistrationCode($user);

                return [
                    'status' => 'CONFIRM_EMAIL',
                    'school_id' => $schoolId,
                    'email' => $normalizedEmail,
                    'user_id' => (int) $user->id,
                    'registration_source' => $registrationSource,
                    'requires_email_confirmation' => true,
                    'message' => 'Die Registrierung wurde gespeichert. Bitte bestaetigen Sie Ihre E-Mail-Adresse mit dem zugesendeten Code.',
                ];
            }

            $this->activateRestaurantUser($user);

            if ($sepaResponse = $this->sepaRequiredResponse(
                $user,
                $schoolId,
                $normalizedEmail,
                $registrationSource,
                'Das Mittagskonto wurde erfolgreich registriert. Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.'
            )) {
                return $sepaResponse;
            }

            return [
                'status' => 'REGISTERED',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'user_id' => (int) $user->id,
                'registration_source' => $registrationSource,
                'requires_email_confirmation' => false,
                'message' => 'Das Mittagskonto wurde erfolgreich registriert.',
            ];
        });
    }

    /**
     * @param  array{school_id:int|string, email:string, token_2fa:string}  $data
     * @return array<string, mixed>
     */
    public function confirmEmail(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $normalizedEmail = $this->normalizeEmail($data['email']);
        $token = trim((string) $data['token_2fa']);

        $payload = $this->manualRegistrationPayload($schoolId, $normalizedEmail);

        if (! $payload || ($payload['status'] ?? null) !== 'pending_email_confirmation') {
            return $this->confirmPendingRegistration($schoolId, $normalizedEmail, $token);
        }

        $expiresAt = $payload['token_2fa_expires_at'] ?? null;
        if (! is_string($expiresAt) || now()->greaterThanOrEqualTo(Carbon::parse($expiresAt))
            || ($payload['session_id'] ?? null) !== session()->getId() || ($payload['attempts'] ?? 5) >= 5) {
            $this->forgetManualRegistration($schoolId, $normalizedEmail);
            abort(401, 'Der Code ist falsch oder abgelaufen.');
        }
        if (! Hash::check($token, (string) ($payload['token_hash'] ?? ''))) {
            $payload['attempts']++;
            $this->storeManualRegistrationPayload($schoolId, $normalizedEmail, $payload);
            abort(401, 'Der Code ist falsch oder abgelaufen.');
        }

        $confirmationToken = Str::random(40);

        $this->storeManualRegistrationPayload(
            $schoolId,
            $normalizedEmail,
            [
                'status' => 'email_confirmed',
                'session_id' => session()->getId(),
                'confirmation_token' => $confirmationToken,
                'confirmation_token_expires_at' => now()->addMinutes($this->manualRegistrationTtlMinutes())->toIso8601String(),
            ]
        );

        return [
            'status' => 'ENTER_USER_DATA',
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'registration_source' => 'new_user',
            'confirmation_token' => $confirmationToken,
            'requires_email_confirmation' => false,
            'message' => 'Die E-Mail-Adresse wurde bestaetigt. Bitte geben Sie jetzt Nachname und Vorname ein.',
        ];
    }

    /**
     * @param  array{school_id:int|string, new_password:string, confirm_password:string}  $data
     * @return array<string, mixed>
     */
    public function changePassword(array $data): array
    {
        $authUser = Auth::user();

        if (! $authUser instanceof User || ! $authUser->hasRole('lunch_user')) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        if ((int) $authUser->school_id !== (int) $data['school_id']) {
            abort(403, 'Sie haben keine Berechtigung.');
        }
        abort_unless(RestrictModuleSession::canChangePassword($authUser, ['lunch_user', 'lunch_candidate', 'user']), 403,
            'Ändern Sie das Kennwort nach der regulären Anmeldung im Profil.');

        app(ModulePasswordChange::class)->change($authUser, $data['new_password'], $data['current_password'] ?? null);

        return [
            'status' => 'PASSWORD_CHANGED',
            'message' => 'Passwort erfolgreich geändert.',
        ];
    }

    /**
     * @param  array{school_id:int|string, email:string, user_id:int|string}  $data
     * @return array<string, mixed>
     */
    public function sendLoginCode(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $normalizedEmail = $this->normalizeEmail($data['email']);
        $user = $this->resolveLoginUser($schoolId, $normalizedEmail, (int) $data['user_id']);
        $this->ensureCodeLoginAllowed($user);

        if ($this->normalizeEmail((string) $user->email) !== $normalizedEmail) {
            $this->sendParentLoginCode($user, $normalizedEmail);
        } else {
            session()->forget(self::PARENT_CHALLENGE_SESSION_KEY);
            $this->admin->sendEmailCode(
                $user, AdminEmailCodePurpose::RestaurantLogin, $normalizedEmail, 'Ihr Login-Code für das Restaurant', session()->getId(), portalMail: true,
            );
        }

        return [
            'status' => 'LOGIN_WITH_CODE',
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'user_id' => (int) $user->id,
            'message' => 'Wir haben einen 6-stelligen Code an Ihre E-Mail-Adresse gesendet.',
        ];
    }

    /**
     * @param  array{school_id:int|string, email:string, user_id:int|string, token_2fa:string}  $data
     * @return array<string, mixed>
     */
    public function loginWithCode(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $normalizedEmail = $this->normalizeEmail($data['email']);
        $user = $this->resolveLoginUser($schoolId, $normalizedEmail, (int) $data['user_id']);
        $this->ensureCodeLoginAllowed($user);

        $token = trim((string) $data['token_2fa']);
        $isParentLogin = $this->normalizeEmail((string) $user->email) !== $normalizedEmail;
        $tokenIsValid = $isParentLogin
            ? $this->consumeParentLoginCode($user, $normalizedEmail, $token)
            : $this->codes->verify($user, AdminEmailCodePurpose::RestaurantLogin, $normalizedEmail, $token, session()->getId());

        if (! $tokenIsValid) {
            return [
                'status' => 'RETRY_LOGIN_WITH_CODE',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'user_id' => (int) $user->id,
                'message' => 'Der Code ist falsch oder abgelaufen.',
            ];
        }

        if (! $isParentLogin) {
            $user->verifyCurrentMailbox($normalizedEmail);
        }

        return $this->completeRestaurantLogin($user, $schoolId, $normalizedEmail, mailboxVerified: ! $isParentLogin);
    }

    /**
     * @param  array{school_id:int|string, email:string, user_id?:int|string, password:string}  $data
     * @return array<string, mixed>
     */
    public function loginWithPassword(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $normalizedEmail = $this->normalizeEmail($data['email']);
        abort_unless(request()->hasSession(), 419, 'Bitte öffnen Sie die Restaurant-Anmeldung erneut.');
        $session = request()->session();
        $session->forget(self::PASSWORD_CHALLENGE_SESSION_KEY);

        if (isset($data['user_id'])) {
            $this->assertVerifiedLookup($data);
            $user = $this->resolveLoginUser($schoolId, $normalizedEmail, (int) $data['user_id']);
        } else {
            $user = $this->findDirectRestaurantUser($schoolId, $normalizedEmail);
        }

        $validPassword = (new Timebox)->call(function (Timebox $timebox) use ($data, $user): bool {
            if ($user?->getAuthPassword() && Hash::check($data['password'], $user->getAuthPassword())) {
                $timebox->returnEarly();

                return true;
            }

            return false;
        }, (int) config('auth.timebox_duration', 200000));

        if (! $validPassword) {
            return [
                'status' => 'RETRY_PASSWORD',
                'school_id' => $schoolId,
                'email' => $normalizedEmail,
                'message' => 'E-Mail-Adresse oder Kennwort ist falsch.',
            ];
        }

        abort_if($user->isExplicitlyInactive(), 403, 'Die Anmeldung ist für dieses Mittagskonto nicht möglich.');

        if (! $this->requiresPasswordFactor($user)) {
            return $this->completeRestaurantLogin($user, $schoolId, $normalizedEmail);
        }

        $authenticator = $user->hasEnabledTwoFactorAuthentication();
        $needsEnrollment = $user->requiresAuthenticator() && ! $authenticator;

        $session->regenerate(true);
        if ($needsEnrollment) {
            abort_if(Auth::guard('web')->check(), 409, 'Bitte melden Sie sich zuerst ab.');
            abort_unless($user->is_active && $user->confirmed_at, 423, 'Dieses Benutzerkonto ist noch nicht freigeschaltet.');
            $this->admin->sendEmailCode(
                $user, AdminEmailCodePurpose::RestaurantAuthenticatorEnrollment,
                $this->authenticatorEnrollment->verifiedAddress($user),
                'Authenticator-App für das Restaurant einrichten', $session->getId(), portalMail: true,
            );
        } elseif (! $authenticator) {
            abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
            $this->admin->sendEmailCode(
                $user, AdminEmailCodePurpose::RestaurantPasswordLogin, $user->email_2fa,
                'Ihr Zwei-Faktor-Code für das Restaurant', $session->getId(), portalMail: true,
            );
        }

        $session->put(self::PASSWORD_CHALLENGE_SESSION_KEY, [
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'user_id' => (int) $user->id,
            'credentials' => app(ImpersonationSession::class)->credentialFingerprint($user),
            'authenticator' => $authenticator,
            'enrollment' => $needsEnrollment ? 'email' : null,
            'expires_at' => now()->addMinutes(AdminEmailCodes::LIFETIME_MINUTES)->timestamp,
            'attempts' => 0,
        ]);

        return [
            'status' => 'VERIFY_PASSWORD_CODE', 'email' => $normalizedEmail, 'authenticator' => $authenticator,
            ...($needsEnrollment ? ['enrollment' => true] : []),
        ];
    }

    public function passwordAccountForLimit(int $schoolId, string $address, mixed $targetId): ?User
    {
        $email = $this->normalizeEmail($address);
        if ($targetId === null) {
            return $this->findDirectRestaurantUser($schoolId, $email);
        }

        $id = filter_var($targetId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 422);
        $this->assertVerifiedLookup(['school_id' => $schoolId, 'email' => $email]);

        return $this->resolveLoginUser($schoolId, $email, $id);
    }

    /**
     * @param  array{school_id:int|string, email:string, token_2fa:string}  $data
     * @return array<string, mixed>
     */
    public function verifyPasswordCode(array $data): array
    {
        $schoolId = (int) $data['school_id'];
        $email = $this->normalizeEmail($data['email']);
        abort_unless(request()->hasSession(), 419, 'Bitte öffnen Sie die Restaurant-Anmeldung erneut.');
        $session = request()->session();
        $challenge = $session->get(self::PASSWORD_CHALLENGE_SESSION_KEY);
        abort_unless(($challenge['school_id'] ?? null) === $schoolId && ($challenge['email'] ?? null) === $email
            && ($challenge['expires_at'] ?? 0) > now()->timestamp && ($challenge['attempts'] ?? 5) < 5, 423,
            'Bitte melden Sie sich zuerst mit Ihrem Kennwort an.');

        $user = $this->resolveLoginUser($schoolId, $email, $challenge['user_id']);
        $authenticator = $user->hasEnabledTwoFactorAuthentication();
        $enrollment = $challenge['enrollment'] ?? null;
        abort_unless($authenticator === $challenge['authenticator']
            && ($authenticator || $user->requiresAuthenticator() === ($enrollment !== null))
            && hash_equals($challenge['credentials'], app(ImpersonationSession::class)->credentialFingerprint($user)), 423,
            'Bitte melden Sie sich zuerst mit Ihrem Kennwort an.');

        $session->increment(self::PASSWORD_CHALLENGE_SESSION_KEY.'.attempts');
        $code = $data['token_2fa'];
        if ($enrollment === 'email') {
            $setup = $this->authenticatorEnrollment->begin($user, $code, AdminEmailCodePurpose::RestaurantAuthenticatorEnrollment);
            $session->put(self::PASSWORD_CHALLENGE_SESSION_KEY.'.enrollment', 'app');
            $session->put(self::PASSWORD_CHALLENGE_SESSION_KEY.'.attempts', 0);
            $session->put(self::PASSWORD_CHALLENGE_SESSION_KEY.'.expires_at', now()->addMinutes(AdminEmailCodes::LIFETIME_MINUTES)->timestamp);

            return [
                'status' => 'ENROLL_PASSWORD_AUTHENTICATOR', 'email' => $email,
                'qr_code_svg' => $setup['qr_code_svg'], 'manual_key' => $setup['manual_key'],
            ];
        }

        if ($enrollment === 'app') {
            $user = $this->authenticatorEnrollment->confirm($code, AdminEmailCodePurpose::RestaurantAuthenticatorEnrollment);

            return [
                ...$this->completeRestaurantLogin($user, $schoolId, $email, authenticatorVerified: true),
                'recovery_codes' => $user->recoveryCodes(),
            ];
        }

        $verified = $authenticator
            ? app(UserAuthenticator::class)->verify($user, $code)
            : $user->is_2fa && filled($user->email_2fa) && $this->codes->verify(
                $user, AdminEmailCodePurpose::RestaurantPasswordLogin, $user->email_2fa, $code, $session->getId(),
            );

        abort_unless($verified, 422, 'Der Code ist falsch oder abgelaufen.');

        return $this->completeRestaurantLogin($user, $schoolId, $email, $authenticator);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveRegistrationContext(int $schoolId, string $normalizedEmail): array
    {
        $existingUser = User::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->orderBy('id')
            ->first();

        if ($existingUser) {
            return [
                'registration_source' => 'existing_user',
                'user' => $existingUser,
            ];
        }

        $teacher = Teacher::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($teacher) {
            return [
                'registration_source' => 'teacher_list',
                'teacher' => $teacher,
            ];
        }

        $importStudent = Import116::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->orderBy('class')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->first();

        if ($importStudent) {
            return [
                'registration_source' => 'import116_student',
                'import_student' => $importStudent,
            ];
        }

        $parentImports = $this->parentImportsForEmail($schoolId, $normalizedEmail);
        if ($parentImports->isNotEmpty()) {
            return [
                'registration_source' => 'import116_parent',
                'parent_imports' => $parentImports,
            ];
        }

        return [
            'registration_source' => 'new_user',
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function registrationContextPayload(array $context, ?string $normalizedEmail = null): array
    {
        return match ($context['registration_source']) {
            'existing_user' => [
                'existing_user' => $this->serializeMatchedUser($context['user']),
            ],
            'teacher_list' => [
                'teacher' => $this->serializeTeacher($context['teacher']),
            ],
            'import116_student' => [
                'student' => $this->serializeImportStudent($context['import_student']),
            ],
            'import116_parent' => [
                'parent_contact' => $this->serializeParentImports($context['parent_imports'], $normalizedEmail),
            ],
            default => [],
        };
    }

    private function registerExistingUser(array $context): User
    {
        /** @var User $user */
        $user = $context['user'];

        return User::query()->lockForUpdate()->findOrFail($user->id);
    }

    private function registerTeacherUser(int $schoolId, string $normalizedEmail): User
    {
        $user = $this->teacherListService->createUserFromTeacher([
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
        ]);

        return $user->fresh();
    }

    private function registerImportStudentUser(array $context, string $address): User
    {
        /** @var Import116 $importStudent */
        $importStudent = $context['import_student'];
        $result = $this->import116Service->createUserFromImport116($importStudent, $address);

        return User::query()->findOrFail((int) $result['user_id']);
    }

    private function registerImportParentUser(
        int $schoolId,
        string $normalizedEmail,
        array $context,
        ?string $fallbackFirstName,
        ?string $fallbackLastName
    ): User {
        /** @var Collection<int, Import116> $parentImports */
        $parentImports = $context['parent_imports'];
        $nameParts = $this->parentNamePartsFromImports($parentImports, $normalizedEmail);
        $activeSchoolyearId = $this->activeSchoolyearIdForSchool($schoolId);

        return User::query()->create([
            'school_id' => $schoolId,
            'schoolyear_id' => $activeSchoolyearId,
            'first_name' => $nameParts['first_name'] ?? $fallbackFirstName,
            'last_name' => $nameParts['last_name'] ?? $fallbackLastName,
            'email' => $normalizedEmail,
            'password' => null,
        ]);
    }

    private function registerManualUser(int $schoolId, string $normalizedEmail, ?string $firstName, ?string $lastName, ?string $password = null): User
    {
        return User::query()->create([
            'school_id' => $schoolId,
            'schoolyear_id' => $this->activeSchoolyearIdForSchool($schoolId),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $normalizedEmail,
            'password' => $password === null ? null : Hash::make($password),
        ]);
    }

    private function completeVerifiedManualRestaurantRegistration(User $user, int $schoolId): bool
    {
        $user->verifyCurrentMailbox($user->email);
        if ($this->newUsersMustConfirmEmail($schoolId)) {
            $user->confirmed_at = null;
            $user->restaurant_confirmed_at = null;
            $user->is_active = 1;
            $user->save();

            $this->assignPendingRestaurantRole($user);
            $this->notifyPendingRestaurantConfirmation($user);

            return false;
        }

        $this->activateRestaurantUser($user);
        $this->loginRestaurantUser($user);
        app(ModulePasswordChange::class)->allowInitialPassword($user);

        return true;
    }

    private function activateRestaurantUser(User $user): void
    {
        $user->confirmed_at = $user->confirmed_at ?? now();
        $user->restaurant_confirmed_at = $user->restaurant_confirmed_at ?? now();
        $user->is_active = 1;
        $user->save();

        if ($this->assignConfirmedRestaurantRole($user)) {
            $this->sendRestaurantConfirmationEmail($user);
        }
    }

    private function confirmRestaurantUser(User $user): void
    {
        $user->restaurant_confirmed_at = $user->restaurant_confirmed_at ?? now();
        $user->is_active = 1;
        $user->save();

        if ($this->assignConfirmedRestaurantRole($user)) {
            $this->sendRestaurantConfirmationEmail($user);
        }
    }

    private function preparePendingRestaurantUser(User $user): void
    {
        $user->confirmed_at = null;
        $user->restaurant_confirmed_at = null;
        $user->is_active = 1;
        $user->save();

        $this->assignPendingRestaurantRole($user);
    }

    public function confirmPendingRestaurantUser(int $userId, string $token): bool
    {
        $user = User::query()->findOrFail($userId);

        if (! $user->hasRole('lunch_candidate')
            || ! $user->email_verified_at
            || $user->restaurant_confirmed_at
            || $user->isExplicitlyInactive()
            || ! $user->consumeToken2Fa2($token)) {
            return false;
        }

        if ($user->roles->every(fn ($role) => $role->name === 'lunch_candidate')) {
            $user->confirmed_at ??= now();
        }
        $user->restaurant_confirmed_at ??= now();
        $user->save();

        if ($this->assignConfirmedRestaurantRole($user)) {
            $this->sendRestaurantConfirmationEmail($user);
        }

        return true;
    }

    public function rejectPendingRestaurantUser(int $userId, string $token): bool
    {
        $user = User::query()->findOrFail($userId);

        if (! $user->hasRole('lunch_candidate')) {
            return false;
        }

        $roleCount = $user->roles()->count();

        if ($roleCount <= 1 && $user->hasDependencies()) {
            return false;
        }

        if (! $user->consumeToken2Fa2($token)) {
            return false;
        }

        return DB::transaction(function () use ($roleCount, $user): bool {
            if ($roleCount > 1) {
                $user->removeRole('lunch_candidate');
                $user->restaurant_confirmed_at = null;
                $user->save();

                return true;
            }

            $user->syncRoles([]);
            $user->delete();

            return true;
        });
    }

    private function assignConfirmedRestaurantRole(User $user): bool
    {
        if ($user->hasRole('lunch_candidate')) {
            $user->removeRole('lunch_candidate');
        }

        if (! $user->hasRole('lunch_user')) {
            $user->assignRole('lunch_user');

            return true;
        }

        return false;
    }

    private function assignPendingRestaurantRole(User $user): void
    {
        if ($user->hasRole('lunch_user')) {
            $user->removeRole('lunch_user');
        }

        if (! $user->hasRole('lunch_candidate')) {
            $user->assignRole('lunch_candidate');
        }
    }

    /** @return array<string, mixed> */
    private function completeRestaurantLogin(User $user, int $schoolId, string $email, ?bool $authenticatorVerified = null, bool $mailboxVerified = false): array
    {
        $this->loginRestaurantUser($user, $email, $authenticatorVerified);
        if ($mailboxVerified) {
            app(ModulePasswordChange::class)->allowInitialPassword($user);
        }

        return $this->sepaRequiredLoginResponse($user, $schoolId, $email) ?? [
            'status' => 'LOGGED_IN',
            'school_id' => $schoolId,
            'email' => $email,
            'user_id' => (int) $user->id,
            'message' => 'Sie sind jetzt angemeldet.',
        ];
    }

    private function loginRestaurantUser(User $user, ?string $loginEmail = null, ?bool $authenticatorVerified = null): void
    {
        $isParentLogin = $loginEmail !== null && $this->normalizeEmail((string) $user->email) !== $loginEmail;

        if ($authenticatorVerified === null) {
            $this->ensureCodeLoginAllowed($user);
            RestrictModuleSession::login($user, RestrictModuleSession::RESTAURANT);
            $user->rememberLogin();
        } else {
            session()->invalidate();
            Cookie::queue(Cookie::forget(Auth::guard('web')->getRecallerName()));
            $this->admin->completeLogin($user, authenticatorVerified: $authenticatorVerified);
            session()->put(RestrictModuleSession::SESSION_KEY, RestrictModuleSession::RESTAURANT);
        }

        if ($isParentLogin) {
            session()->put(RestrictRestaurantParentSession::SESSION_KEY, (int) $user->id);
            session()->put('restaurant.parent_email', $loginEmail);
        }
    }

    private function sendParentLoginCode(User $user, string $email): void
    {
        $token = (string) random_int(100000, 999999);
        $expiryMinutes = AdminEmailCodes::LIFETIME_MINUTES;
        session()->put(self::PARENT_CHALLENGE_SESSION_KEY, [
            'user_id' => (int) $user->id,
            'school_id' => (int) $user->school_id,
            'email' => $email,
            'token_hash' => Hash::make($token),
            'expires_at' => now()->addMinutes($expiryMinutes)->timestamp,
            'attempts_remaining' => 5,
        ]);

        $school = School::query()->findOrFail($user->school_id);
        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify(new StandardEmail([
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Ihr Login-Code für das Restaurant',
            'markdown' => 'mails.homepage.sendCode',
            'token_2fa' => $token,
            'token-expire-time' => $expiryMinutes,
        ]));
    }

    private function consumeParentLoginCode(User $user, string $email, string $token): bool
    {
        $challenge = session(self::PARENT_CHALLENGE_SESSION_KEY);
        if (! is_array($challenge)
            || (int) ($challenge['user_id'] ?? 0) !== (int) $user->id
            || (int) ($challenge['school_id'] ?? 0) !== (int) $user->school_id
            || ($challenge['email'] ?? null) !== $email
            || (int) ($challenge['expires_at'] ?? 0) <= now()->timestamp
            || (int) ($challenge['attempts_remaining'] ?? 0) < 1
        ) {
            session()->forget(self::PARENT_CHALLENGE_SESSION_KEY);

            return false;
        }

        if (! Hash::check($token, (string) ($challenge['token_hash'] ?? ''))) {
            $challenge['attempts_remaining']--;
            session()->put(self::PARENT_CHALLENGE_SESSION_KEY, $challenge);

            return false;
        }

        session()->forget(self::PARENT_CHALLENGE_SESSION_KEY);

        return true;
    }

    private function resolveLoginUser(int $schoolId, string $normalizedEmail, int $userId): User
    {
        $user = User::query()
            ->bySchoolAndRole($schoolId, 'lunch_user')
            ->whereKey($userId)
            ->first();

        if (! $user || $user->isExplicitlyInactive()) {
            abort(403, 'Die Anmeldung ist für dieses Mittagskonto nicht möglich.');
        }

        if (mb_strtolower(trim((string) $user->email)) === $normalizedEmail) {
            return $user;
        }

        $matchedParentUserIds = $this->matchedUsersFromParentEmail($schoolId, $normalizedEmail)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (in_array((int) $user->id, $matchedParentUserIds, true)) {
            return $user;
        }

        abort(403, 'Die Anmeldung ist für dieses Mittagskonto nicht möglich.');
    }

    private function ensureManualNameInput(?string $firstName, ?string $lastName): void
    {
        $messages = [];

        if ($firstName === null) {
            $messages['data.first_name'] = 'Bitte geben Sie den Vornamen ein.';
        }

        if ($lastName === null) {
            $messages['data.last_name'] = 'Bitte geben Sie den Nachnamen ein.';
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    private function ensureManualRegistrationConfirmed(int $schoolId, string $normalizedEmail, string $confirmationToken): void
    {
        $payload = $this->manualRegistrationPayload($schoolId, $normalizedEmail);

        if (! $payload || ($payload['status'] ?? null) !== 'email_confirmed') {
            throw ValidationException::withMessages([
                'data.email' => 'Bitte bestaetigen Sie zuerst Ihre E-Mail-Adresse.',
            ]);
        }

        $payloadToken = $payload['confirmation_token'] ?? null;
        $expiresAt = $payload['confirmation_token_expires_at'] ?? null;

        if (! is_string($payloadToken) || ! hash_equals($payloadToken, $confirmationToken) || ! is_string($expiresAt)
            || now()->greaterThanOrEqualTo(Carbon::parse($expiresAt)) || ($payload['session_id'] ?? null) !== session()->getId()) {
            $this->forgetManualRegistration($schoolId, $normalizedEmail);

            throw ValidationException::withMessages([
                'data.confirmation_token' => 'Die E-Mail-Bestaetigung ist abgelaufen. Bitte fordern Sie einen neuen Code an.',
            ]);
        }
    }

    private function sendManualRegistrationCode(int $schoolId, string $normalizedEmail): void
    {
        $school = School::query()->findOrFail($schoolId);
        $this->codes->reservePublicRegistrationDelivery($schoolId, $normalizedEmail);
        $token = (string) random_int(100000, 999999);

        $this->storeManualRegistrationPayload(
            $schoolId,
            $normalizedEmail,
            [
                'status' => 'pending_email_confirmation',
                'token_hash' => Hash::make($token),
                'token_2fa_expires_at' => now()->addMinutes($this->manualRegistrationTtlMinutes())->toIso8601String(),
                'session_id' => session()->getId(),
                'attempts' => 0,
                'confirmation_token' => null,
                'confirmation_token_expires_at' => null,
            ]
        );

        Notification::route('mail', EmailAliasResolver::resolveConfigured($normalizedEmail))->notify(new StandardEmail([
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Code zur E-Mail-Bestaetigung',
            'markdown' => 'mails.homepage.sendCode',
            'token_2fa' => $token,
            'token-expire-time' => $this->manualRegistrationTtlMinutes(),
        ]));
    }

    private function sendPendingRegistrationCode(User $user): void
    {
        $this->admin->sendEmailCode(
            $user, AdminEmailCodePurpose::RestaurantRegistration, $user->email, 'E-Mail bestätigen', session()->getId(), portalMail: true,
        );
    }

    private function confirmPendingRegistration(int $schoolId, string $email, string $code): array
    {
        $user = User::query()->bySchoolAndRole($schoolId, 'lunch_candidate')->whereRaw('LOWER(email) = ?', [$email])->first();
        abort_unless($user && ! $user->isExplicitlyInactive() && ! $user->email_verified_at && $this->codes->verify(
            $user, AdminEmailCodePurpose::RestaurantRegistration, $user->email, $code, session()->getId(),
        ), 401, 'Der Code ist falsch oder abgelaufen.');
        $user->verifyCurrentMailbox($email);
        abort_unless($user->hasVerifiedEmail(), 409, 'Die E-Mail-Adresse wurde inzwischen geändert.');
        $this->notifyPendingRestaurantConfirmation($user);

        return [
            'status' => 'PENDING_CONFIRMATION',
            'message' => 'Die E-Mail-Adresse ist bestätigt. Die Freischaltung für das Restaurant steht noch aus.',
        ];
    }

    private function notifyPendingRestaurantConfirmation(User $user): void
    {
        if (! $user->hasRole('lunch_candidate') || ! $user->email_verified_at || $user->restaurant_confirmed_at) {
            return;
        }

        $school = School::query()->findOrFail($user->school_id);
        $token = Str::uuid()->toString();
        $fullName = trim(implode(' ', array_filter([
            trim((string) $user->first_name),
            trim((string) $user->last_name),
        ])));

        $user->token_2fa_2 = $token;
        $user->token_2fa_2_expires_at = now()->addMinutes(30);
        $user->save();

        Notification::route('mail', EmailAliasResolver::resolveConfigured((string) $user->email))->notify(new StandardEmail([
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Restaurantanmeldung gespeichert',
            'markdown' => 'mails.homepage.restaurantRegistrationPending',
            'full_name' => $fullName !== '' ? $fullName : trim((string) $user->email),
            'email' => trim((string) $user->email),
            'restaurant_url' => url('/homepage/restaurant?school='.$school->short_name),
        ]));

        $confirmerEmail = $this->restaurantConfirmerEmail($user->school_id);

        if ($confirmerEmail === null) {
            return;
        }

        Notification::route('mail', EmailAliasResolver::resolveConfigured($confirmerEmail))->notify(new StandardEmail([
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Restaurantbenutzer bestaetigen',
            'markdown' => 'mails.admin.confirmRestaurantUser',
            'full_name' => $fullName !== '' ? $fullName : trim((string) $user->email),
            'email' => trim((string) $user->email),
            'confirmation_url' => URL::temporarySignedRoute('homepage.restaurant.confirm-user', now()->addMinutes(30), [
                'user_id' => $user->id,
                'token' => $token,
            ]),
            'refuse_url' => URL::temporarySignedRoute('homepage.restaurant.reject-user', now()->addMinutes(30), [
                'user_id' => $user->id,
                'token' => $token,
            ]),
        ]));
    }

    public function sendRestaurantConfirmationEmail(User $user): void
    {
        $school = School::query()->findOrFail($user->school_id);
        $fullName = trim(implode(' ', array_filter([
            trim((string) $user->first_name),
            trim((string) $user->last_name),
        ])));

        Notification::route('mail', EmailAliasResolver::resolveConfigured((string) $user->email))->notify(new StandardEmail([
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Restaurantanmeldung bestätigt',
            'markdown' => 'mails.homepage.restaurantRegistrationConfirmed',
            'full_name' => $fullName !== '' ? $fullName : trim((string) $user->email),
            'email' => trim((string) $user->email),
            'restaurant_url' => url('/homepage/restaurant?school='.$school->short_name),
        ]));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function manualRegistrationPayload(int $schoolId, string $normalizedEmail): ?array
    {
        $payload = Cache::get($this->manualRegistrationCacheKey($schoolId, $normalizedEmail));

        return is_array($payload) ? $payload : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storeManualRegistrationPayload(int $schoolId, string $normalizedEmail, array $payload): void
    {
        Cache::put(
            $this->manualRegistrationCacheKey($schoolId, $normalizedEmail),
            $payload,
            now()->addMinutes($this->manualRegistrationTtlMinutes())
        );
    }

    private function forgetManualRegistration(int $schoolId, string $normalizedEmail): void
    {
        Cache::forget($this->manualRegistrationCacheKey($schoolId, $normalizedEmail));
    }

    private function manualRegistrationCacheKey(int $schoolId, string $normalizedEmail): string
    {
        return 'restaurant:manual-registration:'.$schoolId.':'.hash('sha256', $normalizedEmail.'|'.session()->getId());
    }

    private function manualRegistrationTtlMinutes(): int
    {
        return AdminEmailCodes::LIFETIME_MINUTES;
    }

    private function activeSchoolyearIdForSchool(int $schoolId): ?int
    {
        $activeSchoolyearId = SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('active_schoolyear_id');

        return $activeSchoolyearId ? (int) $activeSchoolyearId : null;
    }

    private function newUsersMustConfirmEmail(int $schoolId): bool
    {
        return (bool) SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('restaurant_new_users_must_confirm_email');
    }

    private function restaurantConfirmerEmail(int $schoolId): ?string
    {
        $email = SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('restaurant_new_users_confirmer_email');

        return $this->normalizeNullableString($email);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sepaRequiredLoginResponse(User $user, int $schoolId, string $normalizedEmail): ?array
    {
        if (! $this->restaurantSepaMandateService->requiresMandate($user)) {
            return null;
        }

        return [
            'status' => 'SEPA_REQUIRED',
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'user_id' => (int) $user->id,
            'message' => 'Bitte erteilen Sie jetzt das SEPA-Lastschriftmandat.',
            'sepa_flow' => $this->restaurantSepaMandateService->bootstrapFlow($user, 'login'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sepaRequiredResponse(
        User $user,
        int $schoolId,
        string $normalizedEmail,
        string $registrationSource,
        string $message
    ): ?array {
        if (! $this->restaurantSepaMandateService->requiresMandate($user)) {
            return null;
        }

        return [
            'status' => 'SEPA_REQUIRED',
            'school_id' => $schoolId,
            'email' => $normalizedEmail,
            'user_id' => (int) $user->id,
            'registration_source' => $registrationSource,
            'requires_email_confirmation' => false,
            'message' => $message,
            'sepa_flow' => $this->restaurantSepaMandateService->bootstrapFlow($user, 'register'),
        ];
    }

    private function userCanSkipRestaurantConfirmation(User $user): bool
    {
        return $user->hasAdminShellAccess()
            || $user->hasRole('student');
    }

    /**
     * @return Collection<int, Import116>
     */
    private function parentImportsForEmail(int $schoolId, string $normalizedEmail): Collection
    {
        $schoolyear = $this->activeSchoolyearIdForSchool($schoolId);
        if (! $schoolyear) {
            return collect();
        }

        return Import116::query()
            ->where('school_id', $schoolId)
            ->where('schoolyear_id', $schoolyear)
            ->whereNotNull('exists_date')
            ->where(function ($query) use ($normalizedEmail): void {
                $query->whereRaw('LOWER(mother_email) = ?', [$normalizedEmail])
                    ->orWhereRaw('LOWER(father_email) = ?', [$normalizedEmail]);
            })
            ->orderBy('class')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }

    public function hasCurrentParentAccess(User $user, string $email): bool
    {
        return $this->matchedUsersFromParentEmail((int) $user->school_id, $this->normalizeEmail($email))
            ->contains(fn (User $candidate): bool => $candidate->is($user));
    }

    /**
     * @return Collection<int, User>
     */
    private function matchedUsersFromParentEmail(int $schoolId, string $normalizedEmail): Collection
    {
        /** @var array<int, array{user: User, children: array<int, string>}> $matches */
        $matches = [];

        $this->parentImportsForEmail($schoolId, $normalizedEmail)
            ->each(function (Import116 $importRow) use ($schoolId, &$matches): void {
                $linkedUser = $this->linkedLunchUserForImportStudent($schoolId, $importRow);

                if (! $linkedUser) {
                    return;
                }

                $matches[$linkedUser->id] ??= [
                    'user' => $linkedUser,
                    'children' => [],
                ];

                $childLabel = trim(implode(' ', array_filter([
                    trim((string) $importRow->first_name),
                    trim((string) $importRow->last_name),
                ])));

                if ($childLabel !== '' && ! in_array($childLabel, $matches[$linkedUser->id]['children'], true)) {
                    $matches[$linkedUser->id]['children'][] = $childLabel;
                }
            });

        return collect($matches)
            ->map(function (array $match): User {
                $user = $match['user'];
                $user->setAttribute('matched_children', $match['children']);

                return $user;
            })
            ->values();
    }

    /**
     * @param  Collection<int, Import116>  $parentImports
     * @return array<int, string>
     */
    private function childLabelsFromParentImports(Collection $parentImports): array
    {
        return $parentImports
            ->map(fn (Import116 $import): string => trim(implode(' ', array_filter([
                trim((string) $import->first_name),
                trim((string) $import->last_name),
            ]))))
            ->filter(fn (string $child): bool => $child !== '')
            ->unique()
            ->values()
            ->all();
    }

    private function linkedLunchUserForImportStudent(int $schoolId, Import116 $import): ?User
    {
        $directUserId = (int) ($import->user_id ?? 0);
        if ($directUserId > 0) {
            $directUser = User::query()
                ->bySchoolAndRole($schoolId, 'lunch_user')
                ->where('id', $directUserId)
                ->first();

            if ($directUser) {
                return $directUser;
            }
        }

        $linkedByImportId = User::query()
            ->bySchoolAndRole($schoolId, 'lunch_user')
            ->where('import116_id', (int) $import->id)
            ->orderBy('id')
            ->first();

        if ($linkedByImportId) {
            return $linkedByImportId;
        }

        $studentEmail = trim((string) ($import->email ?? ''));
        if ($studentEmail === '') {
            return null;
        }

        return User::query()
            ->bySchoolAndRole($schoolId, 'lunch_user')
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($studentEmail)])
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array{id:int, name:string, email:string, schoolclass:?string, matched_children:array<int, string>}
     */
    private function serializeMatchedUser(User $user): array
    {
        $name = trim(implode(' ', array_filter([
            trim((string) $user->first_name),
            trim((string) $user->last_name),
        ])));

        return [
            'id' => (int) $user->id,
            'name' => $name !== '' ? $name : trim((string) $user->email),
            'email' => trim((string) $user->email),
            'schoolclass' => $user->schoolclass ? (string) $user->schoolclass : null,
            'matched_children' => collect($user->getAttribute('matched_children') ?? [])
                ->filter(fn (mixed $child): bool => is_string($child) && trim($child) !== '')
                ->map(fn (string $child): string => trim($child))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{id:int, name:string, short:?string}
     */
    private function serializeTeacher(Teacher $teacher): array
    {
        return [
            'id' => (int) $teacher->id,
            'name' => trim(implode(' ', array_filter([
                trim((string) $teacher->first_name),
                trim((string) $teacher->last_name),
            ]))),
            'short' => $teacher->short ? (string) $teacher->short : null,
        ];
    }

    /**
     * @return array{id:int, name:string, schoolclass:string, email:?string}
     */
    private function serializeImportStudent(Import116 $importStudent): array
    {
        return [
            'id' => (int) $importStudent->id,
            'name' => trim(implode(' ', array_filter([
                trim((string) $importStudent->first_name),
                trim((string) $importStudent->last_name),
            ]))),
            'schoolclass' => trim((string) $importStudent->class),
            'email' => $this->normalizeNullableString($importStudent->email),
        ];
    }

    /**
     * @param  Collection<int, Import116>  $parentImports
     * @return array{name:?string, children:array<int, string>}
     */
    private function serializeParentImports(Collection $parentImports, ?string $normalizedEmail = null): array
    {
        return [
            'name' => $normalizedEmail ? $this->parentDisplayNameFromImports($parentImports, $normalizedEmail) : null,
            'children' => $parentImports
                ->map(fn (Import116 $import): string => trim(implode(' ', array_filter([
                    trim((string) $import->first_name),
                    trim((string) $import->last_name),
                ]))))
                ->filter(fn (string $child): bool => $child !== '')
                ->unique()
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, Import116>  $parentImports
     * @return array{first_name:?string, last_name:?string}
     */
    private function parentNamePartsFromImports(Collection $parentImports, string $normalizedEmail): array
    {
        $displayName = $this->parentDisplayNameFromImports($parentImports, $normalizedEmail);

        if ($displayName === null) {
            return [
                'first_name' => null,
                'last_name' => null,
            ];
        }

        $segments = preg_split('/\s+/u', $displayName) ?: [];
        $segments = array_values(array_filter($segments, fn (string $segment): bool => trim($segment) !== ''));

        if ($segments === []) {
            return [
                'first_name' => null,
                'last_name' => null,
            ];
        }

        if (count($segments) === 1) {
            return [
                'first_name' => null,
                'last_name' => $segments[0],
            ];
        }

        $lastName = array_pop($segments);

        return [
            'first_name' => trim(implode(' ', $segments)) ?: null,
            'last_name' => $lastName ?: null,
        ];
    }

    /**
     * @param  Collection<int, Import116>  $parentImports
     */
    private function parentDisplayNameFromImports(Collection $parentImports, string $normalizedEmail): ?string
    {
        $names = $parentImports
            ->map(function (Import116 $import) use ($normalizedEmail): ?string {
                if ($this->normalizeNullableString($import->mother_email) !== null
                    && mb_strtolower(trim((string) $import->mother_email)) === $normalizedEmail) {
                    return $this->normalizeNullableString($import->mother_name);
                }

                if ($this->normalizeNullableString($import->father_email) !== null
                    && mb_strtolower(trim((string) $import->father_email)) === $normalizedEmail) {
                    return $this->normalizeNullableString($import->father_name);
                }

                return null;
            })
            ->filter(fn (?string $name): bool => $name !== null)
            ->unique()
            ->values();

        return $names->count() === 1 ? $names->first() : null;
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeOptionalPassword(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return $value === '' ? null : $value;
    }
}

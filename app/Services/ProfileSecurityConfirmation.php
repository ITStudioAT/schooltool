<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;

class ProfileSecurityConfirmation
{
    public const EMAIL = 'email';

    public const PASSWORD = 'password';

    public const SEPA_EXPORT = 'sepa-export';

    public const SEPA_SETTINGS_CHANGE = 'sepa-settings-change';

    public const SEPA_ACCOUNT_STATUS = 'sepa-account-status';

    public const RESTAURANT_CANDIDATE_DELETE = 'restaurant-candidate-delete';

    public const TEACHING_BACKUP_EXPORT = 'teaching-backup-export';

    public const TEACHING_BACKUP_DELETE = 'teaching-backup-delete';

    public const TEACHING_BACKUP_RESTORE = 'teaching-backup-restore';

    public const TEACHING_BACKUP_PARTIAL_RESTORE = 'teaching-backup-partial-restore';

    public const TEACHING_BACKUP_PORTAL_RECOVERY = 'teaching-backup-portal-recovery';

    public const TEACHING_BACKUP_LEGACY_IMPORT = 'teaching-backup-legacy-import';

    public const PERSONAL_TEACHING_BACKUP_EXPORT = 'personal-teaching-backup-export';

    public const PERSONAL_TEACHING_BACKUP_RESTORE = 'personal-teaching-backup-restore';

    public const PERSONAL_TEACHING_BACKUP_DELETE = 'personal-teaching-backup-delete';

    public const PERSONAL_TEACHING_BACKUP_MAPPING = 'personal-teaching-backup-mapping';

    public const USER_ADMINISTRATION = 'user-administration';

    public const SCHOOL_ADMIN_CHANGE = 'school-admin-change';

    public const SCHOOL_LICENCE_ROLE_CHANGE = 'school-licence-role-change';

    public const SCHOOL_DELETION = 'school-deletion';

    public const SCHOOLYEAR_DELETE = 'schoolyear-delete';

    public const TIMETABLE_ACCOUNT_CHANGE = 'timetable-account-change';

    public const TEACHER_ROSTER_IMPORT = 'teacher-roster-import';

    public const IMPORT116_RESET = 'import116-reset';

    public const IMPORT116_HISTORY_DELETE = 'import116-history-delete';

    public const IMPORT116_SOURCE_DOWNLOAD = 'import116-source-download';

    public const STUDENT_EMAIL_IMPORT = 'student-email-import';

    public const ADMIN_ACCOUNT_DELETE = 'admin-account-delete';

    public const ADMIN_ACCOUNT_STATUS = 'admin-account-status';

    public const ADMIN_ACCOUNT_APPROVAL = 'admin-account-approval';

    public const ROLE_CATALOG_CHANGE = 'role-catalog-change';

    public const SPECIALIST_ADMIN_INVITATION = 'specialist-admin-invitation';

    public const MANAGED_ACCOUNT_RECOVERY = 'managed-account-recovery';

    public const MANAGED_PASSWORD_THROTTLE_RECOVERY = 'managed-password-throttle-recovery';

    public const MANAGED_AUTHENTICATOR_RECOVERY = 'managed-authenticator-recovery';

    public const TWO_FACTOR = 'two-factor';

    public const HOPPER_LINK = 'hopper-link';

    private const PROOF = 'auth.profile_confirmation';

    private const CHALLENGE = 'auth.profile_confirmation_challenge';

    private const ONE_USE_PURPOSES = [
        self::HOPPER_LINK,
        self::TEACHING_BACKUP_EXPORT, self::TEACHING_BACKUP_DELETE, self::TEACHING_BACKUP_RESTORE, self::TEACHING_BACKUP_PARTIAL_RESTORE,
        self::TEACHING_BACKUP_PORTAL_RECOVERY, self::PERSONAL_TEACHING_BACKUP_RESTORE, self::USER_ADMINISTRATION,
        self::TIMETABLE_ACCOUNT_CHANGE, self::ADMIN_ACCOUNT_DELETE, self::ADMIN_ACCOUNT_STATUS,
        self::ADMIN_ACCOUNT_APPROVAL, self::ROLE_CATALOG_CHANGE, self::TEACHING_BACKUP_LEGACY_IMPORT, self::PERSONAL_TEACHING_BACKUP_MAPPING,
        self::SCHOOL_ADMIN_CHANGE, self::SCHOOL_DELETION, self::SCHOOL_LICENCE_ROLE_CHANGE, self::TEACHER_ROSTER_IMPORT, self::IMPORT116_RESET,
        self::SCHOOLYEAR_DELETE,
        self::SEPA_EXPORT, self::SEPA_SETTINGS_CHANGE, self::SEPA_ACCOUNT_STATUS, self::RESTAURANT_CANDIDATE_DELETE,
        self::IMPORT116_HISTORY_DELETE, self::IMPORT116_SOURCE_DOWNLOAD, self::STUDENT_EMAIL_IMPORT,
        self::PERSONAL_TEACHING_BACKUP_DELETE, self::MANAGED_ACCOUNT_RECOVERY,
        self::MANAGED_AUTHENTICATOR_RECOVERY, self::MANAGED_PASSWORD_THROTTLE_RECOVERY,
    ];

    private const CONTEXT_PURPOSES = [
        self::HOPPER_LINK,
        self::TEACHING_BACKUP_PARTIAL_RESTORE, self::TEACHING_BACKUP_PORTAL_RECOVERY,
        self::TIMETABLE_ACCOUNT_CHANGE, self::ADMIN_ACCOUNT_DELETE, self::ADMIN_ACCOUNT_STATUS,
        self::ADMIN_ACCOUNT_APPROVAL, self::ROLE_CATALOG_CHANGE, self::TEACHING_BACKUP_LEGACY_IMPORT,
        self::PERSONAL_TEACHING_BACKUP_MAPPING, self::PERSONAL_TEACHING_BACKUP_RESTORE,
        self::USER_ADMINISTRATION, self::SCHOOL_ADMIN_CHANGE, self::SCHOOL_DELETION, self::SCHOOL_LICENCE_ROLE_CHANGE,
        self::SCHOOLYEAR_DELETE,
        self::TEACHER_ROSTER_IMPORT, self::IMPORT116_RESET, self::STUDENT_EMAIL_IMPORT,
        self::SEPA_EXPORT, self::SEPA_SETTINGS_CHANGE, self::SEPA_ACCOUNT_STATUS, self::IMPORT116_HISTORY_DELETE,
        self::RESTAURANT_CANDIDATE_DELETE, self::MANAGED_ACCOUNT_RECOVERY, self::MANAGED_AUTHENTICATOR_RECOVERY, self::MANAGED_PASSWORD_THROTTLE_RECOVERY,
    ];

    public function __construct(
        private readonly AdminEmailCodes $codes,
        private readonly AdminService $admin,
        private readonly UserAuthenticator $authenticator,
        private readonly ImpersonateManager $impersonation,
    ) {}

    /**
     * @param  array<string, mixed>|null  $context
     * @return array{confirmed: bool, factor?: string}
     */
    public function confirm(Request $request, User $user, ?array $context = null): array
    {
        $this->ensureBrowserIdentity($request, $user);
        $user = $user->fresh() ?? abort(403);
        $this->ensureBrowserIdentity($request, $user);
        $data = $request->validate([
            'purpose' => ['required', 'in:'.implode(',', [
                self::EMAIL, self::PASSWORD, self::SPECIALIST_ADMIN_INVITATION, self::TWO_FACTOR,
                self::PERSONAL_TEACHING_BACKUP_EXPORT, ...self::ONE_USE_PURPOSES,
            ])],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
            'passkey' => ['nullable', 'string', 'max:16000'],
            'target_id' => ['required_if:purpose,'.implode(',', [
                self::TEACHING_BACKUP_EXPORT, self::TEACHING_BACKUP_DELETE, self::TEACHING_BACKUP_RESTORE, self::TEACHING_BACKUP_PARTIAL_RESTORE,
                self::TEACHING_BACKUP_PORTAL_RECOVERY, self::PERSONAL_TEACHING_BACKUP_EXPORT, self::PERSONAL_TEACHING_BACKUP_RESTORE,
                self::PERSONAL_TEACHING_BACKUP_MAPPING, self::SCHOOL_LICENCE_ROLE_CHANGE, self::IMPORT116_HISTORY_DELETE,
                self::IMPORT116_SOURCE_DOWNLOAD, self::STUDENT_EMAIL_IMPORT,
                self::PERSONAL_TEACHING_BACKUP_DELETE, self::SEPA_ACCOUNT_STATUS, self::RESTAURANT_CANDIDATE_DELETE,
                self::MANAGED_ACCOUNT_RECOVERY, self::MANAGED_AUTHENTICATOR_RECOVERY, self::MANAGED_PASSWORD_THROTTLE_RECOVERY,
            ]), 'nullable', 'integer', 'min:1'],
        ]);
        if (! $user->getAuthPassword() || ! Hash::check($data['password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => 'Das eingegebene Kennwort ist nicht korrekt.']);
        }

        $purpose = $data['purpose'];
        abort_if(in_array($purpose, self::CONTEXT_PURPOSES, true) && $context === null, 422, 'Die Aktion konnte nicht bestätigt werden.');
        $contextHash = $this->contextHash($context);
        $targetId = isset($data['target_id']) ? (int) $data['target_id'] : null;
        $code = $data['code'] ?? null;
        $session = $request->session();
        $factor = $purpose === self::HOPPER_LINK ? $this->hopperLoginFactor($user) : $this->factor($user);
        $personalBackupChange = in_array($purpose, [self::PERSONAL_TEACHING_BACKUP_RESTORE, self::PERSONAL_TEACHING_BACKUP_DELETE], true);
        $requiresAuthenticator = $purpose === self::SPECIALIST_ADMIN_INVITATION
            || (in_array($purpose, self::ONE_USE_PURPOSES, true) && ! $personalBackupChange && $purpose !== self::HOPPER_LINK)
            || (($personalBackupChange || in_array($purpose, [self::PERSONAL_TEACHING_BACKUP_EXPORT, self::PASSWORD], true))
                && $user->requiresAuthenticator());
        abort_if($requiresAuthenticator && $factor !== 'authenticator', 428, 'Richten Sie zuerst Ihre Authenticator-App ein.');
        $passkeys = app(AdminPasskeys::class);
        if ($passkeys->required($user)) {
            $flow = 'profile.'.hash('sha256', json_encode([$purpose, $targetId, $contextHash], JSON_THROW_ON_ERROR));
            if (! isset($data['passkey'])) {
                return ['confirmed' => false, 'factor' => 'passkey', 'options' => $passkeys->options($request, $user, $flow)];
            }
            $passkeys->verify($request, $user, $flow, $data['passkey']);
        } elseif ($factor === 'authenticator') {
            if ($code === null) {
                return ['confirmed' => false, 'factor' => $factor];
            }
            if (! $this->authenticator->verify($user, $code)) {
                $this->invalidCode();
            }
        } elseif ($factor === 'email') {
            $challengeKey = self::CHALLENGE.'.'.$purpose;
            $challenge = $session->get($challengeKey);
            if ($code === null) {
                $challenge = ['nonce' => Str::random(40), 'target_id' => $targetId, 'context_hash' => $contextHash];
                $this->admin->sendEmailCode(
                    $user, AdminEmailCodePurpose::ProfileSecurityConfirmation, $user->email_2fa, 'Sicherheitsänderung bestätigen', $challenge['nonce'],
                );
                $session->put($challengeKey, $challenge);

                return ['confirmed' => false, 'factor' => $factor];
            }
            if (! is_array($challenge) || ($challenge['target_id'] ?? null) !== $targetId
                || ($challenge['context_hash'] ?? null) !== $contextHash
                || ! $this->codes->verify($user, AdminEmailCodePurpose::ProfileSecurityConfirmation, $user->email_2fa, $code, $challenge['nonce'])) {
                $this->invalidCode();
            }
            $session->forget($challengeKey);
        }

        $session->regenerate(true);
        $session->passwordConfirmed();
        $session->put(self::PROOF.'.'.$purpose, [
            'identity' => $this->fingerprint($user),
            'expires_at' => now()->addMinutes(in_array($purpose, self::ONE_USE_PURPOSES, true) ? 5 : 10)->timestamp,
            'target_id' => $targetId,
            'context_hash' => $contextHash,
            'nonce' => Str::random(40),
        ]);

        return ['confirmed' => true];
    }

    /** @param array<string, mixed>|null $context */
    public function assertConfirmed(Request $request, User $user, string $purpose, ?int $targetId = null, bool $consume = false, ?array $context = null): void
    {
        $this->ensureBrowserIdentity($request, $user);
        $proof = $request->session()->get(self::PROOF.'.'.$purpose);
        abort_unless(is_array($proof) && ($proof['expires_at'] ?? 0) > now()->timestamp
            && ($proof['target_id'] ?? null) === $targetId
            && ($proof['context_hash'] ?? null) === $this->contextHash($context)
            && hash_equals($this->fingerprint($user), $proof['identity'] ?? ''), 428,
            'Bestätigen Sie zuerst Ihr aktuelles Kennwort und, falls eingerichtet, Ihren zweiten Faktor.');
        if ($consume) {
            abort_unless(is_string($proof['nonce'] ?? null) && Cache::store('database')->add(
                'profile-security-consumed:'.$proof['nonce'], true, now()->setTimestamp($proof['expires_at']),
            ), 428, 'Bestätigen Sie die Aktion erneut.');
            $request->session()->forget(self::PROOF.'.'.$purpose);
        }
    }

    /** @param array<string, mixed>|null $context */
    private function contextHash(?array $context): ?string
    {
        return $context === null ? null : hash('sha256', json_encode($context, JSON_THROW_ON_ERROR));
    }

    public function requireExistingFactorConfirmation(Request $request, User $user): void
    {
        if ($this->factor($user) !== null) {
            $this->assertConfirmed($request, $user, self::TWO_FACTOR);
        }
    }

    public static function clear(Session $session): void
    {
        $session->forget([self::PROOF, self::CHALLENGE]);
    }

    public function ensureBrowserIdentity(Request $request, User $user): void
    {
        abort_unless($request->hasSession() && ! $this->impersonation->isImpersonating()
            && Auth::guard('web')->id() === $user->getAuthIdentifier() && ! $user->isExplicitlyInactive(),
            403, 'Diese Änderung ist nur im eigenen angemeldeten Browser möglich.');
    }

    private function factor(User $user): ?string
    {
        if ($user->hasEnabledTwoFactorAuthentication()) {
            return 'authenticator';
        }
        if ($user->is_2fa) {
            return $this->emailFactor($user);
        }

        return null;
    }

    private function hopperLoginFactor(User $user): ?string
    {
        if ($user->usesLoginAuthenticator()) {
            return 'authenticator';
        }
        if ($user->usesLoginEmailFactor()) {
            return $this->emailFactor($user);
        }

        abort_unless($user->allowsAdminPasswordSession(), 428, 'Bestätigen Sie den zweiten Faktor für dieses Konto.');

        return null;
    }

    private function emailFactor(User $user): string
    {
        abort_unless(filled($user->email_2fa) && strcasecmp($user->email, $user->email_2fa) !== 0, 423,
            'Für dieses Konto ist keine gültige zweite E-Mail-Adresse hinterlegt.');

        return 'email';
    }

    private function fingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $user->id, $user->school_id, $user->email, $user->getAuthPassword(),
            (bool) $user->is_2fa, $user->email_2fa, $user->auth_session_version,
            $user->hasEnabledTwoFactorAuthentication() ? $user->authenticator()->two_factor_secret : null,
        ], JSON_THROW_ON_ERROR));
    }

    private function invalidCode(): never
    {
        throw ValidationException::withMessages(['code' => 'Der Code ist falsch oder abgelaufen.']);
    }
}

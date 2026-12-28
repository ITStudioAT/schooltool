<?php

namespace App\Models;

use App\Enums\AdminTileColorScheme;
use App\Notifications\StandardEmail;
use App\Services\AccessScopeService;
use App\Services\EmailAliasResolver;
use App\Traits\UserTrait;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lab404\Impersonate\Models\Impersonate as ImpersonateTrait;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property int $school_id
 * @property int|null $schoolyear_id
 * @property int|null $register_id
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $remember_token
 * @property string|null $auth_session_version
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $shared_authenticator_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property bool $use_school_color_for_admin_ui
 * @property AdminTileColorScheme|null $admin_tile_color_scheme
 * @property bool|null $admin_tile_animations_enabled
 * @property string|null $last_name
 * @property string|null $first_name
 * @property string|null $phone
 * @property Carbon|null $sepa_at
 * @property string|null $login_at
 * @property string|null $login_ip
 * @property int|null $is_2fa
 * @property string|null $token_2fa
 * @property Carbon|null $token_2fa_expires_at
 * @property string|null $token_2fa_2
 * @property string|null $token_2fa_2_expires_at
 * @property string|null $email_2fa
 * @property string|null $email_2fa_verified_at
 * @property bool|int|null $is_active
 * @property string|null $register_started_at
 * @property string|null $register_as
 * @property string|null $confirmed_at
 * @property Carbon|null $restaurant_requested_at
 * @property Carbon|null $restaurant_confirmed_at
 * @property string|null $uuid
 * @property string|null $uuid_at
 * @property-read string $full_name
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read Collection<int, RegisterDateBooking> $registerDateBookings
 * @property-read int|null $register_date_bookings_count
 * @property-read Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read Register|null $selectedRegister
 * @property-read School|null $selectedSchool
 * @property-read Schoolyear|null $selectedSchoolyear
 * @property-read Collection<int, PersonalAccessToken> $tokens
 * @property-read int|null $tokens_count
 *
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User permission($permissions, $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User role($roles, $guard = null, $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereConfirmedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail2fa($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail2faVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereFirstName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereIs2fa($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLastName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLoginAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLoginIp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRegisterAs($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRegisterId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRegisterStartedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRestaurantConfirmedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereSchoolId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereSchoolyearId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereToken2fa($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereToken2fa2($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereToken2fa2ExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereToken2faExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUuidAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutPermission($permissions)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutRole($roles, $guard = null)
 * @method bool hasRole(string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection $roles, string|null $guard = null)
 * @method bool hasAnyRole(string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection $roles, string|null $guard = null)
 * @method bool hasAllRoles(string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection $roles, string|null $guard = null)
 * @method \Illuminate\Database\Eloquent\Collection|\Spatie\Permission\Models\Role[] getRoleNames()
 *
 * @mixin HasRoles
 * @mixin IdeHelperUser
 *
 * @property string|null $sex
 * @property string $schoolclass
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User bySchoolAndRole($schoolId, $roleName)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereSchoolclass($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereSex($value)
 *
 * @property string|null $short
 * @property array<array-key, mixed>|null $restaurant_booking_defaults
 * @property array<array-key, int>|null $hopper_account_ids
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User teachers($school_id = null)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereShort($value)
 *
 * @mixin \Eloquent
 */
class User extends Authenticatable implements MustVerifyEmailContract, PasskeyUser
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use ImpersonateTrait;
    use MustVerifyEmail;
    use Notifiable;
    use PasskeyAuthenticatable;

    public const SPECIALIST_ADMIN_ROLES = [
        'register_admin',
        'teaching_admin',
        'materials_admin',
        'lunch_admin',
        'studentstimetables_admin',
        'studentstimetables_moderator',
    ];

    private const AUTHENTICATOR_ROLES = ['admin', 'super_admin', 'teacher', ...self::SPECIALIST_ADMIN_ROLES];

    use TwoFactorAuthenticatable {
        hasEnabledTwoFactorAuthentication as private hasStandaloneAuthenticator;
        recoveryCodes as private standaloneRecoveryCodes;
    }
    use UserTrait;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $guard_name = 'web';

    protected $fillable = [
        'school_id',
        'schoolyear_id',
        'register_id',
        'email',
        'password',
        'last_name',
        'first_name',
        'short',
        'phone',
        'sex',
        'schoolclass',
        'register_as',
        'import116_id',
        'teaching_active_semester',
        'teaching_count_for_semester_2_date',
        'teaching_behaviour',
        'teaching_behaviour_by_schoolyear',
        'teaching_notifications',
        'teaching_notifications_by_schoolyear',
        'teaching_show_behaviour',
        'teaching_grade_columns_by_schoolyear',
        'teaching_student_grade_columns_by_schoolyear',
        'materials_pagination_number',
        'restaurant_foods_pagination_number',
    ];

    // Protected fields that should NOT be mass assignable:
    // email_verified_at, confirmed_at, is_2fa, token_2fa, token_2fa_expires_at,
    // token_2fa_2, token_2fa_2_expires_at, email_2fa, email_2fa_verified_at,
    // is_active, uuid, uuid_at, login_at, login_ip, remember_token, register_started_at
    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'restaurant_requested_at',
        'password',
        'remember_token',
        'auth_session_version',
        'mailbox_proof',
        'token_2fa',
        'token_2fa_expires_at',
        'token_2fa_2',
        'token_2fa_2_expires_at',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'shared_authenticator_id',
        'sharedAuthenticator',
        'uuid',
        'uuid_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('school_id') || ($user->isDirty('is_active') && ! $user->isExplicitlyInactive())) {
                abort_if(School::onlyTrashed()->whereKey([$user->school_id, $user->getOriginal('school_id')])->exists(),
                    409, 'Das Konto gehört zu einer archivierten Schule.');
            }
            if ($user->exists && $user->isDirty(['email', 'school_id', 'email_verified_at'])) {
                $user->mailbox_proof = null;
            }
            if ($user->exists && $user->isDirty('school_id')) {
                $user->sepa_at = null;
                $user->restaurant_requested_at = null;
            }
        });

        static::updating(function (User $user): void {
            if (! $user->isDirty('is_active')) {
                return;
            }

            if ($user->isExplicitlyInactive()) {
                $user->forceFill([
                    'auth_session_version' => (string) Str::uuid(),
                    'remember_token' => null,
                    'token_2fa' => null,
                    'token_2fa_expires_at' => null,
                    'token_2fa_2' => null,
                    'token_2fa_2_expires_at' => null,
                ]);
            }

            $previous = $user->getOriginal('is_active');
            if ($user->isExplicitlyInactive() || ($previous !== null && ! (bool) $previous)) {
                $user->tokens()->delete();
            }
        });
    }

    public function isExplicitlyInactive(): bool
    {
        return $this->is_active !== null && ! (bool) $this->is_active;
    }

    public function authSessionKey(string $guard): string
    {
        return 'auth.session_version.'.$guard.'.'.$this->getAuthIdentifier();
    }

    public function matchesAuthSession(Session $session, string $guard): bool
    {
        $key = $this->authSessionKey($guard);

        return $session->exists($key) && $session->get($key) === $this->auth_session_version;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'login_second_factor_enabled' => 'boolean',
            'restaurant_requested_at' => 'datetime',
            'restaurant_confirmed_at' => 'datetime',
            'token_2fa_expires_at' => 'datetime',
            'sepa_at' => 'datetime',
            'teaching_behaviour' => 'array',
            'teaching_behaviour_by_schoolyear' => 'array',
            'teaching_notifications' => 'array',
            'teaching_notifications_by_schoolyear' => 'array',
            'teaching_show_behaviour' => 'boolean',
            'teaching_curricula_enabled' => 'boolean',
            'teaching_show_attendance' => 'boolean',
            'teaching_show_works' => 'boolean',
            'teaching_show_games' => 'boolean',
            'teaching_show_evening_school' => 'boolean',
            'teaching_grade_columns_by_schoolyear' => 'array',
            'teaching_student_grade_columns_by_schoolyear' => 'array',
            'restaurant_booking_defaults' => 'array',
            'hopper_account_ids' => 'array',
            'students_timetables_teacher_listed' => 'boolean',
            'use_school_color_for_admin_ui' => 'boolean',
            'admin_tile_color_scheme' => AdminTileColorScheme::class,
            'admin_tile_animations_enabled' => 'boolean',
            'materials_calendar_show_timetable' => 'boolean',
            'materials_calendar_show_month_timetable' => 'boolean',
        ];
    }

    public function scopeTeachers($query, $school_id = null)
    {
        $query->role('teacher');

        if ($school_id) {
            $query->where('school_id', $school_id);
        }

        return $query;
    }

    public function scopeBySchoolAndRole($query, $schoolId, $roleName)
    {
        return $query->where('school_id', $schoolId)
            ->whereHas('roles', function ($q) use ($roleName) {
                $q->where('name', $roleName);
            });
    }

    public function selectedSchool(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_id');
    }

    public function selectedSchoolyear(): BelongsTo
    {
        return $this->belongsTo(Schoolyear::class, 'schoolyear_id');
    }

    public function selectedRegister(): BelongsTo
    {
        return $this->belongsTo(Register::class, 'register_id');
    }

    public function teachingCourseStudents(): HasMany
    {
        return $this->hasMany(TeachingCourseStudent::class);
    }

    public function registerDateBookings(): HasMany
    {
        return $this->hasMany(RegisterDateBooking::class);
    }

    public function getFullNameAttribute(): string
    {
        $firstName = trim((string) $this->first_name);
        $lastName = trim((string) $this->last_name);
        $fullName = trim(implode(' ', array_filter([$firstName, $lastName])));

        if ($fullName !== '') {
            return $fullName;
        }

        return trim((string) $this->email);
    }

    public function import116(): BelongsTo
    {
        return $this->belongsTo(Import116::class);
    }

    public function teachingSchemas(): HasMany
    {
        return $this->hasMany(TeachingSchema::class);
    }

    public function teachingGradeCalculationMode(): string
    {
        return data_get($this->teaching_grade_columns_by_schoolyear, 'calculation_mode') === 'proposed'
            ? 'proposed'
            : 'legacy';
    }

    public function schoolUserLicences(): HasMany
    {
        return $this->hasMany(SchoolUserLicence::class);
    }

    public function restaurantSepaMandates(): HasMany
    {
        return $this->hasMany(RestaurantSepaMandate::class);
    }

    public function materialCards(): HasMany
    {
        return $this->hasMany(MaterialCard::class);
    }

    public function materialWorkspaces(): HasMany
    {
        return $this->hasMany(MaterialWorkspace::class);
    }

    public function shouldDelete(): bool
    {

        if (count($this->roles) > 0) {
            abort(403, 'Benutzer kann nicht gelöscht werden, da er noch Rollen inne hat.');
        }
        $this->delete();

        return true;
    }

    public function sendVerificationEmail(bool $keepActiveLink = false, ?Closure $reserveResend = null): void
    {
        $token = $keepActiveLink ? $this->resendEmailVerificationToken($reserveResend) : $this->issueEmailVerificationToken();
        if ($token === null) {
            return;
        }

        $data = [
            'from_address' => config('mail.from.address'),
            'from_name' => config('mail.from.name'),
            'subject' => 'E-Mail-Verifikation',
            'markdown' => 'spa::mails.admin.sendEmailVerification',
            'url' => rtrim(config('app.url'), '/').'/admin/email_verification#token='.$token,
            'token-expire-time' => config('spa.token_expire_time'),
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($this->email))->notify(new StandardEmail($data));
    }

    public function verifyCurrentMailbox(string $address): void
    {
        if (! $this->exists || $this->hasCurrentMailboxProof() || $this->isDirty(['email', 'school_id'])
            || blank($address) || strcasecmp(trim((string) $this->email), trim($address)) !== 0) {
            return;
        }

        $attributes = ['email_verified_at' => $this->email_verified_at ?? now(), 'mailbox_proof' => $this->mailboxProofDigest()];
        if (self::query()->whereKey($this->id)->where('email', $this->email)->where('school_id', $this->school_id)
            ->where('email_verified_at', $this->getRawOriginal('email_verified_at'))
            ->update($attributes) === 1) {
            $this->forceFill($attributes)->syncOriginalAttributes(array_keys($attributes));
        }
    }

    public function hasCurrentMailboxProof(): bool
    {
        return $this->hasVerifiedEmail() && filled($this->email) && is_string($this->mailbox_proof)
            && hash_equals($this->mailbox_proof, $this->mailboxProofDigest());
    }

    private function mailboxProofDigest(): string
    {
        return hash('sha256', json_encode([(int) $this->id, (int) $this->school_id, $this->email], JSON_THROW_ON_ERROR));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->sendVerificationEmail();
    }

    public function issueEmailVerificationToken(): string
    {
        $token = $this->getKey().'.'.bin2hex(random_bytes(32));
        $this->uuid = $this->emailVerificationDigest($token);
        $this->uuid_at = now();
        $this->save();

        return $token;
    }

    public function matchesEmailVerificationToken(string $token): bool
    {
        return $this->hasActiveVerificationToken()
            && (hash_equals($this->uuid, $this->emailVerificationDigest($token))
                || hash_equals($this->emailVerificationResendToken(), $token));
    }

    private function hasActiveVerificationToken(): bool
    {
        return $this->uuid !== null && $this->uuid_at !== null
            && Carbon::parse($this->uuid_at)->gt(now()->subMinutes(config('spa.token_expire_time')));
    }

    private function resendEmailVerificationToken(?Closure $reserveResend): ?string
    {
        return DB::transaction(function () use ($reserveResend): ?string {
            $user = self::query()->lockForUpdate()->find($this->id);
            if (! $user || $user->isExplicitlyInactive() || $user->hasCurrentMailboxProof()
                || $user->email !== $this->email || $user->school_id !== $this->school_id) {
                return null;
            }

            if ($reserveResend && ! $reserveResend()) {
                return null;
            }

            return $user->hasActiveVerificationToken() ? $user->emailVerificationResendToken() : $user->issueEmailVerificationToken();
        });
    }

    private function emailVerificationResendToken(): string
    {
        $digest = $this->emailVerificationDigest('email-verification-resend:'.$this->uuid);

        return $this->id.'.'.hash_hmac('sha256', $digest, (string) config('app.key'));
    }

    private function emailVerificationDigest(string $token): string
    {
        return hash('sha256', json_encode([$this->school_id, $this->email, $this->auth_session_version, $token], JSON_THROW_ON_ERROR));
    }

    public static function redeemEmailVerificationToken(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $user = self::query()->lockForUpdate()->find((int) Str::before($token, '.'));
            abort_unless($user?->matchesEmailVerificationToken($token), 403, 'Der Bestätigungslink ist ungültig oder abgelaufen.');

            $alreadyVerified = $user->hasCurrentMailboxProof();
            $user->emailVerified();

            return ! $alreadyVerified && $user->hasCurrentMailboxProof();
        });
    }

    public function emailVerified(): bool
    {
        $this->uuid = null;
        $this->uuid_at = null;
        $this->save();
        $this->verifyCurrentMailbox((string) $this->email);

        return true;
    }

    public function hasDependencies(): bool
    {
        if (RegisterDateBooking::where('user_id', $this->id)->count() > 0) {
            return true;
        }

        return false;
    }

    public function canImpersonate(): bool
    {
        return $this->hasRole('super_admin');
    }

    public function canBeImpersonated(): bool
    {
        return true;
    }

    public function requiresAuthenticator(): bool
    {
        return $this->hasAnyRole(self::AUTHENTICATOR_ROLES);
    }

    public function usesLoginAuthenticator(): bool
    {
        return $this->login_second_factor_enabled && $this->hasEnabledTwoFactorAuthentication();
    }

    public function usesLoginEmailFactor(): bool
    {
        return $this->login_second_factor_enabled && $this->is_2fa;
    }

    public function allowsAdminPasswordSession(): bool
    {
        return ! $this->login_second_factor_enabled || ($this->usesLoginEmailFactor() && ! $this->hasEnabledTwoFactorAuthentication() && ! $this->hasPasskeysEnabled());
    }

    public function needsAuthenticatorSession(): bool
    {
        return $this->shared_authenticator_id !== null || $this->requiresAuthenticator() || (bool) $this->login_second_factor_enabled;
    }

    public function sharedAuthenticator(): BelongsTo
    {
        return $this->belongsTo(SharedAuthenticator::class);
    }

    public function authenticator(): self|SharedAuthenticator
    {
        return $this->shared_authenticator_id === null ? $this : $this->sharedAuthenticator ?? abort(423);
    }

    public function hasEnabledTwoFactorAuthentication(): bool
    {
        return $this->shared_authenticator_id !== null || $this->hasStandaloneAuthenticator();
    }

    public function recoveryCodes(): array
    {
        $authenticator = $this->authenticator();
        if ($authenticator->two_factor_recovery_codes === null) {
            return [];
        }

        if ($authenticator instanceof SharedAuthenticator) {
            abort_unless($authenticator->belongsToInstallation(), 423);

            return json_decode(Fortify::currentEncrypter()->decrypt($authenticator->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->standaloneRecoveryCodes();
    }

    public function hasAdminShellAccess(): bool
    {
        if ($this->hasRole('super_admin')) {
            return true;
        }

        $hasAdminRole = $this->relationLoaded('roles')
            ? $this->roles->contains(fn ($role): bool => (bool) ($role->is_admin ?? false))
            : $this->roles()->where('is_admin', true)->exists();

        return $hasAdminRole
            || $this->hasAnyRole(app(AccessScopeService::class)->roleNamesForScope('admin_shell_access'));
    }
}

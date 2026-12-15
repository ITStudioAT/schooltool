<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserGroupMember;
use App\Notifications\StandardEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TeacherListService
{
    private const ENROLLMENT_SESSION = 'login.teacher_authenticator_enrollment';

    public function create(int $schoolId, array $data): Teacher
    {
        $short = trim((string) ($data['short'] ?? ''));
        if ($short !== '') {
            $shortExists = Teacher::where('school_id', $schoolId)
                ->where('short', $short)
                ->exists();

            if ($shortExists) {
                abort(409, 'Das Kurzzeichen wird bereits verwendet');
            }

            $data['short'] = $short;
        } else {
            $data['short'] = null;
        }

        $emailExists = Teacher::where('school_id', $schoolId)
            ->where('email', $data['email'])
            ->exists();

        if ($emailExists) {
            abort(409, 'Die E-Mail-Adresse wird bereits verwendet');
        }

        $data['school_id'] = $schoolId;

        return Teacher::create($data);
    }

    public function update(int $schoolId, array $data): Teacher
    {
        $teacher = Teacher::findOrFail($data['id']);
        $short = trim((string) ($data['short'] ?? ''));

        if ($teacher->school_id !== $schoolId) {
            abort(401, 'Diese Änderung kann nicht durchgeführt werden.');
        }

        if ($short !== (string) ($teacher->short ?? '')) {
            if ($short !== '') {
                $shortExists = Teacher::where('school_id', $schoolId)
                    ->whereNot('id', $data['id'])
                    ->where('short', $short)
                    ->exists();

                if ($shortExists) {
                    abort(409, 'Das Kurzzeichen des Lehrers existiert bereits.');
                }
            }
        }

        if ($data['email'] !== $teacher->email) {
            $emailExists = Teacher::where('school_id', $schoolId)
                ->whereNot('id', $data['id'])
                ->where('email', $data['email'])
                ->exists();

            if ($emailExists) {
                abort(409, 'Die E-Mail des Lehrers existiert bereits.');
            }
        }

        $teacher->update([
            'short' => $short !== '' ? $short : null,
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'],
            'email' => $data['email'],
        ]);

        return $teacher;
    }

    public function previewDeletion(User $actor, array $ids): array
    {
        return $this->deletionPlan($actor, $ids)['preview'];
    }

    public function deleteTeachers(Request $request, User $actor, array $ids, string $preview, bool $timetable = false): void
    {
        DB::transaction(function () use ($request, $actor, $ids, $preview, $timetable): void {
            School::query()->lockForUpdate()->findOrFail($actor->school_id);
            $plan = $this->deletionPlan($actor, $ids, lock: true);
            TeacherBulkActionPreview::assertMatches($plan['preview']['preview'], $preview);

            $security = app(ProfileSecurityConfirmation::class);
            if ($timetable) {
                $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                    $plan['teachers']->sole()->id, consume: true, context: ['action' => 'remove-imported', 'preview' => $preview]);
            } else {
                $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
                    consume: true, context: UserService::accountSelection($ids) + ['scope' => 'teacher_list', 'preview' => $preview]);
            }

            $accounts = app(UserService::class);
            foreach ($plan['teachers'] as $teacher) {
                $accounts->recordSecurityEvent($actor, 'imported_teacher_deleted', $teacher->id,
                    $this->deletionState($teacher), ['deleted' => true]);
                $teacher->delete();
            }
        }, attempts: 3);
    }

    private function deletionPlan(User $actor, array $ids, bool $lock = false): array
    {
        $ids = UserService::accountSelection($ids)['ids'];
        abort_if($ids === [], 422, 'Wählen Sie mindestens eine Lehrkraft aus.');
        $teachers = Teacher::query()
            ->where('school_id', $actor->school_id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
        abort_unless($teachers->count() === count($ids), 404, 'Mindestens eine Lehrkraft wurde an Ihrer Schule nicht gefunden.');

        $groups = UserGroupMember::query()
            ->where('school_id', $actor->school_id)
            ->where('member_provider', UserGroupMember::PROVIDER_TEACHER_LIST_TEACHER)
            ->whereIn('member_ref', array_map(fn (int $id): string => 'teacher_list.teacher:'.$id, $ids))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('id');
        abort_if($groups->isNotEmpty(), 409, 'Die Auswahl enthält Lehrkräfte mit Gruppenmitgliedschaften.');

        $linkedUsers = User::query()->where('school_id', $actor->school_id)
            ->whereIn(DB::raw('LOWER(TRIM(email))'), $teachers->map(fn (Teacher $teacher): string => mb_strtolower(trim($teacher->email))))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->pluck('id');
        abort_if($linkedUsers->isNotEmpty(), 409, 'Für mindestens eine Lehrkraft in der Auswahl besteht bereits ein Konto.');

        $items = $teachers->map(fn (Teacher $teacher): array => ['id' => $teacher->id] + $this->deletionState($teacher))->all();

        return [
            'teachers' => $teachers,
            'preview' => [
                'ids' => $ids,
                'items' => $items,
                'preview' => TeacherBulkActionPreview::fingerprint($actor, 'teacher-list-delete', $items),
            ],
        ];
    }

    private function deletionState(Teacher $teacher): array
    {
        return $teacher->only(['short', 'last_name', 'first_name', 'email', 'is_active']);
    }

    public function requestEnrollmentCode(int $schoolId, string $email): void
    {
        app(Timebox::class)->call(function () use ($schoolId, $email): void {
            try {
                $this->sendCode($schoolId, $email);
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [404, 429], true)) {
                    Log::warning('A teacher enrollment code could not be queued.', ['status' => $exception->getStatusCode()]);
                }
            } catch (Throwable $exception) {
                Log::warning('A teacher enrollment code could not be queued.', ['exception_type' => $exception::class]);
            }
        }, 400_000);
    }

    public function issueActivationCode(Teacher $teacher, User $issuer): string
    {
        abort_unless($this->canAuthorizeEnrollment($issuer, (int) $teacher->school_id), 403);
        $cache = Cache::store('database');
        $key = $this->activationKey($teacher->id);
        $code = bin2hex(random_bytes(16));
        $stored = $cache->lock($key.':lock', 10)->get(fn (): bool => $cache->put(
            $key, [
                'digest' => $this->activationDigest($teacher, $code),
                'issuer_id' => $issuer->id,
                'issuer_credentials' => app(ImpersonationSession::class)->credentialFingerprint($issuer),
            ], now()->addDay(),
        ));
        abort_unless($stored, 503, 'Der Freigabecode konnte nicht gespeichert werden.');

        return $code;
    }

    public function beginEnrollment(int $schoolId, string $email, string $code, ?string $activationCode, TwoFactorAuthenticationProvider $provider, ?string $password = null): ?array
    {
        abort_if(Auth::guard('web')->check(), 409);

        return app(Timebox::class)->call(function (Timebox $timebox) use ($schoolId, $email, $code, $activationCode, $provider, $password): ?array {
            try {
                $teacher = Teacher::where('school_id', $schoolId)->where('email', $email)->where('is_active', true)->first();
                if (! $teacher || $activationCode === null || User::where('school_id', $schoolId)->where('email', $email)->exists()) {
                    return null;
                }
                $activation = $this->activationDigest($teacher, $activationCode);
                if (! $this->activationIsValid($teacher->id, $schoolId, $activation)
                    || ! $this->consumeToken($teacher, $code)) {
                    return null;
                }
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() === 429) {
                    return null;
                }

                throw $exception;
            }

            if ($password !== null) {
                $user = $this->activateTeacher([
                    'teacher_id' => $teacher->id, 'school_id' => $schoolId, 'email' => $teacher->email, 'activation' => $activation,
                ], $password);
                app(AdminService::class)->completeLogin($user, adminPasswordVerified: true);
                $timebox->returnEarly();

                return ['step' => 'LOGIN_SUCCESS'];
            }

            $secret = $provider->generateSecretKey((int) config('fortify-options.two-factor-authentication.secret-length', 16));
            $encryptedSecret = Fortify::currentEncrypter()->encrypt($secret);
            $account = new User(['email' => $teacher->email]);
            $account->two_factor_secret = $encryptedSecret;
            session()->regenerate(true);
            session()->put(self::ENROLLMENT_SESSION, [
                'teacher_id' => $teacher->id,
                'school_id' => $teacher->school_id,
                'email' => $teacher->email,
                'secret' => $encryptedSecret,
                'activation' => $activation,
                'expires_at' => now()->addMinutes(10)->timestamp,
            ]);
            $timebox->returnEarly();

            return ['qr_code_svg' => $account->twoFactorQrCodeSvg(), 'manual_key' => $secret];
        }, 400_000);
    }

    public function confirmEnrollment(string $code, TwoFactorAuthenticationProvider $provider): User
    {
        abort_if(Auth::guard('web')->check(), 409);
        $pending = session()->get(self::ENROLLMENT_SESSION, []);
        abort_unless(($pending['expires_at'] ?? 0) > now()->timestamp, 401, 'Die Einrichtung ist abgelaufen. Starten Sie die Anmeldung erneut.');

        if (! $provider->verify(Fortify::currentEncrypter()->decrypt($pending['secret']), $code)) {
            throw ValidationException::withMessages(['code' => 'Der Authenticator-Code ist ungültig.']);
        }

        $account = $this->activateTeacher($pending);
        session()->forget(self::ENROLLMENT_SESSION);

        return $account;
    }

    private function activateTeacher(array $pending, #[\SensitiveParameter] ?string $password = null): User
    {
        $cache = Cache::store('database');
        $key = $this->activationKey($pending['teacher_id']);
        $account = $cache->lock($key.':lock', 10)->get(function () use ($pending, $key, $cache, $password): User {
            return DB::transaction(function () use ($pending, $key, $cache, $password): User {
                abort_unless(isset($pending['activation']) && $this->activationIsValid($pending['teacher_id'],
                    $pending['school_id'], $pending['activation'], lockIssuer: true),
                    401, 'Die Freigabe ist abgelaufen oder wurde widerrufen.');

                $teacher = Teacher::query()->whereKey($pending['teacher_id'])->where('school_id', $pending['school_id'])
                    ->where('email', $pending['email'])->where('is_active', true)->lockForUpdate()->first();
                abort_unless($teacher && $teacher->email === $pending['email'], 401, 'Die Einrichtung ist abgelaufen.');

                $account = $this->createUserFromTeacher(['school_id' => $teacher->school_id, 'email' => $teacher->email]);
                $account->verifyCurrentMailbox($teacher->email);
                $account->assignRole('teacher');
                if ($password !== null) {
                    $account->setPassword($password);
                } else {
                    $account->forceFill([
                        'two_factor_secret' => $pending['secret'],
                        'two_factor_confirmed_at' => now(),
                        'two_factor_recovery_codes' => UserAuthenticator::newRecoveryCodes(),
                        'login_second_factor_enabled' => true,
                    ])->save();
                }
                abort_unless($cache->forget($key), 409, 'Die Freigabe ist abgelaufen.');

                return $account;
            });
        });
        abort_if($account === false, 429, 'Die Freigabe wird bereits verarbeitet.');

        return $account;
    }

    private function activationIsValid(int $teacherId, int $schoolId, string $digest, bool $lockIssuer = false): bool
    {
        $grant = Cache::store('database')->get($this->activationKey($teacherId));
        if (! is_array($grant) || ! hash_equals($grant['digest'], $digest)) {
            return false;
        }

        $issuer = User::query()->when($lockIssuer, fn ($query) => $query->lockForUpdate())->find($grant['issuer_id']);

        return $issuer && $this->canAuthorizeEnrollment($issuer, $schoolId)
            && hash_equals($grant['issuer_credentials'], app(ImpersonationSession::class)->credentialFingerprint($issuer));
    }

    private function canAuthorizeEnrollment(User $issuer, int $schoolId): bool
    {
        return (int) $issuer->school_id === $schoolId && $issuer->is_active && $issuer->confirmed_at !== null
            && $issuer->hasRole('admin') && $issuer->hasEnabledTwoFactorAuthentication();
    }

    private function activationKey(int $teacherId): string
    {
        return 'teacher-enrollment-activation:'.$teacherId;
    }

    private function activationDigest(Teacher $teacher, string $code): string
    {
        return hash_hmac('sha256', $teacher->school_id.'|'.$teacher->email.'|'.$code, (string) config('app.key'));
    }

    public function sendCode(int $schoolId, string $email): void
    {
        abort_if(User::where('school_id', $schoolId)->where('email', $email)->exists(), 404);
        $teacher = Teacher::where('school_id', $schoolId)->where('email', $email)->where('is_active', true)->first();
        abort_unless($teacher, 404);

        $school = School::find($schoolId);
        abort_unless($school, 404);

        $code = app(AdminEmailCodes::class)->issue($teacher, AdminEmailCodePurpose::TeacherEnrollment, $teacher->email, session()->getId());

        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/logos/'.$school->logo),
            'subject' => 'Code zum Bestätigen Ihrer Anmeldung',
            'markdown' => 'mails.admin.sendCode',
            'token_2fa' => $code,
            'token-expire-time' => AdminEmailCodes::LIFETIME_MINUTES,
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify(new StandardEmail($mail));
    }

    public function checkToken(Teacher $teacher, string $code, bool $consume = false): bool
    {
        return $teacher->is_active && app(AdminEmailCodes::class)->verify(
            $teacher, AdminEmailCodePurpose::TeacherEnrollment, $teacher->email, $code, session()->getId(), $consume,
        );
    }

    public function consumeToken(Teacher $teacher, string $token): bool
    {
        return $this->checkToken($teacher, $token, consume: true);
    }

    public function createUserFromTeacher(array $data): User
    {
        $teacher = Teacher::where('school_id', $data['school_id'])
            ->where('email', $data['email'])
            ->where('is_active', true)
            ->lockForUpdate()
            ->firstOrFail();

        abort_if(User::where('school_id', $teacher->school_id)->where('email', $teacher->email)->exists(), 409,
            'Für diese E-Mail-Adresse besteht bereits ein Konto an dieser Schule.');

        $activeSchoolyearId = SchoolTool::query()
            ->where('school_id', $teacher->school_id)
            ->value('active_schoolyear_id');

        $user = User::create([
            'school_id' => $teacher->school_id,
            'schoolyear_id' => $activeSchoolyearId,
            'short' => $teacher->short,
            'last_name' => $teacher->last_name,
            'first_name' => $teacher->first_name,
            'email' => $teacher->email,
            'password' => null,
        ]);

        $user->confirmed_at = now();
        $user->is_active = 1;
        $user->login_at = now();
        $user->login_ip = request()->ip();
        $user->save();

        return $user;
    }
}

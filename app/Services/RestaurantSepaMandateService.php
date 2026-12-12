<?php

namespace App\Services;

use App\Http\Middleware\RestrictModuleSession;
use App\Http\Middleware\RestrictRestaurantParentSession;
use App\Models\Import116;
use App\Models\RestaurantSepaMandate;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Rules\Iban;
use App\Support\SafeHtml;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RestaurantSepaMandateService
{
    public function __construct(
        private SafeHtml $safeHtml,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function bootstrapFlow(User $user, string $entryPoint = 'login'): ?array
    {
        $flow = DB::transaction(function () use ($entryPoint, $user): ?array {
            $lockedUser = $this->lockActor($user);

            if (! $this->requiresMandate($lockedUser)) {
                return null;
            }
            if ($lockedUser->sepa_at !== null) {
                $lockedUser->sepa_at = null;
                $lockedUser->save();
            }

            $mandate = $this->activeMandateForUser($lockedUser)
                ?? $this->createDraftMandate($lockedUser, $entryPoint);

            if (! $mandate->entry_point) {
                $mandate->entry_point = $entryPoint;
                $mandate->save();
            }

            return $this->serializeMandate($mandate);
        }, attempts: 3);

        if ($flow !== null) {
            session()->put(
                'restaurant.sepa_flow_bindings.'.(string) $flow['flow_uuid'],
                ['user_id' => $user->id, 'school_id' => (int) $user->school_id, 'auth_session_version' => $user->auth_session_version],
            );
        }

        return $flow;
    }

    public function actorForFlow(?User $authenticatedUser, string $flowUuid): User
    {
        if ($authenticatedUser instanceof User) {
            return $authenticatedUser;
        }

        $binding = session()->get('restaurant.sepa_flow_bindings.'.$flowUuid);
        abort_unless(is_array($binding) && isset($binding['user_id'], $binding['school_id'])
            && array_key_exists('auth_session_version', $binding), 401);

        $user = User::query()->where('school_id', $binding['school_id'])->find($binding['user_id']);
        abort_unless($user && ! $user->isExplicitlyInactive() && $user->auth_session_version === $binding['auth_session_version'], 401);

        return $user;
    }

    public function requiresMandate(User $user): bool
    {
        if (! $user->hasAnyRole(['lunch_user', 'lunch_candidate'])) {
            return false;
        }

        return $this->sepaOnlineEnabled((int) $user->school_id)
            && ($user->sepa_at === null || $this->hasForeignOnlineApproval($user));
    }

    /**
     * @param  array{
     *     flow_uuid:string,
     *     account_holder_name:string,
     *     address_line:string,
     *     postal_code:string,
     *     city:string,
     *     country:string,
     *     iban:string,
     *     bic:?string,
     *     child_entries:array<int, array{name:string, schoolclass:string}>
     * }  $data
     * @return array<string, mixed>
     */
    public function submitMandate(User $actor, array $data, string $ipAddress): array
    {
        $children = collect($data['child_entries'])
            ->map(fn (array $entry): array => [
                'name' => trim((string) ($entry['name'] ?? '')),
                'schoolclass' => trim((string) ($entry['schoolclass'] ?? '')),
            ])
            ->filter(fn (array $entry): bool => $entry['name'] !== '' || $entry['schoolclass'] !== '')
            ->values()
            ->all();

        if ($children === []) {
            throw ValidationException::withMessages([
                'data.child_entries' => 'Bitte geben Sie mindestens ein Kind an.',
            ]);
        }

        [$mandate, $confirmationCode] = DB::transaction(function () use ($actor, $children, $data, $ipAddress): array {
            [, $mandate] = $this->lockedMandate($actor, (string) $data['flow_uuid']);

            $this->requireState($mandate, 'draft', 'Das SEPA-Lastschriftmandat wurde bereits übermittelt.');

            $schoolSettings = $this->schoolSettingsForUser($mandate->user);
            $confirmationCode = $this->generateConfirmationCode();

            $mandate->fill([
                'status' => 'pending_code',
                'account_holder_name' => trim((string) $data['account_holder_name']),
                'address_line' => trim((string) $data['address_line']),
                'postal_code' => trim((string) $data['postal_code']),
                'city' => trim((string) $data['city']),
                'country' => trim((string) $data['country']),
                'iban' => $this->normalizeIban((string) $data['iban']),
                'bic' => $this->normalizeNullableString($data['bic'] ?? null),
                'child_entries' => $children,
                'sepa_payee_snapshot' => $schoolSettings['sepa_payee'],
                'sepa_mandate_text_snapshot' => $schoolSettings['sepa_mandate_text'],
                'accepted_at' => now(),
                'accepted_ip' => $ipAddress,
                'confirmation_attempts' => 0,
                'confirmation_code_expires_at' => now()->addMinutes($this->confirmationTtlMinutes()),
                'code_sent_at' => now(),
                'code_sent_ip' => $ipAddress,
            ]);
            $mandate->confirmation_code = Hash::make($this->confirmationInput($mandate, $confirmationCode));
            $mandate->save();

            return [$mandate->fresh(['user.selectedSchool']), $confirmationCode];
        }, attempts: 3);

        $this->sendConfirmationCode($mandate, $confirmationCode);

        return [
            'status' => 'CODE_SENT',
            'message' => 'Wir haben einen 6-stelligen Bestätigungscode an Ihre E-Mail-Adresse gesendet.',
            'flow' => $this->serializeMandate($mandate),
        ];
    }

    /**
     * @param  array{flow_uuid:string, code:string}  $data
     * @return array<string, mixed>
     */
    public function confirmCode(User $actor, array $data, string $ipAddress): array
    {
        $mandate = DB::transaction(function () use ($actor, $data, $ipAddress): ?RestaurantSepaMandate {
            [$lockedUser, $mandate] = $this->lockedMandate($actor, (string) $data['flow_uuid']);

            $this->requireState($mandate, 'pending_code', 'Der Bestätigungsschritt ist nicht mehr aktiv.');

            $expectedCodeHash = trim((string) ($mandate->confirmation_code ?? ''));
            $providedCode = trim((string) $data['code']);

            if ($expectedCodeHash === '' || ! $mandate->confirmation_code_expires_at || now()->greaterThanOrEqualTo($mandate->confirmation_code_expires_at)) {
                $this->throwInvalidConfirmationCode();
            }

            if (! Hash::check($this->confirmationInput($mandate, $providedCode), $expectedCodeHash)) {
                $mandate->confirmation_attempts++;
                if ($mandate->confirmation_attempts >= 5) {
                    $mandate->confirmation_code = null;
                    $mandate->confirmation_code_expires_at = null;
                }
                $mandate->save();

                return null;
            }

            $mandate->status = 'confirmed';
            $mandate->confirmed_at = now();
            $mandate->confirmed_ip = $ipAddress;
            $mandate->confirmation_code = null;
            $mandate->confirmation_code_expires_at = null;
            $mandate->save();

            if ($lockedUser->sepa_at === null || $this->hasForeignOnlineApproval($lockedUser)) {
                $lockedUser->sepa_at = $mandate->confirmed_at;
            }
            $lockedUser->save();

            return $mandate->fresh(['user.selectedSchool']);
        }, attempts: 3);

        if ($mandate === null) {
            $this->throwInvalidConfirmationCode();
        }
        $this->sendMandateReceiptNotification($mandate);

        return [
            'status' => 'CONFIRMED',
            'message' => 'Das SEPA-Lastschriftmandat wurde online bestätigt.',
            'flow' => $this->serializeMandate($mandate),
        ];
    }

    /**
     * @param  array{flow_uuid:string}  $data
     * @return array<string, mixed>
     */
    public function resendCode(User $actor, array $data, string $ipAddress): array
    {
        [$mandate, $confirmationCode] = DB::transaction(function () use ($actor, $data, $ipAddress): array {
            [, $mandate] = $this->lockedMandate($actor, (string) $data['flow_uuid']);

            $this->requireState(
                $mandate,
                'pending_code',
                'Der Bestätigungscode kann nur im Bestätigungsschritt erneut gesendet werden.',
            );

            $confirmationCode = $this->generateConfirmationCode();
            $mandate->fill([
                'confirmation_attempts' => 0,
                'confirmation_code_expires_at' => now()->addMinutes($this->confirmationTtlMinutes()),
                'code_sent_at' => now(),
                'code_sent_ip' => $ipAddress,
            ]);
            $mandate->confirmation_code = Hash::make($this->confirmationInput($mandate, $confirmationCode));
            $mandate->save();

            return [$mandate->fresh(['user.selectedSchool']), $confirmationCode];
        }, attempts: 3);

        $this->sendConfirmationCode($mandate, $confirmationCode);

        return [
            'status' => 'CODE_SENT',
            'message' => 'Wir haben einen neuen 6-stelligen Bestätigungscode an Ihre E-Mail-Adresse gesendet.',
            'flow' => $this->serializeMandate($mandate),
        ];
    }

    /**
     * @param  array{flow_uuid:string}  $data
     * @return array<string, mixed>
     */
    public function completeFlow(User $actor, array $data, string $ipAddress): array
    {
        $mandate = DB::transaction(function () use ($actor, $data, $ipAddress): RestaurantSepaMandate {
            [, $mandate] = $this->lockedMandate($actor, (string) $data['flow_uuid']);

            $this->requireState($mandate, 'confirmed', 'Das SEPA-Lastschriftmandat ist nicht abschließbar.');

            if (! $mandate->confirmed_at) {
                throw ValidationException::withMessages([
                    'data.flow_uuid' => 'Das SEPA-Lastschriftmandat muss zuerst bestätigt werden.',
                ]);
            }

            $mandate->status = 'completed';
            $mandate->completed_at = now();
            $mandate->completed_ip = $ipAddress;
            $mandate->save();

            return $mandate->fresh(['user.selectedSchool', 'user.roles']);
        }, attempts: 3);

        $user = $mandate->user;
        $loggedIn = false;

        session()->forget('restaurant.sepa_flow_bindings.'.$mandate->flow_uuid);

        $protected = $user->is_2fa || $user->hasEnabledTwoFactorAuthentication() || $user->requiresAuthenticator();
        if ($user->hasRole('lunch_user') && $protected) {
            $loggedIn = (int) Auth::guard('web')->id() === (int) $user->id;
        } elseif ($user->hasRole('lunch_user')) {
            $isParentLogin = (int) session(RestrictRestaurantParentSession::SESSION_KEY, 0) === (int) $user->id;
            $parentEmail = session('restaurant.parent_email');
            $user->rememberLogin();
            RestrictModuleSession::login($user, RestrictModuleSession::RESTAURANT);

            if ($isParentLogin) {
                session()->put(RestrictRestaurantParentSession::SESSION_KEY, (int) $user->id);
                session()->put('restaurant.parent_email', $parentEmail);
            }
            $loggedIn = true;
        }

        return [
            'status' => 'COMPLETED',
            'logged_in' => $loggedIn,
            'pending_confirmation' => $user->hasRole('lunch_candidate') && ! $user->hasRole('lunch_user'),
            'message' => $loggedIn
                ? 'Das SEPA-Lastschriftmandat wurde gespeichert. Sie sind jetzt angemeldet.'
                : 'Das SEPA-Lastschriftmandat wurde gespeichert. Die Freischaltung für das Restaurant ist noch ausständig.',
            'flow' => $this->serializeMandate($mandate),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function publicSettingsForSchool(?School $school): array
    {
        $schoolTool = $school?->schoolTool;

        return [
            'sepa_online_enabled' => (bool) ($schoolTool?->restaurant_sepa_online_enabled ?? false),
            'sepa_payee' => $this->safeHtml->sanitize((string) ($schoolTool?->restaurant_sepa_payee ?? '')),
            'sepa_mandate_text' => $this->safeHtml->sanitize((string) ($schoolTool?->restaurant_sepa_mandate_text ?? '')),
        ];
    }

    private function sepaOnlineEnabled(int $schoolId): bool
    {
        return (bool) SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('restaurant_sepa_online_enabled');
    }

    private function activeMandateForUser(User $user): ?RestaurantSepaMandate
    {
        return RestaurantSepaMandate::query()
            ->where('user_id', $user->id)
            ->where('school_id', $user->school_id)
            ->whereNull('completed_at')
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }

    private function hasForeignOnlineApproval(User $user): bool
    {
        // An identical timestamp associates a legacy account flag with a recorded online confirmation.
        // Manual and imported approvals have no such record and continue to be honored in the current school.
        $approvingSchools = RestaurantSepaMandate::query()
            ->where('user_id', $user->id)->where('confirmed_at', $user->sepa_at)
            ->whereIn('status', ['confirmed', 'completed'])->pluck('school_id');

        return $approvingSchools->isNotEmpty()
            && ! $approvingSchools->contains(fn (int $schoolId): bool => $schoolId === (int) $user->school_id);
    }

    private function createDraftMandate(User $user, string $entryPoint): RestaurantSepaMandate
    {
        $schoolSettings = $this->schoolSettingsForUser($user);

        return RestaurantSepaMandate::query()->create([
            'user_id' => $user->id,
            'school_id' => $user->school_id,
            'flow_uuid' => (string) Str::uuid(),
            'status' => 'draft',
            'entry_point' => $entryPoint,
            'child_entries' => $this->defaultChildEntries($user),
            'sepa_payee_snapshot' => $schoolSettings['sepa_payee'],
            'sepa_mandate_text_snapshot' => $schoolSettings['sepa_mandate_text'],
        ]);
    }

    /**
     * @return array<int, array{name:string, schoolclass:string}>
     */
    private function defaultChildEntries(User $user): array
    {
        $children = Import116::query()->activeForParent($user)
            ->orderBy('class')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['first_name', 'last_name', 'class'])
            ->map(fn (Import116 $child): array => [
                'name' => trim(implode(' ', array_filter([
                    trim((string) $child->first_name),
                    trim((string) $child->last_name),
                ]))),
                'schoolclass' => trim((string) ($child->class ?? '')),
            ])
            ->filter(fn (array $entry): bool => $entry['name'] !== '' || $entry['schoolclass'] !== '')
            ->values()
            ->all();

        if ($children !== []) {
            return $children;
        }

        $fallbackName = trim(implode(' ', array_filter([
            trim((string) $user->first_name),
            trim((string) $user->last_name),
        ])));

        return [[
            'name' => $fallbackName,
            'schoolclass' => trim((string) ($user->schoolclass ?? '')),
        ]];
    }

    /**
     * @return array{sepa_payee:string, sepa_mandate_text:string}
     */
    private function schoolSettingsForUser(User $user): array
    {
        $schoolTool = SchoolTool::query()
            ->where('school_id', $user->school_id)
            ->first();

        return [
            'sepa_payee' => $this->safeHtml->sanitize((string) ($schoolTool?->restaurant_sepa_payee ?? '')),
            'sepa_mandate_text' => $this->safeHtml->sanitize((string) ($schoolTool?->restaurant_sepa_mandate_text ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMandate(RestaurantSepaMandate $mandate): array
    {
        $mandate->loadMissing('user.selectedSchool');
        $user = $mandate->user;
        $school = $user?->selectedSchool;
        $settings = $this->schoolSettingsForUser($user);
        $children = collect($mandate->status === 'draft' ? $this->defaultChildEntries($user) : $mandate->child_entries)
            ->map(fn (array $entry): array => [
                'name' => trim((string) ($entry['name'] ?? '')),
                'schoolclass' => trim((string) ($entry['schoolclass'] ?? '')),
            ])
            ->values()
            ->all();

        return [
            'flow_uuid' => $mandate->flow_uuid,
            'status' => $mandate->status,
            'entry_point' => $mandate->entry_point,
            'school_name' => $school?->long_name ?: $school?->short_name,
            'email' => trim((string) ($user?->email ?? '')),
            'account_holder_name' => trim((string) ($mandate->account_holder_name ?? '')),
            'address_line' => trim((string) ($mandate->address_line ?? '')),
            'postal_code' => trim((string) ($mandate->postal_code ?? '')),
            'city' => trim((string) ($mandate->city ?? '')),
            'country' => trim((string) ($mandate->country ?? 'Österreich')) ?: 'Österreich',
            'iban' => $this->redactIban((string) ($mandate->iban ?? '')),
            'bic' => $this->redactBic((string) ($mandate->bic ?? '')),
            'child_entries' => $children,
            'sepa_payee' => $this->safeHtml->sanitize(
                (string) ($mandate->sepa_payee_snapshot ?: $settings['sepa_payee']),
            ),
            'sepa_mandate_text' => $this->safeHtml->sanitize(
                (string) ($mandate->sepa_mandate_text_snapshot ?: $settings['sepa_mandate_text']),
            ),
            'accepted_at' => $mandate->accepted_at?->toIso8601String(),
            'confirmed_at' => $mandate->confirmed_at?->toIso8601String(),
            'completed_at' => $mandate->completed_at?->toIso8601String(),
            'signature_uuid' => $mandate->confirmed_at ? $mandate->flow_uuid : null,
        ];
    }

    /** @return array{User, RestaurantSepaMandate} */
    private function lockedMandate(User $actor, string $flowUuid): array
    {
        $user = $this->lockActor($actor);
        abort_unless($user->hasAnyRole(['lunch_user', 'lunch_candidate']) && $this->sepaOnlineEnabled((int) $user->school_id), 403);
        $mandate = RestaurantSepaMandate::query()
            ->with('user.selectedSchool')
            ->where('user_id', $user->id)
            ->where('school_id', $user->school_id)
            ->where('flow_uuid', $flowUuid)
            ->lockForUpdate()
            ->firstOrFail();

        return [$user, $mandate];
    }

    private function lockActor(User $actor): User
    {
        $user = User::query()
            ->whereKey($actor->id)
            ->lockForUpdate()
            ->firstOrFail();
        abort_if($user->isExplicitlyInactive() || (int) $user->school_id !== (int) $actor->school_id
            || $user->auth_session_version !== $actor->auth_session_version, 401);

        return $user;
    }

    private function requireState(RestaurantSepaMandate $mandate, string $expectedState, string $message): void
    {
        if ($mandate->status === $expectedState) {
            return;
        }

        throw ValidationException::withMessages([
            'data.flow_uuid' => $message,
        ]);
    }

    private function throwInvalidConfirmationCode(): never
    {
        throw ValidationException::withMessages([
            'data.code' => 'Der Code ist falsch oder abgelaufen.',
        ]);
    }

    private function confirmationInput(RestaurantSepaMandate $mandate, #[\SensitiveParameter] string $code): string
    {
        $user = $mandate->user;

        return hash_hmac('sha256', json_encode([
            $code, $mandate->flow_uuid, $user->id, $user->school_id,
            $user->email, EmailAliasResolver::resolveConfigured((string) $user->email),
            $user->getAuthPassword(), $user->auth_session_version,
            $mandate->account_holder_name, $mandate->address_line, $mandate->postal_code,
            $mandate->city, $mandate->country, $mandate->iban, $mandate->bic,
            $mandate->child_entries, $mandate->sepa_payee_snapshot, $mandate->sepa_mandate_text_snapshot,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function generateConfirmationCode(): string
    {
        return (string) random_int(100000, 999999);
    }

    private function confirmationTtlMinutes(): int
    {
        return (int) config('schooltool.token_expire_time', 15);
    }

    private function sendConfirmationCode(RestaurantSepaMandate $mandate, string $confirmationCode): void
    {
        $user = $mandate->user;
        $school = $user->selectedSchool ?: School::query()->find($user->school_id);

        Notification::route('mail', EmailAliasResolver::resolveConfigured((string) $user->email))
            ->notify(new StandardEmail([
                'from_address' => config('schooltool.noreply_email'),
                'from_name' => $school?->long_name ?: config('app.name'),
                'logo' => $school?->logo ? asset('/storage/images/'.$school->logo) : null,
                'subject' => 'Code zur SEPA-Bestätigung',
                'markdown' => 'mails.homepage.sendCode',
                'token_2fa' => $confirmationCode,
                'token-expire-time' => $this->confirmationTtlMinutes(),
            ]));
    }

    private function sendMandateReceiptNotification(RestaurantSepaMandate $mandate): void
    {
        $mandate->loadMissing(['user.selectedSchool']);

        $owner = EmailAliasResolver::resolveConfigured(trim((string) $mandate->user?->email));
        $office = EmailAliasResolver::resolveConfigured($this->restaurantServiceEmailForSchoolId((int) $mandate->school_id));
        $mailData = $this->confirmedSepaMandateMailData($mandate);
        if ($owner !== '') {
            Notification::route('mail', $owner)->notify(new StandardEmail([
                ...$mailData,
                'receipt_url' => RestaurantSepaReceiptAccess::url($mandate),
                'owner' => true,
            ]));
        }

        if ($office !== '' && strcasecmp($owner, $office) !== 0) {
            Notification::route('mail', $office)->notify(new StandardEmail([
                ...$mailData,
                'receipt_url' => rtrim(config('app.url'), '/').'/admin/restaurant',
                'owner' => false,
            ]));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function confirmedSepaMandateMailData(RestaurantSepaMandate $mandate): array
    {
        $school = $mandate->user?->selectedSchool ?: School::query()->find($mandate->school_id);

        return [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school?->long_name ?: config('app.name'),
            'logo' => $school?->logo ? asset('/storage/images/'.$school->logo) : null,
            'subject' => 'SEPA-Lastschriftmandat im Restaurantportal',
            'markdown' => 'mails.homepage.sepaReceiptReady',
        ];
    }

    private function restaurantServiceEmailForSchoolId(int $schoolId): string
    {
        return trim((string) SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('restaurant_service_email'));
    }

    private function normalizeIban(string $value): string
    {
        return Iban::validateIban($value)['normalizedIban'];
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    private function redactIban(string $iban): string
    {
        $normalized = $this->normalizeNullableString($iban);

        if ($normalized === null) {
            return '';
        }

        return Str::mask($normalized, '*', 4, max(0, strlen($normalized) - 8));
    }

    private function redactBic(string $bic): string
    {
        $normalized = $this->normalizeNullableString($bic);

        if ($normalized === null) {
            return '';
        }

        return Str::mask($normalized, '*', 0, max(0, strlen($normalized) - 4));
    }
}

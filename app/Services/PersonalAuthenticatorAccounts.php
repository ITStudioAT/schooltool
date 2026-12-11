<?php

namespace App\Services;

use App\Models\SharedAuthenticator;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

class PersonalAuthenticatorAccounts
{
    private const SETUP = 'auth.personal_authenticator_setup';

    public function __construct(
        private readonly HopperAuthentication $hopper,
        private readonly UserAuthenticator $authenticator,
        private readonly ImpersonationSession $security,
        private readonly UserService $accounts,
    ) {}

    public function options(Request $request, User $actor): array
    {
        $this->hopper->authorizeBrowser($request, $actor);
        $candidates = [];
        if ($actor->hasEnabledTwoFactorAuthentication()) {
            $candidates = User::query()->with(['selectedSchool', 'roles'])
                ->whereKey($actor->hopper_account_ids ?? [])
                ->whereNull('shared_authenticator_id')->whereNotNull('two_factor_confirmed_at')
                ->where('school_id', '!=', $actor->school_id)->get()
                ->filter(fn (User $target): bool => $this->verifiedPair($actor, $target))
                ->map(fn (User $target): array => [
                    'id' => $target->id,
                    'email' => $target->email,
                    'school' => $target->selectedSchool?->long_name,
                ])->values()->all();
        }

        return [
            'shared' => $actor->shared_authenticator_id !== null,
            'linked_count' => $actor->shared_authenticator_id === null ? 0
                : User::where('shared_authenticator_id', $actor->shared_authenticator_id)->whereKeyNot($actor->id)->count(),
            'candidates' => $candidates,
        ];
    }

    public function connect(Request $request, User $actor, #[\SensitiveParameter] array $proof): void
    {
        $this->hopper->authorizeBrowser($request, $actor);
        $targetId = (int) $proof['target_id'];
        $error = DB::transaction(function () use ($actor, $targetId, $proof): ?string {
            $accounts = User::query()->whereKey([$actor->id, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $accounts->get($actor->id);
            $target = $accounts->get($targetId);
            abort_unless($source && $target && $this->sameBrowserAccount($actor, $source)
                && $target->shared_authenticator_id === null && $this->verifiedPair($source, $target), 409,
                'Dieses Konto kann nicht verbunden werden. Prüfen Sie die bestätigte Hopp-Verknüpfung.');

            if (! Hash::check($proof['password'], $source->getAuthPassword())) {
                return 'password';
            }
            if (! Hash::check($proof['target_password'], $target->getAuthPassword())) {
                return 'target_password';
            }
            if (! $this->authenticator->verify($target, $proof['target_code'])) {
                return 'target_code';
            }
            if (! $this->authenticator->verify($source, $proof['code'])) {
                return 'code';
            }

            $factor = $source->shared_authenticator_id === null
                ? (new SharedAuthenticator)->forceFill([
                    'installation' => SharedAuthenticator::installation(),
                    'two_factor_secret' => $source->two_factor_secret,
                    'two_factor_recovery_codes' => $source->two_factor_recovery_codes,
                    'two_factor_confirmed_at' => $source->two_factor_confirmed_at,
                ])
                : $this->authenticator->lockShared($source);
            if (! $factor->exists) {
                $factor->save();
                $this->updateAccount($source, $factor, []);
            }
            $this->updateAccount($target, $factor, []);
            $this->hopper->rememberVerifiedLink($source, $target);
            $this->accounts->recordSecurityEvent($source, 'personal_authenticator_connected', $target->id, [], [], $target->school_id);

            return null;
        });

        if ($error !== null) {
            $this->invalidProof($error);
        }
        $this->signOut($request);
    }

    public function beginSetup(Request $request, User $actor, #[\SensitiveParameter] array $proof): array
    {
        $this->hopper->authorizeBrowser($request, $actor);
        $request->session()->forget(self::SETUP);
        $state = DB::transaction(function () use ($actor, $proof): ?string {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($this->sameBrowserAccount($actor, $user) && $user->shared_authenticator_id !== null, 409);
            $user->setRelation('sharedAuthenticator', $this->authenticator->lockShared($user));

            if (! Hash::check($proof['password'], $user->getAuthPassword())) {
                return null;
            }
            $verified = isset($proof['code'])
                ? $this->authenticator->verify($user, $proof['code'])
                : $this->authenticator->consumeRecoveryCode($user, $proof['recovery_code']) !== null;

            return $verified ? $this->security->credentialFingerprint($user) : null;
        });
        if ($state === null) {
            $this->invalidProof('code');
        }

        $secret = $this->authenticator->newSecret();
        $encrypted = Fortify::currentEncrypter()->encrypt($secret);
        $request->session()->put(self::SETUP, [
            'user_id' => $actor->id,
            'session_id' => $request->session()->getId(),
            'credentials' => $state,
            'operation' => $proof['operation'],
            'secret' => $encrypted,
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);
        $pending = clone $actor;
        $pending->two_factor_secret = $encrypted;

        return ['qr_code_svg' => $pending->twoFactorQrCodeSvg(), 'manual_key' => $secret];
    }

    public function finishSetup(Request $request, User $actor, #[\SensitiveParameter] string $code): void
    {
        $this->hopper->authorizeBrowser($request, $actor);
        $pending = $request->session()->get(self::SETUP);
        abort_unless(is_array($pending) && $pending['user_id'] === $actor->id
            && $pending['session_id'] === $request->session()->getId() && $pending['expires_at'] > now()->timestamp,
            409, 'Die Einrichtung ist abgelaufen. Starten Sie sie erneut.');

        DB::transaction(function () use ($actor, $pending, $code): void {
            $user = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($this->sameBrowserAccount($actor, $user) && $user->shared_authenticator_id !== null, 409);
            $factor = $this->authenticator->lockShared($user);
            $user->setRelation('sharedAuthenticator', $factor);
            abort_unless(hash_equals($pending['credentials'], $this->security->credentialFingerprint($user)), 409,
                'Die Einrichtung ist abgelaufen. Starten Sie sie erneut.');
            if (! $this->authenticator->verifySecret($pending['secret'], $code)) {
                $this->invalidProof('code');
            }

            $newFactor = [
                'two_factor_secret' => $pending['secret'],
                'two_factor_recovery_codes' => UserAuthenticator::newRecoveryCodes(),
                'two_factor_confirmed_at' => now(),
            ];
            if ($pending['operation'] === 'separate') {
                $this->updateAccount($user, null, $newFactor);
                if (! User::where('shared_authenticator_id', $factor->id)->exists()) {
                    $factor->delete();
                }
                $event = 'personal_authenticator_separated';
            } else {
                $factor->forceFill($newFactor)->save();
                $event = 'personal_authenticator_replaced';
            }
            $this->accounts->recordSecurityEvent($user, $event, $user->id, [], []);
        });
        $this->signOut($request);
    }

    public function cancelSetup(Request $request, User $actor): void
    {
        $this->hopper->authorizeBrowser($request, $actor);
        $request->session()->forget(self::SETUP);
    }

    private function verifiedPair(User $source, User $target): bool
    {
        return $source->school_id !== $target->school_id
            && filled($source->getAuthPassword()) && filled($target->getAuthPassword())
            && $source->hasEnabledTwoFactorAuthentication() && $target->hasEnabledTwoFactorAuthentication()
            && $this->hopper->verifiedLink($source, $target);
    }

    private function sameBrowserAccount(User $actor, User $locked): bool
    {
        return $locked->is_active && $locked->confirmed_at && $locked->hasAdminShellAccess()
            && filled($locked->getAuthPassword())
            && hash_equals($this->security->credentialFingerprint($actor), $this->security->credentialFingerprint($locked));
    }

    private function updateAccount(User $user, ?SharedAuthenticator $factor, #[\SensitiveParameter] array $standalone): void
    {
        $user->forceFill($standalone + [
            'shared_authenticator_id' => $factor?->getKey(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'auth_session_version' => (string) Str::uuid(),
            'remember_token' => null,
        ])->save();
        $user->unsetRelation('sharedAuthenticator');
        $user->tokens()->delete();
    }

    private function signOut(Request $request): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function invalidProof(string $field): never
    {
        throw ValidationException::withMessages([$field => 'Kennwort oder Authenticator-Code ist falsch oder abgelaufen.']);
    }
}

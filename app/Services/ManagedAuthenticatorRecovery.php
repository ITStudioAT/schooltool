<?php

namespace App\Services;

use App\Models\SharedAuthenticator;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Support\UserAdministrationSchool;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

class ManagedAuthenticatorRecovery
{
    private const LIFETIME_MINUTES = 15;

    private const MAX_ATTEMPTS = 5;

    private const SETUP = 'auth.managed_authenticator_recovery';

    public function __construct(
        private readonly ProfileSecurityConfirmation $profileSecurity,
        private readonly UserAuthenticator $authenticator,
        private readonly UserService $accounts,
    ) {}

    public function canIssueFor(User $actor, User $target): bool
    {
        return $this->authorizedActor($actor) && $actor->isNot($target) && $this->eligibleTarget($target);
    }

    public function confirmationContext(Request $request, User $actor, int $account): array
    {
        $context = $this->authorizationContext($request, $actor);
        $target = User::where('school_id', $context['school_id'])->findOrFail($account);

        return $this->targetContext($actor, $target, $context);
    }

    public function issue(Request $request, User $actor, string $account): void
    {
        $context = $this->authorizationContext($request, $actor);
        DB::transaction(function () use ($request, $actor, $account, $context): void {
            [$currentActor, $target] = $this->lockAccounts($actor->id, $account);
            abort_unless($currentActor && $this->authorizedActor($currentActor), 403);
            abort_unless($target && (int) $target->school_id === $context['school_id'], 404);
            $proof = $this->targetContext($currentActor, $target, $context);
            $this->profileSecurity->assertConfirmed($request, $currentActor, ProfileSecurityConfirmation::MANAGED_AUTHENTICATOR_RECOVERY,
                targetId: $target->id, consume: true, context: $proof);

            $cache = $this->cache();
            $key = $this->key($target->id);
            abort_unless($cache->add($key.':issued', true, now()->addMinute()), 429,
                'Für dieses Konto wurde gerade eine Authenticator-Neueinrichtung angefordert.');
            $token = Str::random(48);
            $grant = [
                'digest' => hash('sha256', $token),
                'actor_id' => $currentActor->id,
                'actor_state' => $this->fingerprint($currentActor),
                'target_state' => $proof['account_state'],
                'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->timestamp,
                'attempts' => 0,
            ];
            $this->store($key, $grant);
            $this->accounts->recordSecurityEvent($currentActor, 'authenticator_recovery_requested', $target->id, [], [
                'reason' => $context['reason'], 'owner_confirmed' => true,
            ], $target->school_id);

            $mailbox = PrivilegedAuthenticatorEnrollment::verifiedMailbox($target);
            $mail = new StandardEmail([
                'from_address' => config('schooltool.noreply_email'),
                'from_name' => $target->selectedSchool->long_name,
                'subject' => 'Schooltool-Authenticator neu einrichten',
                'markdown' => 'mails.admin.managedAuthenticatorRecovery',
                'minutes' => self::LIFETIME_MINUTES,
                'token' => $token,
                'url' => rtrim(config('app.url'), '/').route('admin.authenticator-recovery.show', ['account' => $target->id], absolute: false).'#'.$token,
            ]);
            DB::afterCommit(fn () => Notification::route('mail', EmailAliasResolver::resolveConfigured($mailbox))->notify($mail));
        });
    }

    public function start(Request $request, string $account, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): void
    {
        $setup = $this->withGrant($account, function (User $target, User $actor, array $grant) use ($request, $token, $password): ?array {
            if (! isset($grant['digest']) || ! hash_equals($grant['digest'], hash('sha256', $token))) {
                return null;
            }
            if (! Hash::check($password, $target->getAuthPassword())) {
                $this->failedAttempt($target, $grant);

                return null;
            }

            $session = $request->session();
            $session->invalidate();
            $session->regenerateToken();
            $nonce = Str::random(48);
            $secret = Fortify::currentEncrypter()->encrypt($this->authenticator->newSecret());
            unset($grant['digest']);
            $grant['browser_proof'] = $this->browserProof($request, $nonce);
            $grant['attempts'] = 0;
            $this->store($this->key($target->id), $grant);

            return ['account' => (string) $target->id, 'nonce' => $nonce, 'secret' => $secret];
        });
        if ($setup === null) {
            $this->invalidProof('Der Link oder das Kennwort ist ungültig oder die Freigabe ist abgelaufen.');
        }

        $request->session()->put(self::SETUP, $setup);
    }

    /** @return array{qr: string, manual_key: string}|null */
    public function setup(Request $request, string $account): ?array
    {
        $pending = $this->pendingSetup($request, $account);
        if ($pending === null) {
            return null;
        }

        return $this->withGrant($account, function (User $target, User $actor, array $grant) use ($request, $pending): ?array {
            if (! $this->matchesBrowser($request, $pending, $grant)) {
                return null;
            }

            $provisioningAccount = clone $target;
            $provisioningAccount->two_factor_secret = $pending['secret'];
            $username = Fortify::username();
            $school = $target->selectedSchool->short_name ?: $target->selectedSchool->long_name;
            $provisioningAccount->{$username} .= ' ('.$school.')';

            return [
                'qr' => $provisioningAccount->twoFactorQrCodeSvg(),
                'manual_key' => Fortify::currentEncrypter()->decrypt($pending['secret']),
            ];
        });
    }

    public function finish(Request $request, string $account, #[\SensitiveParameter] string $code): void
    {
        $pending = $this->pendingSetup($request, $account);
        $completed = $pending && $this->withGrant($account, function (User $target, User $actor, array $grant) use ($request, $pending, $code): bool {
            if (! $this->matchesBrowser($request, $pending, $grant)) {
                return false;
            }
            if (! $this->authenticator->verifySecret($pending['secret'], $code)) {
                $this->failedAttempt($target, $grant);

                return false;
            }

            $sharedId = $target->shared_authenticator_id;
            $this->authenticator->setAccountFactor($target, null, [
                'two_factor_secret' => $pending['secret'],
                'two_factor_recovery_codes' => UserAuthenticator::newRecoveryCodes(),
                'two_factor_confirmed_at' => now(),
            ]);
            $target->passkeys()->delete();
            if ($sharedId !== null && ! User::where('shared_authenticator_id', $sharedId)->exists()) {
                SharedAuthenticator::whereKey($sharedId)->delete();
            }
            abort_unless($this->cache()->forget($this->key($target->id)), 409);
            $this->accounts->recordSecurityEvent($actor, 'authenticator_recovery_completed', $target->id, [], [
                'detached_from_shared_factor' => $sharedId !== null,
            ], $target->school_id);

            return true;
        });
        if (! $completed) {
            $this->invalidProof('Der App-Code ist ungültig oder die Freigabe ist abgelaufen.');
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function authorizationContext(Request $request, User $actor): array
    {
        abort_unless($this->authorizedActor($actor), 403);
        $this->profileSecurity->ensureBrowserIdentity($request, $actor);
        $input = $request->validate([
            'context' => ['required', 'array:school_id,owner_confirmed,reason'],
            'context.owner_confirmed' => ['required', 'accepted'],
            'context.reason' => ['required', 'string', 'min:8', 'max:250'],
        ])['context'];

        return [
            'school_id' => UserAdministrationSchool::resolve($request, $actor, 'context.school_id'),
            'owner_confirmed' => true,
            'reason' => $input['reason'],
        ];
    }

    private function targetContext(User $actor, User $target, array $context): array
    {
        abort_unless($this->canIssueFor($actor, $target), 409,
            'Für dieses Konto ist keine Authenticator-Neueinrichtung möglich.');

        return $context + ['account_state' => $this->fingerprint($target)];
    }

    private function authorizedActor(User $user): bool
    {
        return (bool) $user->is_active && $user->confirmed_at !== null && $user->hasRole('super_admin')
            && filled($user->getAuthPassword()) && $this->hasValidFactor($user);
    }

    private function eligibleTarget(User $user): bool
    {
        return (bool) $user->is_active && $user->confirmed_at !== null && $user->hasAdminShellAccess()
            && filled($user->getAuthPassword()) && $this->hasValidFactor($user) && $user->selectedSchool !== null
            && PrivilegedAuthenticatorEnrollment::verifiedMailbox($user) !== null;
    }

    private function hasValidFactor(User $user): bool
    {
        $factor = $user->shared_authenticator_id === null ? $user : $user->sharedAuthenticator;

        return $factor !== null && (! $factor instanceof SharedAuthenticator || $factor->belongsToInstallation())
            && $user->hasEnabledTwoFactorAuthentication()
            && filled($factor->two_factor_secret) && $factor->two_factor_confirmed_at !== null;
    }

    /** @return array{?User, ?User} */
    private function lockAccounts(int $actorId, string $account): array
    {
        $users = User::whereKey([$actorId, $account])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $factorIds = $users->pluck('shared_authenticator_id')->filter()->unique()->values()->all();
        $factors = SharedAuthenticator::whereKey($factorIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($users as $user) {
            if ($user->shared_authenticator_id !== null) {
                $user->setRelation('sharedAuthenticator', $factors->get($user->shared_authenticator_id));
            }
        }

        return [$users->get($actorId), $users->get($account)];
    }

    private function withGrant(string $account, Closure $action): mixed
    {
        $key = $this->key($account);
        $actorId = $this->cache()->get($key)['actor_id'] ?? null;
        if ($actorId === null) {
            return null;
        }

        return DB::transaction(function () use ($account, $actorId, $key, $action): mixed {
            [$actor, $target] = $this->lockAccounts($actorId, $account);
            $grant = $this->cache()->get($key);
            if (! $actor || ! $target || ! is_array($grant) || $grant['actor_id'] !== $actorId
                || $grant['expires_at'] <= now()->timestamp || ! $this->canIssueFor($actor, $target)
                || ! hash_equals($grant['actor_state'], $this->fingerprint($actor))
                || ! hash_equals($grant['target_state'], $this->fingerprint($target))) {
                return null;
            }

            return $action($target, $actor, $grant);
        });
    }

    private function pendingSetup(Request $request, string $account): ?array
    {
        $setup = $request->session()->get(self::SETUP);

        return is_array($setup) && $setup['account'] === $account ? $setup : null;
    }

    private function matchesBrowser(Request $request, array $pending, array $grant): bool
    {
        return isset($grant['browser_proof']) && hash_equals($grant['browser_proof'], $this->browserProof($request, $pending['nonce']));
    }

    private function browserProof(Request $request, string $nonce): string
    {
        return hash_hmac('sha256', $request->session()->getId().':'.$nonce, Crypt::getKey());
    }

    private function failedAttempt(User $user, array $grant): void
    {
        $key = $this->key($user->id);
        if (++$grant['attempts'] >= self::MAX_ATTEMPTS) {
            $this->cache()->forget($key);

            return;
        }

        $this->store($key, $grant);
    }

    private function store(string $key, #[\SensitiveParameter] array $grant): void
    {
        abort_unless($this->cache()->put($key, $grant, now()->setTimestamp($grant['expires_at'])), 503);
    }

    private function cache(): Repository
    {
        return Cache::build(array_replace(config('cache.stores.database'), ['connection' => DB::connection()->getName()]));
    }

    private function key(int|string $account): string
    {
        return self::SETUP.':'.SharedAuthenticator::installation().':'.$account;
    }

    private function fingerprint(User $user): string
    {
        $factor = $user->authenticator();

        return hash_hmac('sha256', json_encode([
            $user->id, $user->school_id, $user->confirmed_at, $user->email, $user->email_verified_at,
            $user->is_2fa, $user->email_2fa, $user->email_2fa_verified_at, $user->getAuthPassword(),
            $user->auth_session_version, $user->roles->pluck('name')->sort()->values(),
            $user->shared_authenticator_id, $factor->two_factor_secret, $factor->two_factor_confirmed_at, $factor->two_factor_recovery_codes,
        ], JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    private function invalidProof(string $message): never
    {
        throw ValidationException::withMessages(['recovery' => $message]);
    }
}

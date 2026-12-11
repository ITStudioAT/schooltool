<?php

namespace App\Services;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManagedAccountRecovery
{
    private const LIFETIME_MINUTES = 15;

    public function __construct(
        private readonly ProfileSecurityConfirmation $profileSecurity,
        private readonly UserAuthenticator $authenticator,
        private readonly ResetUserPassword $reset,
        private readonly UserService $accounts,
    ) {}

    public function eligible(User $user): bool
    {
        return (bool) $user->is_active && $user->confirmed_at !== null && filled($user->getAuthPassword())
            && PrivilegedAuthenticatorEnrollment::verifiedMailbox($user) !== null;
    }

    /** @return array{school_id: int, account_state: string} */
    public function confirmationContext(User $user): array
    {
        abort_unless($this->eligible($user), 409, 'Die Wiederherstellung setzt ein aktives, bestätigtes Konto mit Kennwort und bestätigter E-Mail-Adresse voraus.');

        return ['school_id' => (int) $user->school_id, 'account_state' => $this->fingerprint($user)];
    }

    public function issue(Request $request, User $actor, string $target, int $schoolId): void
    {
        DB::transaction(function () use ($request, $actor, $target, $schoolId): void {
            $user = User::where('school_id', $schoolId)->lockForUpdate()->findOrFail($target);
            $actor = $actor->fresh() ?? abort(403);
            Gate::forUser($actor)->authorize('updateManagedAccount', [$user, $schoolId]);
            $context = $this->confirmationContext($user);
            $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY,
                targetId: $user->id, consume: true, context: $context);

            $cache = Cache::store('database');
            $key = $this->key($user);
            abort_unless($cache->add($key.':issued', true, now()->addMinute()), 429,
                'Für dieses Konto wurde gerade eine Wiederherstellung angefordert.');
            $token = Str::random(48);
            $expiresAt = now()->addMinutes(self::LIFETIME_MINUTES);
            abort_unless($cache->put($key, [
                'digest' => hash('sha256', $token),
                'state' => $context['account_state'],
                'actor_id' => $actor->id,
                'actor_session_version' => $actor->auth_session_version,
                'actor_credentials' => app(ImpersonationSession::class)->credentialFingerprint($actor),
                'expires_at' => $expiresAt->timestamp,
                'attempts' => 0,
            ], $expiresAt), 503, 'Die Wiederherstellung konnte nicht gespeichert werden.');

            $this->accounts->recordSecurityEvent($actor, 'account_recovery_requested', $user->id, [], [], $schoolId);
            $mailbox = PrivilegedAuthenticatorEnrollment::verifiedMailbox($user);
            $mail = new StandardEmail([
                'from_address' => config('schooltool.noreply_email'),
                'from_name' => $user->selectedSchool->long_name,
                'subject' => 'Schooltool-Konto wiederherstellen',
                'markdown' => 'mails.admin.managedAccountRecovery',
                'minutes' => self::LIFETIME_MINUTES,
                'token' => $token,
                'url' => rtrim(config('app.url'), '/').route('admin.account-recovery.show', ['account' => $user->id], absolute: false).'#'.$token,
            ]);
            DB::afterCommit(fn () => Notification::route('mail', EmailAliasResolver::resolveConfigured($mailbox))->notify($mail));
        });
    }

    /** @param array{token: string, password: string, password_confirmation: string, authenticator_code?: ?string} $data */
    public function finish(string $account, #[\SensitiveParameter] array $data): bool
    {
        $result = DB::transaction(function () use ($account, $data): ?bool {
            $user = User::query()->lockForUpdate()->find($account);
            $cache = Cache::store('database');
            $grant = $user ? $cache->get($this->key($user)) : null;
            if (! is_array($grant) || ($grant['expires_at'] ?? 0) <= now()->timestamp || ! $this->eligible($user)
                || ! hash_equals($grant['digest'], hash('sha256', $data['token']))
                || ! hash_equals($grant['state'], $this->fingerprint($user))) {
                return null;
            }

            $actor = User::find($grant['actor_id']);
            if (! $actor || $actor->isExplicitlyInactive() || $actor->auth_session_version !== $grant['actor_session_version']
                || (isset($grant['actor_credentials'])
                    && ! hash_equals($grant['actor_credentials'], app(ImpersonationSession::class)->credentialFingerprint($actor)))
                || Gate::forUser($actor)->denies('updateManagedAccount', [$user, (int) $user->school_id])) {
                return null;
            }

            if ($user->hasEnabledTwoFactorAuthentication() && ! $this->authenticator->verify(
                $user, $data['authenticator_code'] ?? '',
            )) {
                $this->recordIncorrectFactor($user, $grant);

                return null;
            }

            $this->reset->reset($user, $data);
            abort_unless($cache->forget($this->key($user)), 409);
            $this->accounts->recordSecurityEvent($actor, 'account_recovery_completed', $user->id, [], [], $user->school_id);

            return $user->hasAdminShellAccess();
        });

        if ($result === null) {
            throw ValidationException::withMessages(['token' => 'Der Link ist ungültig oder abgelaufen oder der Authenticator-Code ist falsch.']);
        }

        return $result;
    }

    private function recordIncorrectFactor(User $user, array $grant): void
    {
        $cache = Cache::store('database');
        if (++$grant['attempts'] >= 5) {
            $cache->forget($this->key($user));

            return;
        }

        abort_unless($cache->put($this->key($user), $grant, now()->setTimestamp($grant['expires_at'])), 503);
    }

    private function key(User $user): string
    {
        return 'managed-account-recovery:'.$user->id;
    }

    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', json_encode([
            $user->id, $user->school_id, $user->email, $user->email_verified_at, (bool) $user->is_2fa,
            PrivilegedAuthenticatorEnrollment::verifiedMailbox($user), $user->email_2fa_verified_at,
            $user->confirmed_at, $user->getAuthPassword(), $user->auth_session_version,
            $user->hasEnabledTwoFactorAuthentication() ? $user->authenticator()->two_factor_secret : null,
            $user->roles->pluck('name')->sort()->values(),
        ], JSON_THROW_ON_ERROR), Crypt::getKey());
    }
}

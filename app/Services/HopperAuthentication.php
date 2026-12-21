<?php

namespace App\Services;

use App\Models\User;
use App\Support\LocalDevelopmentRequest;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lab404\Impersonate\Services\ImpersonateManager;

class HopperAuthentication
{
    private const PROOFS = 'auth.hopper.proofs';

    private const PRIMARY = 'auth.hopper.primary';

    private const PENDING = 'auth.hopper.pending';

    private const ACTIVE_LINK = 'auth.hopper.active_link';

    private const PROOF_MINUTES = 10;

    private const PROTECTED_SWITCH_SECONDS = 120;

    private const LOCAL_PROTECTED_SWITCH_SECONDS = 20 * 60;

    private ?bool $available = null;

    public function __construct(private readonly ImpersonationSession $security, private readonly ImpersonateManager $impersonation) {}

    public function authorizeBrowser(Request $request, User $source): void
    {
        abort_unless($this->isAuthorizedBrowser($request, $source), 403);
    }

    public function hasFreshAccountProofs(Request $request, User $source, User $target): bool
    {
        if (! $this->isAuthorizedBrowser($request, $source)) {
            return false;
        }

        $session = $request->session();
        $primary = (int) $session->get(self::PRIMARY);

        return ($primary === $source->id || $primary === $target->id)
            && $this->proofWithin($session, $source, self::PROTECTED_SWITCH_SECONDS) !== null
            && $this->proofWithin($session, $target, self::PROTECTED_SWITCH_SECONDS) !== null;
    }

    private function isAuthorizedBrowser(Request $request, User $source): bool
    {
        return $request->hasSession() && ! $request->bearerToken()
            && Auth::guard('web')->id() === $source->getKey()
            && ! $this->impersonation->isImpersonating() && $this->eligible($source);
    }

    public function recordDirectLogin(Session $session, User $user): void
    {
        $session->forget(self::ACTIVE_LINK);
        $pending = $session->pull(self::PENDING);
        $passwordProof = $this->security->adminPasswordProof($session, $user);
        $mfaProof = $this->security->hopperMfaProof($session, $user);
        if ($user->needsAuthenticatorSession() && ! ($passwordProof['password_verified'] ?? false) && $mfaProof === null) {
            $session->forget([self::PRIMARY, self::PROOFS]);

            return;
        }
        $matchesIntent = is_array($pending)
            && ($pending['expires_at'] ?? 0) > now()->timestamp
            && $this->matchesDirectLogin($pending, $user);

        if (! $matchesIntent) {
            $session->forget(self::PROOFS);
            $session->put(self::PRIMARY, $user->id);
        } elseif ($pending['link'] ?? false) {
            $source = User::find($pending['source']);
            if ($source && $this->eligible($source)
                && ($this->recentProof($session, $source)
                    || (is_string($pending['confirmed_source'] ?? null)
                        && hash_equals($this->fingerprint($source), $pending['confirmed_source'])))) {
                $this->rememberVerifiedLink($source, $user);
            }
        }

        if ($this->eligible($user)) {
            $proofs = $session->get(self::PROOFS, []);
            $localPreview = $this->allowsLocalProofReuse(request());
            $proofs[$user->id] = [
                'credentials' => $this->fingerprint($user),
                'verified_at' => now()->timestamp,
                'expires_at' => now()->addSeconds($localPreview ? self::LOCAL_PROTECTED_SWITCH_SECONDS : self::PROOF_MINUTES * 60)->timestamp,
                'local_preview' => $localPreview,
                'admin_password' => $passwordProof,
                'authenticator' => $mfaProof,
            ];
            $session->put(self::PROOFS, array_slice($proofs, -10, null, true));
        }
    }

    public function prepareLink(Request $request, User $source, int $schoolId, string $email, ?string $schoolLabel): array
    {
        $this->authorizeBrowser($request, $source);
        abort_unless($this->available(), 503, 'Die sichere Hopp-Verknüpfung ist noch nicht verfügbar.');
        $session = $request->session();
        $pending = [
            'source' => $source->id,
            'link' => true,
            'enrollment' => $this->enrollmentFingerprint($email, $schoolId),
        ];
        if (! $this->recentProof($session, $source)) {
            app(ProfileSecurityConfirmation::class)->assertConfirmed(
                $request,
                $source,
                ProfileSecurityConfirmation::HOPPER_LINK,
                consume: true,
                context: $this->linkConfirmationContext($schoolId, $email),
            );
            $pending['confirmed_source'] = $this->fingerprint($source);
        }

        return $this->startLogin($session, $pending, $email, $schoolId, $schoolLabel);
    }

    public function linkConfirmationContext(int $schoolId, string $email): array
    {
        return ['school_id' => $schoolId, 'email' => mb_strtolower(trim($email))];
    }

    private function matchesDirectLogin(array $pending, User $user): bool
    {
        if (isset($pending['enrollment'])) {
            return $user->id !== $pending['source']
                && hash_equals($pending['enrollment'], $this->enrollmentFingerprint((string) $user->email, (int) $user->school_id));
        }

        return ($pending['target'] ?? null) === $user->id
            && ($pending['target_credentials'] ?? null) === $this->fingerprint($user);
    }

    private function enrollmentFingerprint(string $email, int $schoolId): string
    {
        return hash_hmac('sha256', 'schooltool/hopp/enrollment:'.$schoolId.':'.mb_strtolower(trim($email)), Crypt::getKey());
    }

    public function switch(Request $request, User $source, User $target): ?array
    {
        $this->authorizeBrowser($request, $source);
        $session = $request->session();
        $linked = $this->verifiedLink($source, $target);
        $primary = (int) $session->get(self::PRIMARY);
        $primaryCanReachTarget = $primary === $source->id || $primary === $target->id;
        $targetProtected = $target->needsAuthenticatorSession();
        $targetProof = $targetProtected ? $this->recentProtectedSwitchProof($request, $target) : null;
        if ($linked && $primaryCanReachTarget && (! $targetProtected || $targetProof)) {
            $this->resetBrowser($session);
            Auth::guard('web')->login($target, false);
            if ($this->security->matchesAdminPassword($targetProof['admin_password'] ?? null, $target)) {
                $this->security->restoreAdminPassword($session, $target, $targetProof['admin_password']);
            } elseif ($target->needsAuthenticatorSession()) {
                $this->security->restoreHopperMfa($session, $target, $targetProof['authenticator'] ?? null,
                    $targetProof['maximum_age'] ?? self::PROTECTED_SWITCH_SECONDS);
            }
            $session->put(self::ACTIVE_LINK, ['source' => $source->id, 'target' => $target->id]);
            $session->regenerate(true);

            return null;
        }

        return $this->startDirectLogin($session, $source, $target,
            link: ! $linked && $this->available() && $this->recentProof($session, $source) !== null);
    }

    public function hasLinkedSwitch(Session $session): bool
    {
        return $session->has(self::ACTIVE_LINK);
    }

    public function validActiveLink(Session $session, User $user): bool
    {
        $link = $session->get(self::ACTIVE_LINK);
        if ($link === null) {
            return true;
        }

        $target = $user;
        if ($user->id !== $link['target']) {
            if (! $this->impersonation->isImpersonating() || (int) $this->impersonation->getImpersonatorId() !== $link['target']) {
                return false;
            }
            $target = User::find($link['target']);
        }
        $source = User::find($link['source']);

        return $source && $target && $this->verifiedLink($source, $target);
    }

    public function verifiedLink(User $source, User $target): bool
    {
        if ($source->is($target) || ! $this->eligible($source) || ! $this->eligible($target)
            || ! $this->hasReciprocalBookmarks($source, $target) || ! $this->available()) {
            return false;
        }
        [$first, $second] = $source->id < $target->id ? [$source, $target] : [$target, $source];

        return DB::table('hopper_verified_links')->where(['first_user_id' => $first->id, 'second_user_id' => $second->id])
            ->where('first_credentials', $this->fingerprint($first))
            ->where('second_credentials', $this->fingerprint($second))->exists();
    }

    public function rememberVerifiedLink(User $source, User $target): void
    {
        if ($source->is($target) || ! $this->eligible($source) || ! $this->eligible($target) || ! $this->available()) {
            return;
        }
        [$first, $second] = $source->id < $target->id ? [$source, $target] : [$target, $source];
        DB::transaction(function () use ($first, $second, $source, $target): void {
            $current = User::query()->whereIn('id', [$first->id, $second->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ([$first, $second] as $user) {
                $locked = $current->get($user->id);
                if (! $locked || $this->fingerprint($locked) !== $this->fingerprint($user)) {
                    return;
                }
            }
            app(UserHopperService::class)->storeHopperAccount($source, $target);
            DB::table('hopper_verified_links')->updateOrInsert(
                ['first_user_id' => $first->id, 'second_user_id' => $second->id],
                ['first_credentials' => $this->fingerprint($first),
                    'second_credentials' => $this->fingerprint($second), 'verified_at' => now()],
            );
            app(UserService::class)->recordSecurityEvent($source, 'hopper_link_verified', $target->id, [], ['linked' => true]);
        });
    }

    public function revokeVerifiedLink(int $sourceId, int $targetId): void
    {
        if (! $this->available()) {
            return;
        }
        DB::table('hopper_verified_links')->where([
            'first_user_id' => min($sourceId, $targetId), 'second_user_id' => max($sourceId, $targetId),
        ])->delete();
    }

    private function hasReciprocalBookmarks(User $source, User $target): bool
    {
        return in_array($target->id, array_map('intval', $source->hopper_account_ids ?? []), true)
            && in_array($source->id, array_map('intval', $target->hopper_account_ids ?? []), true);
    }

    private function available(): bool
    {
        return $this->available ??= Schema::hasTable('hopper_verified_links');
    }

    private function startDirectLogin(Session $session, User $source, User $target, bool $link): array
    {
        return $this->startLogin($session, [
            'source' => $source->id, 'target' => $target->id, 'link' => $link,
            'target_credentials' => $this->fingerprint($target),
        ], $target->email, (int) $target->school_id, $target->selectedSchool?->long_name);
    }

    private function startLogin(Session $session, array $pending, string $email, int $schoolId, ?string $schoolLabel): array
    {
        $this->resetBrowser($session);
        $session->put(self::PENDING, $pending + ['expires_at' => now()->addMinutes(self::PROOF_MINUTES)->timestamp]);

        return [
            'reauthentication_required' => true,
            'redirect' => route('login', absolute: false),
            'login_hint' => [
                'email' => $email,
                'school_id' => $schoolId,
                'school_label' => $schoolLabel,
            ],
        ];
    }

    private function resetBrowser(Session $session): void
    {
        $proofs = $session->get(self::PROOFS, []);
        $primary = $session->get(self::PRIMARY);
        Auth::guard('web')->logout();
        $session->invalidate();
        $session->regenerateToken();
        $session->put([self::PROOFS => $proofs, self::PRIMARY => $primary]);
    }

    private function recentProof(Session $session, User $user): ?array
    {
        return $this->proofWithin($session, $user, self::PROOF_MINUTES * 60);
    }

    private function proofWithin(Session $session, User $user, int $maximumAge): ?array
    {
        $proof = $session->get(self::PROOFS.'.'.$user->id);
        $verifiedAt = $proof['verified_at'] ?? null;
        $now = now()->timestamp;
        if (! $this->eligible($user) || ! is_array($proof) || $proof['expires_at'] <= $now
            || ! is_int($verifiedAt) || $verifiedAt > $now || $verifiedAt <= $now - $maximumAge
            || $proof['credentials'] !== $this->fingerprint($user)
            || ($user->needsAuthenticatorSession() && (! ($proof['admin_password']['password_verified'] ?? false)
                || ! $this->security->matchesAdminPassword($proof['admin_password'] ?? null, $user))
                && ! $this->security->validHopperMfa($user, $proof['authenticator'] ?? null, $maximumAge))) {
            return null;
        }

        return $proof;
    }

    private function recentProtectedSwitchProof(Request $request, User $target): ?array
    {
        $session = $request->session();
        $proof = $session->get(self::PROOFS.'.'.$target->id);
        $maximumAge = ($proof['local_preview'] ?? false) === true && $this->allowsLocalProofReuse($request)
            ? self::LOCAL_PROTECTED_SWITCH_SECONDS : self::PROTECTED_SWITCH_SECONDS;
        $verified = $this->proofWithin($session, $target, $maximumAge);

        return $verified === null ? null : [...$verified, 'maximum_age' => $maximumAge];
    }

    private function allowsLocalProofReuse(Request $request): bool
    {
        return config('spa.local_hopper_proof_reuse') === true
            && $request->header('Origin') === $request->getSchemeAndHttpHost()
            && LocalDevelopmentRequest::isLoopbackPhpServer($request);
    }

    private function fingerprint(User $user): string
    {
        return hash('sha256', json_encode([
            $this->security->credentialFingerprint($user),
            $user->school_id, $user->email, $user->email_verified_at, $user->confirmed_at, $user->is_active,
            $user->is_2fa, $user->email_2fa, $user->email_2fa_verified_at,
            $user->roles()->pluck('name')->sort()->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function eligible(User $user): bool
    {
        return (bool) $user->is_active && filled($user->confirmed_at) && filled($user->email) && $user->hasAdminShellAccess();
    }
}

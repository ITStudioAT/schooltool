<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

    private ?bool $available = null;

    public function __construct(private readonly ImpersonationSession $security, private readonly ImpersonateManager $impersonation) {}

    public function authorizeBrowser(Request $request, User $source): void
    {
        abort_unless($request->hasSession() && ! $request->bearerToken()
            && Auth::guard('web')->id() === $source->getKey()
            && ! $this->impersonation->isImpersonating() && $this->eligible($source), 403);
    }

    public function recordDirectLogin(Session $session, User $user): void
    {
        $session->forget(self::ACTIVE_LINK);
        $pending = $session->pull(self::PENDING);
        $matchesIntent = is_array($pending)
            && $pending['target'] === $user->id
            && $pending['target_credentials'] === $this->fingerprint($user)
            && $pending['expires_at'] > now()->timestamp;

        if (! $matchesIntent) {
            $session->forget(self::PROOFS);
            $session->put(self::PRIMARY, $user->id);
        } elseif ($pending['link']) {
            $source = User::find($pending['source']);
            if ($source && $this->recentProof($session, $source)) {
                $this->rememberVerifiedLink($source, $user);
            }
        }

        if ($this->eligible($user)) {
            $proofs = $session->get(self::PROOFS, []);
            $proofs[$user->id] = [
                'credentials' => $this->fingerprint($user),
                'expires_at' => now()->addMinutes(self::PROOF_MINUTES)->timestamp,
                'authenticator' => $this->security->hopperMfaProof($session, $user),
            ];
            $session->put(self::PROOFS, array_slice($proofs, -10, null, true));
        }
    }

    public function prepareLink(Request $request, User $source, User $target): ?array
    {
        $this->authorizeBrowser($request, $source);
        abort_unless($this->available(), 503, 'Die sichere Hopp-Verknüpfung ist noch nicht verfügbar.');
        abort_unless($source->isNot($target) && $this->eligible($target), 422, 'Dieses Konto kann nicht verknüpft werden.');
        if ($this->verifiedLink($source, $target)) {
            return null;
        }
        $session = $request->session();
        abort_unless($this->recentProof($session, $source), 428, 'Melden Sie sich vor dem Verknüpfen im Ausgangskonto erneut an.');
        if ($this->recentProof($session, $target)) {
            $this->rememberVerifiedLink($source, $target);

            return null;
        }

        return $this->startDirectLogin($session, $source, $target, link: true);
    }

    public function switch(Request $request, User $source, User $target): ?array
    {
        $this->authorizeBrowser($request, $source);
        $session = $request->session();
        $linked = $this->verifiedLink($source, $target);
        $primary = (int) $session->get(self::PRIMARY);
        $primaryCanReachTarget = $primary === $source->id || $primary === $target->id;
        $targetProtected = $target->requiresAuthenticator() || $target->hasEnabledTwoFactorAuthentication() || $target->is_2fa;
        $targetProof = $this->recentProof($session, $target);
        if ($linked && $primaryCanReachTarget && (! $targetProtected || $targetProof)) {
            $this->resetBrowser($session);
            Auth::guard('web')->login($target, false);
            if ($target->requiresAuthenticator()) {
                $this->security->restoreHopperMfa($session, $target, $targetProof['authenticator'] ?? null);
            }
            $session->put(self::ACTIVE_LINK, ['source' => $source->id, 'target' => $target->id]);
            $session->regenerate(true);

            return null;
        }

        return $this->startDirectLogin($session, $source, $target,
            link: ! $linked && $this->available() && $this->recentProof($session, $source) !== null);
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
        $this->resetBrowser($session);
        $session->put(self::PENDING, [
            'source' => $source->id, 'target' => $target->id, 'link' => $link,
            'target_credentials' => $this->fingerprint($target), 'expires_at' => now()->addMinutes(self::PROOF_MINUTES)->timestamp,
        ]);

        return [
            'reauthentication_required' => true,
            'redirect' => route('login', absolute: false),
            'login_hint' => [
                'email' => $target->email,
                'school_id' => $target->school_id,
                'school_label' => $target->selectedSchool?->long_name,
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
        $proof = $session->get(self::PROOFS.'.'.$user->id);
        if (! $this->eligible($user) || ! is_array($proof) || $proof['expires_at'] <= now()->timestamp
            || $proof['credentials'] !== $this->fingerprint($user)
            || ($user->requiresAuthenticator() && ! $this->security->validHopperMfa($user, $proof['authenticator'] ?? null))) {
            return null;
        }

        return $proof;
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

<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Middleware\RestrictRestaurantParentSession;
use App\Models\RestaurantSepaMandate;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Lab404\Impersonate\Services\ImpersonateManager;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class RestaurantSepaReceiptAccess
{
    public function __construct(
        private readonly AdminEmailCodes $codes,
        private readonly AdminService $admin,
        private readonly ImpersonateManager $impersonation,
        private readonly TwoFactorAuthenticationProvider $authenticator,
    ) {}

    public static function url(RestaurantSepaMandate $mandate): string
    {
        $path = URL::temporarySignedRoute(
            'homepage.restaurant.sepa.receipt', now()->addDays(7), ['flowUuid' => $mandate->flow_uuid], absolute: false,
        );

        return rtrim(config('app.url'), '/').$path;
    }

    public function directOwner(Request $request): ?User
    {
        $user = Auth::guard('web')->user();
        if ($user === null) {
            return null;
        }

        abort_unless($user instanceof User && ! $user->isExplicitlyInactive()
            && $user->hasAnyRole(['lunch_user', 'lunch_candidate'])
            && ! $this->impersonation->isImpersonating()
            && ! $request->session()->has(RestrictRestaurantParentSession::SESSION_KEY), 403);

        return $user;
    }

    /** @return Builder<RestaurantSepaMandate> */
    public function receipts(User $user): Builder
    {
        return RestaurantSepaMandate::query()
            ->where('user_id', $user->getKey())
            ->where('school_id', $user->school_id)
            ->whereIn('status', ['confirmed', 'completed'])
            ->whereNotNull('confirmed_at');
    }

    public function factor(User $user): ?string
    {
        if ($user->hasEnabledTwoFactorAuthentication()) {
            return 'authenticator';
        }

        if ($user->requiresAuthenticator()) {
            return null;
        }

        return $this->emailAddress($user) !== null ? 'email' : null;
    }

    public function sendCode(Request $request, User $user, RestaurantSepaMandate $mandate, string $operation): void
    {
        if ($this->factor($user) !== 'email' || ($email = $this->emailAddress($user)) === null) {
            abort(403);
        }

        $this->admin->sendEmailCode(
            $user,
            AdminEmailCodePurpose::RestaurantSepaReceipt,
            $email,
            'SEPA-Beleg im Restaurantportal bestätigen',
            $this->context($request, $user, $mandate, $operation),
            portalMail: true,
        );
    }

    public function verify(Request $request, User $user, RestaurantSepaMandate $mandate, string $operation, string $code): bool
    {
        return match ($this->factor($user)) {
            'authenticator' => $this->verifyAuthenticator($user, $code),
            'email' => $this->codes->verify(
                $user,
                AdminEmailCodePurpose::RestaurantSepaReceipt,
                $this->emailAddress($user),
                $code,
                $this->context($request, $user, $mandate, $operation),
            ),
            default => false,
        };
    }

    private function verifyAuthenticator(User $user, string $code): bool
    {
        try {
            return Cache::lock('restaurant-sepa-factor:'.$user->getKey(), 10)->block(2, fn (): bool => $this->authenticator->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code));
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function emailAddress(User $user): ?string
    {
        // The primary mailbox can also establish or replace a Restaurant
        // password. A download challenge must use an independent factor.
        if ($user->is_2fa && $user->email_2fa_verified_at && filled($user->email_2fa)
            && strcasecmp(trim((string) $user->email), trim($user->email_2fa)) !== 0
            && strcasecmp(EmailAliasResolver::resolveConfigured((string) $user->email), EmailAliasResolver::resolveConfigured($user->email_2fa)) !== 0) {
            return $user->email_2fa;
        }

        return null;
    }

    private function context(Request $request, User $user, RestaurantSepaMandate $mandate, string $operation): string
    {
        return implode(':', [
            $request->session()->getId(),
            $mandate->getKey(),
            $user->auth_session_version,
            $operation,
        ]);
    }
}

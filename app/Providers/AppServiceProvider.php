<?php

namespace App\Providers;

use App\Http\Controllers\PasswordThrottleRecoveryController;
use App\Http\Middleware\RestrictModuleSession;
use App\Http\Middleware\ThrottleAccountPassword;
use App\Listeners\StudentTimetableV3SessionSubscriber;
use App\Listeners\TeachingAssessmentRelaySubscriber;
use App\Listeners\TwoFactorSecuritySubscriber;
use App\Models\McAttempt;
use App\Models\User;
use App\Services\EmailAliasResolver;
use App\Services\ImpersonationSession;
use App\Services\OvhProductionStorage;
use App\Services\ProfileSecurityConfirmation;
use App\Services\RestaurantHomepageAuthService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\SchoolUserLicenceAssignmentService;
use App\Services\SchoolyearService;
use App\Services\TeachingFileRollback;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->singleton(SchoolUserLicenceAssignmentService::class);
        $this->app->singleton(TeachingFileRollback::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(TransactionBeginning::class, [TeachingFileRollback::class, 'transactionBeginning']);
        Event::listen(TransactionRolledBack::class, [TeachingFileRollback::class, 'rolledBack']);

        Storage::extend(OvhProductionStorage::DRIVER, fn ($app, array $settings) => $app
            ->make(OvhProductionStorage::class)
            ->disk($app['filesystem'], $settings));

        View::addNamespace('spa', resource_path('views/vendor/spa'));
        Route::model('user', User::class);
        $this->app['router']->pushMiddlewareToGroup('web', StartSession::class);

        if (config('app.env') === 'production') {
            URL::forceScheme('https');
            URL::useOrigin(config('app.url'));
        }

        $multipleChoiceActor = function (Request $request): string {
            if ($request->attributes->has('multiple_choice_rate_actor')) {
                return $request->attributes->get('multiple_choice_rate_actor');
            }
            $actor = 'ip:'.$request->ip();
            if ($request->user() !== null) {
                $actor = 'user:'.$request->user()->getAuthIdentifier();
            } else {
                $token = (string) $request->header('X-MC-Access', '');
                if (preg_match('/\A[a-f0-9]{64}\z/', $token) === 1 && Schema::hasTable('mc_attempts')) {
                    $attemptId = McAttempt::query()->where('access_token_hash', hash('sha256', $token))->value('id');
                    if ($attemptId !== null) {
                        $actor = 'attempt:'.$attemptId;
                    }
                }
            }
            $request->attributes->set('multiple_choice_rate_actor', $actor);

            return $actor;
        };
        foreach (['multiple-choice' => 180, 'multiple-choice-access' => 30, 'multiple-choice-activity' => 120] as $name => $maximum) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($maximum)->by($multipleChoiceActor($request)));
        }

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(config('spa.api_throttle', 60))->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('student-timetable-calculations', function (Request $request): array {
            $user = $request->user();

            return [
                Limit::perMinute(12)->by('student-timetable-account:'.($user?->id ?? $request->ip())),
                Limit::perMinute(60)->by('student-timetable-school:'.($user?->school_id ?? $request->ip())),
            ];
        });

        RateLimiter::for('web', function (Request $request) use ($multipleChoiceActor) {
            if ($request->is('api/multiple-choice/*')) {
                $actor = $multipleChoiceActor($request);

                return Limit::perMinute(str_starts_with($actor, 'ip:') ? config('spa.web_throttle', 60) : 180)->by('multiple-choice:'.$actor);
            }

            return Limit::perMinute(config('spa.web_throttle', 60))->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('matura', function (Request $request) {
            $actor = $request->user()?->id
                ? 'user:'.$request->user()->id
                : 'station:'.($request->session()->get('matura_access.id') ?? $request->ip());

            return Limit::perMinute(120)->by($actor);
        });

        RateLimiter::for('global', function (Request $request) {
            if ($request->is('api/multiple-choice/*')) {
                return Limit::perMinute(config('spa.multiple_choice_ingress_throttle', 1200))->by('multiple-choice-ingress:'.$request->ip());
            }

            return Limit::perMinute(config('spa.global_throttle', 1000))->by($request->ip());
        });

        RateLimiter::for('uploads', function (Request $request) {
            $actor = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return [
                Limit::perMinute(180)->by("uploads-minute:{$actor}"),
                Limit::perHour(2000)->by("uploads-hour:{$actor}"),
            ];
        });

        RateLimiter::for('csp-reports', function (Request $request): array {
            return [
                Limit::perMinute(20)->by('csp-address:'.hash('sha256', (string) $request->ip())),
                Limit::perMinute(240)->by('csp-total'),
            ];
        });

        RateLimiter::for('health-queue-tests', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');

            return [
                Limit::perMinute(3)->by("health-queue-tests-user:{$userId}"),
                Limit::perMinute(10)->by('health-queue-tests-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('authentication', function (Request $request) {
            $identity = data_get($request->all(), 'data.email')
                ?? $request->input('email')
                ?? data_get($request->all(), 'data.user_id')
                ?? $request->input('user_id');
            $identity = is_scalar($identity) ? Str::lower(trim((string) $identity)) : '';
            $ip = (string) $request->ip();
            $endpoint = $request->path();
            $browser = $request->hasSession() ? hash('sha256', $request->session()->getId()) : null;

            $limits = [Limit::perMinute(240)->by("authentication-endpoint-ip:{$endpoint}|{$ip}")];
            if ($identity !== '') {
                $limits[] = Limit::perMinute(10)->by("authentication:{$endpoint}|{$identity}|{$ip}");
            }
            if ($browser !== null) {
                $limits[] = Limit::perMinute(20)->by('authentication-browser:'.$browser);
            }

            return $limits;
        });

        RateLimiter::for('restaurant-public-pdf', fn (Request $request): array => [
            Limit::perMinute(25)->by('restaurant-pdf-ip:'.$request->ip()),
            Limit::perMinute(120)->by('restaurant-pdf-total'),
        ]);

        RateLimiter::for('account-password', function (Request $request): array {
            $restaurant = $request->is('api/homepage/restaurant/login_with_password');
            [$email, $school] = match (true) {
                $request->is('api/admin/login_step_2', 'api/admin/login_step_3') => [$request->input('data.email'), $request->input('data.school.id')],
                $restaurant => [$request->input('data.email'), $request->input('data.school_id')],
                default => [$request->input('email'), $request->input('school_id')],
            };
            if (! is_string($email) || strlen($email) > 255 || ! is_scalar($school)
                || filter_var($school, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return [];
            }
            $user = $restaurant
                ? app(RestaurantHomepageAuthService::class)->passwordAccountForLimit((int) $school, $email, $request->input('data.user_id'))
                : User::query()->where('school_id', (int) $school)->where('email', trim($email))->first();
            $account = $user ? 'user:'.$user->id : 'address:'.hash('sha256', (int) $school.'|'.Str::lower(trim($email)));
            $request->attributes->set(ThrottleAccountPassword::ACCOUNT_ATTRIBUTE, $account);
            $failedPassword = static function (Response $response): bool {
                if ($response->getStatusCode() === 401) {
                    return true;
                }
                $data = $response instanceof JsonResponse ? $response->getData(true) : [];

                return in_array($data['status'] ?? null, ['password_not_valid', 'RETRY_PASSWORD'], true);
            };

            if ($user && PasswordThrottleRecoveryController::hasProof($request, $user)) {
                return [Limit::perMinutes(10, 5)->by('account-password-verified:'.$account)->after($failedPassword)];
            }

            $blocked = static fn (Request $request, array $headers): JsonResponse => response()->json([
                'message' => 'Zu viele Fehlversuche. Öffnen Sie /anmeldung-freigeben, um die Kennwortanmeldung in diesem Browser freizugeben.',
                'recovery_url' => route('password-throttle.show', absolute: false),
            ], 429, $headers + ['Cache-Control' => 'no-store']);

            return [
                Limit::perMinutes(3, 12)->by('account-password-short:'.$account)->after($failedPassword)->response($blocked),
                Limit::perMinutes(15, 30)->by('account-password-long:'.$account)->after($failedPassword)->response($blocked),
            ];
        });

        foreach (['two-factor-challenge', 'two-factor-passkey-options'] as $phase) {
            RateLimiter::for($phase, function (Request $request) use ($phase): Limit {
                $userId = $request->hasSession() ? $request->session()->get('login.id') : null;

                return $userId === null
                    ? Limit::perMinute(30)->by($phase.':anonymous:'.$request->ip())
                    : Limit::perMinute(5)->by($phase.':user:'.$userId);
            });
        }

        RateLimiter::for('two-factor-management', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');

            return [
                Limit::perMinute(5)->by("two-factor-management-user:{$userId}"),
                Limit::perMinute(30)->by('two-factor-management-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('two-factor-confirmation', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');

            return [
                Limit::perMinute(5)->by("two-factor-confirmation-user:{$userId}"),
                Limit::perMinute(30)->by('two-factor-confirmation-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('password-confirmation', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');

            return [
                Limit::perMinute(5)->by("password-confirmation-user:{$userId}"),
                Limit::perMinute(30)->by('password-confirmation-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('hopper-enrollment', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');

            return [
                Limit::perMinute(5)->by("hopper-enrollment-user:{$userId}"),
                Limit::perMinute(30)->by('hopper-enrollment-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('sepa-flow', function (Request $request) {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'missing');
            $value = data_get($request->input('data'), 'flow_uuid');
            $flowUuid = is_string($value) && Str::isUuid($value) ? Str::lower($value) : null;
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(10)->by("sepa-flow:{$userId}|{$flowUuid}|{$ip}"),
                Limit::perMinute(30)->by("sepa-flow-ip:{$ip}"),
                ...($flowUuid === null ? [] : [Limit::perMinute(12)->by('sepa-flow-scope:'.$flowUuid)]),
            ];
        });

        Event::subscribe(ImpersonationSession::class);
        Event::subscribe(TwoFactorSecuritySubscriber::class);
        Event::subscribe(StudentTimetableV3SessionSubscriber::class);
        Event::subscribe(TeachingAssessmentRelaySubscriber::class);
        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User || ! in_array($event->guard, ['web', 'register'], true)) {
                return;
            }

            if (request()->hasSession()) {
                $session = request()->session();
                if ($event->guard === 'web') {
                    $session->forget(RestrictModuleSession::SESSION_KEY);
                    ProfileSecurityConfirmation::clear($session);
                }
                $session->put($event->user->authSessionKey($event->guard), $event->user->auth_session_version);
            }

            if ($event->guard !== 'web' || ! Auth::guard('web')->viaRemember()) {
                return;
            }

            $event->user->forceFill([
                'login_at' => now(),
                'login_ip' => request()->ip(),
            ])->save();
        });
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            return $isValid && (! $token->tokenable instanceof User
                || (! $token->tokenable->isExplicitlyInactive() && ! $token->tokenable->needsAuthenticatorSession()));
        });
        Event::listen([Authenticated::class, TokenAuthenticated::class], function (Authenticated|TokenAuthenticated $event): void {
            $user = $event instanceof Authenticated ? $event->user : $event->token->tokenable;
            if ($user instanceof User && ! $user->schoolyear_id) {
                app(SchoolyearService::class)->ensureActualSchoolyearForUser($user);
            }
        });

        Gate::define('viewPulse', fn (User $user): bool => $user->hasRole('super_admin'));
        Gate::define('use-version-four', fn (?User $user): bool => app(SchoolToolModuleStatusService::class)->canAccessVersionFour($user));
        Gate::define('use-class-speaker-election', fn (?User $user): bool => app(SchoolToolModuleStatusService::class)->canAccessVersionFourFeature($user, 'elections'));
        Gate::define('use-matura', fn (?User $user): bool => app(SchoolToolModuleStatusService::class)->canAccessVersionFourFeature($user, 'matura'));
        Gate::define('use-tutoring-dashboard', fn (User $user): bool => app(SchoolToolModuleStatusService::class)->canAccessTutoringDashboard($user));

        Pulse::user(fn (User $user): array => [
            'name' => "User #{$user->getAuthIdentifier()}",
            'extra' => '',
            'avatar' => '',
        ]);

        Event::listen(MessageSending::class, function (MessageSending $event): void {
            app(EmailAliasResolver::class)->rewriteMessageRecipients($event->message);
        });

        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            if ($event->channel === 'mail') {
                app(EmailAliasResolver::class)->rewriteNotificationMailRoute($event->notifiable);
            }
        });
    }
}

<?php

use App\Http\Controllers\CspReportController;
use App\Http\Middleware\AbaAccess;
use App\Http\Middleware\ApiAllowed;
use App\Http\Middleware\BrowserSecurityHeaders;
use App\Http\Middleware\EnforceImpersonationSession;
use App\Http\Middleware\EnsureActiveAccountSession;
use App\Http\Middleware\RestrictModuleSession;
use App\Http\Middleware\RestrictRestaurantParentSession;
use App\Http\Middleware\RestrictStudentsTimetablesImpersonation;
use App\Http\Middleware\ToolLicensed;
use App\Http\Middleware\UsePersistentLocalSession;
use App\Http\Middleware\WebAllowed;
use App\Support\SessionLogin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            Route::post(CspReportController::PATH, CspReportController::class)
                ->middleware('throttle:csp-reports')->name('security.csp-report');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(BrowserSecurityHeaders::class);
        $middleware->prepend(UsePersistentLocalSession::class);
        $isCspReport = static fn (Request $request): bool => $request->is(CspReportController::PATH);
        $middleware->trimStrings(except: [$isCspReport, 'data.current_password']);
        $middleware->convertEmptyStringsToNull(except: [$isCspReport]);
        $middleware->statefulApi();
        $middleware->appendToGroup('web', EnforceImpersonationSession::class);
        $middleware->appendToGroup('api', EnforceImpersonationSession::class);
        $middleware->appendToPriorityList(StartSession::class, EnforceImpersonationSession::class);
        $middleware->appendToGroup('web', EnsureActiveAccountSession::class);
        $middleware->appendToGroup('api', EnsureActiveAccountSession::class);
        $middleware->appendToPriorityList(EnforceImpersonationSession::class, EnsureActiveAccountSession::class);
        $middleware->appendToGroup('web', RestrictModuleSession::class);
        $middleware->appendToGroup('api', RestrictModuleSession::class);
        $middleware->appendToPriorityList(EnsureActiveAccountSession::class, RestrictModuleSession::class);
        $middleware->appendToGroup('web', RestrictRestaurantParentSession::class);
        $middleware->appendToGroup('api', RestrictRestaurantParentSession::class);
        $middleware->appendToPriorityList(StartSession::class, RestrictRestaurantParentSession::class);
        $middleware->alias([
            'aba-access' => AbaAccess::class,
            'web-allowed' => WebAllowed::class,
            'api-allowed' => ApiAllowed::class,
            'students-timetables-impersonation' => RestrictStudentsTimetablesImpersonation::class,
            'tool-licensed' => ToolLicensed::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*') || ($request->expectsJson() && $request->header('X-Inertia') !== 'true')) {
                return response()->json(['message' => $exception->getMessage()], 401)
                    ->header(SessionLogin::REQUIRED_HEADER, '1');
            }

            return SessionLogin::redirect($request);
        });
        $exceptions->dontFlash([
            'new_password', 'confirm_password', 'data.current_password', 'data.new_password', 'data.confirm_password',
            'target_password', 'data.password', 'data.password_confirmation',
            'password_repeat', 'data.password_repeat', 'login_code', 'data.login_code',
            'target_code', 'data.target_code', 'verification_code', 'data.verification_code',
            'code', 'data.code', 'recovery_code', 'data.recovery_code',
            'token_2fa', 'data.token_2fa', 'token_2fa_2', 'data.token_2fa_2', 'passkey', 'data.passkey',
            'token', 'data.token', 'credential', 'data.credential', 'authenticator_code', 'device_secret', 'activation_code',
        ]);
    })->create();

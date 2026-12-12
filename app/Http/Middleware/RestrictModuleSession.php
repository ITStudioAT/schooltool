<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class RestrictModuleSession
{
    public const SESSION_KEY = 'auth.module';

    public const RESTAURANT = 'restaurant';

    public const STUDENTS_TIMETABLES = 'students-timetables';

    public const TEACHING = 'teaching';

    public static function assertLoginAllowed(User $user): void
    {
        abort_if($user->requiresAuthenticator(), 423, 'Bitte melden Sie sich mit Ihrer Authenticator-App über die Admin-Anmeldung an.');
        abort_if($user->is_2fa || $user->hasEnabledTwoFactorAuthentication(), 423,
            'Dieses Benutzerkonto ist mit Zwei-Faktor-Authentifizierung geschützt. Bitte verwenden Sie die Admin-Anmeldung.');
    }

    public static function login(User $user, string $module): void
    {
        self::assertLoginAllowed($user);

        $guard = Auth::guard('web');
        session()->invalidate();
        Cookie::queue(Cookie::forget($guard->getRecallerName()));
        $guard->login($user);
        session()->put(self::SESSION_KEY, $module);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $module = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        if ($module === null || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        $allowed = match ($module) {
            self::RESTAURANT => ['homepage/restaurant', 'homepage/restaurant/*', 'api/homepage/restaurant/*', 'assets/restaurant/ingredient-icons/*'],
            self::STUDENTS_TIMETABLES => [
                'students-timetables', 'students-timetables/*',
                'homepage/students-timetables', 'homepage/students-timetables/*',
                'api/homepage/students-timetables/*',
            ],
            self::TEACHING => [
                'student', 'student/*', 'api/homepage/student/*', 'api/homepage/notes', 'api/homepage/notes/*',
                'api/number-systems/*', 'api/multiple-choice/*', 'multiple-choice', 'multiple-choice/*',
            ],
            default => [],
        };
        if ($module === self::TEACHING && $request->routeIs(
            'student-material-explanations.show',
            'teaching-entry-notifications.confirm.show',
            'teaching-entry-notifications.confirm.store',
        )) {
            return $next($request);
        }
        if ($request->is(...$allowed) || $request->is(
            '/', 'sanctum/csrf-cookie', 'api/admin/token', 'api/admin/impersonation/status',
            'api/homepage/config', 'api/homepage/load_schools_for_tool', 'api/homepage/logout', 'api/admin/execute_logout',
            'admin/login', 'api/admin/config', 'api/admin/login_step_email', 'api/admin/login_step_2', 'api/admin/login_step_3', 'api/admin/two-factor-challenge',
            'api/homepage/login_schools', 'api/homepage/login_step_email', 'api/homepage/login_step_password', 'api/homepage/login_step_2fa',
        )) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            abort(403, 'Diese Anmeldung ist auf das jeweilige Modul beschränkt. Für den Verwaltungsbereich melden Sie sich regulär an.');
        }

        return redirect('/admin/login');
    }

    public static function canChangePassword(User $user, array $moduleRoles): bool
    {
        return ! $user->is_2fa && ! $user->hasEnabledTwoFactorAuthentication()
            && $user->roles->pluck('name')->diff($moduleRoles)->isEmpty();
    }
}

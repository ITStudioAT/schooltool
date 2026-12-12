<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\RestaurantHomepageAuthService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RestrictRestaurantParentSession
{
    public const SESSION_KEY = 'restaurant.parent_user_id';

    public function __construct(private RestaurantHomepageAuthService $access) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $parentUserId = (int) $request->session()->get(self::SESSION_KEY, 0);
        if ($parentUserId < 1) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();
        if (! $user instanceof User || (int) $user->id !== $parentUserId) {
            $request->session()->forget([self::SESSION_KEY, 'restaurant.parent_email']);

            return $next($request);
        }

        $email = $request->session()->get('restaurant.parent_email');
        if (! $request->is('api/homepage/logout', 'api/admin/execute_logout')
            && (! is_string($email) || ! $this->access->hasCurrentParentAccess($user, $email))) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => 'Der Elternzugang ist nicht mehr gültig.'], 401)
                : redirect('/homepage/restaurant');
        }

        if (! $request->is('api/homepage/restaurant/change_password') && $request->is(
            'homepage/restaurant',
            'homepage/restaurant/*',
            'api/homepage/restaurant/*',
            'api/homepage/config',
            'api/homepage/load_schools_for_tool',
            'api/homepage/logout',
            'api/admin/execute_logout',
            'api/admin/token',
            'sanctum/csrf-cookie',
        )) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            abort(403, 'Dieser Elternzugang ist auf das Restaurant beschränkt.');
        }

        return redirect('/homepage/restaurant');
    }
}

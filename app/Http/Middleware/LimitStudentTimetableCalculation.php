<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class LimitStudentTimetableCalculation
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        $accountLock = Cache::lock('student-timetable-account:'.$user->getAuthIdentifier(), 180);
        abort_unless($accountLock->get(), 429, 'Für dieses Konto läuft bereits eine Stundenplanberechnung.', ['Retry-After' => '2']);

        try {
            return Cache::funnel('student-timetable-calculation:')
                ->limit(6)
                ->releaseAfter(180)
                ->block(0)
                ->then(
                    fn (): Response => $next($request),
                    fn () => abort(429, 'Die Stundenplanberechnung ist gerade ausgelastet. Bitte versuche es in Kürze erneut.', ['Retry-After' => '2']),
                );
        } finally {
            $accountLock->release();
        }
    }
}

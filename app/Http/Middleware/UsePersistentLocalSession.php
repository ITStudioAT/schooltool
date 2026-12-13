<?php

namespace App\Http\Middleware;

use App\Support\LocalDevelopmentRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UsePersistentLocalSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! LocalDevelopmentRequest::allowsPersistentSession($request)) {
            return $next($request);
        }

        $previous = config()->getMany(['session.lifetime', 'session.expire_on_close']);
        // The browser renews this cookie on each visit. Chromium caps persistent cookies at 400 days.
        config(['session.lifetime' => 400 * 24 * 60, 'session.expire_on_close' => false]);

        try {
            return $next($request);
        } finally {
            config($previous);
        }
    }
}

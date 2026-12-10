<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class BrowserSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $enforceScripts = $request->is(
            '/',
            'admin',
            'admin/*',
            'application',
            'application/*',
            'homepage',
            'homepage/*',
            'student',
            'student/*',
            'students-timetables',
            'students-timetables/*',
            'multiple-choice',
            '00-manager',
            'learning-materials/*',
            'explanations/*',
            'teaching/entry-notifications/*',
            'up',
        );
        $nonce = $enforceScripts ? Vite::useCspNonce() : null;
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        $legacyDomain = config('session.legacy_cookie_domain');
        if (filled($legacyDomain) && $request->is('sanctum/csrf-cookie')) {
            foreach ([config('session.legacy_cookie'), 'XSRF-TOKEN'] as $cookie) {
                $response->headers->clearCookie($cookie, config('session.path'), $legacyDomain, $request->isSecure());
            }
        }

        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            if (! $response->headers->has('Referrer-Policy')) {
                $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
            }
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
            $policy = "frame-ancestors 'self'; object-src 'none'; base-uri 'self'";
            $endpoint = route('security.csp-report', absolute: false);
            $reporting = "; report-uri {$endpoint}; report-to schooltool-csp";
            $response->headers->set('Reporting-Endpoints', 'schooltool-csp="'.route('security.csp-report').'"', false);
            if ($enforceScripts) {
                $policy .= "; script-src 'self' 'nonce-{$nonce}'".$this->developmentScriptOrigin().$reporting;
            } else {
                $response->headers->set('Content-Security-Policy-Report-Only', "script-src 'self'; ".$policy.$reporting);
            }
            $response->headers->set('Content-Security-Policy', $policy, false);
        }

        return $response;
    }

    private function developmentScriptOrigin(): string
    {
        if (! app()->isLocal() || ! Vite::isRunningHot()) {
            return '';
        }

        $origin = parse_url(trim((string) file_get_contents(Vite::hotFile())));
        if (! is_array($origin) || ! in_array($origin['scheme'] ?? null, ['http', 'https'], true)
            || ! preg_match('/\A(?:[\w.-]+|\[[0-9a-f:]+\])\z/i', $origin['host'] ?? '')) {
            return '';
        }

        return ' '.$origin['scheme'].'://'.$origin['host'].(isset($origin['port']) ? ':'.$origin['port'] : '');
    }
}

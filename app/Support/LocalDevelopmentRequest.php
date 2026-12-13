<?php

namespace App\Support;

use Illuminate\Http\Request;

class LocalDevelopmentRequest
{
    private const LOOPBACK = ['127.0.0.1', '::1', '[::1]', 'localhost'];

    public static function allowsPersistentSession(Request $request): bool
    {
        return config('spa.local_persistent_session') === true
            && config('session.driver') === 'file'
            && self::isLoopbackPhpServer($request)
            && in_array($request->header('Sec-Fetch-Site'), [null, 'none', 'same-origin'], true)
            && (! $request->headers->has('Origin') || $request->header('Origin') === $request->getSchemeAndHttpHost());
    }

    public static function isLoopbackPhpServer(Request $request): bool
    {
        // The CLI exception is for isolated HTTP feature tests with synthetic server parameters.
        $builtInServer = PHP_SAPI === 'cli-server' || (PHP_SAPI === 'cli' && app()->runningUnitTests());
        if (! $builtInServer || ! app()->environment(['local', 'testing'])) {
            return false;
        }

        // The built-in server supplies SERVER_NAME from its listening address.
        $serverAddress = $request->server('SERVER_ADDR') ?? $request->server('SERVER_NAME');
        $appUrl = parse_url((string) config('app.url'));
        if (! in_array($serverAddress, self::LOOPBACK, true)
            || ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || ! in_array($appUrl['host'] ?? null, self::LOOPBACK, true)
            || ! in_array($request->getHost(), self::LOOPBACK, true)
            || $request->getPort() !== ($appUrl['port'] ?? (($appUrl['scheme'] ?? null) === 'https' ? 443 : 80))) {
            return false;
        }

        foreach ($request->headers->keys() as $header) {
            if (str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true)) {
                return false;
            }
        }

        return true;
    }
}

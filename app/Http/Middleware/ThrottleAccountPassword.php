<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class ThrottleAccountPassword extends ThrottleRequests
{
    public const ACCOUNT_ATTRIBUTE = 'schooltool.account_password_limit';

    protected function handleRequest($request, Closure $next, array $limits): Response
    {
        $account = $request->attributes->get(self::ACCOUNT_ATTRIBUTE);
        if (! is_string($account)) {
            return parent::handleRequest($request, $next, $limits);
        }

        $response = Cache::store('database')->lock('account-password-in-flight:'.$account, 30)
            ->get(fn (): Response => parent::handleRequest($request, $next, $limits));
        if ($response === false) {
            throw new TooManyRequestsHttpException(1, 'Für dieses Konto wird bereits ein Anmeldeversuch geprüft.');
        }

        return $response;
    }
}

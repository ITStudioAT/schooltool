<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class TeachingPostmark
{
    public static function request(): PendingRequest
    {
        abort_unless(filled(config('services.postmark.token')), 422, 'Der Postmark-Versandzugang ist nicht konfiguriert.');

        return Http::baseUrl('https://api.postmarkapp.com')
            ->withHeaders(['X-Postmark-Server-Token' => (string) config('services.postmark.token')])
            ->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(12);
    }
}

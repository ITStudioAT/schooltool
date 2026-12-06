<?php

namespace App\Services;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class OvhStorageCache
{
    public static function repository(): Repository
    {
        $cache = Cache::store(app()->isProduction() ? 'ovh-tests' : 'file');
        if (! $cache instanceof Repository) {
            throw new RuntimeException('Der OVH-Statuscache ist nicht verfügbar.');
        }

        return $cache;
    }

    public static function locks(Repository $cache): LockProvider
    {
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new RuntimeException('Der OVH-Statuscache unterstützt keine Sperren.');
        }

        return $store;
    }
}

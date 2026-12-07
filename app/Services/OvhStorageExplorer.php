<?php

namespace App\Services;

use DateTimeInterface;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

use function Illuminate\Support\defer;

class OvhStorageExplorer
{
    private const REFRESH_SECONDS = 30;

    public function __construct(private OvhProductionStorage $storage, private FilesystemManager $filesystems) {}

    public function overview(bool $forceRefresh = false): array
    {
        $cache = $this->cache();
        $key = 'ovh-storage-explorer:'.app()->environment().':'.OvhProductionStorage::BUCKET;
        $lock = OvhStorageCache::locks($cache)->lock($key.':refresh', 120);
        $refreshing = $lock->isLocked();
        $record = $cache->get($key, []);
        if (! $refreshing && ($forceRefresh || now()->timestamp - ($record['attempted_at'] ?? 0) >= self::REFRESH_SECONDS)) {
            if ($lock->get()) {
                $previousAttempt = $record['attempt_id'] ?? null;
                $record = $cache->get($key, []);
                if ($previousAttempt !== ($record['attempt_id'] ?? null)) {
                    $lock->release();
                } else {
                    $refreshing = true;
                    defer(function () use ($key, $lock): void {
                        try {
                            $this->refresh($key);
                        } finally {
                            $lock->release();
                        }
                    });
                }
            } else {
                $refreshing = $lock->isLocked();
                $record = $cache->get($key, []);
            }
        }

        return [
            'snapshot' => $record['snapshot'] ?? null,
            'refreshing' => $refreshing,
            'failed_at' => $record['failed_at'] ?? null,
        ];
    }

    private function refresh(string $key): void
    {
        $cache = $this->cache();
        $snapshot = $cache->get($key)['snapshot'] ?? null;
        $attempt = (string) Str::uuid();
        $failedAt = null;
        try {
            $snapshot = $this->listInventory();
            $snapshot['revision'] = $attempt;
        } catch (Throwable) {
            $failedAt = now()->timestamp;
        }
        $cache->forever($key, [
            'snapshot' => $snapshot,
            'attempt_id' => $attempt,
            'attempted_at' => now()->timestamp,
            'failed_at' => $failedAt,
        ]);
    }

    private function listInventory(): array
    {
        $disk = $this->storage->disk($this->filesystems, [
            'throw' => true,
            'http' => ['connect_timeout' => 4, 'timeout' => 12],
            'retries' => 1,
        ]);
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException;
        }
        $pages = $disk->getClient()->getPaginator('ListObjectsV2', ['Bucket' => OvhProductionStorage::BUCKET]);
        $folders = [];
        $files = [];
        $tokens = [];
        $deadline = microtime(true) + 60;
        foreach ($pages as $page) {
            $token = $page['NextContinuationToken'];
            if (microtime(true) >= $deadline
                || (($page['IsTruncated'] ?? false) && (! is_string($token) || $token === '' || isset($tokens[$token])))) {
                throw new RuntimeException;
            }
            if (is_string($token)) {
                $tokens[$token] = true;
            }
            foreach ($page['Contents'] ?? [] as $object) {
                $path = $object['Key'] ?? null;
                $bytes = filter_var($object['Size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if (! is_string($path) || $path === '' || $bytes === false) {
                    throw new RuntimeException;
                }
                for ($slash = strpos($path, '/'); $slash !== false; $slash = strpos($path, '/', $slash + 1)) {
                    if ($slash > 0) {
                        $folders[substr($path, 0, $slash)] = true;
                    }
                }
                if (! str_ends_with($path, '/')) {
                    $modified = $object['LastModified'] ?? null;
                    $files[$path] = [
                        'path' => $path,
                        'bytes' => $bytes,
                        'modified_at' => $modified instanceof DateTimeInterface ? $modified->getTimestamp() : null,
                    ];
                }
            }
        }

        return ['folders' => array_map('strval', array_keys($folders)), 'files' => array_values($files), 'captured_at' => now()->timestamp];
    }

    private function cache(): Repository
    {
        return OvhStorageCache::repository();
    }
}

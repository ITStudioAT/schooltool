<?php

namespace App\Services;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use RuntimeException;
use Throwable;

class OvhBucketInventory
{
    private const CURRENT = 'ovh-test-inventory:current';

    private const LAST_RUN = 'ovh-test-inventory:last-run';

    private const LOCK = 'ovh-test-inventory:scan';

    private const MEASUREMENTS = ['standard_before', 'standard_before_cleanup', 'large_before', 'large_before_cleanup'];

    private const IDLE_REFRESH_SECONDS = 15;

    private const ACTIVE_REFRESH_SECONDS = 8;

    private const MIN_REFRESH_SECONDS = 3;

    public function __construct(private OvhStorageTest $storageTest) {}

    public function current(?string $phase = null): array
    {
        $cache = $this->cache();
        $entry = $cache->get(self::CURRENT);
        if (! $this->recent($entry, $phase)) {
            OvhStorageCache::locks($cache)->lock(self::LOCK, 120)->get(function () use ($cache, &$entry, $phase): void {
                $entry = $cache->get(self::CURRENT);
                if (! $this->recent($entry, $phase)) {
                    $this->measure($phase);
                    $entry = $cache->get(self::CURRENT);
                }
            });
        }

        return [
            'snapshot' => $entry['last_good'] ?? null,
            'attempted_at' => $entry['attempted_at'] ?? null,
            'status' => match (true) {
                ! isset($entry['attempted_at']) => 'pending',
                ! isset($entry['last_good']) => 'unavailable',
                $this->recent($entry, $phase) && $entry['successful'] => 'current',
                default => 'stale',
            },
        ];
    }

    public function measurements(?string $activeRun, ?string $interruptedRun = null): array
    {
        $record = $this->cache()->get(self::LAST_RUN, []);
        $selectedRun = $activeRun ?? $interruptedRun;
        if ($selectedRun !== null && ($record['run'] ?? null) !== $selectedRun) {
            $record = [];
        }

        $missing = match (true) {
            $interruptedRun !== null => $this->withoutSnapshot('aborted'),
            isset($record['run']) && ! isset($record['measurements']) => $this->withoutSnapshot('not_recorded'),
            default => null,
        };
        $measurements = array_fill_keys(self::MEASUREMENTS, $missing);
        $measurements['standard_before'] = $record['before'] ?? $missing;

        return array_replace($measurements, $record['measurements'] ?? []);
    }

    public function beginRun(string $run): void
    {
        $cache = $this->cache();
        if (($cache->get(self::LAST_RUN)['run'] ?? null) !== $run) {
            $cache->forever(self::LAST_RUN, ['run' => $run, 'measurements' => []]);
        }
    }

    public function beforePhase(string $run, string $mode): void
    {
        $this->record($run, $mode.'_before', fn (): array => $this->capture());
    }

    public function beforeCleanup(string $run, string $mode, ?array $expectedObjects): void
    {
        if ($expectedObjects === null) {
            $this->record($run, $mode.'_before', fn (): array => $this->withoutSnapshot('aborted'));
            $this->record($run, $mode.'_before_cleanup', fn (): array => $this->withoutSnapshot('aborted'));

            return;
        }

        $this->record($run, $mode.'_before_cleanup', fn (): array => $this->capture($expectedObjects));
    }

    public function skipPhase(string $run, string $mode): void
    {
        foreach (['_before', '_before_cleanup'] as $point) {
            $this->record($run, $mode.$point, fn (): array => $this->withoutSnapshot('skipped'));
        }
    }

    private function record(string $run, string $point, callable $measure): void
    {
        $cache = $this->cache();
        $record = $cache->get(self::LAST_RUN, []);
        if (($record['run'] ?? null) !== $run || ! isset($record['measurements'])
            || isset($record['measurements'][$point])) {
            return;
        }

        $measurement = $measure();
        $record = $cache->get(self::LAST_RUN, []);
        if (($record['run'] ?? null) !== $run) {
            return;
        }
        $record['measurements'][$point] ??= $measurement;
        $cache->forever(self::LAST_RUN, $record);
    }

    private function withoutSnapshot(string $status, ?int $attemptedAt = null): array
    {
        return ['status' => $status, 'snapshot' => null, 'attempted_at' => $attemptedAt];
    }

    private function capture(array $expectedObjects = []): array
    {
        try {
            return OvhStorageCache::locks($this->cache())->lock(self::LOCK, 120)->block(12, fn (): array => $this->measure(expectedObjects: $expectedObjects));
        } catch (LockTimeoutException) {
            return $this->withoutSnapshot('unavailable', now()->timestamp);
        }
    }

    private function measure(?string $phase = null, array $expectedObjects = []): array
    {
        $totals = null;
        try {
            $totals = $this->readTotals($expectedObjects);
        } catch (Throwable) {
            // Neither object names nor signed request details belong in the status or logs.
        }
        $attemptedAt = now()->timestamp;
        $snapshot = $totals === null ? null : $totals + ['captured_at' => $attemptedAt];

        $cache = $this->cache();
        $previous = $cache->get(self::CURRENT, []);
        $cache->forever(self::CURRENT, [
            'attempted_at' => $attemptedAt,
            'successful' => $snapshot !== null,
            'last_good' => $snapshot ?? $previous['last_good'] ?? null,
            'phase' => $phase,
        ]);

        if ($snapshot !== null && $expectedObjects !== []) {
            return $this->withoutSnapshot('incomplete', $attemptedAt);
        }

        return [
            'status' => $snapshot === null ? 'unavailable' : 'current',
            'snapshot' => $snapshot,
            'attempted_at' => $attemptedAt,
        ];
    }

    private function readTotals(array &$expectedObjects): array
    {
        if (! $this->storageTest->configured([
            'bucket' => OvhStorageTest::BUCKET,
            'endpoint' => OvhStorageTest::ENDPOINT,
            'region' => OvhStorageTest::REGION,
        ])) {
            throw new RuntimeException;
        }

        $prefix = OvhStorageTest::PREFIX.'/';
        $folders = [];
        $files = 0;
        $bytes = 0;
        $deadline = microtime(true) + 60;
        $pages = $this->storageTest->s3Client()->getPaginator('ListObjectsV2', [
            'Bucket' => OvhStorageTest::BUCKET,
            'Prefix' => $prefix,
        ]);
        $previousToken = null;
        foreach ($pages as $page) {
            $nextToken = $page['NextContinuationToken'];
            if (microtime(true) >= $deadline
                || (($page['IsTruncated'] ?? false) && (blank($nextToken) || $nextToken === $previousToken))) {
                throw new RuntimeException;
            }
            $previousToken = $nextToken;
            foreach ($page['Contents'] ?? [] as $object) {
                if (! str_starts_with($object['Key'], $prefix) || ! isset($object['Size'])) {
                    throw new RuntimeException;
                }
                $path = substr($object['Key'], strlen($prefix));
                if (($expectedObjects[$object['Key']] ?? null) === (int) $object['Size']) {
                    unset($expectedObjects[$object['Key']]);
                }
                $bytes += $object['Size'];
                if ($path !== '' && ! str_ends_with($path, '/')) {
                    $files++;
                }
                for ($slash = strpos($path, '/'); $slash !== false; $slash = strpos($path, '/', $slash + 1)) {
                    $folders[substr($path, 0, $slash + 1)] = true;
                }
            }
        }

        return ['folders' => count($folders), 'files' => $files, 'bytes' => $bytes];
    }

    private function recent(?array $entry, ?string $phase): bool
    {
        $age = now()->timestamp - ($entry['attempted_at'] ?? 0);
        $interval = $phase === null ? self::IDLE_REFRESH_SECONDS : self::ACTIVE_REFRESH_SECONDS;

        return $age < self::MIN_REFRESH_SECONDS || (($entry['phase'] ?? null) === $phase && $age < $interval);
    }

    private function cache(): Repository
    {
        return OvhStorageCache::repository();
    }
}

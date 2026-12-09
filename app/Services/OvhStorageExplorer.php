<?php

namespace App\Services;

use App\Models\User;
use Closure;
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

    public function __construct(
        private OvhProductionStorage $storage,
        private FilesystemManager $filesystems,
        private UserHopperService $hopper,
    ) {}

    public function overview(User $user, bool $forceRefresh = false): array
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

        return $this->visibleSnapshots($record['snapshot'] ?? null, $user) + [
            'refreshing' => $refreshing,
            'failed_at' => $record['failed_at'] ?? null,
        ];
    }

    private function visibleSnapshots(?array $snapshot, User $user): array
    {
        if ($snapshot === null) {
            return ['snapshot' => null, 'personal' => null, 'pending_rename' => null, 'operation_status' => null];
        }

        $personalRoot = $this->personalRoot($user, fn (string $root): bool => in_array($root, $snapshot['folders'], true));
        $personalPrefix = $personalRoot === null ? null : $personalRoot.'/';
        $personal = ['folders' => [], 'files' => []];
        $general = array_replace($snapshot, ['folders' => [], 'files' => []]);

        foreach ($snapshot['folders'] as $path) {
            if ($personalPrefix !== null && str_starts_with($path, $personalPrefix)) {
                $personal['folders'][] = substr($path, strlen($personalPrefix));
            } elseif ($path !== 'Users' && ! str_starts_with($path, 'Users/')) {
                $general['folders'][] = $path;
            }
        }
        foreach ($snapshot['files'] as $file) {
            $path = $file['path'];
            if ($personalPrefix !== null && str_starts_with($path, $personalPrefix)) {
                $personal['files'][] = array_replace($file, ['path' => substr($path, strlen($personalPrefix))]);
            } elseif ($path !== 'Users' && ! str_starts_with($path, 'Users/')) {
                $general['files'][] = $file;
            }
        }

        return [
            'snapshot' => $general,
            'personal' => $personalRoot === null ? null : $personal,
        ] + $this->operationView($personalRoot, $personal);
    }

    private function operationView(?string $root, array $personal): array
    {
        if ($root === null) {
            return ['pending_rename' => null, 'operation_status' => null];
        }

        try {
            $disk = $this->storage->disk($this->filesystems, [
                'throw' => true,
                'http' => ['connect_timeout' => 3, 'timeout' => 8],
                'retries' => 0,
            ]);
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new RuntimeException;
            }
            $client = $disk->getClient();
            $journal = new OvhPersonalOperationJournal($client, $root);
            $receipt = $journal->transfer();
            if (($receipt['phase'] ?? null) === 'copy' && ! $journal->busy()) {
                $paths = ($receipt['file'] ?? false) ? array_column($personal['files'], 'path') : $personal['folders'];
                if (! in_array($receipt['source'], $paths, true)) {
                    $journal->locked(fn () => app(OvhPersonalFolders::class)->reconcile($client, $root, $journal));
                }
            }

            return $journal->view();
        } catch (Throwable) {
            return ['pending_rename' => null, 'operation_status' => ['busy' => false, 'phase' => 'unavailable']];
        }
    }

    /** @param Closure(string): bool $exists */
    public function personalRoot(User $user, Closure $exists): ?string
    {
        $ownRoot = $this->rootFor($user);
        if ($exists($ownRoot)) {
            return $ownRoot;
        }

        $linkedRoots = $this->hopper->mutuallySwitchableAccountUsers($user)
            ->filter(fn (User $account): bool => $account->hasRole('super_admin'))
            ->map(fn (User $account): string => $this->rootFor($account))
            ->filter($exists);

        return $linkedRoots->count() === 1 ? $linkedRoots->sole() : null;
    }

    private function rootFor(User $user): string
    {
        return 'Users/'.$user->getKey().'/Explorer';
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
                if (str_starts_with($path, OvhPersonalOperationJournal::PREFIX)) {
                    continue;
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

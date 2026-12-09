<?php

namespace App\Services;

use App\Models\User;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Middleware;
use Aws\ResultInterface;
use Aws\S3\S3ClientInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

use function Illuminate\Support\defer;

class OvhStorageExplorer
{
    private const REFRESH_SECONDS = 30;

    private const PERSONAL_READ_SECONDS = 10;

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

    public function download(User $user, string $path, bool $personal): StreamedResponse
    {
        abort_if(str_starts_with($path, '/') || str_ends_with($path, '/') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path), 404);
        abort_if(! $personal && ($path === 'Users' || str_starts_with($path, 'Users/')
            || str_starts_with($path, OvhPersonalOperationJournal::PREFIX)), 404);

        try {
            $client = $this->client(['http' => ['connect_timeout' => 3, 'timeout' => 12], 'retries' => 0]);
            $key = $path;
            if ($personal) {
                $root = $this->personalRoot($user, fn (string $prefix): bool => ! empty($client->listObjectsV2([
                    'Bucket' => OvhProductionStorage::BUCKET, 'Prefix' => $prefix.'/', 'MaxKeys' => 1,
                ])['Contents']));
                abort_if($root === null, 404);
                $key = $root.'/'.$path;
            }
            $object = $client->getObject([
                'Bucket' => OvhProductionStorage::BUCKET, 'Key' => $key,
                '@http' => ['stream' => true, 'read_timeout' => 15],
            ]);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (AwsException $exception) {
            abort_if($exception->getStatusCode() === 404, 404, 'Die Datei ist nicht mehr verfügbar.');
            abort(503, 'Die Datei konnte gerade nicht aus OVH geladen werden.');
        } catch (Throwable) {
            abort(503, 'Die Datei konnte gerade nicht aus OVH geladen werden.');
        }

        $body = $object['Body'];

        return response()->streamDownload(static function () use ($body): void {
            try {
                while (! $body->eof()) {
                    $chunk = $body->read(65536);
                    if ($chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                $body->close();
            }
        }, basename($path), [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $object['ContentLength'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function personalOverview(User $user): array
    {
        $deadline = hrtime(true) + self::PERSONAL_READ_SECONDS * 1_000_000_000;
        try {
            $client = $this->client(['retries' => 0]);
            $client->getHandlerList()->prependInit(Middleware::mapCommand(static function (CommandInterface $command) use ($deadline): CommandInterface {
                $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                if ($remaining <= 0) {
                    throw new RuntimeException('Personal inventory deadline reached.');
                }
                $command['@http'] = array_replace($command['@http'] ?? [], [
                    'connect_timeout' => min(2, $remaining),
                    'timeout' => min(4, $remaining),
                ]);

                return $command;
            }));

            $firstPages = [];
            $root = $this->personalRoot($user, function (string $root) use ($client, &$firstPages): bool {
                $page = $client->listObjectsV2(['Bucket' => OvhProductionStorage::BUCKET, 'Prefix' => $root.'/']);
                if (empty($page['Contents'])) {
                    if ($page['IsTruncated'] ?? false) {
                        throw new RuntimeException('Incomplete personal root listing.');
                    }

                    return false;
                }
                $firstPages[$root] = $page;

                return true;
            });
            if ($root === null) {
                return ['personal' => null, 'captured_at' => now()->timestamp, 'pending_rename' => null, 'operation_status' => null];
            }

            $prefix = $root.'/';
            $inventory = $this->inventory($this->personalPages($client, $prefix, $firstPages[$root]), prefix: $prefix);

            return ['personal' => $inventory, 'captured_at' => now()->timestamp] + $this->operationView($root, $inventory, $client);
        } catch (Throwable $exception) {
            $context = ['exception' => $exception::class];
            if ($exception instanceof AwsException) {
                $context += ['operation' => $exception->getCommand()->getName(), 'status' => $exception->getStatusCode()];
            }
            Log::warning('Personal OVH inventory read failed.', $context);

            abort(503, 'Der persönliche Ordner konnte nicht gelesen werden. Versuche es erneut.');
        }
    }

    private function personalPages(S3ClientInterface $client, string $prefix, ResultInterface $firstPage): iterable
    {
        $page = $firstPage;
        while (true) {
            yield $page;
            if (! ($page['IsTruncated'] ?? false)) {
                return;
            }
            $page = $client->listObjectsV2([
                'Bucket' => OvhProductionStorage::BUCKET,
                'Prefix' => $prefix,
                'ContinuationToken' => $page['NextContinuationToken'],
            ]);
        }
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

    private function operationView(?string $root, array $personal, ?S3ClientInterface $client = null): array
    {
        if ($root === null) {
            return ['pending_rename' => null, 'operation_status' => null];
        }

        try {
            $readOnly = $client !== null;
            $client ??= $this->client([
                'http' => ['connect_timeout' => 3, 'timeout' => 8],
                'retries' => 0,
            ]);
            $journal = new OvhPersonalOperationJournal($client, $root);
            $receipt = $journal->transfer();
            if (($receipt['phase'] ?? null) === 'copy' && ! $journal->busy()) {
                $paths = ($receipt['file'] ?? false) ? array_column($personal['files'], 'path') : $personal['folders'];
                if (! in_array($receipt['source'], $paths, true)) {
                    $folders = app(OvhPersonalFolders::class);
                    if (! $readOnly) {
                        $journal->locked(fn (): bool => $folders->reconcile($client, $root, $journal));
                    } elseif ($folders->reconcile($client, $root, $journal, readOnly: true)) {
                        $view = $journal->view();
                        $view['pending_rename'] = null;
                        $view['operation_status']['phase'] = 'conflict';

                        return $view;
                    }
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

        $linkedRoots = $this->hopper->linkedAccountsWithSameVerifiedEmail($user)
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
        $client = $this->client([
            'http' => ['connect_timeout' => 4, 'timeout' => 12],
            'retries' => 1,
        ]);
        $pages = $client->getPaginator('ListObjectsV2', ['Bucket' => OvhProductionStorage::BUCKET]);

        return $this->inventory($pages, deadline: microtime(true) + 60) + ['captured_at' => now()->timestamp];
    }

    private function inventory(iterable $pages, string $prefix = '', ?float $deadline = null): array
    {
        $folders = [];
        $files = [];
        $tokens = [];
        foreach ($pages as $page) {
            $token = $page['NextContinuationToken'];
            if (($deadline !== null && microtime(true) >= $deadline)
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
                if (! str_starts_with($path, $prefix)) {
                    throw new RuntimeException('Object outside inventory prefix.');
                }
                if (str_starts_with($path, OvhPersonalOperationJournal::PREFIX)) {
                    continue;
                }
                $path = substr($path, strlen($prefix));
                if ($path === '') {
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

        return ['folders' => array_map('strval', array_keys($folders)), 'files' => array_values($files)];
    }

    private function client(array $settings): S3ClientInterface
    {
        $disk = $this->storage->disk($this->filesystems, $settings + ['throw' => true]);
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException;
        }

        return $disk->getClient();
    }

    private function cache(): Repository
    {
        return OvhStorageCache::repository();
    }
}

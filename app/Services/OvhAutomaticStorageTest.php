<?php

namespace App\Services;

use App\Jobs\RunOvhStorageTest;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Uid\Ulid;
use Throwable;

class OvhAutomaticStorageTest
{
    public const BYTES = 3 * 1024 ** 3;

    private const PART_BYTES = 64 * 1024 ** 2;

    private const BLOCK_BYTES = 1024 ** 2;

    private const BUCKET = OvhStorageTest::BUCKET;

    private const LOCK = 'ovh-test-automatic-active';

    private const ACTIVE_RUN = 'ovh-test-automatic-current';

    private const MODES = ['standard', 'large'];

    public function __construct(private OvhStorageTest $storageTest) {}

    public function start(int $owner): array
    {
        $this->checkConfiguration();
        $connection = config('queue.default');
        $online = app()->isProduction();
        $queue = $online ? RunOvhStorageTest::ONLINE_QUEUE : 'maintenance';
        $driver = config("queue.connections.{$connection}.driver");
        abort_unless($online ? $connection === 'redis' && $driver === 'redis' : in_array($driver, ['database', 'redis'], true),
            503, 'Der OVH-Test benötigt einen eingerichteten Hintergrunddienst.');

        $run = (string) Str::ulid();
        $lock = $this->cache()->lock(self::LOCK, 1800, $run);
        abort_unless($lock->get(), 409, 'Es läuft bereits ein OVH-Dateitest.');

        $state = [
            'id' => $run,
            'owner' => $owner,
            'done' => false,
            'mode' => 'suite',
            'active_mode' => 'standard',
            'phases' => [],
        ];

        try {
            foreach (self::MODES as $mode) {
                $phase = $this->newPhase($owner, $mode, $run);
                $state['phases'][$mode] = $phase['id'];
                $this->save($phase);
            }
            $this->save($state);
            $this->cache()->put(self::ACTIVE_RUN, $run, now()->addDay());
            Bus::dispatch((new RunOvhStorageTest($owner, $run))->onConnection($connection)->onQueue($queue));
            $this->cache()->put($this->latestKey($owner), $run, now()->addDay());
        } catch (Throwable) {
            $lock->release();
            $this->cache()->forget($this->cacheKey($run));
            abort(503, 'Der Dateitest konnte nicht im Hintergrund gestartet werden.');
        }

        return $this->overview($owner);
    }

    public function status(int $owner, string $run): array
    {
        $this->checkAvailability();
        $state = $this->cache()->get($this->cacheKey($run));
        abort_if(($state['owner'] ?? null) !== $owner, 404);

        return $state['mode'] === 'suite' ? $this->suiteView($state) : $this->view($state);
    }

    public function overview(int $owner): array
    {
        $this->checkAvailability();
        $cache = $this->cache();
        $id = $cache->get(self::ACTIVE_RUN);
        $last = is_string($id) ? $cache->get($this->cacheKey($id)) : null;
        $active = $last && ! $last['done'] && $cache->restoreLock(self::LOCK, $id)->isOwnedByCurrentProcess() ? $last : null;
        $latest = $cache->get($this->latestKey($owner));
        $state = is_string($latest) ? $cache->get($this->cacheKey($latest)) : null;
        $suite = ($state['owner'] ?? null) === $owner ? $this->suiteView($state) : null;
        if ($suite && ! $state['done'] && ($active['id'] ?? null) !== $state['id']) {
            $suite['status'] = 'interrupted';
            $mode = $suite['active_mode'];
            $suite['phases'][$mode]['status'] = 'interrupted';
            $suite['phases'][$mode]['steps'] = $this->interruptedSteps($suite['phases'][$mode]['steps']);
        }

        $summary = null;
        if ($active !== null) {
            $phase = $active['mode'] === 'suite' ? $this->phase($active, $active['active_mode']) : $active;
            $summary = $this->publicPhase($this->view($phase));
            $summary['mine'] = $active['owner'] === $owner;
        }

        $recent = [];
        if ($active === null && $last && $last['owner'] !== $owner) {
            $phases = $last['mode'] === 'suite' ? $this->suiteView($last)['phases'] : [$last['mode'] => $this->view($last)];
            foreach ($phases as $mode => $phase) {
                if (! $last['done'] && ! $phase['done']) {
                    $phase['status'] = 'interrupted';
                    $phase['steps'] = $this->interruptedSteps($phase['steps']);
                }
                $recent[$mode] = $this->publicPhase($phase);
            }
        }

        return ['active' => $summary, 'suite' => $suite, 'recent' => (object) $recent];
    }

    private function publicPhase(array $phase): array
    {
        return array_intersect_key($phase, array_flip(['mode', 'bytes', 'steps', 'counts', 'started_at', 'updated_at', 'status']));
    }

    private function interruptedSteps(array $steps): array
    {
        return array_map(static fn (array $step): array => $step['status'] === 'running'
            ? ['status' => 'error', 'message' => 'Der Hintergrunddienst meldet keinen aktiven Test mehr.'] : $step, $steps);
    }

    private function newPhase(int $owner, string $mode, string $suite): array
    {
        $state = [
            'id' => (string) Str::ulid(),
            'suite' => $suite,
            'owner' => $owner,
            'done' => false,
            'mode' => $mode,
            'bytes' => $mode === 'large' ? self::BYTES : 96 * 1024 ** 2,
            'steps' => array_fill_keys(['connection', 'upload', 'download', 'compare', 'cleanup'], ['status' => 'pending']),
        ];
        if ($mode === 'standard') {
            $state['files'] = $this->standardFiles();
        }

        return $state;
    }

    private function phase(array $suite, string $mode): array
    {
        return $this->cache()->get($this->cacheKey($suite['phases'][$mode]));
    }

    private function suiteView(array $state): array
    {
        $phases = [];
        foreach (self::MODES as $mode) {
            $phases[$mode] = $this->view($this->phase($state, $mode));
            if ($mode !== $state['active_mode'] && $phases[$mode]['status'] === 'queued') {
                $phases[$mode]['status'] = 'waiting';
            }
        }
        $status = $phases[$state['active_mode']]['status'];

        return [
            'id' => $state['id'], 'mode' => 'suite', 'active_mode' => $state['active_mode'], 'done' => $state['done'],
            'status' => $state['done'] ? (($state['success'] ?? false) ? 'finished' : 'failed') : ($status === 'queued' ? 'queued' : 'running'),
            'started_at' => Ulid::fromString($state['id'])->getDateTime()->getTimestamp(),
            'phases' => $phases,
        ];
    }

    private function view(array $state): array
    {
        unset($state['owner'], $state['suite'], $state['multipart_id'], $state['object_touched']);
        $state['started_at'] = $state['began_at'] ?? Ulid::fromString($state['id'])->getDateTime()->getTimestamp();
        unset($state['began_at']);
        $statuses = array_column($state['steps'], 'status');
        $state['status'] = match (true) {
            $state['skipped'] ?? false => 'skipped',
            $state['done'] => count(array_unique($statuses)) === 1 && $statuses[0] === 'success' ? 'finished' : 'failed',
            $state['steps']['connection']['status'] === 'pending' => 'queued',
            default => 'running',
        };
        $state['counts'] = ['total' => $state['mode'] === 'standard' ? count($state['files']) : 48];
        foreach (['upload', 'download', 'compare', 'cleanup'] as $step) {
            $state['counts'][$step] = $state['mode'] === 'standard'
                ? count(array_filter($state['files'], static fn (array $file): bool => $file['steps'][$step]['status'] === 'success'))
                : intdiv($state['steps'][$step]['bytes'] ?? 0, self::PART_BYTES);
        }
        if ($state['mode'] === 'large') {
            $state['files'] = [[
                'path' => 'synthetic-3-gib.bin',
                'bytes' => self::BYTES,
                'steps' => ['generate' => $state['generation'] ?? ['status' => 'pending']] + $state['steps'],
            ]];
            unset($state['generation']);
        }
        foreach ($state['files'] ?? [] as $index => $file) {
            unset($state['files'][$index]['touched'], $state['files'][$index]['hash']);
        }

        return $state;
    }

    public function execute(int $owner, string $run): void
    {
        $state = $this->cache()->get($this->cacheKey($run));
        if (($state['owner'] ?? null) !== $owner || $state['done']) {
            return;
        }
        if (! $this->cache()->restoreLock(self::LOCK, $run)->isOwnedByCurrentProcess()) {
            $this->interrupted($owner, $run);

            return;
        }

        $deadline = microtime(true) + 25 * 60;
        if ($state['mode'] === 'suite') {
            $this->executeSuite($state, $deadline);

            return;
        }

        if ($state['mode'] === 'standard') {
            $this->executeStandard($state, $deadline);
        } else {
            $this->executeLarge($state, $deadline);
        }
    }

    private function executeSuite(array &$suite, float $deadline): void
    {
        $success = true;
        foreach (self::MODES as $mode) {
            $state = $this->phase($suite, $mode);
            if (! $success) {
                $this->skipPhase($state);

                continue;
            }
            $suite['active_mode'] = $mode;
            $this->save($suite);
            if ($mode === 'standard') {
                $this->executeStandard($state, $deadline);
            } else {
                $this->executeLarge($state, $deadline);
            }
            $success = $this->view($state)['status'] === 'finished';
        }
        $suite['success'] = $success;
        $this->finishRun($suite);
    }

    private function skipPhase(array &$phase): void
    {
        $phase['skipped'] = true;
        $phase['steps'] = array_fill_keys(array_keys($phase['steps']), ['status' => 'skipped']);
        $this->finishRun($phase);
    }

    private function executeLarge(array &$state, float $deadline): void
    {
        $owner = $state['owner'];
        $run = $state['id'];
        $s3 = null;
        $prefix = $this->largePrefix($owner, $run);
        $object = $this->object($owner, $run);
        $messages = [
            'connection' => 'Der private OVH-Testbucket ist nicht erreichbar oder der Zugriff fehlt.',
            'upload' => 'Der Multipart-Upload zu OVH ist fehlgeschlagen oder hat zu lange gedauert.',
            'download' => 'OVH hat einen Abschnitt nicht vollständig geliefert oder der Download hat zu lange gedauert.',
            'compare' => 'Dateigröße oder SHA-256 stimmen nicht überein.',
        ];

        $step = 'connection';
        try {
            $started = $this->begin($state, $step);
            $this->checkConfiguration();
            $s3 = $this->storageTest->disk()->getClient();
            $s3->listObjectsV2(['Bucket' => self::BUCKET, 'Prefix' => $prefix, 'MaxKeys' => 1]);
            $this->complete($state, $step, $started);

            $step = 'upload';
            $this->begin($state, $step);
            $state['multipart_id'] = (string) $s3->createMultipartUpload($object + [
                'ACL' => 'private',
                'ContentType' => 'application/octet-stream',
                'ServerSideEncryption' => 'AES256',
            ])['UploadId'];
            $state['object_touched'] = true;
            $this->save($state);
            [$upload, $uploadSeconds] = $this->upload($s3, $object, $state, $deadline);
            $state['steps']['upload'] = ['status' => 'success', 'seconds' => round($uploadSeconds, 2), 'bytes' => self::BYTES];
            $this->save($state);

            $step = 'download';
            $started = $this->begin($state, $step);
            [$download, $received] = $this->downloadLarge($s3, $object, $state, $deadline);
            $this->complete($state, $step, $started, ['bytes' => $received]);

            $step = 'compare';
            $started = $this->begin($state, $step);
            if ($received !== self::BYTES || ! hash_equals($upload, $download)) {
                throw new RuntimeException;
            }
            $state['sha256'] = $download;
            $this->complete($state, $step, $started);
        } catch (Throwable) {
            if (($state['generation']['status'] ?? null) === 'running') {
                $state['generation'] = ['status' => 'error', 'message' => 'Die Testdatei wurde nicht vollständig erzeugt.'];
            }
            $this->error($state, $step, $messages[$step]);
        } finally {
            $this->finish($state, $object, $s3);
        }
    }

    public function interrupted(int $owner, string $run): void
    {
        $state = $this->cache()->get($this->cacheKey($run));
        if (($state['owner'] ?? null) !== $owner || $state['done']) {
            return;
        }
        if ($state['mode'] === 'suite') {
            $this->interrupted($owner, $state['phases'][$state['active_mode']]);
            foreach (self::MODES as $mode) {
                $phase = $this->phase($state, $mode);
                if (! $phase['done']) {
                    $this->skipPhase($phase);
                }
            }
            $this->finishRun($state);

            return;
        }

        foreach ($state['steps'] as $name => $step) {
            if ($step['status'] === 'running') {
                $this->error($state, $name, 'Der Hintergrunddienst hat den Test unterbrochen.');
            }
        }
        if ($state['steps']['connection']['status'] === 'pending') {
            $this->error($state, 'connection', 'Der Hintergrunddienst konnte den Test nicht ausführen.');
        }

        if ($state['mode'] === 'standard') {
            $this->finishStandard($state, $this->standardPrefix($state));
        } else {
            $this->finish($state, $this->object($owner, $run));
        }
    }

    private function standardFiles(): array
    {
        $files = [];
        $sizes = [8192, 4096, ...array_fill(0, 6, 6144), ...array_fill(0, 24, 1280),
            ...array_fill(0, 48, 320), ...array_fill(0, 39, 76), 108];
        foreach ($sizes as $index => $kib) {
            $files[] = [
                'path' => sprintf('Ordner-%d/Gruppe-%d/datei-%03d.bin', $index % 4 + 1, intdiv($index, 4) % 3 + 1, $index + 1),
                'bytes' => $kib * 1024,
                'steps' => array_fill_keys(['generate', 'upload', 'download', 'compare', 'cleanup'], ['status' => 'pending']),
            ];
        }

        return $files;
    }

    private function executeStandard(array &$state, float $deadline): void
    {
        $s3 = null;
        $step = 'connection';
        $fileStep = 'generate';
        $index = null;
        $prefix = $this->standardPrefix($state);
        $messages = [
            'connection' => 'Der private OVH-Testbucket ist nicht erreichbar oder der Zugriff fehlt.',
            'generate' => 'Die synthetische Testdatei konnte nicht vollständig erzeugt werden.',
            'upload' => 'Die Testdatei konnte nicht vollständig zu OVH hochgeladen werden.',
            'download' => 'OVH hat die Testdatei nicht vollständig geliefert.',
            'compare' => 'Dateigröße oder SHA-256 stimmen nicht überein.',
        ];

        try {
            $started = $this->begin($state, $step);
            $this->checkConfiguration();
            $s3 = $this->storageTest->disk()->getClient();
            $s3->listObjectsV2(['Bucket' => self::BUCKET, 'Prefix' => $prefix, 'MaxKeys' => 1]);
            $this->complete($state, $step, $started);

            $step = 'upload';
            $this->begin($state, $step);
            $sent = 0;
            $seconds = 0.0;
            foreach ($state['files'] as $index => $file) {
                $fileStep = 'generate';
                $this->checkDeadline($deadline);
                $started = $this->beginFile($state, $index, $fileStep);
                [$body, $hash] = $this->syntheticFile($file['bytes']);
                try {
                    $state['files'][$index]['hash'] = $hash;
                    $this->completeFile($state, $index, $fileStep, $started);

                    $fileStep = 'upload';
                    $state['files'][$index]['touched'] = true;
                    $started = $this->beginFile($state, $index, $fileStep);
                    $s3->putObject($this->standardObject($prefix, $file) + [
                        'ACL' => 'private',
                        'ContentType' => 'application/octet-stream',
                        'ServerSideEncryption' => 'AES256',
                        'Body' => $body,
                        'ContentLength' => $file['bytes'],
                        '@http' => ['timeout' => 45],
                    ]);
                    $seconds += microtime(true) - $started;
                    $sent += $file['bytes'];
                    $state['steps']['upload']['bytes'] = $sent;
                    $this->completeFile($state, $index, $fileStep, $started);
                } finally {
                    if (is_resource($body)) {
                        fclose($body);
                    }
                }
            }
            $state['steps']['upload'] = ['status' => 'success', 'seconds' => round($seconds, 2), 'bytes' => $sent];

            $step = 'download';
            $this->begin($state, $step);
            $this->begin($state, 'compare');
            $seconds = 0.0;
            $verifiedSeconds = 0.0;
            $received = 0;
            foreach ($state['files'] as $index => $file) {
                $step = $fileStep = 'download';
                $this->checkDeadline($deadline);
                $started = $this->beginFile($state, $index, $fileStep);
                $response = $s3->getObject($this->standardObject($prefix, $file) + [
                    '@http' => ['stream' => true, 'timeout' => 45, 'read_timeout' => 15],
                ]);
                $body = $response['Body'];
                $hash = hash_init('sha256');
                $length = 0;
                try {
                    while (! $body->eof()) {
                        $payload = $body->read(self::BLOCK_BYTES);
                        $length += strlen($payload);
                        if ($payload === '' && ! $body->eof() || $length > $file['bytes']) {
                            throw new RuntimeException;
                        }
                        hash_update($hash, $payload);
                    }
                } finally {
                    $body->close();
                }
                $seconds += microtime(true) - $started;
                $received += $length;
                $state['steps']['download']['bytes'] = $received;
                $this->completeFile($state, $index, $fileStep, $started);

                $step = $fileStep = 'compare';
                $started = $this->beginFile($state, $index, $fileStep);
                if ($length !== $file['bytes'] || ! hash_equals($file['hash'], hash_final($hash))) {
                    throw new RuntimeException;
                }
                $verifiedSeconds += microtime(true) - $started;
                $this->completeFile($state, $index, $fileStep, $started);
            }
            $state['steps']['download'] = ['status' => 'success', 'seconds' => round($seconds, 2), 'bytes' => $received];
            $state['steps']['compare'] = ['status' => 'success', 'seconds' => round($verifiedSeconds, 2)];
            $this->save($state);
        } catch (Throwable) {
            $this->error($state, $step, $messages[$step === 'connection' ? $step : $fileStep]);
            if ($index !== null) {
                $state['files'][$index]['steps'][$fileStep] = ['status' => 'error', 'message' => $messages[$fileStep]];
            }
            foreach (['download', 'compare'] as $unfinished) {
                if ($state['steps'][$unfinished]['status'] === 'running') {
                    $state['steps'][$unfinished] = ['status' => 'skipped'];
                }
            }
        } finally {
            $this->finishStandard($state, $prefix, $s3);
        }
    }

    private function syntheticFile(int $length): array
    {
        $body = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($body === false) {
            throw new RuntimeException;
        }
        $hash = hash_init('sha256');
        try {
            for ($offset = 0; $offset < $length; $offset += self::BLOCK_BYTES) {
                $size = min(self::BLOCK_BYTES, $length - $offset);
                $payload = random_bytes($size);
                if (fwrite($body, $payload) !== $size) {
                    throw new RuntimeException;
                }
                hash_update($hash, $payload);
            }
            rewind($body);

            return [$body, hash_final($hash)];
        } catch (Throwable $error) {
            fclose($body);
            throw $error;
        }
    }

    private function finishStandard(array &$state, string $prefix, ?S3Client $s3 = null): void
    {
        $touched = array_filter($state['files'], static fn (array $file): bool => $file['touched'] ?? false);
        if ($touched === []) {
            $state['steps']['cleanup'] = ['status' => 'skipped'];
            $this->finishRun($state);

            return;
        }

        $started = $this->begin($state, 'cleanup');
        $message = 'Die Entfernung aus dem OVH-Testordner konnte nicht bestätigt werden.';
        try {
            if ($s3 === null) {
                $this->checkConfiguration();
                $s3 = $this->storageTest->disk()->getClient();
            }
            $objects = [];
            foreach ($touched as $index => $file) {
                $objects[] = ['Key' => $prefix.$file['path']];
                $state['files'][$index]['steps']['cleanup'] = ['status' => 'running'];
            }
            $this->save($state);
            try {
                $s3->deleteObjects(['Bucket' => self::BUCKET, 'Delete' => ['Objects' => $objects, 'Quiet' => true]]);
            } catch (Throwable) {
                // The listing below determines which exact objects still need to be removed.
            }
            $list = ['Bucket' => self::BUCKET, 'Prefix' => $prefix, 'MaxKeys' => 1000];
            $remaining = array_column($s3->listObjectsV2($list)['Contents'] ?? [], 'Key');
            foreach ($objects as $object) {
                if (in_array($object['Key'], $remaining, true)) {
                    try {
                        $s3->deleteObject(['Bucket' => self::BUCKET] + $object);
                    } catch (Throwable) {
                        // The final listing reports entries the service could not remove.
                    }
                }
            }
            $remaining = array_column($s3->listObjectsV2($list)['Contents'] ?? [], 'Key');
            $clean = true;
            foreach ($touched as $index => $file) {
                $exists = in_array($prefix.$file['path'], $remaining, true);
                $state['files'][$index]['steps']['cleanup'] = $exists
                    ? ['status' => 'error', 'message' => $message] : ['status' => 'success'];
                $clean = $clean && ! $exists;
            }
            if (! $clean) {
                throw new RuntimeException;
            }
            $this->complete($state, 'cleanup', $started);
        } catch (Throwable) {
            foreach (array_keys($touched) as $index) {
                if ($state['files'][$index]['steps']['cleanup']['status'] !== 'success') {
                    $state['files'][$index]['steps']['cleanup'] = ['status' => 'error', 'message' => $message];
                }
            }
            $this->error($state, 'cleanup', $message);
        } finally {
            $this->finishRun($state);
        }
    }

    private function standardPrefix(array $state): string
    {
        return $this->storageTest->prefix('standard-test')."/{$state['owner']}/{$state['id']}/";
    }

    private function standardObject(string $prefix, array $file): array
    {
        return ['Bucket' => self::BUCKET, 'Key' => $prefix.$file['path']];
    }

    private function beginFile(array &$state, int $index, string $step): float
    {
        $state['files'][$index]['steps'][$step] = ['status' => 'running'];
        $this->save($state);

        return microtime(true);
    }

    private function completeFile(array &$state, int $index, string $step, float $started): void
    {
        $state['files'][$index]['steps'][$step] = ['status' => 'success', 'seconds' => round(microtime(true) - $started, 3)];
        $this->save($state);
    }

    private function finishRun(array &$state): void
    {
        $state['done'] = true;
        $state['peak_php_bytes'] = memory_get_peak_usage(true);
        $this->save($state);
        if (! isset($state['suite'])) {
            $this->cache()->restoreLock(self::LOCK, $state['id'])->release();
        }
    }

    private function upload(S3Client $s3, array $object, array &$state, float $deadline): array
    {
        $hash = hash_init('sha256');
        $parts = [];
        $generationSeconds = 0.0;
        $uploadSeconds = 0.0;
        $state['generation'] = ['status' => 'running'];
        $this->save($state);
        $multipart = $object + ['UploadId' => $state['multipart_id']];
        for ($offset = 0; $offset < self::BYTES; $offset += self::PART_BYTES) {
            $this->checkDeadline($deadline);
            $number = intdiv($offset, self::PART_BYTES) + 1;
            $part = fopen('php://temp/maxmemory:1048576', 'w+b');
            if ($part === false) {
                throw new RuntimeException;
            }

            try {
                $started = microtime(true);
                for ($block = 0; $block < self::PART_BYTES / self::BLOCK_BYTES; $block++) {
                    $seed = hash('sha256', "{$state['id']}/{$number}/{$block}", true);
                    $payload = str_repeat($seed, intdiv(self::BLOCK_BYTES, strlen($seed)));
                    if (fwrite($part, $payload) !== self::BLOCK_BYTES) {
                        throw new RuntimeException;
                    }
                    hash_update($hash, $payload);
                }
                rewind($part);
                $generationSeconds += microtime(true) - $started;
                if ($offset + self::PART_BYTES === self::BYTES) {
                    $state['generation'] = ['status' => 'success', 'seconds' => round($generationSeconds, 2)];
                    $this->save($state);
                }
                $started = microtime(true);
                $result = $s3->uploadPart($multipart + [
                    'PartNumber' => $number,
                    'Body' => $part,
                    'ContentLength' => self::PART_BYTES,
                    '@http' => ['timeout' => 90],
                ]);
                $uploadSeconds += microtime(true) - $started;
                if (blank($result['ETag'] ?? null)) {
                    throw new RuntimeException;
                }
                $parts[] = ['PartNumber' => $number, 'ETag' => $result['ETag']];
            } finally {
                if (is_resource($part)) {
                    fclose($part);
                }
            }

            $state['steps']['upload']['bytes'] = $offset + self::PART_BYTES;
            $this->save($state);
        }

        $started = microtime(true);
        $s3->completeMultipartUpload($multipart + [
            'MultipartUpload' => ['Parts' => $parts],
            '@http' => ['timeout' => 90],
        ]);
        $uploadSeconds += microtime(true) - $started;
        unset($state['multipart_id']);
        $this->save($state);

        return [hash_final($hash), $uploadSeconds];
    }

    private function downloadLarge(S3Client $s3, array $object, array &$state, float $deadline): array
    {
        $hash = hash_init('sha256');
        $received = 0;
        for ($offset = 0; $offset < self::BYTES; $offset += self::PART_BYTES) {
            $this->checkDeadline($deadline);
            $end = $offset + self::PART_BYTES - 1;
            $response = $s3->getObject($object + [
                'Range' => "bytes={$offset}-{$end}",
                '@http' => ['stream' => true, 'timeout' => 90, 'read_timeout' => 30],
            ]);
            $body = $response['Body'];
            try {
                if (($response['ContentRange'] ?? '') !== "bytes {$offset}-{$end}/".self::BYTES) {
                    throw new RuntimeException;
                }
                $remaining = self::PART_BYTES;
                while ($remaining > 0) {
                    $bytes = $body->read(min(self::BLOCK_BYTES, $remaining));
                    if ($bytes === '') {
                        throw new RuntimeException;
                    }
                    hash_update($hash, $bytes);
                    $remaining -= strlen($bytes);
                }
            } finally {
                $body->close();
            }

            $received += self::PART_BYTES;
            $state['steps']['download']['bytes'] = $received;
            $this->save($state);
        }

        return [hash_final($hash), $received];
    }

    private function finish(array &$state, array $object, ?S3Client $s3 = null): void
    {
        if ($state['object_touched'] ?? false) {
            $started = $this->begin($state, 'cleanup');
            try {
                if ($s3 === null) {
                    $this->checkConfiguration();
                    $s3 = $this->storageTest->disk()->getClient();
                }
                try {
                    if (isset($state['multipart_id'])) {
                        try {
                            $s3->abortMultipartUpload($object + ['UploadId' => $state['multipart_id']]);
                            unset($state['multipart_id']);
                        } catch (AwsException $error) {
                            if ($error->getAwsErrorCode() !== 'NoSuchUpload') {
                                throw $error;
                            }
                            unset($state['multipart_id']);
                        }
                    }
                } finally {
                    $s3->deleteObject($object);
                    $listing = $s3->listObjectsV2([
                        'Bucket' => self::BUCKET,
                        'Prefix' => $object['Key'],
                        'MaxKeys' => 1,
                    ]);
                    if (! empty($listing['Contents'])) {
                        throw new RuntimeException;
                    }
                }
                $this->complete($state, 'cleanup', $started);
            } catch (Throwable) {
                $this->error($state, 'cleanup', 'Die Entfernung des Testobjekts oder des Multipart-Uploads konnte nicht bestätigt werden.');
            }
        } else {
            $state['steps']['cleanup'] = ['status' => 'skipped'];
        }

        $this->finishRun($state);
    }

    private function checkConfiguration(): void
    {
        $this->checkAvailability();
        abort_unless($this->storageTest->configured([
            'bucket' => self::BUCKET,
            'endpoint' => OvhStorageTest::ENDPOINT,
            'region' => OvhStorageTest::REGION,
        ]),
            503, 'Der private OVH-Testzugang in Paris fehlt.');
    }

    private function checkAvailability(): void
    {
        abort_unless(app()->environment('local') || $this->storageTest->onlineConfigured(), 404);
    }

    private function cache(): Repository
    {
        return Cache::store(app()->isProduction() ? 'ovh-tests' : 'file');
    }

    private function checkDeadline(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException;
        }
    }

    private function object(int $owner, string $run): array
    {
        return ['Bucket' => self::BUCKET, 'Key' => $this->largePrefix($owner, $run).'synthetic-3-gib.bin'];
    }

    private function largePrefix(int $owner, string $run): string
    {
        return $this->storageTest->prefix('large-test')."/{$owner}/{$run}/";
    }

    private function begin(array &$state, string $step): float
    {
        $state['steps'][$step] = ['status' => 'running'];
        if ($step === 'connection') {
            $state['began_at'] = time();
        }
        $this->save($state);

        return microtime(true);
    }

    private function complete(array &$state, string $step, float $started, array $data = []): void
    {
        $state['steps'][$step] = ['status' => 'success', 'seconds' => round(microtime(true) - $started, 2)] + $data;
        $this->save($state);
    }

    private function error(array &$state, string $step, string $message): void
    {
        $state['steps'][$step] = ['status' => 'error', 'message' => $message] + $state['steps'][$step];
        $this->save($state);
    }

    private function cacheKey(string $run): string
    {
        return 'ovh-test-automatic-run:'.$run;
    }

    private function latestKey(int $owner): string
    {
        return 'ovh-test-automatic-latest:'.$owner;
    }

    private function save(array $state): void
    {
        $state['updated_at'] = time();
        $this->cache()->put($this->cacheKey($state['id']), $state, now()->addDay());
    }
}

<?php

namespace App\Services;

use App\Models\User;
use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class OvhPersonalFolders
{
    private const MAX_PUT_BYTES = 5 * 1024 ** 3;

    private const MOVE_METADATA = 'schooltool-explorer-move';

    private const BUCKET = ['Bucket' => OvhProductionStorage::BUCKET];

    private const DELETE_PREVIEW_MINUTES = 15;

    private ?array $lastOperationStatus = null;

    public function __construct(
        private OvhProductionStorage $storage,
        private FilesystemManager $filesystems,
        private OvhStorageExplorer $explorer,
    ) {}

    public function operationStatus(): ?array
    {
        return $this->lastOperationStatus;
    }

    public function create(User $user, string $parent, string $name): string
    {
        $this->validatePath($parent, 'parent', allowRoot: true);
        $name = $this->validateName($name);
        $path = $parent === '' ? $name : "$parent/$name";

        return $this->withRoot($user, function (S3ClientInterface $client, string $root, Repository $cache, OvhPersonalOperationJournal $journal) use ($parent, $path): string {
            $this->ensureNoTransfer($client, $root, $journal);
            $target = "$root/$path";
            $this->validateKeyLength($target.'/');
            abort_unless($parent === '' || $this->directoryExists($client, "$root/$parent"), 404, 'Der ausgewählte Ordner ist nicht mehr vorhanden.');
            $this->assertUnused($client, $target);

            $journal->track('create', $path, fn () => $this->putNewObject($client, ['Key' => $target.'/', 'Body' => '', 'ContentLength' => 0]));

            return $path;
        });
    }

    public function upload(User $user, string $parent, UploadedFile $file): string
    {
        $this->validatePath($parent, 'parent', allowRoot: true);
        $name = $this->validateName($file->getClientOriginalName());
        $path = $parent === '' ? $name : "$parent/$name";

        return $this->withRoot($user, function (S3ClientInterface $client, string $root, Repository $cache, OvhPersonalOperationJournal $journal) use ($file, $parent, $path): string {
            $this->ensureNoTransfer($client, $root, $journal);
            $target = "$root/$path";
            $this->validateKeyLength($target);
            abort_unless($parent === '' || $this->directoryExists($client, "$root/$parent"), 404, 'Der ausgewählte Ordner ist nicht mehr vorhanden.');
            $this->assertUnused($client, $target);

            app(UploadMalwareScanner::class)->assertClean($file->getPathname());

            $body = fopen($file->getPathname(), 'rb');
            if ($body === false) {
                throw new RuntimeException;
            }
            try {
                $journal->track('upload', $path, fn () => $this->putNewObject($client, [
                    'Key' => $target,
                    'Body' => $body,
                    'ContentLength' => $file->getSize(),
                    'ContentType' => $file->getMimeType() ?: 'application/octet-stream',
                    'ContentDisposition' => 'attachment',
                ]));
            } finally {
                fclose($body);
            }

            return $path;
        }, timeout: 45);
    }

    public function rename(User $user, string $source, string $name, bool $file = false, bool $changeExtension = false): string
    {
        $this->validatePath($source, 'source');
        $name = $this->validateName($name);
        $slash = strrpos($source, '/');
        $previousName = $slash === false ? $source : substr($source, $slash + 1);
        if ($file && ! $changeExtension && $this->extension($previousName) !== $this->extension($name)) {
            throw ValidationException::withMessages(['name' => 'Gib die Dateiendung ausdrücklich zur Änderung frei.']);
        }
        $path = $slash === false ? $name : substr($source, 0, $slash + 1).$name;
        if ($source === $path) {
            throw ValidationException::withMessages(['name' => 'Wähle einen anderen Namen.']);
        }

        return $this->transferTo($user, $source, $path, $file, 'rename');
    }

    public function transfer(User $user, string $source, string $parent, bool $file, string $action): string
    {
        $this->validatePath($source, 'source');
        $this->validatePath($parent, 'parent', allowRoot: true);
        $lastSlash = strrpos($source, '/');
        $name = $lastSlash === false ? $source : substr($source, $lastSlash + 1);
        $path = $parent === '' ? $name : "$parent/$name";
        if ($source === $path || (! $file && ($parent === $source || str_starts_with($parent, $source.'/')))) {
            throw ValidationException::withMessages(['parent' => 'Wähle einen anderen Zielordner außerhalb des Quellordners.']);
        }

        return $this->transferTo($user, $source, $path, $file, $action, $parent);
    }

    private function transferTo(User $user, string $source, string $path, bool $file, string $action, ?string $parent = null): string
    {
        return $this->withRoot($user, function (S3ClientInterface $client, string $root, Repository $cache, OvhPersonalOperationJournal $journal) use ($source, $path, $file, $action, $parent): string {
            $deadline = microtime(true) + 22;
            $sourceKey = "$root/$source";
            $targetKey = "$root/$path";
            $this->validateKeyLength($file ? $sourceKey : $sourceKey.'/', 'source');
            $this->validateKeyLength($file ? $targetKey : $targetKey.'/');

            $receipt = $journal->transfer();
            $sameMove = ($receipt['source'] ?? null) === $source && ($receipt['target'] ?? null) === $path
                && ($receipt['file'] ?? false) === $file && ($receipt['action'] ?? 'rename') === $action;
            if (! $sameMove) {
                $this->ensureNoTransfer($client, $root, $journal);
            }
            $active = OvhPersonalOperationJournal::active($journal->transfer());
            abort_unless($parent === null || $parent === '' || $this->directoryExists($client, "$root/$parent"), 404, 'Der ausgewählte Zielordner ist nicht mehr vorhanden.');

            if (! $active) {
                $objects = $this->objectsAt($client, $sourceKey, $file, $deadline);
                if ($sameMove) {
                    $sameCopy = $action === 'copy' && $objects !== [] && $this->sameObjects($objects, $receipt['objects'] ?? []);
                    $target = $this->objectsAt($client, $targetKey, $file, $deadline);
                    if ($sameCopy && $this->sameObjects($target, $receipt['copies'] ?? [])) {
                        return $path;
                    }
                    if ($action !== 'copy' && $objects === [] && $target !== []) {
                        return $path;
                    }
                }
                abort_if($objects === [], 404, $file ? 'Die Quelldatei ist nicht mehr vorhanden.' : 'Der Quellordner ist nicht mehr vorhanden.');
                $this->assertUnused($client, $targetKey);

                foreach ($objects as $key => $object) {
                    $relativeKey = substr($key, strlen($root) + 1);
                    $this->validatePath(str_ends_with($relativeKey, '/') ? substr($relativeKey, 0, -1) : $relativeKey, 'source');
                    $this->validateKeyLength($targetKey.substr($key, strlen($sourceKey)));
                    abort_if($object['bytes'] > self::MAX_PUT_BYTES, 422, 'Für Dateien über 5 GiB ist eine separate Übertragung erforderlich.');
                }

                $receipt = [
                    'source' => $source,
                    'target' => $path,
                    'file' => $file,
                    'action' => $action,
                    'token' => (string) Str::uuid(),
                    'phase' => 'copy',
                    'objects' => $objects,
                    'copies' => [],
                ];
                $journal->saveTransfer($receipt);
            }

            try {
                $this->moveObjects($client, $journal, $receipt, $sourceKey, $targetKey, $deadline);
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() === 409 && ($journal->transfer()['phase'] ?? null) === 'copy') {
                    // This phase has never deleted a source object. Leave all objects intact and allow a new target.
                    $journal->closeObsoleteTransfer();
                }
                throw $exception;
            }

            return $path;
        });
    }

    public function previewDeletion(User $user, string $source, bool $file = false): array
    {
        $this->validatePath($source, 'source');

        return $this->withRoot($user, function (S3ClientInterface $client, string $root, Repository $cache, OvhPersonalOperationJournal $journal) use ($user, $source, $file): array {
            $this->ensureNoTransfer($client, $root, $journal);
            $key = "$root/$source";
            $this->validateKeyLength($file ? $key : $key.'/', 'source');
            $objects = $this->objectsAt($client, $key, $file, microtime(true) + 22);
            abort_if($objects === [], 404, $file ? 'Die ausgewählte Datei ist nicht mehr vorhanden.' : 'Der ausgewählte Ordner ist nicht mehr vorhanden.');

            $directories = [];
            $files = 0;
            foreach ($objects as $objectKey => $object) {
                $relativeKey = substr($objectKey, strlen($root) + 1);
                $isMarker = str_ends_with($objectKey, '/');
                $this->validatePath($isMarker ? substr($relativeKey, 0, -1) : $relativeKey, 'source');
                if (! $isMarker || $object['bytes'] > 0) {
                    $files++;
                }
                $suffix = $file ? '' : substr($objectKey, strlen($key) + 1);
                for ($slash = strpos($suffix, '/'); $slash !== false; $slash = strpos($suffix, '/', $slash + 1)) {
                    $directories[substr($suffix, 0, $slash)] = true;
                }
            }

            $token = (string) Str::uuid();
            $proofKey = self::deletionReceiptKey($journal->legacyKey(), $user, $token);
            $this->saveDeletionReceipt($cache, $proofKey, ['source' => $source, 'file' => $file, 'objects' => $objects, 'phase' => 'preview']);

            return ['token' => $token, 'source' => $source, 'files' => $files, 'folders' => count($directories)];
        });
    }

    public function delete(User $user, string $source, string $token, bool $file = false): string
    {
        $this->validatePath($source, 'source');

        return $this->withRoot($user, function (S3ClientInterface $client, string $root, Repository $cache, OvhPersonalOperationJournal $journal) use ($user, $source, $token, $file): string {
            $this->ensureNoTransfer($client, $root, $journal);
            $proofKey = self::deletionReceiptKey($journal->legacyKey(), $user, $token);
            $confirmed = $cache->get($proofKey);
            abort_unless(($confirmed['source'] ?? null) === $source && ($confirmed['file'] ?? false) === $file,
                409, 'Die Löschvorschau fehlt oder passt nicht zur Auswahl. Prüfe den Inhalt erneut.');
            if ($confirmed['phase'] === 'done') {
                return $source;
            }

            $key = "$root/$source";
            $deadline = microtime(true) + 22;
            $remaining = $this->objectsAt($client, $key, $file, $deadline);
            $changed = $file ? 'Die Datei wurde seit der Prüfung verändert. Prüfe die Auswahl erneut.' : 'Der Ordnerinhalt hat sich geändert. Prüfe die verbleibenden Inhalte erneut.';
            abort_if($confirmed['phase'] === 'preview' && count($remaining) !== count($confirmed['objects']), 409, $changed);
            foreach ($remaining as $objectKey => $object) {
                abort_unless(($confirmed['objects'][$objectKey] ?? null) === $object, 409, $changed);
            }

            $confirmed['phase'] = 'delete';
            $confirmed['operation_id'] ??= (string) Str::uuid();
            $this->saveDeletionReceipt($cache, $proofKey, $confirmed);
            $journal->track('delete', $source, function () use ($client, $cache, $proofKey, $source, $file, $key, $remaining, $deadline, $changed): void {
                krsort($remaining);
                foreach ($remaining as $objectKey => $object) {
                    $this->checkDeadline($deadline, 'Die Löschung wurde unterbrochen. Bestätige erneut, um mit den verbleibenden Objekten fortzufahren.');
                    $this->deleteUnchangedObject($client, $objectKey, $object['etag']);
                }
                abort_if($this->objectsAt($client, $key, $file, $deadline) !== [], 409, $changed);
                $this->saveDeletionReceipt($cache, $proofKey, ['source' => $source, 'file' => $file, 'phase' => 'done']);
            }, $confirmed['operation_id']);

            return $source;
        });
    }

    private function withRoot(User $user, Closure $operation, int $timeout = 8): array|string
    {
        try {
            $disk = $this->storage->disk($this->filesystems, [
                'throw' => true,
                'http' => ['connect_timeout' => 3, 'timeout' => $timeout],
                'retries' => 0,
            ]);
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new RuntimeException;
            }
            $client = $disk->getClient();
            $root = $this->explorer->personalRoot($user, fn (string $prefix): bool => $this->directoryExists($client, $prefix));
            abort_if($root === null, 404, 'Für dieses Konto ist kein persönlicher Ordner verfügbar.');

            $cache = OvhStorageCache::repository();
            $key = OvhPersonalOperationJournal::legacyKeyFor($root);
            $lock = OvhStorageCache::locks($cache)->lock($key.':lock', 120);
            $result = $lock->get(function () use ($client, $root, $cache, $operation): array|string {
                $journal = new OvhPersonalOperationJournal($client, $root);
                $response = $journal->locked(fn (): array|string => $operation($client, $root, $cache, $journal));
                $this->lastOperationStatus = $journal->view()['operation_status'];

                return $response;
            });
            abort_if($result === false, 409, 'In diesem Explorer läuft bereits eine Ordneraktion. Versuche es gleich erneut.');

            return $result;
        } catch (ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Exception messages can contain signed requests or private object keys.
            $context = ['exception' => $exception::class];
            if ($exception instanceof AwsException) {
                $context += [
                    'operation' => $exception->getCommand()->getName(),
                    'status' => $exception->getStatusCode(),
                    'provider_code' => $exception->getAwsErrorCode(),
                    'provider_request_id' => $exception->getAwsRequestId(),
                ];
            }
            Log::warning('Personal OVH storage operation interrupted.', $context);

            abort(503, 'OVH hat die Aktion unterbrochen. Versuche es im selben Ordner erneut.');
        }
    }

    private static function deletionReceiptKey(string $receiptKey, User $user, string $token): string
    {
        return $receiptKey.':delete:'.hash('sha256', $user->getKey().'/'.$token);
    }

    private function saveDeletionReceipt(Repository $cache, string $key, array $receipt): void
    {
        if (! $cache->put($key, $receipt, now()->addMinutes(self::DELETE_PREVIEW_MINUTES))) {
            throw new RuntimeException;
        }
    }

    private function ensureNoTransfer(S3ClientInterface $client, string $root, OvhPersonalOperationJournal $journal): void
    {
        $this->reconcile($client, $root, $journal);
        abort_if(OvhPersonalOperationJournal::active($journal->transfer()), 409, 'Setze zuerst die begonnene Datei- oder Ordneraktion fort.');
    }

    public function reconcile(S3ClientInterface $client, string $root, OvhPersonalOperationJournal $journal, bool $readOnly = false): bool
    {
        $receipt = $journal->transfer();
        if (($receipt['phase'] ?? null) !== 'copy' || empty($receipt['objects'])) {
            return false;
        }

        $file = $receipt['file'] ?? false;
        $source = $root.'/'.$receipt['source'];
        $target = $root.'/'.$receipt['target'];
        $deadline = microtime(true) + 22;
        if ($this->objectsAt($client, $source, $file, $deadline) !== []) {
            return false;
        }

        // A copy-phase receipt never deleted anything. Close it only when the entire
        // expected target tree is already present and leave both paths untouched.
        $expected = [];
        foreach ($receipt['objects'] as $path => $object) {
            $expected[$target.substr($path, strlen($source))] = $object['bytes'];
        }
        $actual = array_map(fn (array $object): int => $object['bytes'], $this->objectsAt($client, $target, $file, $deadline));
        if (! $this->sameObjects($actual, $expected)) {
            return false;
        }
        if (! $readOnly) {
            $journal->closeObsoleteTransfer();
        }

        return true;
    }

    private function moveObjects(
        S3ClientInterface $client,
        OvhPersonalOperationJournal $journal,
        array $receipt,
        string $source,
        string $target,
        float $deadline,
    ): void {
        $file = $receipt['file'] ?? false;
        $sourceObjects = $this->objectsAt($client, $source, $file, $deadline);
        $targetObjects = $this->objectsAt($client, $target, $file, $deadline);
        $changed = $file ? 'Die Quelldatei wurde seit Beginn der Aktion verändert.' : 'Der Quellordner wurde seit Beginn der Aktion verändert.';
        ksort($sourceObjects);
        ksort($receipt['objects']);
        abort_if(array_diff_key($sourceObjects, $receipt['objects']) !== [], 409, $changed);
        if ($receipt['phase'] === 'copy') {
            abort_unless($sourceObjects === $receipt['objects'], 409, $changed);
        } else {
            foreach ($sourceObjects as $key => $object) {
                abort_unless($object === $receipt['objects'][$key], 409, $changed);
            }
        }

        $expectedTargets = [];
        foreach ($receipt['objects'] as $key => $object) {
            $expectedTargets[$target.substr($key, strlen($source))] = $key;
        }
        abort_if(array_diff_key($targetObjects, $expectedTargets) !== [], 409, 'Der Zielordner enthält inzwischen weitere Objekte. Er wurde nicht überschrieben.');
        abort_if($file ? $this->directoryExists($client, $target) : $this->head($client, $target) !== null,
            409, 'Eine Datei oder ein Ordner mit diesem Namen ist bereits vorhanden.');

        foreach ($expectedTargets as $destination => $original) {
            $this->checkDeadline($deadline);
            $object = $receipt['objects'][$original];
            $proof = hash('sha256', $receipt['token']."\n".$original."\n".$object['etag']);
            $knownCopy = $receipt['copies'][$destination] ?? null;
            if ($knownCopy !== null && ($targetObjects[$destination] ?? null) === $knownCopy) {
                continue;
            }

            if (! isset($targetObjects[$destination]) && $receipt['phase'] === 'copy') {
                $this->copyObject($client, $original, $destination, $object, $proof, $deadline);
            }

            $head = $this->head($client, $destination);
            abort_unless(
                ($head['Metadata'][self::MOVE_METADATA] ?? null) === $proof
                    && (int) ($head['ContentLength'] ?? -1) === $object['bytes']
                    && is_string($head['ETag'] ?? null)
                    && ($knownCopy === null || $head['ETag'] === $knownCopy['etag']),
                409,
                'Das Ziel wurde verändert oder ist belegt. Es wurde nichts überschrieben.',
            );
            $receipt['copies'][$destination] = ['etag' => $head['ETag'], 'bytes' => $object['bytes']];
            $journal->saveTransfer($receipt);
        }

        if (($receipt['action'] ?? 'rename') === 'copy') {
            abort_unless($this->sameObjects($this->objectsAt($client, $target, $file, $deadline), $receipt['copies']),
                409, 'Der Zielinhalt wurde verändert. Die Quelle bleibt erhalten.');
            $receipt['phase'] = 'done';
            $journal->saveTransfer($receipt);

            return;
        }

        // Persist the complete, verified set before the first source deletion.
        $receipt['phase'] = 'delete';
        $journal->saveTransfer($receipt);

        // Delete the folder marker last so an interrupted move can be retried from the tree.
        krsort($sourceObjects);
        foreach ($sourceObjects as $original => $object) {
            $this->checkDeadline($deadline);
            $destination = $target.substr($original, strlen($source));
            $copy = $this->head($client, $destination);
            abort_unless(($copy['ETag'] ?? null) === $receipt['copies'][$destination]['etag']
                && (int) ($copy['ContentLength'] ?? -1) === $object['bytes'],
                409,
                'Eine Zielkopie fehlt oder wurde verändert. Die zugehörige Quelldatei bleibt erhalten.',
            );

            $this->deleteUnchangedObject($client, $original, $object['etag']);
        }

        abort_if($this->objectsAt($client, $source, $file, $deadline) !== [], 409, $changed);
        $journal->saveTransfer([
            'source' => $receipt['source'], 'target' => $receipt['target'], 'file' => $file,
            'action' => $receipt['action'] ?? 'rename', 'token' => $receipt['token'], 'phase' => 'done',
        ]);
    }

    private function sameObjects(array $first, array $second): bool
    {
        ksort($first);
        ksort($second);

        return $first === $second;
    }

    private function deleteUnchangedObject(S3ClientInterface $client, string $key, string $etag): void
    {
        try {
            $client->deleteObject(self::BUCKET + ['Key' => $key, 'IfMatch' => trim($etag, '"')]);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 412) {
                abort(409, 'Eine Datei wurde seit der Prüfung geändert und bleibt erhalten.');
            }
            if ($exception->getStatusCode() !== 404) {
                throw $exception;
            }
        }
    }

    private function putNewObject(S3ClientInterface $client, array $object): void
    {
        try {
            $client->putObject(self::BUCKET + ['IfNoneMatch' => '*', 'ServerSideEncryption' => 'AES256'] + $object);
        } catch (AwsException $exception) {
            if (in_array($exception->getStatusCode(), [409, 412], true)) {
                abort(409, 'Eine Datei oder ein Ordner mit diesem Namen ist bereits vorhanden.');
            }
            throw $exception;
        }
    }

    private function copyObject(S3ClientInterface $client, string $source, string $target, array $object, string $proof, float $deadline): void
    {
        $body = tmpfile();
        if ($body === false) {
            throw new RuntimeException;
        }

        try {
            $record = $client->getObject(self::BUCKET + [
                'Key' => $source,
                'IfMatch' => $object['etag'],
                '@http' => ['sink' => $body, 'decode_content' => false],
            ]);
            if (fstat($body)['size'] !== $object['bytes'] || ! rewind($body)) {
                throw new RuntimeException;
            }
            $checksum = hash_init('md5');
            if (hash_update_stream($checksum, $body) !== $object['bytes'] || ! rewind($body)) {
                throw new RuntimeException;
            }
            $headers = array_intersect_key($record->toArray(), array_flip([
                'CacheControl', 'ContentDisposition', 'ContentEncoding', 'ContentLanguage', 'ContentType', 'Expires',
            ]));
            $tagging = [];
            if (($record['TagCount'] ?? 0) > 0) {
                $tags = $client->getObjectTagging(self::BUCKET + ['Key' => $source])['TagSet'] ?? [];
                $tagging['Tagging'] = http_build_query(array_column($tags, 'Value', 'Key'), '', '&', PHP_QUERY_RFC3986);
            }
            $this->checkDeadline($deadline);
            $client->putObject(self::BUCKET + [
                'Key' => $target,
                'Body' => $body,
                'ContentLength' => $object['bytes'],
                // Send the checksum computed over the staged source bytes without an additional SDK checksum.
                '@context' => ['request_checksum_calculation' => 'when_required'],
                'ContentMD5' => base64_encode(hash_final($checksum, true)),
                'IfNoneMatch' => '*',
                'ServerSideEncryption' => 'AES256',
                'Metadata' => array_replace($record['Metadata'] ?? [], [self::MOVE_METADATA => $proof]),
            ] + $headers + $tagging);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 412) {
                abort(409, 'Quelle oder Ziel wurde verändert. Vorhandene Objekte wurden nicht überschrieben.');
            }
            throw $exception;
        } finally {
            fclose($body);
        }
    }

    /** @return array<string, array{etag: string, bytes: int}> */
    private function objectsAt(S3ClientInterface $client, string $key, bool $file, float $deadline): array
    {
        if (! $file) {
            return $this->listObjects($client, $key.'/', $deadline);
        }

        $this->checkDeadline($deadline);
        $head = $this->head($client, $key);
        if ($head === null) {
            return [];
        }
        $bytes = filter_var($head['ContentLength'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $etag = $head['ETag'] ?? null;
        if ($bytes === false || ! is_string($etag) || trim($etag, '"') === '') {
            throw new RuntimeException;
        }

        return [$key => ['etag' => $etag, 'bytes' => $bytes]];
    }

    /** @return array<string, array{etag: string, bytes: int}> */
    private function listObjects(S3ClientInterface $client, string $prefix, float $deadline): array
    {
        $objects = [];
        $tokens = [];
        $this->checkDeadline($deadline);
        foreach ($client->getPaginator('ListObjectsV2', self::BUCKET + ['Prefix' => $prefix]) as $page) {
            $token = $page['NextContinuationToken'];
            if (($page['IsTruncated'] ?? false) && (! is_string($token) || $token === '' || isset($tokens[$token]))) {
                throw new RuntimeException;
            }
            if (is_string($token)) {
                $tokens[$token] = true;
            }
            foreach ($page['Contents'] ?? [] as $object) {
                $key = $object['Key'] ?? '';
                $bytes = filter_var($object['Size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if (! str_starts_with($key, $prefix) || $bytes === false || ! is_string($object['ETag'] ?? null) || trim($object['ETag'], '"') === '') {
                    throw new RuntimeException;
                }
                $objects[$key] = ['etag' => $object['ETag'], 'bytes' => $bytes];
            }
            $this->checkDeadline($deadline);
        }

        return $objects;
    }

    private function assertUnused(S3ClientInterface $client, string $key): void
    {
        abort_if($this->head($client, $key) !== null || $this->directoryExists($client, $key), 409, 'Eine Datei oder ein Ordner mit diesem Namen ist bereits vorhanden.');
    }

    private function directoryExists(S3ClientInterface $client, string $path): bool
    {
        $page = $client->listObjectsV2(self::BUCKET + ['Prefix' => $path.'/', 'MaxKeys' => 1]);

        return ! empty($page['Contents']);
    }

    private function head(S3ClientInterface $client, string $key): ?array
    {
        try {
            return $client->headObject(self::BUCKET + ['Key' => $key])->toArray();
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return null;
            }
            throw $exception;
        }
    }

    private function checkDeadline(float $deadline, string $message = 'Die Anfrage wurde unterbrochen. Wiederhole die Aktion, um fortzufahren.'): void
    {
        abort_if(microtime(true) >= $deadline, 503, $message);
    }

    private function validateName(string $name): string
    {
        if (trim($name, ' ') === '' || ! $this->validSegment($name) || preg_match('/[:*?"<>|]/u', $name) !== 0) {
            throw ValidationException::withMessages(['name' => 'Gib einen gültigen Ordnernamen ohne Schrägstriche oder Sonderzeichen wie : * ? " < > | ein.']);
        }

        return $name;
    }

    private function extension(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0 ? substr($name, $dot + 1) : '';
    }

    private function validatePath(string $path, string $field, bool $allowRoot = false): void
    {
        if ($path === '' && $allowRoot) {
            return;
        }

        foreach (explode('/', $path) as $segment) {
            if (! $this->validSegment($segment)) {
                throw ValidationException::withMessages([$field => 'Wähle einen gültigen Unterordner im persönlichen Explorer.']);
            }
        }
    }

    private function validSegment(string $segment): bool
    {
        return ! in_array($segment, ['', '.', '..'], true)
            && preg_match('~[\\\\/\p{C}]~u', $segment) === 0;
    }

    private function validateKeyLength(string $key, string $field = 'name'): void
    {
        if (strlen($key) > 1024) {
            throw ValidationException::withMessages([$field => 'Der vollständige Ordnerpfad ist zu lang.']);
        }
    }
}

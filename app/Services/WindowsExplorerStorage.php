<?php

namespace App\Services;

use App\Models\User;
use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WindowsExplorerStorage
{
    public function __construct(
        private OvhProductionStorage $storage,
        private OvhStorageExplorer $explorer,
        private FilesystemManager $filesystems,
        private WindowsExplorerAccess $access,
    ) {}

    /** @return array{S3ClientInterface, string} */
    public function scope(User $user, ?string $boundRootHash = null): array
    {
        $scope = $this->request(function () use ($user, $boundRootHash): array {
            $disk = $this->storage->disk($this->filesystems, []);
            abort_unless($disk instanceof AwsS3V3Adapter, 503, 'Der persönliche Speicher ist gerade nicht erreichbar.');
            $client = $disk->getClient();
            $root = $this->explorer->personalRoot(
                $user,
                fn (string $prefix): bool => $this->directoryExists($client, $prefix, $boundRootHash),
            );

            return [$client, $root];
        });
        abort_if($scope[1] === null, 403, 'Der persönliche Speicherordner ist nicht eindeutig verfügbar.');

        return $scope;
    }

    public function revision(S3ClientInterface $client, string $root): string
    {
        return $this->request(function () use ($client, $root): string {
            $status = (new OvhPersonalOperationJournal($client, $root))->view()['operation_status'];
            if (($status['busy'] ?? false) || in_array($status['phase'] ?? null, ['working', 'copy', 'delete'], true)) {
                return 'busy';
            }

            return $status['revision'] ?? 'initial';
        });
    }

    public function listing(S3ClientInterface $client, string $root, string $path, ?string $cursor, bool $recursive = false): array
    {
        $prefix = $path === '' ? "{$root}/" : "{$root}/{$path}/";

        return $this->request(function () use ($client, $root, $prefix, $cursor, $recursive): array {
            $status = (new OvhPersonalOperationJournal($client, $root))->view();
            $page = $client->listObjectsV2(array_filter([
                'Bucket' => OvhProductionStorage::BUCKET,
                'Prefix' => $prefix,
                'Delimiter' => $recursive ? null : '/',
                'MaxKeys' => 500,
                'ContinuationToken' => $cursor,
            ], static fn (mixed $value): bool => $value !== null));
            $entries = [];
            foreach ($page['CommonPrefixes'] ?? [] as $folder) {
                if (! str_starts_with($folder['Prefix'], $prefix)) {
                    continue;
                }
                $name = substr($folder['Prefix'], strlen($prefix), -1);
                $entries[] = ['name' => $name, 'directory' => true, 'bytes' => 0, 'version' => null];
            }
            foreach ($page['Contents'] ?? [] as $object) {
                if (! str_starts_with($object['Key'], $prefix)) {
                    continue;
                }
                $name = substr($object['Key'], strlen($prefix));
                if ($name !== '' && ($recursive || ! str_contains($name, '/'))) {
                    $directory = $recursive && str_ends_with($name, '/');
                    $entries[] = [
                        'name' => $directory ? substr($name, 0, -1) : $name,
                        'directory' => $directory,
                        'bytes' => $directory ? 0 : (int) $object['Size'],
                        'version' => $directory ? null : ($object['ETag'] ?? null),
                    ];
                }
            }

            return ['entries' => $entries, 'next' => $page['NextContinuationToken'] ?? null, 'operation_status' => $status['operation_status']];
        });
    }

    public function file(S3ClientInterface $client, string $root, array $input): StreamedResponse
    {
        return $this->request(function () use ($client, $root, $input): StreamedResponse {
            $end = $input['offset'] + $input['length'] - 1;
            $result = $client->getObject([
                'Bucket' => OvhProductionStorage::BUCKET,
                'Key' => $root.'/'.$input['path'],
                'Range' => "bytes={$input['offset']}-{$end}",
                'IfMatch' => $input['version'],
                '@http' => ['stream' => true, 'read_timeout' => 15],
            ]);
            $body = $result['Body'];
            $length = (int) $result['ContentLength'];
            if ($length !== $input['length']) {
                $body->close();
                abort(409, 'Die Datei wurde geändert. Öffne den Speicher erneut.');
            }

            return response()->stream(static function () use ($body): void {
                try {
                    while (! $body->eof() && ! connection_aborted()) {
                        $chunk = $body->read(65536);
                        if ($chunk === '') {
                            break;
                        }
                        echo $chunk;
                    }
                } catch (Throwable) {
                    // A short body fails the client's size check without logging signed provider requests.
                } finally {
                    $body->close();
                }
            }, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => (string) $length,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Accel-Buffering' => 'no',
            ]);
        });
    }

    private function directoryExists(S3ClientInterface $client, string $root, ?string $boundRootHash): bool
    {
        $result = $client->listObjectsV2([
            'Bucket' => OvhProductionStorage::BUCKET,
            'Prefix' => "{$root}/",
            'MaxKeys' => 1,
        ]);

        if (($result['Contents'] ?? []) !== []) {
            return true;
        }

        if ($boundRootHash === null || ! hash_equals($boundRootHash, $this->access->rootHash($root))) {
            return false;
        }

        // An implicit root has no directory marker after its final object is deleted.
        // Accept it only for an existing grant to this very root and a recorded deletion.
        $status = (new OvhPersonalOperationJournal($client, $root))->view()['operation_status'];

        return ($status['action'] ?? null) === 'delete'
            && (($status['busy'] ?? false) || ($status['phase'] ?? null) === 'done');
    }

    private function request(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (AwsException $exception) {
            match ($exception->getStatusCode()) {
                404 => abort(404, 'Die Datei ist nicht mehr verfügbar.'),
                412, 416 => abort(409, 'Die Datei wurde geändert. Öffne den Speicher erneut.'),
                default => abort(503, 'Der persönliche Speicher ist gerade nicht erreichbar.'),
            };
        } catch (Throwable) {
            abort(503, 'Der persönliche Speicher ist gerade nicht erreichbar.');
        }
    }
}

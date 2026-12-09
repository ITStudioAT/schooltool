<?php

namespace App\Services;

use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OvhPersonalOperationJournal
{
    public const PREFIX = 'Users/.schooltool-storage-status/';

    private const LEASE_SECONDS = 180;

    private array $record = ['schema' => 1, 'lease_until' => 0, 'transfer' => null, 'operation' => null];

    private ?string $etag = null;

    private string $keyHash;

    public function __construct(private S3ClientInterface $client, string $root)
    {
        $this->keyHash = hash('sha256', OvhProductionStorage::BUCKET.'/'.$root);

        try {
            $result = $client->getObject($this->object());
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() !== 404) {
                throw $exception;
            }
            $this->record['transfer'] = OvhStorageCache::repository()->get($this->legacyKey());

            return;
        }

        $record = json_decode((string) $result['Body'], true, flags: JSON_THROW_ON_ERROR);
        $etag = $result['ETag'] ?? null;
        if (($record['schema'] ?? null) !== 1 || ! is_int($record['lease_until'] ?? null)
            || ! array_key_exists('transfer', $record) || ! array_key_exists('operation', $record)
            || ! is_string($etag) || trim($etag, '"') === '') {
            throw new RuntimeException('Invalid storage status.');
        }

        $this->record = $record;
        $this->etag = $etag;
    }

    public function legacyKey(): string
    {
        return 'ovh-personal-folder:'.$this->keyHash;
    }

    public static function legacyKeyFor(string $root): string
    {
        return 'ovh-personal-folder:'.hash('sha256', OvhProductionStorage::BUCKET.'/'.$root);
    }

    public function transfer(): ?array
    {
        return $this->record['transfer'];
    }

    public function busy(): bool
    {
        return $this->record['lease_until'] > now()->timestamp;
    }

    public function locked(Closure $operation): mixed
    {
        abort_if($this->busy(), 409, 'In diesem Explorer läuft bereits eine Speicheraktion. Versuche es gleich erneut.');

        $this->write(['lease_until' => now()->timestamp + self::LEASE_SECONDS]);
        try {
            return $operation();
        } finally {
            $this->write(['lease_until' => 0]);
        }
    }

    public function saveTransfer(array $receipt): void
    {
        $status = $this->transferStatus($receipt);
        $this->write(['transfer' => $receipt, 'operation' => $status]);
    }

    public function closeObsoleteTransfer(): void
    {
        $status = $this->transferStatus($this->transfer());
        $this->write(['transfer' => null, 'operation' => array_replace($status, ['phase' => 'conflict'])]);
    }

    public function track(string $action, string $path, Closure $operation, ?string $operationId = null): mixed
    {
        $status = [
            'id' => $operationId ?? (string) Str::uuid(), 'action' => $action, 'phase' => 'working',
            'source' => $action === 'delete' ? $path : null, 'target' => $action === 'delete' ? null : $path,
            'updated_at' => now()->toIso8601String(),
        ];
        $this->write(['operation' => $status]);
        try {
            $result = $operation();
        } catch (Throwable $exception) {
            $this->write(['operation' => array_replace($status, ['phase' => 'interrupted', 'updated_at' => now()->toIso8601String()])]);
            throw $exception;
        }
        $this->write(['operation' => array_replace($status, ['phase' => 'done', 'updated_at' => now()->toIso8601String()])]);

        return $result;
    }

    public function view(): array
    {
        $receipt = $this->transfer();
        $pending = self::active($receipt) ? [
            'source' => $receipt['source'], 'target' => $receipt['target'],
            'file' => $receipt['file'] ?? false, 'action' => $receipt['action'] ?? 'rename',
        ] : null;
        $status = $this->record['operation'] ?? ($pending === null ? null : $this->transferStatus($receipt, legacy: true));
        $busy = $this->busy();
        if (! $busy && ($status['phase'] ?? null) === 'working') {
            $status['phase'] = 'interrupted';
        }

        return [
            'pending_rename' => $pending,
            'operation_status' => $status === null && ! $busy ? null : [
                'busy' => $busy, 'revision' => $this->record['revision'] ?? null,
            ] + ($status ?? []),
        ];
    }

    public static function active(?array $receipt): bool
    {
        return in_array($receipt['phase'] ?? null, ['copy', 'delete'], true);
    }

    private function transferStatus(array $receipt, bool $legacy = false): array
    {
        $previous = $this->record['operation'];
        $token = $receipt['token'] ?? $this->record['transfer']['token'] ?? null;
        $id = $token === null ? null : hash('sha256', 'storage-operation:'.$token);

        return [
            'id' => $id,
            'action' => $receipt['action'] ?? 'rename',
            'phase' => $receipt['phase'],
            'source' => $receipt['source'],
            'target' => $receipt['target'],
            'verified_objects' => isset($receipt['copies']) ? count($receipt['copies']) : ($previous['verified_objects'] ?? 0),
            'total_objects' => isset($receipt['objects']) ? count($receipt['objects']) : ($previous['total_objects'] ?? 0),
            'updated_at' => $legacy ? null : now()->toIso8601String(),
        ];
    }

    private function object(): array
    {
        return ['Bucket' => OvhProductionStorage::BUCKET, 'Key' => self::PREFIX.$this->keyHash.'/status.json'];
    }

    private function write(array $changes): void
    {
        $next = array_replace($this->record, $changes, ['revision' => (string) Str::uuid()]);
        $body = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $condition = $this->etag === null ? ['IfNoneMatch' => '*'] : ['IfMatch' => trim($this->etag, '"')];
        try {
            $result = $this->client->putObject($this->object() + $condition + [
                'Body' => $body,
                'ContentLength' => strlen($body),
                'ContentType' => 'application/json',
                'ServerSideEncryption' => 'AES256',
            ]);
        } catch (AwsException $exception) {
            if (in_array($exception->getStatusCode(), [409, 412], true)) {
                abort(409, 'Der Speicherstatus wurde auf einem anderen Gerät aktualisiert. Lade die Ordneransicht neu.');
            }

            throw $exception;
        }
        $etag = $result['ETag'] ?? null;
        if (! is_string($etag) || trim($etag, '"') === '') {
            throw new RuntimeException('Missing storage status version.');
        }

        $this->record = $next;
        $this->etag = $etag;
    }
}

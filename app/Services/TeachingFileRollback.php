<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use WeakMap;

class TeachingFileRollback
{
    /** @var WeakMap<Connection, array<string, array{disk: string, path: string}>> */
    private WeakMap $pending;

    public function __construct()
    {
        $this->pending = new WeakMap;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function transaction(Closure $operation): mixed
    {
        $connection = DB::connection();
        try {
            return $connection->transaction($operation);
        } finally {
            $this->retainPending($connection);
        }
    }

    public function track(string $disk, string $path): void
    {
        $connection = DB::connection();
        $connection->afterRollBack(function () use ($connection, $disk, $path): void {
            // Laravel also invokes these callbacks when PDO commit throws. The database
            // may already have committed, so only a confirmed rollback may delete files.
            $pending = $this->pending[$connection] ?? [];
            $pending[$disk.':'.$path] = ['disk' => $disk, 'path' => $path];
            $this->pending[$connection] = $pending;
        });
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $pending = $this->pending[$event->connection] ?? [];
        unset($this->pending[$event->connection]);

        foreach ($pending as $file) {
            TeachingWorkSubmissions::cleanupUncommittedFile($file['disk'], $file['path']);
        }
    }

    public function transactionBeginning(TransactionBeginning $event): void
    {
        $this->retainPending($event->connection);
    }

    private function retainPending(Connection $connection): void
    {
        if (isset($this->pending[$connection])) {
            Log::warning('New teaching files retained because the database outcome was not confirmed.', [
                'count' => count($this->pending[$connection]),
            ]);
            unset($this->pending[$connection]);
        }
    }
}

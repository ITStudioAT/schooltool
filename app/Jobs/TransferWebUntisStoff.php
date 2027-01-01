<?php

namespace App\Jobs;

use App\Services\WebUntisStoffDispatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class TransferWebUntisStoff implements ShouldQueue
{
    use Queueable;

    public int $timeout = 175;

    public int $tries = 1;

    public function __construct(
        public int $userId,
        public int $dateId,
        public string $operation,
        public string $revision,
        public bool $prepare,
    ) {
        $this->onConnection('redis')->onQueue(WebUntisStoffDispatch::QUEUE);
    }

    public function handle(WebUntisStoffDispatch $dispatch): void
    {
        $dispatch->process($this);
    }

    public function failed(?Throwable $exception): void
    {
        app(WebUntisStoffDispatch::class)->finish(
            $this->userId, $this->dateId, $this->operation, $this->revision, 'failed',
            'Der WebUntis-Auftrag konnte nicht bestätigt werden. Bitte den Termin prüfen und erneut versuchen.',
        );
    }
}

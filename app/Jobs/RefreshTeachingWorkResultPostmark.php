<?php

namespace App\Jobs;

use App\Services\TeachingWorkResultPostmark;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshTeachingWorkResultPostmark implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 25;

    public int $uniqueFor = 120;

    public function __construct(public string $deliveryId) {}

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

    public function handle(TeachingWorkResultPostmark $status): void
    {
        $status->refresh($this->deliveryId);
    }
}

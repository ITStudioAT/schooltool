<?php

namespace App\Jobs;

use App\Services\TeachingWorkResultMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendTeachingWorkResultMail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public bool $failOnTimeout = true;

    public function __construct(public string $deliveryId) {}

    public function handle(TeachingWorkResultMail $mail): void
    {
        $mail->sendOne($this->deliveryId);
    }
}

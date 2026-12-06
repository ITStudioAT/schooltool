<?php

namespace App\Jobs;

use App\Services\OvhAutomaticStorageTest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunOvhStorageTest implements ShouldQueue
{
    use Queueable;

    public const ONLINE_QUEUE = 'ovh-storage-tests';

    public int $tries = 1;

    public int $timeout = 1650;

    public bool $failOnTimeout = true;

    public function __construct(public int $owner, public string $run) {}

    public function handle(OvhAutomaticStorageTest $test): void
    {
        $test->execute($this->owner, $this->run);
    }

    public function failed(?Throwable $error): void
    {
        app(OvhAutomaticStorageTest::class)->interrupted($this->owner, $this->run);
    }
}

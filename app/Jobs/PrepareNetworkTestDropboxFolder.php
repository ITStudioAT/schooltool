<?php

namespace App\Jobs;

use App\Services\NetworkTestDropboxFolders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class PrepareNetworkTestDropboxFolder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public array $backoff = [20, 60];

    public function __construct(public int $testId, public string $run) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->testId))->expireAfter(950)->dontRelease()];
    }

    public function handle(NetworkTestDropboxFolders $folders): void
    {
        $folders->prepare($this->testId, $this->run);
    }

    public function failed(?Throwable $exception): void
    {
        app(NetworkTestDropboxFolders::class)->markFailed(
            $this->testId, $this->run, 'Die Dropbox-Ordneranlage wurde unterbrochen. Sie kann erneut versucht werden.',
        );
    }
}

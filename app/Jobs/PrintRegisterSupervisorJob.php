<?php

namespace App\Jobs;

use App\Services\PrintRegisterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PrintRegisterSupervisorJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public $user, public $data)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $service = app(PrintRegisterService::class);
        $service->sendExport($this->user->getKey(), (int) $this->data['register_id'], $service->printSupervisor(...), 'Pdf-Datei (Betreuer)');
    }
}

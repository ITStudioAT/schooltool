<?php

namespace App\Listeners;

use App\Services\TeachingAssessmentQueue;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Str;

class TeachingAssessmentRelaySubscriber
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobProcessed::class, [$this, 'settle']);
        $events->listen(JobFailed::class, [$this, 'settle']);
    }

    public function settle(JobProcessed|JobFailed $event): void
    {
        if ($event->connectionName !== 'redis' || $event->job->isReleased()) {
            return;
        }

        $payload = $event->job->payload();
        $deliveryId = $payload['uuid'] ?? null;
        $jobId = $payload['schooltool_relay_job_id'] ?? null;
        if (is_int($jobId) && $jobId > 0 && Str::isUuid($deliveryId)) {
            app(TeachingAssessmentQueue::class)->settleDelivery($jobId, $deliveryId);
        }
    }
}

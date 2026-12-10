<?php

namespace App\Console\Commands;

use App\Services\TeachingAssessmentQueue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('teaching:assessment-relay-quarantine')]
#[Description('List the first 100 quarantined teaching queue records without their payloads')]
class ListQuarantinedTeachingRelayJobs extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TeachingAssessmentQueue $queue): int
    {
        $this->table(
            ['Database job ID', 'Quarantined at (UTC)'],
            $queue->quarantinedJobs()->map(fn (object $job): array => [$job->id, gmdate('Y-m-d H:i:s', $job->available_at)]),
        );

        return self::SUCCESS;
    }
}

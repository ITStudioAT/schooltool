<?php

namespace App\Services;

use App\Jobs\CreateTeachingAssessment;
use App\Jobs\FinalizeMultipleChoiceTest;
use App\Jobs\SendTeachingWorkAssignments;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

class TeachingAssessmentQueue
{
    private const AssignmentOutbox = 'teaching-assignment-mail';

    public function enqueueAssignment(SendTeachingWorkAssignments|FinalizeMultipleChoiceTest $job, ?DateTimeInterface $when = null): void
    {
        $queue = $this->usesRedis() ? self::AssignmentOutbox : CreateTeachingAssessment::QUEUE;
        $database = Queue::connection('database');
        $job->beforeCommit();
        $id = $when === null ? $database->push($job, queue: $queue) : $database->later($when, $job, queue: $queue);
        if ($when === null) {
            $this->publishAfterCommit((int) $id);
        }
    }

    public function publishAfterCommit(int $jobId): void
    {
        if (! $this->usesRedis()) {
            return;
        }

        DB::afterCommit(function () use ($jobId): void {
            try {
                $this->publish($jobId);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function publishPending(): void
    {
        foreach ($this->pendingJobs()->orderBy('id')->limit(25)->pluck('id') as $jobId) {
            $this->publish((int) $jobId);
        }
    }

    public function usesRedis(): bool
    {
        return config('queue.default') === 'redis';
    }

    private function publish(int $jobId): void
    {
        DB::transaction(function () use ($jobId): void {
            $pending = $this->pendingJobs()->where('id', $jobId);
            $row = (clone $pending)->lockForUpdate()->first(['payload', 'queue']);
            if ($row === null) {
                return;
            }

            $job = $this->relayJob($row->queue, $row->payload);
            // Let RedisQueue build its own reservation payload before removing the durable copy.
            if (! Queue::connection('redis')->push($job->beforeCommit(), queue: CreateTeachingAssessment::QUEUE)) {
                throw new RuntimeException('Redis did not acknowledge the assessment job.');
            }
            $pending->delete();
        });
    }

    private function relayJob(string $queue, string $payload): CreateTeachingAssessment|SendTeachingWorkAssignments|FinalizeMultipleChoiceTest
    {
        $command = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'] ?? null;
        $classes = $queue === self::AssignmentOutbox
            ? [SendTeachingWorkAssignments::class, FinalizeMultipleChoiceTest::class] : [CreateTeachingAssessment::class];
        $job = is_string($command) ? unserialize($command, ['allowed_classes' => $classes]) : null;

        return match (true) {
            $job instanceof CreateTeachingAssessment => new CreateTeachingAssessment($job->workId, $job->runId),
            $job instanceof SendTeachingWorkAssignments => new SendTeachingWorkAssignments($job->workId, $job->slot, $job->batchId, $job->recipient),
            $job instanceof FinalizeMultipleChoiceTest => new FinalizeMultipleChoiceTest($job->testId),
            default => throw new RuntimeException('Invalid stored assessment job.'),
        };
    }

    private function pendingJobs(): Builder
    {
        return DB::table(config('queue.connections.database.table'))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('queue', CreateTeachingAssessment::QUEUE)
                    ->where('payload->data->commandName', CreateTeachingAssessment::class))
                ->orWhere(fn (Builder $query) => $query->where('queue', self::AssignmentOutbox)
                    ->whereIn('payload->data->commandName', [SendTeachingWorkAssignments::class, FinalizeMultipleChoiceTest::class])))
            ->where('attempts', 0)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', now()->getTimestamp());
    }
}

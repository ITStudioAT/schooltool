<?php

namespace App\Services;

use App\Jobs\CreateTeachingAssessment;
use App\Jobs\FinalizeMultipleChoiceTest;
use App\Jobs\SendTeachingWorkAssignments;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

class TeachingAssessmentQueue
{
    private const AssignmentOutbox = 'teaching-assignment-mail';

    private const Quarantine = 'teaching-relay-quarantine';

    private const RetryDelays = [60, 300, 900];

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

        DB::afterCommit(fn () => $this->publish($jobId));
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

    /** @return Collection<int, object{id: int, available_at: int}> */
    public function quarantinedJobs(): Collection
    {
        return DB::table(config('queue.connections.database.table'))
            ->where('queue', self::Quarantine)
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'available_at']);
    }

    private function publish(int $jobId): void
    {
        try {
            $failure = DB::transaction(function () use ($jobId): ?array {
                $pending = $this->pendingJobs()->where('id', $jobId);
                $row = (clone $pending)->lockForUpdate()->first(['payload', 'queue']);
                if ($row === null) {
                    return null;
                }

                try {
                    $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                    $job = $this->relayJob($row->queue, $payload);
                } catch (Throwable $exception) {
                    $pending->update(['queue' => self::Quarantine, 'available_at' => now()->getTimestamp()]);

                    return ['state' => 'quarantined', 'reason' => $exception::class];
                }

                try {
                    // Keep the durable database copy until Redis acknowledges the handoff.
                    if (! Queue::connection('redis')->push($job->beforeCommit(), queue: CreateTeachingAssessment::QUEUE)) {
                        throw new RuntimeException('Redis did not acknowledge the assessment job.');
                    }
                } catch (Throwable $exception) {
                    $attempt = min(max((int) ($payload['schooltool_relay_retry'] ?? 0), 0), count(self::RetryDelays) - 1);
                    $payload['schooltool_relay_retry'] = min($attempt + 1, count(self::RetryDelays) - 1);
                    $retryAt = now()->getTimestamp() + self::RetryDelays[$attempt];
                    $pending->update([
                        'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                        'available_at' => $retryAt,
                    ]);

                    return ['state' => 'delayed', 'reason' => $exception::class, 'retry_at' => $retryAt];
                }

                $pending->delete();

                return null;
            });
        } catch (Throwable $exception) {
            Log::error('Teaching queue could not update a relay job.', ['job_id' => $jobId, 'reason' => $exception::class]);

            return;
        }

        if ($failure !== null) {
            Log::log(
                $failure['state'] === 'quarantined' ? 'error' : 'warning',
                'Teaching queue relay job needs attention.',
                ['job_id' => $jobId, ...$failure],
            );
        }
    }

    /** @param array<string, mixed> $payload */
    private function relayJob(string $queue, array $payload): CreateTeachingAssessment|SendTeachingWorkAssignments|FinalizeMultipleChoiceTest
    {
        $command = $payload['data']['command'] ?? null;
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
        $jobs = DB::table(config('queue.connections.database.table'));
        $jobClass = $jobs->getGrammar()->wrap('payload->data->commandName');

        return $jobs
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('queue', CreateTeachingAssessment::QUEUE)
                    ->whereRaw("case when json_valid(payload) then coalesce({$jobClass} = ?, 1) else 1 end", [CreateTeachingAssessment::class]))
                ->orWhere('queue', self::AssignmentOutbox))
            ->where('attempts', 0)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', now()->getTimestamp());
    }
}

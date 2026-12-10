<?php

namespace App\Services;

use App\Jobs\CreateTeachingAssessment;
use App\Jobs\FinalizeMultipleChoiceTest;
use App\Jobs\SendTeachingWorkAssignments;
use App\Models\McTest;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TeachingAssessmentQueue
{
    private const AssignmentOutbox = 'teaching-assignment-mail';

    private const AwaitingWorker = 'teaching-relay-awaiting-worker';

    private const Quarantine = 'teaching-relay-quarantine';

    private const ReconcileSeconds = 300;

    private const RetryDelays = [60, 300, 900];

    public function __construct(private TeachingAssessmentRedisRelay $redis) {}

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

    /** @return array{due: int, overdue: int, quarantined: int, redis: string} */
    public function health(): array
    {
        $now = now()->timestamp;
        $waiting = $this->outbox()->where('queue', '!=', self::AwaitingWorker)->where('available_at', '<=', $now);
        $overdue = $this->outbox()->where('queue', self::AwaitingWorker)->where('created_at', '<=', $now - 3600);

        return [
            'due' => (int) $waiting->count(),
            'overdue' => (int) $overdue->count() + (int) (clone $waiting)->where('created_at', '<=', $now - 900)->count(),
            'quarantined' => (int) DB::table(config('queue.connections.database.table'))->where('queue', self::Quarantine)->count(),
            'redis' => $this->redis->durabilityStatus(),
        ];
    }

    public function settleDelivery(int $jobId, string $deliveryId): void
    {
        try {
            DB::transaction(function () use ($jobId, $deliveryId): void {
                $pending = $this->outbox()->where('id', $jobId);
                $payload = (clone $pending)->lockForUpdate()->value('payload');
                if (! is_string($payload) || data_get(json_decode($payload, true), 'uuid') !== $deliveryId) {
                    return;
                }

                $this->settle($pending, $deliveryId, $jobId);
            });
        } catch (Throwable $exception) {
            Log::error('Teaching queue could not settle a relay delivery.', ['job_id' => $jobId, 'reason' => $exception::class]);
        }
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
                    $source = $row->queue === self::AwaitingWorker ? ($payload['schooltool_relay_source'] ?? '') : $row->queue;
                    $job = $this->relayJob($source, $payload);
                    $deliveryId = $payload['uuid'] ?? null;
                    if (! Str::isUuid($deliveryId)) {
                        throw new RuntimeException('Invalid teaching queue delivery ID.');
                    }
                } catch (Throwable $exception) {
                    $pending->update(['queue' => self::Quarantine, 'available_at' => now()->getTimestamp()]);

                    return ['state' => 'quarantined', 'reason' => $exception::class];
                }

                try {
                    if ($row->queue === self::AwaitingWorker) {
                        if ($this->redis->hasActiveDelivery($deliveryId)) {
                            $pending->update(['available_at' => now()->timestamp + self::ReconcileSeconds]);

                            return null;
                        }
                        if (! $this->businessIsPending($job)) {
                            $this->settle($pending, $deliveryId, $jobId);

                            return null;
                        }
                    }

                    $this->redis->publish($job->beforeCommit(), $deliveryId, $jobId);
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

                $payload['schooltool_relay_source'] = $source;
                unset($payload['schooltool_relay_retry']);
                $pending->update([
                    'queue' => self::AwaitingWorker,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'available_at' => now()->timestamp + self::ReconcileSeconds,
                ]);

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

    private function settle(Builder $pending, string $deliveryId, int $jobId): void
    {
        $pending->delete();
        DB::afterCommit(function () use ($deliveryId, $jobId): void {
            try {
                $this->redis->forgetAcknowledgement($deliveryId);
            } catch (Throwable $exception) {
                Log::warning('Teaching queue could not clear a relay receipt.', ['job_id' => $jobId, 'reason' => $exception::class]);
            }
        });
    }

    private function businessIsPending(CreateTeachingAssessment|SendTeachingWorkAssignments|FinalizeMultipleChoiceTest $job): bool
    {
        return match (true) {
            $job instanceof CreateTeachingAssessment => app(TeachingAssessmentRuns::class)->isQueuedForRelay($job->workId, $job->runId),
            $job instanceof SendTeachingWorkAssignments => app(TeachingWorkAssignmentMail::class)->isQueuedForRelay(
                $job->workId, $job->slot, $job->batchId, $job->recipient,
            ),
            $job instanceof FinalizeMultipleChoiceTest => McTest::query()->whereKey($job->testId)
                ->whereIn('status', ['published', 'withdrawn'])
                ->whereHas('attempts', fn ($query) => $query->whereNull('completed_at'))->exists(),
        };
    }

    /** @param array<string, mixed> $payload */
    private function relayJob(string $queue, array $payload): CreateTeachingAssessment|SendTeachingWorkAssignments|FinalizeMultipleChoiceTest
    {
        $command = $payload['data']['command'] ?? null;
        $classes = match ($queue) {
            self::AssignmentOutbox => [SendTeachingWorkAssignments::class, FinalizeMultipleChoiceTest::class],
            CreateTeachingAssessment::QUEUE => [CreateTeachingAssessment::class],
            default => throw new RuntimeException('Invalid teaching queue source.'),
        };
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
        return $this->outbox()->where('available_at', '<=', now()->getTimestamp());
    }

    private function outbox(): Builder
    {
        $jobs = DB::table(config('queue.connections.database.table'));
        $jobClass = $jobs->getGrammar()->wrap('payload->data->commandName');

        return $jobs
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('queue', CreateTeachingAssessment::QUEUE)
                    ->whereRaw("case when json_valid(payload) then coalesce({$jobClass} = ?, 1) else 1 end", [CreateTeachingAssessment::class]))
                ->orWhereIn('queue', [self::AssignmentOutbox, self::AwaitingWorker]))
            ->where('attempts', 0)
            ->whereNull('reserved_at');
    }
}

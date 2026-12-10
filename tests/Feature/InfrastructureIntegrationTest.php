<?php

use App\Jobs\CreateTeachingAssessment;
use App\Models\MaterialV2Item;
use App\Models\School;
use App\Models\User;
use App\Services\MaterialsV2\MaterialV2ScoutSearchService;
use App\Services\TeachingAssessmentQueue;
use App\Services\TeachingAssessmentRedisRelay;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Queue\Connectors\RedisConnector;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;

uses(DatabaseTruncation::class);

it('uses MySQL and executes the Materials V2 full-text Scout index', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())
        ->toMatch('/^pest_test(?:_test_\d+)?$/');

    $fullTextIndex = collect(DB::select(
        "SHOW INDEX FROM material_v2_items WHERE Key_name = 'material_v2_items_search_fulltext'",
    ));

    expect($fullTextIndex)->toHaveCount(3);

    $expectedIndexes = [
        'teachers' => [
            'teachers_school_email_index',
            'teachers_email_index',
            'teachers_school_sort_index',
        ],
    ];

    foreach ($expectedIndexes as $table => $indexNames) {
        $actualIndexNames = collect(DB::select("SHOW INDEX FROM {$table}"))
            ->pluck('Key_name')
            ->unique();

        expect($actualIndexNames)->toContain(...$indexNames);
    }

    foreach (['tutoring_subjects', 'tutoring_offers', 'tutoring_offer_requests'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    $school = School::factory()->create();
    $user = User::factory()->create(['school_id' => $school->id]);
    $searchToken = 'scout'.Str::lower(Str::random(16));
    $item = MaterialV2Item::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'title' => "Infrastructure {$searchToken}",
        'description' => 'Committed MySQL full-text integration record.',
        'search_text' => "integration {$searchToken}",
    ]);

    try {
        $results = app(MaterialV2ScoutSearchService::class)
            ->search($user, $searchToken, 1, 18);

        expect($results->total())->toBe(1)
            ->and($results->items()[0]->is($item))->toBeTrue();
    } finally {
        $item->forceDelete();
        $user->delete();
        $school->delete();
    }
})->group('integration', 'mysql');

it('pushes and consumes an isolated Redis queue job', function (): void {
    $queueName = 'integration-'.Str::lower(Str::random(20));
    config()->set('queue.connections.redis-integration', [
        'driver' => 'redis',
        'connection' => 'integration',
        'queue' => $queueName,
        'retry_after' => 60,
        'block_for' => null,
        'after_commit' => false,
    ]);

    Redis::purge('integration');

    $redis = Redis::connection('integration');
    $queue = Queue::connection('redis-integration');
    $probeKey = 'probe:'.Str::lower(Str::random(20));

    try {
        $redis->set($probeKey, 'ready');
        expect((string) $redis->get($probeKey))->toBe('ready');

        $queue->pushRaw(json_encode([
            'uuid' => (string) Str::uuid(),
            'displayName' => 'Infrastructure integration probe',
            'attempts' => 0,
        ], JSON_THROW_ON_ERROR), $queueName);

        expect($queue->size($queueName))->toBe(1);

        $job = $queue->pop($queueName);

        expect($job)->not->toBeNull();

        $job?->delete();

        expect($queue->size($queueName))->toBe(0);
    } finally {
        $queue->clear($queueName);
        $redis->del($probeKey);
        Redis::purge('integration');
    }
})->group('integration', 'redis');

it('keeps a single Redis assessment when a handoff acknowledgement is ambiguous', function (bool $consumeBeforeRetry, bool $rollBackSql): void {
    $this->freezeTime();
    Event::fake([JobPending::class, JobPushed::class]);
    $redisConfig = config('database.redis.integration');
    $redisConfig['prefix'] .= 'assessments-'.Str::lower(Str::random(20)).':';
    config([
        'database.redis.assessment-integration' => $redisConfig,
        'queue.connections.redis.connection' => 'assessment-integration',
    ]);
    Queue::extend('redis', fn () => new RedisConnector(app('redis')));
    $queue = Queue::connection('redis');
    $transport = app(TeachingAssessmentRedisRelay::class);
    $queueName = CreateTeachingAssessment::QUEUE;
    $runId = (string) Str::uuid();
    $database = Queue::connection('database');
    $jobId = $database->push((new CreateTeachingAssessment(42, $runId))->beforeCommit(), queue: $queueName);
    $deliveryId = json_decode(DB::table('jobs')->where('id', $jobId)->value('payload'), true, flags: JSON_THROW_ON_ERROR)['uuid'];
    $receiptKey = 'schooltool:teaching-relay:queues:'.$queueName;

    if (! $rollBackSql) {
        $fake = $this->mock(TeachingAssessmentRedisRelay::class);
        $fake->shouldReceive('publish')->once()->withArgs(
            fn (CreateTeachingAssessment $job, string $id, int $outboxId): bool => $job->runId === $runId && $id === $deliveryId && $outboxId === $jobId,
        )->andReturnUsing(function (CreateTeachingAssessment $job, string $id, int $outboxId) use ($transport): void {
            $transport->publish($job, $id, $outboxId);

            throw new RuntimeException('Synthetic loss of the Redis response after admission');
        });
        $fake->shouldReceive('publish')->once()->withArgs(
            fn (CreateTeachingAssessment $job, string $id, int $outboxId): bool => $job->runId === $runId && $id === $deliveryId && $outboxId === $jobId,
        )->andReturnUsing($transport->publish(...));
        $fake->shouldReceive('forgetAcknowledgement')->once()->with($deliveryId)
            ->andReturnUsing($transport->forgetAcknowledgement(...));
    }

    $relay = app(TeachingAssessmentQueue::class);
    $consumeJob = function () use ($queue, $queueName, $deliveryId, $runId, $jobId) {
        $reserved = $queue->pop($queueName);
        expect($reserved)->not->toBeNull()
            ->and($reserved->attempts())->toBe(1)
            ->and($reserved->getJobId())->toBe($deliveryId)
            ->and($reserved->payload()['uuid'])->toBe($deliveryId)
            ->and($reserved->payload()['schooltool_relay_job_id'])->toBe($jobId)
            ->and($reserved->payload()['data']['command'])->toContain($runId);
        $reserved->delete();

        return $reserved;
    };

    try {
        if ($rollBackSql) {
            DB::beginTransaction();
            try {
                $relay->publishPending();
                expect($database->size($queueName))->toBe(0);
                expect((bool) Redis::connection('assessment-integration')->hexists($receiptKey, $deliveryId))->toBeTrue();
            } finally {
                DB::rollBack();
            }
        } else {
            $relay->publishPending();
            $this->travel(61)->seconds();
        }

        expect($database->size($queueName))->toBe(1)
            ->and($queue->size($queueName))->toBe(1);
        $reserved = $consumeBeforeRetry ? $consumeJob() : null;

        $relay->publishPending();

        expect($database->size($queueName))->toBe(0)
            ->and($queue->size($queueName))->toBe($consumeBeforeRetry ? 0 : 1)
            ->and($database->size('teaching-relay-awaiting-worker'))->toBe(1)
            ->and((bool) Redis::connection('assessment-integration')->hexists($receiptKey, $deliveryId))->toBeTrue();
        Event::assertDispatchedTimes(JobPending::class, 1);
        Event::assertDispatchedTimes(JobPushed::class, 1);

        Event::dispatch(new JobProcessed('redis', $reserved ?? $consumeJob()));
        expect($queue->size($queueName))->toBe(0);
        $this->assertDatabaseMissing('jobs', ['id' => $jobId]);
        expect((bool) Redis::connection('assessment-integration')->hexists($receiptKey, $deliveryId))->toBeFalse();
    } finally {
        $queue->clear($queueName);
        Redis::connection('assessment-integration')->del($receiptKey);
        Redis::purge('assessment-integration');
    }
})->with([
    'lost Redis response before consumption' => [false, false],
    'lost Redis response after consumption' => [true, false],
    'rolled back admission transition of the SQL outbox row' => [true, true],
])->group('integration', 'redis');

it('reconciles only a pending assessment with the same delivery ID when Redis queue state is lost', function (): void {
    $this->freezeTime();
    Event::fake([JobPending::class, JobPushed::class]);
    $redisConfig = config('database.redis.integration');
    $redisConfig['prefix'] .= 'reconcile-'.Str::lower(Str::random(20)).':';
    config([
        'database.redis.assessment-integration' => $redisConfig,
        'queue.connections.redis.connection' => 'assessment-integration',
    ]);
    Queue::extend('redis', fn () => new RedisConnector(app('redis')));
    $queue = Queue::connection('redis');
    $redis = Redis::connection('assessment-integration');
    $name = CreateTeachingAssessment::QUEUE;
    $ledger = 'schooltool:teaching-relay:queues:'.$name;
    $database = Queue::connection('database');
    $relay = app(TeachingAssessmentQueue::class);
    $ids = [];

    foreach (['queued', 'completed', 'running'] as $index => $state) {
        $workId = 40 + $index;
        $run = (string) Str::uuid();
        Cache::store('teaching-assessment')->put("teaching-assessment-run:{$workId}:{$run}", ['state' => $state], now()->addHour());
        $id = $database->push((new CreateTeachingAssessment($workId, $run))->beforeCommit(), queue: $name);
        $ids[$state] = [$id, json_decode(DB::table('jobs')->where('id', $id)->value('payload'), true, flags: JSON_THROW_ON_ERROR)['uuid']];
    }

    try {
        $relay->publishPending();
        expect($queue->size($name))->toBe(3)
            ->and($database->size('teaching-relay-awaiting-worker'))->toBe(3);

        $this->travel(301)->seconds();
        $relay->publishPending();
        expect($queue->size($name))->toBe(3);
        Event::assertDispatchedTimes(JobPushed::class, 3);

        // Lose just the ready queue and leave its receipts in place.
        $redis->del('queues:'.$name);
        $this->travel(301)->seconds();
        $relay->publishPending();
        expect($queue->size($name))->toBe(1)
            ->and($database->size('teaching-relay-awaiting-worker'))->toBe(1);
        $pending = $queue->pop($name);
        expect($pending->payload()['uuid'])->toBe($ids['queued'][1]);
        $pending->release(1800);
        Event::dispatch(new JobProcessed('redis', $pending));
        $this->travel(301)->seconds();
        $relay->publishPending();
        expect($queue->size($name))->toBe(1)
            ->and($database->size('teaching-relay-awaiting-worker'))->toBe(1);
        Event::assertDispatchedTimes(JobPushed::class, 4);
    } finally {
        $queue->clear($name);
        $redis->del($ledger);
        Redis::purge('assessment-integration');
    }
})->group('integration', 'redis');

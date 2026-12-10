<?php

use App\Jobs\CreateTeachingAssessment;
use App\Services\TeachingAssessmentQueue;
use App\Services\TeachingAssessmentRedisRelay;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

it('logs degraded Redis durability in production without stopping the relay', function (array $persistence, array $memory, array $config, bool $healthy): void {
    $this->app->instance('env', 'production');
    config(['cache.stores.database' => ['driver' => 'array']]);
    Log::spy();
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('info')->once()->with('persistence')->andReturn($persistence);
    $connection->shouldReceive('info')->once()->with('memory')->andReturn($memory);
    $connection->shouldReceive('config')->once()->with('GET', 'appendfsync')->andReturn($config);
    $relay = $this->partialMock(TeachingAssessmentRedisRelay::class);
    $relay->shouldReceive('getConnection')->once()->andReturn($connection);

    $relay->observeDurability();
    if ($healthy) {
        Log::shouldNotHaveReceived('warning');
    } else {
        Log::shouldHaveReceived('warning')->once()->with('Teaching queue Redis durability needs attention.', ['state' => 'degraded']);
    }
})->with([
    'Predis on persistent Redis' => [
        ['Persistence' => ['aof_enabled' => '1', 'loading' => '0', 'aof_last_write_status' => 'ok']],
        ['Memory' => ['maxmemory_policy' => 'noeviction']], ['appendfsync', 'everysec'], true,
    ],
    'PhpRedis on persistent Redis' => [
        ['aof_enabled' => 1, 'loading' => 0, 'aof_last_write_status' => 'ok'],
        ['maxmemory_policy' => 'noeviction'], ['appendfsync' => 'always'], true,
    ],
    'cache-style eviction' => [
        ['aof_enabled' => 1, 'loading' => 0, 'aof_last_write_status' => 'ok'],
        ['maxmemory_policy' => 'allkeys-lru'], ['appendfsync' => 'always'], false,
    ],
    'AOF disabled' => [
        ['aof_enabled' => 0, 'loading' => 0, 'aof_last_write_status' => 'ok'],
        ['maxmemory_policy' => 'noeviction'], ['appendfsync' => 'always'], false,
    ],
    'restoring from disk' => [
        ['aof_enabled' => 1, 'loading' => 1, 'aof_last_write_status' => 'ok'],
        ['maxmemory_policy' => 'noeviction'], ['appendfsync' => 'always'], false,
    ],
    'AOF write failure' => [
        ['aof_enabled' => 1, 'loading' => 0, 'aof_last_write_status' => 'err'],
        ['maxmemory_policy' => 'noeviction'], ['appendfsync' => 'always'], false,
    ],
    'unbounded fsync' => [
        ['aof_enabled' => 1, 'loading' => 0, 'aof_last_write_status' => 'ok'],
        ['maxmemory_policy' => 'noeviction'], ['appendfsync' => 'no'], false,
    ],
]);

it('publishes and checks the same delivery on writable Redis even if persistence or inspection is unavailable', function (bool $inspectionFails): void {
    $this->app->instance('env', 'production');
    config(['cache.stores.database' => ['driver' => 'array']]);
    Event::fake([JobPending::class, JobPushed::class]);
    Log::spy();
    $connection = Mockery::mock(Connection::class);
    $inspection = $connection->shouldReceive('info')->twice()->with('persistence');
    if ($inspectionFails) {
        $inspection->andThrow(new RuntimeException('Synthetic inspection failure'));
    } else {
        $inspection->andReturn(['aof_enabled' => 0, 'loading' => 0, 'aof_last_write_status' => 'ok']);
        $connection->shouldReceive('info')->twice()->with('memory')->andReturn(['maxmemory_policy' => 'allkeys-lru']);
        $connection->shouldReceive('config')->twice()->with('GET', 'appendfsync')->andReturn(['appendfsync' => 'everysec']);
    }

    $connection->shouldReceive('isCluster')->twice()->andReturn(false);
    $connection->shouldReceive('hexists')->once()->andReturn(false);
    $connection->shouldReceive('eval')->once()->withArgs(
        fn (string $script, int $keyCount, ...$args): bool => $keyCount === 3 && $args[3] === 'delivery'
            && json_decode($args[4], true, flags: JSON_THROW_ON_ERROR)['schooltool_relay_job_id'] === 1,
    )->andReturn(1);
    $connection->shouldReceive('eval')->once()->withArgs(
        fn (string $script, int $keyCount, ...$args): bool => $keyCount === 4 && $args[4] === 'delivery',
    )->andReturn(0);
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->andReturn($connection);

    (new TeachingAssessmentRedisRelay($factory, $this->app))->publish(new CreateTeachingAssessment(42, 'synthetic'), 'delivery', 1);
    expect((new TeachingAssessmentRedisRelay($factory, $this->app))->hasActiveDelivery('delivery'))->toBeFalse();

    Event::assertDispatched(JobPushed::class);
    Log::shouldHaveReceived('warning')->once()->with(
        'Teaching queue Redis durability needs attention.',
        ['state' => $inspectionFails ? 'inspection_unavailable' : 'degraded'],
    );
})->with([false, true]);

it('allows a verified separate Redis instance for the durable teaching queue', function (bool $sharedServer): void {
    config(['queue.connections.redis.connection' => 'durable-queue']);
    $separate = Mockery::mock(Connection::class);
    $separate->shouldReceive('info')->once()->with('persistence')->andReturn([
        'aof_enabled' => 1, 'loading' => 0, 'aof_last_write_status' => 'ok',
    ]);
    $separate->shouldReceive('info')->once()->with('memory')->andReturn(['maxmemory_policy' => 'noeviction']);
    $separate->shouldReceive('info')->once()->with('server')->andReturn(['run_id' => 'durable-identity']);
    $separate->shouldReceive('config')->once()->with('GET', 'appendfsync')->andReturn(['appendfsync' => 'everysec']);
    $shared = Mockery::mock(Connection::class);
    $shared->shouldReceive('info')->times($sharedServer ? 1 : 2)->with('server')
        ->andReturn(['run_id' => $sharedServer ? 'durable-identity' : 'different-identity']);
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->with('durable-queue')->andReturn($separate);
    $factory->shouldReceive('connection')->with('default')->andReturn($shared);
    $factory->shouldReceive('connection')->with('cache')->andReturn($shared);
    $relay = new TeachingAssessmentRedisRelay($factory, $this->app);

    expect($relay->durabilityStatus())->toBe($sharedServer ? 'not_isolated' : 'healthy');
    if ($sharedServer) {
        expect(fn () => $relay->publish(new CreateTeachingAssessment(42, 'synthetic'), 'delivery', 1))
            ->toThrow(HttpException::class, 'Dedicated teaching queue durability is unavailable');
    } else {
        $relay->observeDurability();
    }
})->with([false, true]);

it('emits protected aggregated teaching backlog and recovery alerts once per transition', function (): void {
    config(['cache.stores.database' => ['driver' => 'array']]);
    $backlog = ['due' => 52, 'overdue' => 1, 'quarantined' => 0, 'redis' => 'healthy'];
    $clear = ['due' => 0, 'overdue' => 0, 'quarantined' => 0, 'redis' => 'healthy'];
    $queue = $this->mock(TeachingAssessmentQueue::class);
    $queue->shouldReceive('usesRedis')->times(4)->andReturn(true);
    $queue->shouldReceive('health')->times(4)->andReturn($backlog, $backlog, $clear, $clear);
    $logger = Mockery::mock(LoggerInterface::class);
    Log::shouldReceive('channel')->twice()->with('teaching_queue_health')->andReturn($logger);
    $logger->shouldReceive('warning')->once()->with('Teaching queue requires attention.', $backlog);
    $logger->shouldReceive('notice')->once()->with('Teaching queue recovered.', $clear);

    $this->artisan('teaching:queue-health')->assertExitCode(1);
    $this->artisan('teaching:queue-health')->assertExitCode(1);
    $this->artisan('teaching:queue-health')->assertExitCode(0);
    $this->artisan('teaching:queue-health')->assertExitCode(0);
});

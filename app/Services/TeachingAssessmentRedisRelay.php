<?php

namespace App\Services;

use App\Jobs\CreateTeachingAssessment;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\RedisQueue;
use RuntimeException;
use Throwable;

class TeachingAssessmentRedisRelay extends RedisQueue
{
    private ?string $durability = null;

    public function __construct(Factory $redis, Container $container)
    {
        $settings = config('queue.connections.redis');
        parent::__construct($redis, $settings['queue'], $settings['connection']);
        $this->setContainer($container);
        $this->setConnectionName('redis');
        $this->setConfig($settings);
    }

    public function publish(ShouldQueue $job, string $deliveryId, int $outboxId): void
    {
        $this->observeDurability();
        $queue = CreateTeachingAssessment::QUEUE;
        $redis = $this->getConnection();
        $queueKey = $this->getQueueRedisKey($queue);
        $acknowledgements = $this->acknowledgementKey();

        // The SQL outbox locks this delivery while Horizon registers its pending state.
        // A replay of an admitted delivery must leave the existing worker state intact.
        if ($redis->hexists($acknowledgements, $deliveryId)) {
            return;
        }

        $payload = (new JobPayload($this->createPayload($job, $this->getQueue($queue))))
            ->prepare($job)
            ->set(['uuid' => $deliveryId, 'id' => $deliveryId, 'schooltool_relay_job_id' => $outboxId]);

        $this->raiseJobQueueingEvent($queue, $job, $payload->value, null);
        $this->event($this->getQueue($queue), new JobPending($payload->value));

        // Admission and its receipt must survive a lost network response together.
        $admitted = $redis->eval(<<<'LUA'
if redis.call('HEXISTS', KEYS[3], ARGV[1]) == 1 then
    return 0
end
local notificationType = redis.call('TYPE', KEYS[2]).ok
if notificationType ~= 'none' and notificationType ~= 'list' then
    return redis.error_reply('Invalid queue notification list')
end
redis.call('RPUSH', KEYS[1], ARGV[2])
redis.call('HSET', KEYS[3], ARGV[1], 1)
redis.call('RPUSH', KEYS[2], 1)
return 1
LUA, 3, $queueKey, $queueKey.':notify', $acknowledgements, $deliveryId, $payload->value);

        if ($admitted === 0) {
            return;
        }
        if ($admitted !== 1) {
            throw new RuntimeException('Redis did not acknowledge the assessment job.');
        }

        $this->event($this->getQueue($queue), new JobPushed($payload->value));
        $this->raiseJobQueuedEvent($queue, $deliveryId, $job, $payload->value, null);
    }

    public function forgetAcknowledgement(string $deliveryId): void
    {
        $this->getConnection()->hdel($this->acknowledgementKey(), $deliveryId);
    }

    public function hasActiveDelivery(string $deliveryId): bool
    {
        $this->observeDurability();
        $key = $this->getQueueRedisKey(CreateTeachingAssessment::QUEUE);

        // Horizon uses the same keys for ready, running and delayed jobs. Leave
        // large queues alone until their backlog shrinks enough to inspect.
        $active = $this->getConnection()->eval(<<<'LUA'
local limit = 1000
if redis.call('LLEN', KEYS[1]) > limit
    or redis.call('ZCARD', KEYS[2]) > limit
    or redis.call('ZCARD', KEYS[3]) > limit then
    return 1
end
for _, jobs in ipairs({
    redis.call('LRANGE', KEYS[1], 0, -1),
    redis.call('ZRANGE', KEYS[2], 0, -1),
    redis.call('ZRANGE', KEYS[3], 0, -1)
}) do
    for _, job in ipairs(jobs) do
        local ok, payload = pcall(cjson.decode, job)
        if ok and type(payload) == 'table' and payload.uuid == ARGV[1] then
            return 1
        end
    end
end
redis.call('HDEL', KEYS[4], ARGV[1])
return 0
LUA, 4, $key, $key.':reserved', $key.':delayed', $this->acknowledgementKey(), $deliveryId);
        if ($active !== 0 && $active !== 1) {
            throw new RuntimeException('Redis did not confirm the assessment delivery state.');
        }

        return $active === 1;
    }

    public function observeDurability(): void
    {
        $dedicated = config('queue.connections.redis.connection') === 'durable-queue';
        if (! $dedicated && ! app()->isProduction()) {
            return;
        }

        $state = $this->durabilityStatus();
        abort_if($dedicated && $state !== 'healthy', 503, 'Dedicated teaching queue durability is unavailable.');
        if ($state === 'healthy') {
            return;
        }

        // Existing installations can retain the legacy transport while they
        // prepare the dedicated server. SQL remains authoritative throughout.
        try {
            if (Cache::store('database')->add('teaching-queue:redis-durability-warning', true, now()->addHour())) {
                Log::warning('Teaching queue Redis durability needs attention.', ['state' => $state]);
            }
        } catch (Throwable) {
            // The SQL relay keeps retrying independently of observability.
        }
    }

    public function durabilityStatus(): string
    {
        return $this->durability ??= $this->inspectDurability();
    }

    private function inspectDurability(): string
    {
        try {
            $redis = $this->getConnection();
            $persistence = $redis->info('persistence');
            $memory = $redis->info('memory');
            $configuration = $redis->config('GET', 'appendfsync');

            if (($memory['Memory']['maxmemory_policy'] ?? $memory['maxmemory_policy'] ?? null) === 'noeviction'
                && (int) ($persistence['Persistence']['aof_enabled'] ?? $persistence['aof_enabled'] ?? 0) === 1
                && (int) ($persistence['Persistence']['loading'] ?? $persistence['loading'] ?? 1) === 0
                && ($persistence['Persistence']['aof_last_write_status'] ?? $persistence['aof_last_write_status'] ?? null) === 'ok'
                && in_array($configuration['appendfsync'] ?? $configuration[1] ?? null, ['always', 'everysec'], true)) {
                return config('queue.connections.redis.connection') === 'durable-queue' ? $this->isolationStatus() : 'healthy';
            }

            return 'degraded';
        } catch (Throwable) {
            return 'inspection_unavailable';
        }
    }

    private function isolationStatus(): string
    {
        $dedicated = $this->serverIdentity($this->getConnection()->info('server'));
        if ($dedicated === null) {
            return 'inspection_unavailable';
        }

        foreach (['default', 'cache'] as $name) {
            $shared = $this->serverIdentity($this->getRedis()->connection($name)->info('server'));
            if ($shared === $dedicated) {
                return 'not_isolated';
            }
            if ($shared === null) {
                return 'inspection_unavailable';
            }
        }

        return 'healthy';
    }

    private function serverIdentity(array $info): ?string
    {
        $id = $info['Server']['run_id'] ?? $info['run_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function acknowledgementKey(): string
    {
        return 'schooltool:teaching-relay:'.$this->getQueueRedisKey(CreateTeachingAssessment::QUEUE);
    }
}

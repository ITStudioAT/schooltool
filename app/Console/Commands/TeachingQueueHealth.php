<?php

namespace App\Console\Commands;

use App\Services\TeachingAssessmentQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TeachingQueueHealth extends Command
{
    protected $signature = 'teaching:queue-health';

    protected $description = 'Check Redis durability and the durable teaching queue backlog';

    public function handle(TeachingAssessmentQueue $queue): int
    {
        if (! $queue->usesRedis()) {
            $this->line('SQL queue transport selected.');

            return self::SUCCESS;
        }

        $health = $queue->health();
        $unhealthy = $health['redis'] !== 'healthy' || $health['due'] >= 50 || $health['overdue'] > 0 || $health['quarantined'] > 0;
        $cache = Cache::store('database');
        $stateKey = 'teaching-queue:health-state';
        $cache->lock($stateKey.':lock', 30)->get(function () use ($cache, $health, $stateKey, $unhealthy): void {
            $lastState = $cache->get($stateKey);
            if ($unhealthy && ($lastState !== 'unhealthy' || $cache->add($stateKey.':reminder', true, now()->addHour()))) {
                Log::channel('teaching_queue_health')->warning('Teaching queue requires attention.', $health);
                $cache->put($stateKey.':reminder', true, now()->addHour());
            } elseif (! $unhealthy && $lastState === 'unhealthy') {
                Log::channel('teaching_queue_health')->notice('Teaching queue recovered.', $health);
                $cache->forget($stateKey.':reminder');
            }
            $cache->forever($stateKey, $unhealthy ? 'unhealthy' : 'healthy');
        });
        $this->line(json_encode($health, JSON_THROW_ON_ERROR));

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }
}

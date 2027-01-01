<?php

use App\Jobs\CreateTeachingAssessment;
use App\Jobs\RunOvhStorageTest;
use App\Services\OvhStorageTest;
use App\Services\WebUntisStoffDispatch;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

describe('local database queue health', function (): void {
    beforeEach(function (): void {
        app()->instance('env', 'local');
        config(['queue.default' => 'database']);
        Cache::forget('health:worker');

        foreach ([MasterSupervisorRepository::class, SupervisorRepository::class] as $repository) {
            app()->bind($repository, fn () => throw new RuntimeException('Horizon must not be resolved for database workers.'));
        }
    });

    it('reads queue sizes and a fresh critical heartbeat without contacting Horizon', function (): void {
        $queue = Mockery::mock(QueueContract::class);
        $queue->shouldReceive('size')->times(7)->andReturn(0);
        Queue::shouldReceive('connection')->with('database')->once()->andReturn($queue);
        Cache::put('health:worker', now()->toIso8601String());

        $this->artisan('queue:health-check')
            ->expectsOutputToContain('Horizon-Metriken sind hier nicht verfügbar.')
            ->expectsOutputToContain('Worker-Heartbeat der critical-Queue ist aktuell.')
            ->assertSuccessful();
    });

    it('does not report missing stale or invalid heartbeats as healthy', function (?string $heartbeat): void {
        $queue = Mockery::mock(QueueContract::class);
        $queue->shouldReceive('size')->times(7)->andReturn(0);
        Queue::shouldReceive('connection')->with('database')->once()->andReturn($queue);

        if ($heartbeat !== null) {
            Cache::put('health:worker', $heartbeat);
        }

        $this->artisan('queue:health-check')->assertExitCode(2);
    })->with([
        'missing' => null,
        'stale' => '2000-01-01T00:00:00+00:00',
        'invalid' => 'invalid-heartbeat',
        'future' => '2999-01-01T00:00:00+00:00',
    ]);

    it('reports an unreadable database backend as unhealthy', function (): void {
        Queue::shouldReceive('connection')->with('database')->once()
            ->andThrow(new RuntimeException('Synthetic database outage'));

        $this->artisan('queue:health-check')
            ->expectsOutputToContain('Status konnte nicht gelesen werden.')
            ->assertExitCode(2);
    });
});

it('reports a running Horizon supervisor', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) ['status' => 'running'],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([
        (object) [
            'status' => 'running',
            'options' => [
                'queue' => 'critical,notifications,default,imports,materials,maintenance,'.CreateTeachingAssessment::QUEUE,
            ],
        ],
    ]);
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check')
        ->expectsOutputToContain('Horizon laeuft.')
        ->assertExitCode(0);
});

it('requires the WebUntis worker only when its production supervisor is configured', function (bool $configured, bool $running): void {
    app()->instance('env', 'production');
    config(['horizon.environments.production.supervisor-webuntis-stoff' => $configured ? ['maxProcesses' => 1] : null]);

    $masters = Mockery::mock(MasterSupervisorRepository::class);
    $masters->shouldReceive('all')->once()->andReturn([(object) ['status' => 'running']]);
    app()->instance(MasterSupervisorRepository::class, $masters);

    $queues = ['critical', 'notifications', 'default', 'imports', 'materials', 'maintenance', CreateTeachingAssessment::QUEUE];
    if ($running) {
        $queues[] = WebUntisStoffDispatch::QUEUE;
    }
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([(object) [
        'status' => 'running',
        'options' => ['queue' => implode(',', $queues)],
    ]]);
    app()->instance(SupervisorRepository::class, $supervisors);

    $command = $this->artisan('queue:health-check');
    if ($configured && ! $running) {
        $command->expectsOutputToContain('Fehlende Queues: '.WebUntisStoffDispatch::QUEUE)->assertExitCode(3);
    } else {
        $command->assertSuccessful();
    }
})->with([[false, false], [true, false], [true, true]]);

it('expects the dedicated OVH queue when the online test is configured', function (bool $hasOvhWorker, int $exitCode): void {
    $storageTest = Mockery::mock(OvhStorageTest::class);
    $storageTest->shouldReceive('onlineConfigured')->once()->andReturn(true);
    app()->instance(OvhStorageTest::class, $storageTest);

    $masters = Mockery::mock(MasterSupervisorRepository::class);
    $masters->shouldReceive('all')->once()->andReturn([(object) ['status' => 'running']]);
    app()->instance(MasterSupervisorRepository::class, $masters);

    $running = [(object) [
        'status' => 'running',
        'options' => ['queue' => 'critical,notifications,default,imports,materials,maintenance,'.CreateTeachingAssessment::QUEUE],
    ]];
    if ($hasOvhWorker) {
        $running[] = (object) [
            'status' => 'running',
            'options' => ['queue' => RunOvhStorageTest::ONLINE_QUEUE],
        ];
    }
    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn($running);
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check')
        ->expectsOutputToContain($hasOvhWorker ? 'Horizon laeuft.' : 'Fehlende Queues: '.RunOvhStorageTest::ONLINE_QUEUE)
        ->assertExitCode($exitCode);
})->with([
    'OVH worker running' => [true, 0],
    'OVH worker missing' => [false, 3],
]);

it('reports queues missing from running Horizon supervisors', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) ['status' => 'running'],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([
        (object) [
            'status' => 'running',
            'options' => ['queue' => 'critical,notifications'],
        ],
    ]);
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check')
        ->expectsOutputToContain('Horizon bedient nicht alle erwarteten Queues.')
        ->expectsOutputToContain('Fehlende Queues: default, imports, materials, maintenance, '.CreateTeachingAssessment::QUEUE)
        ->assertExitCode(3);
});

it('reports a paused Horizon supervisor', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) ['status' => 'paused'],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $this->artisan('queue:health-check')
        ->expectsOutputToContain('Horizon ist pausiert.')
        ->assertExitCode(1);
});

it('reports Horizon as inactive without starting or killing processes', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $this->artisan('queue:health-check')
        ->expectsOutputToContain('Horizon ist inaktiv.')
        ->expectsOutputToContain('Erwartete Queues: critical, notifications, default, imports, materials, maintenance, '.CreateTeachingAssessment::QUEUE)
        ->expectsOutputToContain('Produktionsprozess: php artisan horizon')
        ->assertExitCode(2);

    $source = file_get_contents(app_path('Console/Commands/QueueHealthCheck.php'));

    expect($source)
        ->not->toContain('exec(')
        ->not->toContain('popen(')
        ->not->toContain('pkill')
        ->not->toContain('queue:retry');
});

it('requires a replacement Horizon master when an old process is excluded', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) [
            'name' => 'schooltool-old-master',
            'pid' => '123',
            'status' => 'running',
            'supervisors' => ['schooltool-old-supervisor'],
        ],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->never();
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check --exclude-master-pid=123')
        ->expectsOutputToContain('Horizon ist inaktiv.')
        ->assertExitCode(2);
});

it('uses only supervisors owned by a replacement Horizon master', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) [
            'name' => 'schooltool-old-master',
            'pid' => '123',
            'status' => 'running',
            'supervisors' => ['schooltool-old-supervisor'],
        ],
        (object) [
            'name' => 'schooltool-new-master',
            'pid' => '456',
            'status' => 'running',
            'supervisors' => ['schooltool-new-supervisor'],
        ],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([
        (object) [
            'name' => 'schooltool-old-supervisor',
            'status' => 'running',
            'options' => [
                'queue' => 'critical,notifications,default,imports,materials,maintenance,'.CreateTeachingAssessment::QUEUE,
            ],
        ],
        (object) [
            'name' => 'schooltool-new-supervisor',
            'status' => 'running',
            'options' => ['queue' => 'critical,notifications'],
        ],
    ]);
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check --exclude-master-pid=123')
        ->expectsOutputToContain('Horizon bedient nicht alle erwarteten Queues.')
        ->expectsOutputToContain('Fehlende Queues: default, imports, materials, maintenance, '.CreateTeachingAssessment::QUEUE)
        ->assertExitCode(3);
});

it('accepts a replacement Horizon master serving every configured queue', function (): void {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->once()->andReturn([
        (object) [
            'name' => 'schooltool-old-master',
            'pid' => '123',
            'status' => 'running',
            'supervisors' => ['schooltool-old-supervisor'],
        ],
        (object) [
            'name' => 'schooltool-new-master',
            'pid' => '456',
            'status' => 'running',
            'supervisors' => ['schooltool-new-supervisor'],
        ],
    ]);
    app()->instance(MasterSupervisorRepository::class, $repository);

    $supervisors = Mockery::mock(SupervisorRepository::class);
    $supervisors->shouldReceive('all')->once()->andReturn([
        (object) [
            'name' => 'schooltool-old-supervisor',
            'status' => 'running',
            'options' => ['queue' => 'critical'],
        ],
        (object) [
            'name' => 'schooltool-new-supervisor',
            'status' => 'running',
            'options' => [
                'queue' => 'critical,notifications,default,imports,materials,maintenance,'.CreateTeachingAssessment::QUEUE,
            ],
        ],
    ]);
    app()->instance(SupervisorRepository::class, $supervisors);

    $this->artisan('queue:health-check --exclude-master-pid=123')
        ->expectsOutputToContain('Horizon laeuft.')
        ->assertSuccessful();
});

<?php

use App\Jobs\BuildMaterialStorageAuditJob;
use App\Jobs\CreateTeachingAssessment;
use App\Jobs\HealthJob;
use App\Jobs\MaterialsV2\ProcessMaterialV2Item;
use App\Jobs\StudentsTimetables\ProcessTimetableImportJob;
use App\Notifications\StandardEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Pulse\Recorders\CacheInteractions;
use Laravel\Pulse\Recorders\Servers;
use Laravel\Pulse\Recorders\SlowOutgoingRequests;
use Laravel\Pulse\Recorders\UserJobs;
use Laravel\Pulse\Recorders\UserRequests;
use Tests\TestCase;

uses(TestCase::class);

it('keeps queue retry windows above every explicit job timeout', function () {
    $jobFiles = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(app_path('Jobs'), FilesystemIterator::SKIP_DOTS),
    );
    $timeouts = [];

    foreach ($jobFiles as $jobFile) {
        if ($jobFile->getExtension() !== 'php') {
            continue;
        }

        $relativePath = Str::after($jobFile->getPathname(), app_path('Jobs').DIRECTORY_SEPARATOR);
        $class = 'App\\Jobs\\'.str_replace(
            [DIRECTORY_SEPARATOR, '.php'],
            ['\\', ''],
            $relativePath,
        );

        if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class)) {
            continue;
        }

        $timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;

        if (is_int($timeout)) {
            $timeouts[$class] = $timeout;
        }
    }

    expect($timeouts)->not->toBeEmpty();

    foreach (['database', 'beanstalkd', 'redis'] as $connection) {
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

        foreach ($timeouts as $class => $timeout) {
            expect($retryAfter)
                ->toBeGreaterThanOrEqual(
                    $timeout + 60,
                    "{$connection} retry_after is too short for {$class}.",
                );
        }
    }
});

it('keeps every Horizon timeout below the Redis retry window', function (): void {
    $redisRetryAfter = (int) config('queue.connections.redis.retry_after');
    $supervisors = config('horizon.defaults');

    expect($supervisors)->toBeArray()->not->toBeEmpty();

    foreach ($supervisors as $name => $supervisor) {
        $horizonTimeout = (int) ($supervisor['timeout'] ?? 0);

        expect($horizonTimeout)
            ->toBeGreaterThan(0, "{$name} must define a positive timeout.")
            ->and($redisRetryAfter)
            ->toBeGreaterThan($horizonTimeout, "{$name} timeout must remain below retry_after.");
    }
});

it('segments latency-sensitive, import, material, and maintenance workloads', function (): void {
    expect(config('horizon.defaults.supervisor-critical.queue'))
        ->toBe(['critical', 'notifications'])
        ->and(config('horizon.defaults.supervisor-default.queue'))
        ->toBe(['default'])
        ->and(config('horizon.defaults.supervisor-imports.queue'))
        ->toBe(['imports'])
        ->and(config('horizon.defaults.supervisor-long-running.queue'))
        ->toBe(['materials', 'maintenance', CreateTeachingAssessment::QUEUE])
        ->and((new HealthJob)->queue)->toBe('critical')
        ->and((new ProcessTimetableImportJob(1))->queue)->toBe('imports')
        ->and((new ProcessMaterialV2Item(1))->queue)->toBe('materials')
        ->and((new BuildMaterialStorageAuditJob(1, 'operation'))->queue)->toBe('maintenance')
        ->and((new StandardEmail([]))->viaQueues())->toBe(['mail' => 'notifications']);
});

it('provisions the segmented supervisors in the testing environment', function (): void {
    $plan = ProvisioningPlan::get('testing-master');

    expect($plan->hasEnvironment('testing'))->toBeTrue()
        ->and($plan->optionsFor('testing', 'supervisor-critical')->queue)->toBe('critical,notifications')
        ->and($plan->optionsFor('testing', 'supervisor-default')->queue)->toBe('default')
        ->and($plan->optionsFor('testing', 'supervisor-imports')->queue)->toBe('imports')
        ->and($plan->optionsFor('testing', 'supervisor-long-running')->queue)->toBe('materials,maintenance,'.CreateTeachingAssessment::QUEUE);
});

it('starts segmented queue workers and the scheduler in the local development workflow', function (): void {
    $composer = json_decode(
        file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $developmentCommand = implode(' ', $composer['scripts']['dev']);
    $localQueueCommand = implode(' ', $composer['scripts']['queues:local']);
    $developmentLauncher = file_get_contents(base_path('scripts/local-dev.mjs'));

    expect($developmentCommand)
        ->toContain('node scripts/local-dev.mjs')
        ->not->toContain('php artisan horizon')
        ->not->toContain('queue:listen');

    expect($developmentLauncher)
        ->toContain("['artisan', 'queue:work', '--once', '--queue=critical,notifications'")
        ->toContain("['artisan', 'queue:work', '--once', '--queue=default'")
        ->toContain("['artisan', 'queue:work', '--once', '--queue=imports'")
        ->toContain("['artisan', 'queue:work', '--once', '--queue=materials,maintenance'")
        ->toContain("startJob(['artisan', 'schedule:run'])")
        ->not->toContain('queue:listen')
        ->not->toContain('horizon');

    expect($localQueueCommand)
        ->toContain('--queue=critical,notifications')
        ->toContain('--queue=default')
        ->toContain('queue:listen --queue=imports --sleep=1 --tries=1 --timeout=1830')
        ->not->toContain('queue:work --queue=imports')
        ->toContain('--queue=materials,maintenance');
});

it('ships a production process monitor for Horizon', function (): void {
    $supervisorConfig = file_get_contents(base_path('supervisor.horizon.conf.example'));
    $horizonTimeout = collect(config('horizon.defaults'))->max('timeout');

    preg_match('/^stopwaitsecs=(\d+)$/m', $supervisorConfig, $stopWaitMatches);

    expect($supervisorConfig)
        ->toContain('[program:schooltool-horizon]')
        ->toContain('command=php artisan horizon')
        ->toContain('autostart=true')
        ->toContain('autorestart=true')
        ->not->toContain('queue:work')
        ->and($stopWaitMatches)
        ->toHaveKey(1)
        ->and((int) $stopWaitMatches[1])
        ->toBeGreaterThan((int) $horizonTimeout);
});

it('recovers Cloudways Horizon before and after deployment', function (): void {
    $deploymentScript = file_get_contents(base_path('scripts/deploy_cloudways.sh'));

    preg_match(
        '/DEPLOY_HORIZON_MONITOR_RESTART_TIMEOUT:-(\d+)/',
        $deploymentScript,
        $monitorRestartTimeoutMatches,
    );
    preg_match(
        '/DEPLOY_HORIZON_DIRECT_START_TIMEOUT:-(\d+)/',
        $deploymentScript,
        $directStartTimeoutMatches,
    );

    expect($deploymentScript)
        ->toContain('verify_queue_runtime')
        ->toContain('wait_for_queue_runtime')
        ->toContain('ensure_queue_runtime')
        ->toContain('start_horizon_directly')
        ->toContain('php artisan queue:health-check')
        ->toContain('DEPLOY_HORIZON_MONITOR_RESTART_TIMEOUT:-10')
        ->toContain('DEPLOY_HORIZON_DIRECT_START_TIMEOUT:-60')
        ->toContain('DEPLOY_HORIZON_MONITOR_RESTART_TIMEOUT must be a positive number of seconds.')
        ->toContain('DEPLOY_HORIZON_DIRECT_START_TIMEOUT must be a positive number of seconds.')
        ->toContain('attempt <= horizon_monitor_restart_timeout')
        ->toContain('attempt <= horizon_direct_start_timeout')
        ->toContain('nohup php artisan horizon 8>&- 9>&- >> storage/logs/horizon.log 2>&1 </dev/null &')
        ->toContain('Recycling unhealthy Horizon master process(es):')
        ->toContain('kill -TERM "$process_id"')
        ->toContain('health_check_arguments+=("--exclude-master-pid=${process_id}")')
        ->toContain('combined_excluded_process_ids+="$existing_process_ids"')
        ->toContain('if wait_for_queue_runtime "$combined_excluded_process_ids"; then')
        ->toContain('start_horizon_directly "$excluded_process_ids"')
        ->toMatch('/start_horizon_directly\(\).*?if php artisan queue:health-check.*?existing_process_ids=.*?kill -TERM "\$process_id"/s')
        ->toMatch('/kill -TERM "\$process_id".*?if wait_for_queue_runtime "\$combined_excluded_process_ids"; then\s+return\s+fi\s+\s*if php artisan queue:health-check.*?nohup php artisan horizon/s')
        ->toMatch('/ensure_queue_runtime\(\).*?if \[ -n "\$excluded_process_ids" \]; then\s+start_horizon_directly "\$excluded_process_ids"\s+\s*return\s+fi\s+\s*if wait_for_queue_runtime/s')
        ->toMatch('/verify_queue_runtime\(\).*?php artisan queue:health-check.*?ensure_queue_runtime/s')
        ->toMatch('/verify_queue_runtime\s+.*?php artisan down.*?prune-unlisted.*?prepare_frontend_artifact/s')
        ->toMatch('/install_frontend_artifact\s+php artisan app:update --no-interaction --skip-frontend\s+.*?chmod 0600 -- "\$ovh_test_vault"\s+fi\s+php artisan optimize/s')
        ->toMatch('/php artisan optimize.*?previous_horizon_process_ids=.*?php artisan horizon:terminate\s+ensure_queue_runtime "\$previous_horizon_process_ids"\s+\s*php artisan up/s')
        ->not->toContain('wait_for_previous_horizon_to_exit')
        ->not->toContain('DEPLOY_HORIZON_RESTART_TIMEOUT')
        ->not->toContain('horizon_restart_timeout');

    expect($monitorRestartTimeoutMatches)
        ->toHaveKey(1)
        ->and($directStartTimeoutMatches)
        ->toHaveKey(1)
        ->and((int) $monitorRestartTimeoutMatches[1])
        ->toBeGreaterThan(0)
        ->toBeLessThan((int) $directStartTimeoutMatches[1]);
});

it('validates the published frontend release with the complete background CI policy', function (): void {
    $deploymentScript = file_get_contents(base_path('scripts/deploy_cloudways.sh'));
    $workflow = file_get_contents(base_path('.github/workflows/ci.yml'));
    $gitHelpers = file_get_contents(base_path('scripts/git_helpers.ps1'));

    expect($workflow)
        ->toContain('php-quality:')
        ->toContain('frontend:')
        ->toContain('php-tests:')
        ->toContain('infrastructure:')
        ->toContain('release-integrity:')
        ->toContain('Release approval (policy v3)')
        ->toContain('php scripts/ci-php-tests.php coverage')
        ->toContain('php scripts/frontend-release.php verify "$(git rev-parse HEAD^)"')
        ->toContain("if: github.event_name == 'push' && github.ref == 'refs/heads/main'")
        ->toMatch('/php-quality:.*?if: needs\.classify\.outputs\.lane == \'full\'/s')
        ->toMatch('/frontend:.*?if: needs\.classify\.outputs\.lane == \'full\'/s')
        ->toMatch('/php-tests:.*?if: needs\.classify\.outputs\.lane == \'full\'/s')
        ->toMatch('/infrastructure:.*?if: needs\.classify\.outputs\.lane == \'full\'/s')
        ->not->toContain('composer test:php:smoke')
        ->not->toContain('npm run test:ui:smoke')
        ->not->toContain('contents: write')
        ->not->toContain('git push origin HEAD:main')
        ->and($deploymentScript)
        ->toContain('frontend_release_archive="${project_directory}/deployment/frontend-build.tar.gz"')
        ->toContain('frontend_release_archive_hash="${project_directory}/deployment/frontend-build.sha256"')
        ->toContain('frontend_release_marker="${project_directory}/deployment/source-commit"')
        ->toContain('frontend_release_manifest="${project_directory}/deployment/source-manifest.sha256"')
        ->toContain('php scripts/frontend-release.php verify')
        ->toContain('tar -xzf "$frontend_release_archive"')
        ->toContain('artifact_source_commit="$(tr -d \'\r\n\' < "$frontend_artifact_directory/deployment-source.txt")"')
        ->toContain('if [ "$artifact_source_commit" != "$release_source_commit" ]')
        ->toContain('public/.schooltool-build.XXXXXX')
        ->toContain('flock -n 9')
        ->toContain('php artisan app:update --no-interaction --skip-frontend')
        ->toContain('Run gitpush locally and use Cloudways Pull again.')
        ->not->toContain('git fetch')
        ->not->toContain('git rev-parse')
        ->and($gitHelpers)
        ->toContain('Invoke-SchooltoolReleaseChecks')
        ->toContain('php scripts/frontend-release.php create $sourceCommit')
        ->toContain('php scripts/frontend-release.php verify $sourceCommit')
        ->toContain('deployment/frontend-build.sha256')
        ->toContain('git push @pushArguments')
        ->toContain('Test-SchooltoolAncestor $mainBeforeChecks $releaseCommit')
        ->toContain('$pushArguments = @(\'--atomic\', "--force-with-lease=refs/heads/main:$mainBeforeChecks")')
        ->toContain('--force-with-lease=refs/heads/$($Feature.Branch):$ExpectedFeatureCommit')
        ->toContain('--force-with-lease=$($Feature.ReservationRef):$($Feature.ReservationCommit)')
        ->toContain('$pushArguments += \':\' + $Feature.ReservationRef')
        ->not->toContain(':refs/heads/codex/active-feature')
        ->toContain('$pushArguments += @(\'origin\', "${releaseCommit}:refs/heads/main")')
        ->toContain('Use gitdeploy for live publication after package and target checks.');
});

it('runs isolated infrastructure and Horizon smoke coverage in CI', function (): void {
    $workflow = file_get_contents(base_path('.github/workflows/ci.yml'));
    $composer = json_decode(
        file_get_contents(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect(config('database.redis.integration.url'))->toBeNull()
        ->and(config('database.redis.integration.host'))->toBe('127.0.0.1')
        ->and((int) config('database.redis.integration.database'))->toBe(15)
        ->and(config('database.redis.integration.prefix'))->toContain('integration')
        ->and($composer['scripts']['test:integration'])
        ->toContain('@php artisan test --compact tests/Feature/InfrastructureIntegrationTest.php --fail-on-skipped')
        ->and($workflow)
        ->toContain('mysql:')
        ->toContain('redis:')
        ->toContain('composer test:integration')
        ->toContain('php artisan horizon')
        ->toContain('php artisan queue:health-check')
        ->not->toContain('RUN_REDIS_INTEGRATION_TESTS');
});

it('keeps sensitive Pulse user and request recording disabled', function (): void {
    expect(config('pulse.recorders.'.UserJobs::class.'.enabled'))->toBeFalse()
        ->and(config('pulse.recorders.'.UserRequests::class.'.enabled'))->toBeFalse()
        ->and(config('pulse.recorders.'.Servers::class.'.enabled'))->toBeFalse()
        ->and(config('pulse.storage.driver'))->toBe('database')
        ->and(config('pulse.ingest.driver'))->toBe('storage')
        ->and(config('pulse.recorders.'.CacheInteractions::class.'.ignore'))
        ->toContain('#^restaurant:manual-registration:#')
        ->and(config('pulse.recorders.'.SlowOutgoingRequests::class.'.groups'))
        ->toHaveKey('#\?.*$#', '');
});

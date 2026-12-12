<?php

use App\Jobs\HealthJob;
use App\Models\QueueTest;
use App\Models\RestaurantSepaMandate;
use App\Models\StudentTimetableV3Timetable;
use App\Services\AdminSecurityAuditArchive;
use App\Services\NetworkTestService;
use App\Services\TeachingAssessmentQueue;
use App\Services\TeachingWorkActionLog;
use App\Services\TeachingWorkResultPostmark;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
*/

Schedule::command('health:scheduler-heartbeat')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::job(new HealthJob)
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->when(fn (): bool => ! app()->environment('local')
        || config('queue.connections.'.config('queue.default').'.driver') === 'redis')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('uploads:cleanup-expired')
    ->hourlyAt(17)
    ->onOneServer()
    ->withoutOverlapping();

Schedule::call(fn () => app(AdminSecurityAuditArchive::class)->maintain())
    ->name('administrative-security-audit-archive')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('private:prune-orphan-school-folders')
    ->dailyAt('03:00')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('private:prune-import116-sources', ['--apply' => true])
    ->dailyAt('03:20')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('matura:prune-visit-history', ['--apply' => true])
    ->dailyAt('03:30')
    ->environments('production')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('model:prune', [
    '--model' => [QueueTest::class, StudentTimetableV3Timetable::class, RestaurantSepaMandate::class],
])
    ->dailyAt('03:10')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('teaching:backup-maintenance')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);

Schedule::call(fn () => app(TeachingAssessmentQueue::class)->publishPending())
    ->name('teaching-assessments:publish-pending')
    ->everyMinute()
    ->when(fn (): bool => app(TeachingAssessmentQueue::class)->usesRedis())
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('teaching:queue-health')
    ->everyFiveMinutes()
    ->when(fn (): bool => app(TeachingAssessmentQueue::class)->usesRedis())
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::call(fn () => app(TeachingWorkActionLog::class)->queuePending())
    ->name('teaching:publish-work-actions')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('teaching:send-reminders')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::call(fn () => app(TeachingWorkResultPostmark::class)->queueDue())
    ->name('teaching:refresh-postmark-results')
    ->everyMinute()
    ->when(fn (): bool => app()->isProduction())
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('multiple-choice:finalize-expired')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::call(fn () => app(NetworkTestService::class)->finalizeExpired())
    ->name('network-tests:finalize-expired')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('teaching:end-expired-portal-releases')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(10);

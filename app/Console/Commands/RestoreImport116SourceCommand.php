<?php

namespace App\Console\Commands;

use App\Services\Import116SourceQuarantine;
use Illuminate\Console\Command;
use Throwable;

class RestoreImport116SourceCommand extends Command
{
    protected $signature = 'private:restore-import116-source {school} {schoolyear} {run}';

    protected $description = 'Restore a verified quarantined Import 116 source to its original scoped path';

    public function handle(Import116SourceQuarantine $quarantine): int
    {
        $scope = array_map(fn (string $argument) => filter_var($this->argument($argument), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]), ['school', 'schoolyear', 'run']);
        try {
            if (! in_array(false, $scope, true) && $quarantine->restore(...$scope)) {
                $this->info('Import 116 source restored.');

                return self::SUCCESS;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        $this->error('The source could not be verified and restored for the requested school, year and run.');

        return self::FAILURE;
    }
}

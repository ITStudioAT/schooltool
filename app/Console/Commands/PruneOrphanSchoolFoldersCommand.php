<?php

namespace App\Console\Commands;

use App\Services\InstallUpdateService;
use App\Services\SchoolFolderQuarantine;
use Illuminate\Console\Command;
use RuntimeException;

class PruneOrphanSchoolFoldersCommand extends Command
{
    protected $signature = 'private:prune-orphan-school-folders
        {--dry-run : Inspect candidates, retained paths or one exact restore target without changing files}
        {--restore= : Restore one retained folder to its original relative path}';

    protected $description = 'Quarantine confirmed orphan school folders and recover retained folders';

    public function handle(InstallUpdateService $service, SchoolFolderQuarantine $quarantine): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $restore = $this->option('restore');
        try {
            if ($this->input->hasParameterOption('--restore')) {
                $problem = $quarantine->restoreProblem((string) $restore);
                if ($problem !== null) {
                    $this->error($problem);

                    return self::FAILURE;
                }
                if ($dryRun) {
                    $this->info("Restore target available: {$restore}. No files were changed.");

                    return self::SUCCESS;
                }
                if (! $quarantine->restore($restore)) {
                    $this->error('The restore could not be completed. Check the original location and rerun the dry-run.');

                    return self::FAILURE;
                }
                $this->info("Restored folder: {$restore}");

                return self::SUCCESS;
            }
            $result = $service->pruneOrphanPrivateSchoolFolders(! $dryRun);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach (['orphans' => 'Orphan candidates', 'retained' => 'Retained quarantine paths', 'failed' => 'Folders requiring review'] as $key => $label) {
            if ($result[$key] !== []) {
                $this->line("{$label}:");
                foreach ($result[$key] as $path) {
                    $this->line(" - {$path}");
                }
            }
        }

        if ($dryRun) {
            $this->info('Dry-run mode: no files were changed.');

            return self::SUCCESS;
        }

        $this->info('Quarantined folders: '.count($result['quarantined']));
        $this->info('Restored folders: '.count($result['restored']));

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\TeachingBackup;
use App\Services\TeachingBackupLegacyMigration;
use Illuminate\Console\Command;
use Throwable;

class TeachingBackupLegacyMigrationCommand extends Command
{
    protected $signature = 'teaching:backup-migrate-legacy
        {school : School ID}
        {--id=* : Backup IDs for the selected school}
        {--apply : Write and verify protected replacements for the selected backups}
        {--remove-source : Reverify replacements and remove their retained legacy originals}';

    protected $description = 'Inventory school backups or explicitly migrate verified legacy backups';

    public function handle(TeachingBackupLegacyMigration $migration): int
    {
        $school = filter_var($this->argument('school'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $ids = array_unique($this->option('id'));
        $apply = $this->option('apply');
        $remove = $this->option('remove-source');
        if ($school === false || ($apply && $remove) || (($apply || $remove) && $ids === [])
            || collect($ids)->contains(fn (string $id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
            $this->error('Provide a school ID and specific backup IDs for each write action.');

            return self::INVALID;
        }
        $backups = TeachingBackup::query()->where('school_id', $school)
            ->when($ids !== [], fn ($query) => $query->whereKey($ids));
        if ($ids !== [] && $backups->count() !== count($ids)) {
            $this->error('One or more backup IDs are outside the selected school or unavailable.');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($backups->lazyById(100) as $backup) {
            try {
                $status = match (true) {
                    $apply => $migration->migrate($backup) ? 'migrated with original retained' : 'already protected',
                    $remove => $migration->removeOriginal($backup) ? 'original removed after verification' : 'no retained source',
                    default => $migration->status($backup),
                };
                $this->line("Backup {$backup->id}, schoolyear {$backup->schoolyear_id}, {$status}.");
            } catch (Throwable) {
                $failed++;
                $this->error("Action failed for backup {$backup->id}. Review the stored backup.");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Import116SourceQuarantine;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('private:prune-import116-sources {--apply : Apply verified archive decisions} {--school= : Limit to this school ID} {--encrypt-only : Migrate legacy sources without purging any files}')]
#[Description('Inspect encryption and retention of private Import 116 sources and quarantine')]
class PruneImport116SourceQuarantineCommand extends Command
{
    public function handle(Import116SourceQuarantine $quarantine): int
    {
        $schoolOption = $this->option('school');
        $schoolId = $schoolOption === null ? null : filter_var($schoolOption, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($schoolId === false) {
            $this->error('Enter a positive school ID.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $encryptOnly = (bool) $this->option('encrypt-only');
        if ($encryptOnly && $schoolId === null) {
            $this->error('Specify --school for the encryption-only transition.');

            return self::INVALID;
        }
        $counts = [];
        $entries = function () use ($quarantine, $apply, $schoolId, $encryptOnly): iterable {
            yield from $quarantine->maintainActiveSources($apply, $schoolId, $encryptOnly);
            yield from $quarantine->maintain($apply, $schoolId, $encryptOnly);
        };
        foreach ($entries() as $entry) {
            $status = $entry['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $deadline = $entry['purge_after'] === null ? '-' : gmdate('Y-m-d H:i:s', $entry['purge_after']).' UTC';
            $this->line("School {$entry['school_id']} / year {$entry['schoolyear_id']} / run {$entry['run_id']} — {$status} — {$deadline}");
        }

        if ($apply && $counts !== []) {
            Log::log(isset($counts['review']) ? 'warning' : 'info', 'Import 116 source retention checked.', $counts);
        }
        $this->info($apply ? 'Retention run finished.' : 'Inspection finished.');

        return $apply && isset($counts['review']) ? self::FAILURE : self::SUCCESS;
    }
}

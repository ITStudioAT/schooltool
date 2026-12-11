<?php

namespace App\Console\Commands;

use App\Services\Import116SourceQuarantine;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('private:prune-import116-sources {--apply : Apply verified retention decisions} {--school= : Inspect or apply only for this school ID}')]
#[Description('Inspect retention for private Import 116 source quarantine')]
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
        $counts = [];
        foreach ($quarantine->maintain($apply, $schoolId) as $entry) {
            $status = $entry['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $deadline = $entry['purge_after'] === null ? '-' : gmdate('Y-m-d H:i:s', $entry['purge_after']).' UTC';
            $this->line("School {$entry['school_id']} / year {$entry['schoolyear_id']} / run {$entry['run_id']} — {$status} — {$deadline}");
        }

        if ($apply && $counts !== []) {
            Log::log(isset($counts['review']) ? 'warning' : 'info', 'Import 116 quarantine retention checked.', $counts);
        }
        $this->info($apply ? 'Retention run finished.' : 'Inspection finished.');

        return $apply && isset($counts['review']) ? self::FAILURE : self::SUCCESS;
    }
}

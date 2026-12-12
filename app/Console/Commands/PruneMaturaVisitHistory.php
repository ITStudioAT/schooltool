<?php

namespace App\Console\Commands;

use App\Models\MaturaSession;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('matura:prune-visit-history {--apply : Delete eligible visit records and their events}')]
#[Description('Apply retention to the visit history of closed Matura sessions')]
class PruneMaturaVisitHistory extends Command
{
    public function handle(): int
    {
        $days = filter_var(config('schooltool.matura_visit_history_retention_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('Matura visit history retention requires a positive number of days.');

            return self::INVALID;
        }

        if (! Schema::hasTable('matura_sessions')) {
            $this->info('Matura visit history tables are unavailable.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);
        $eligible = $this->eligibleSessions($cutoff);
        if (! $this->option('apply')) {
            $this->info('Eligible Matura sessions: '.$eligible->count());

            return self::SUCCESS;
        }

        $pruned = 0;
        foreach ($eligible->lazyById(100, column: 'id') as $candidate) {
            $pruned += DB::transaction(function () use ($candidate, $cutoff): int {
                $session = $this->eligibleSessions($cutoff)->whereKey($candidate->id)->lockForUpdate()->first();
                if ($session === null) {
                    return 0;
                }

                $session->events()->whereNotNull('matura_visit_id')->delete();

                return $session->visits()->delete();
            }, attempts: 3);
        }

        $this->info("Removed Matura visit records: {$pruned}");

        return self::SUCCESS;
    }

    /** @return Builder<MaturaSession> */
    private function eligibleSessions(CarbonInterface $cutoff): Builder
    {
        return MaturaSession::query()
            ->where('status', 'closed')
            ->where('exam_date', '<=', $cutoff->toDateString())
            ->where('updated_at', '<=', $cutoff)
            ->whereHas('visits')
            ->whereDoesntHave('visits', fn (Builder $visits): Builder => $visits
                ->whereNotIn('status', ['completed', 'cancelled', 'voided']));
    }
}

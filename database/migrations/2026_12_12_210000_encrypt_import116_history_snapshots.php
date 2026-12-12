<?php

use App\Casts\Import116HistorySnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('import116_run_changes')->select('id')->chunkById(100, function (Collection $changes): void {
            DB::transaction(function () use ($changes): void {
                $rows = DB::table('import116_run_changes')->whereIn('id', $changes->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get(['id', ...Import116HistorySnapshot::Columns]);

                foreach ($rows as $row) {
                    $updates = [];
                    foreach (Import116HistorySnapshot::Columns as $column) {
                        $value = $row->{$column};
                        if ($value !== null && ! Import116HistorySnapshot::isEncrypted($value)) {
                            $updates[$column] = Import116HistorySnapshot::encode(Import116HistorySnapshot::decode($value));
                        }
                    }

                    if ($updates !== []) {
                        DB::table('import116_run_changes')->where('id', $row->id)->update($updates);
                    }
                }
            }, attempts: 3);
        });
    }
};

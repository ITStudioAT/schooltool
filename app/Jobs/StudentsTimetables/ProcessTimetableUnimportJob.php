<?php

namespace App\Jobs\StudentsTimetables;

use App\Models\TimetableImport;
use App\Services\StudentsTimetables\QueuedImportAuthorization;
use App\Services\StudentsTimetables\TimetableImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessTimetableUnimportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 1200;

    private ?array $authorization = null;

    private string $previousStatus = 'completed';

    public function __construct(
        public int $timetableImportId,
        ?array $authorization = null,
        string $previousStatus = 'completed',
    ) {
        $this->authorization = $authorization;
        $this->previousStatus = $previousStatus;
        $this->onQueue('imports');
    }

    public function handle(TimetableImportService $service): void
    {
        $import = TimetableImport::find($this->timetableImportId);

        if (! $import || $import->import_status !== 'deleting') {
            return;
        }

        if (! QueuedImportAuthorization::allows($this->authorization, (int) $import->school_id)) {
            $import->update(['import_status' => $this->previousStatus, 'import_message' => 'Die Berechtigung für die Löschung ist abgelaufen.', 'finished_at' => now()]);

            return;
        }

        $service->unimport($import);
    }

    public function failed(Throwable $exception): void
    {
        TimetableImport::whereKey($this->timetableImportId)->update([
            'import_status' => 'failed',
            'import_error' => mb_substr($exception->getMessage(), 0, 1000),
            'import_message' => 'Import konnte nicht gelöscht werden.',
            'finished_at' => now(),
        ]);
    }
}

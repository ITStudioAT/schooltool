<?php

namespace App\Jobs\StudentsTimetables;

use App\Models\StudentTimetableRecognitionImport;
use App\Services\StudentsTimetables\QueuedImportAuthorization;
use App\Services\StudentsTimetables\RecognitionImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessRecognitionCsvImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    private ?array $authorization = null;

    public function __construct(
        public int $recognitionImportId,
        ?array $authorization = null,
    ) {
        $this->authorization = $authorization;
        $this->onQueue('imports');
    }

    public function handle(RecognitionImportService $service): void
    {
        $import = StudentTimetableRecognitionImport::find($this->recognitionImportId);

        if (! $import || ! in_array($import->import_status, ['pending', 'running'], true)) {
            return;
        }

        if (! QueuedImportAuthorization::allows($this->authorization, (int) $import->school_id)) {
            $import->update(['import_status' => 'failed', 'import_message' => 'Die Berechtigung für diesen Import ist abgelaufen.']);

            return;
        }

        $service->processImport($import);
    }

    public function failed(Throwable $exception): void
    {
        StudentTimetableRecognitionImport::whereKey($this->recognitionImportId)->update([
            'import_status' => 'failed',
            'import_message' => mb_substr($exception->getMessage(), 0, 1000),
        ]);
    }
}

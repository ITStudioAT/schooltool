<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\Teaching\Import116Resource;
use App\Models\Import116;
use App\Models\Import116Run;
use App\Models\Import116RunChange;
use App\Models\School;
use App\Models\User;
use App\Services\Import116SourceArchive;
use App\Services\Import116SourceQuarantine;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use App\Support\PrivateImportSourceFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class Import116Controller extends Controller
{
    public function loadClassStudents(Request $request)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'teacher', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'schoolclass' => 'nullable|string|max:255',
            'schoolclasses' => 'nullable|array',
            'schoolclasses.*' => 'string|max:255',
        ]);

        $schoolclass = $validated['schoolclass'] ?? null;
        $schoolclasses = $validated['schoolclasses'] ?? null;

        $managesImports = $auth_user->hasAnyRole(['admin', 'teaching_admin', 'studentstimetables_admin']);
        $studentsQuery = Import116::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->whereNotNull('class')
            ->where('class', '!=', '');

        if ($schoolclasses && count($schoolclasses) > 0) {
            $studentsQuery->whereIn('class', $schoolclasses);
        } elseif ($schoolclass) {
            $studentsQuery->where('class', $schoolclass);
        } elseif (! $managesImports) {
            return response()->json(['data' => [], 'classes' => []]);
        }

        if (! $managesImports) {
            $students = $studentsQuery->whereNotNull('exists_date')
                ->orderBy('class')->orderBy('last_name')->orderBy('first_name')
                ->get(['id', 'class', 'last_name', 'first_name', 'sex']);

            return response()->json([
                'data' => $students->map(fn (Import116 $student): array => $student->attributesToArray() + ['import116_id' => $student->id]),
                'classes' => $students->pluck('class')->unique()->values(),
            ]);
        }

        $students = $studentsQuery
            ->orderBy('class')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        $classes = Import116::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->whereNotNull('class')
            ->where('class', '!=', '')
            ->distinct()
            ->orderBy('class')
            ->pluck('class');

        return response()->json([
            'data' => Import116Resource::collection($students),
            'classes' => $classes,
        ]);
    }

    public function runs(Request $request)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureRunTrackingTables();

        $validated = $request->validate([
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        $historyLimit = (int) config('schooltool.import116_runs_history_limit', 10);
        $limit = min((int) ($validated['limit'] ?? $historyLimit), max(1, $historyLimit));

        $runs = Import116Run::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->orderByDesc('id')
            ->limit($limit)
            ->withCount('changes')->withMax('changes', 'updated_at')
            ->get();
        $canDelete = $auth_user->hasAnyRole(['admin', 'super_admin', 'teaching_admin', 'studentstimetables_admin']);
        $canDownload = $auth_user->hasAnyRole(['admin', 'super_admin']);

        $availableResetRuns = Import116Run::query()
            ->where('school_id', $auth_user->school_id)
            ->where('schoolyear_id', $auth_user->schoolyear_id)
            ->where('status', 'completed')
            ->whereNull('undone_at')
            ->count();

        return response()->json([
            'data' => $runs->map(fn (Import116Run $run): array => $this->serializeRun($run) + [
                'delete_preview' => $canDelete && $this->canDeleteHistory($run) ? $this->historyDeletePreview($auth_user, $run) : null,
                'source_download_allowed' => $canDownload,
            ])->values(),
            'meta' => [
                'history_limit' => $historyLimit,
                'reset_max_runs' => $this->resetMaxRuns(),
                'available_reset_runs' => (int) $availableResetRuns,
            ],
        ]);
    }

    public function runDetails(Request $request, Import116Run $import116_run)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureRunTrackingTables();
        $this->assertRunInCurrentSchoolyear($import116_run, (int) $auth_user->school_id, $auth_user->schoolyear_id);

        $changes = Import116RunChange::query()
            ->where('import116_run_id', $import116_run->id)
            ->orderBy('change_type')
            ->orderBy('student_code')
            ->get(['id', 'change_type', 'student_code', 'summary']);

        $grouped = [
            'inserted' => [],
            'updated' => [],
            'deleted' => [],
        ];

        foreach ($changes as $change) {
            $type = (string) $change->change_type;
            if (! array_key_exists($type, $grouped)) {
                $grouped[$type] = [];
            }
            $grouped[$type][] = $this->serializeRunChange($change);
        }

        return response()->json([
            'run' => $this->serializeRun($import116_run, true),
            'changes' => $grouped,
        ]);
    }

    public function downloadSource(
        Request $request,
        Import116Run $import116_run,
        ProfileSecurityConfirmation $security,
        UserService $accounts,
        Import116SourceArchive $archives,
    ): BinaryFileResponse {
        if (! $authUser = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureRunTrackingTables();
        $this->assertRunInCurrentSchoolyear($import116_run, (int) $authUser->school_id, $authUser->schoolyear_id);

        $sourcePath = $this->import116SourcePath($import116_run);
        if ($sourcePath === null) {
            abort(404, 'Die importierte Quelldatei ist nicht mehr verfügbar.');
        }

        $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::IMPORT116_SOURCE_DOWNLOAD, $import116_run->id, consume: true);
        $extension = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));
        $contentType = $extension === 'xls'
            ? 'application/vnd.ms-excel'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $plaintext = $archives->materialize($sourcePath);
        try {
            $response = response()->download(
                $plaintext,
                PrivateImportSourceFile::downloadName($this->displayImportSourceName($import116_run->source_path), '116', $extension),
                ['Content-Type' => $contentType],
            );
            $accounts->recordSecurityEvent($authUser, 'import116_source_download', $import116_run->id, [], [
                'schoolyear_id' => (int) $import116_run->schoolyear_id,
            ]);

            return $response->deleteFileAfterSend($plaintext !== $sourcePath);
        } catch (Throwable $exception) {
            if ($plaintext !== $sourcePath) {
                @unlink($plaintext);
            }
            throw $exception;
        }
    }

    public function previewResetRuns(Request $request): JsonResponse
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin']) ?: abort(403);
        $this->ensureRunTrackingTables();
        $data = DB::transaction(function () use ($request, $actor): array {
            $actor = $this->lockResetScope($actor);
            [$runs, , $preview] = $this->resetPlan($request, $actor);

            return ['preview' => $preview, 'runs' => $runs->map(fn (Import116Run $run): array => $this->serializeRun($run))];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function resetRuns(Request $request, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin']) ?: abort(403);
        $this->ensureRunTrackingTables();

        $result = DB::transaction(function () use ($request, $actor, $security, $accounts): array {
            $actor = $this->lockResetScope($actor);
            [$runs, $changes, $preview] = $this->resetPlan($request, $actor);
            $submitted = $request->validate(['preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/']])['preview'];
            abort_unless(hash_equals($preview, $submitted), 409, 'Die Importdaten wurden geändert. Rufen Sie die Vorschau erneut auf.');
            $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::IMPORT116_RESET,
                consume: true, context: ['preview' => $preview]);

            foreach ($runs as $run) {
                foreach ($changes->get($run->id, []) as $change) {
                    if ($change->before_snapshot === null) {
                        $this->rollbackInsertedStudent($change, $change->after_snapshot);
                    } else {
                        $this->restoreImport116Snapshot(array_replace($change->before_snapshot, [
                            'student_code' => $change->student_code,
                            'school_id' => $run->school_id,
                            'schoolyear_id' => $run->schoolyear_id,
                        ]));
                    }
                }

                $run->forceFill(['status' => 'undone', 'undone_at' => now(), 'undone_by_user_id' => $actor->id])->save();
                $accounts->recordSecurityEvent($actor, 'import116_run_reset', $run->id,
                    ['status' => 'completed', 'schoolyear_id' => $run->schoolyear_id], ['status' => 'undone']);
            }

            return [
                'requested_count' => $runs->count(),
                'reset_count' => $runs->count(),
                'runs' => $runs->map(fn (Import116Run $run): array => $this->serializeRun($run)),
            ];
        });

        return response()->json([
            'message' => $result['reset_count'] === 1
                ? '1 Import wurde zurückgesetzt.'
                : "{$result['reset_count']} Importe wurden zurückgesetzt.",
            'result' => $result,
        ]);
    }

    private function resetPlan(Request $request, User $actor): array
    {
        $validated = $request->validate([
            'count' => ['nullable', 'integer', 'min:1'],
            'target_import_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $targetImportId = isset($validated['target_import_id']) ? (int) $validated['target_import_id'] : null;
        $maxResetRuns = $this->resetMaxRuns();
        $scope = Import116Run::query()->where('school_id', $actor->school_id)->where('schoolyear_id', $actor->schoolyear_id);
        abort_if((clone $scope)->where('status', 'running')->where('started_at', '>=', now()->subMinutes(15))->exists(),
            409, 'Ein Schülerimport läuft. Warten Sie auf seinen Abschluss.');
        $activeRuns = $scope
            ->where('status', 'completed')
            ->whereNull('undone_at')
            ->orderByDesc('id')
            ->limit($maxResetRuns + 1)
            ->lockForUpdate()
            ->get();

        if ($activeRuns->isEmpty()) {
            abort(422, 'Es sind keine abgeschlossenen Importe zum Zurücksetzen vorhanden.');
        }

        if ($targetImportId) {
            $targetIndex = $activeRuns->search(fn (Import116Run $run) => (int) $run->id === $targetImportId);
            if ($targetIndex === false) {
                abort(422, 'Der ausgewählte Import kann nicht zurückgesetzt werden.');
            }
            $requestedCount = (int) $targetIndex + 1;
        } else {
            $requestedCount = (int) ($validated['count'] ?? 0);
        }

        if ($requestedCount <= 0) {
            abort(422, 'Bitte einen Import auswählen oder eine Anzahl angeben.');
        }

        if ($requestedCount > $maxResetRuns) {
            abort(422, "Es dürfen maximal {$maxResetRuns} Importe gleichzeitig zurückgesetzt werden.");
        }

        $runs = $activeRuns->take($requestedCount)->values();
        if ($runs->count() < $requestedCount) {
            abort(422, 'Es sind nicht genügend abgeschlossene Importe zum Zurücksetzen vorhanden.');
        }

        $changes = Import116RunChange::query()->whereIn('import116_run_id', $runs->modelKeys())
            ->orderByDesc('id')->lockForUpdate()->get();
        $records = Import116::query()->where('school_id', $actor->school_id)->where('schoolyear_id', $actor->schoolyear_id)
            ->whereIn('student_code', $changes->pluck('student_code')->unique())->orderBy('id')->lockForUpdate()->get();
        $restoreUserIds = $changes->map(fn (Import116RunChange $change) => $change->before_snapshot['user_id'] ?? null)->filter()->unique();
        $linkedUsers = User::query()->where('school_id', $actor->school_id)
            ->where(fn ($query) => $query->whereIn('import116_id', $records->modelKeys())->orWhereIn('id', $restoreUserIds))
            ->orderBy('id')->lockForUpdate()->get(['id', 'import116_id']);
        $byRun = $changes->groupBy('import116_run_id');
        $this->assertResetSnapshots($actor, $runs, $byRun, $records, $linkedUsers->keyBy('id'));
        $preview = hash_hmac('sha256', json_encode([
            $actor->id, $actor->school_id, $actor->schoolyear_id,
            $runs->modelKeys(), $changes->toArray(), $records->toArray(), $linkedUsers->toArray(),
        ], JSON_THROW_ON_ERROR), Crypt::getKey());

        return [$runs, $byRun, $preview];
    }

    private function lockResetScope(User $actor): User
    {
        School::query()->lockForUpdate()->findOrFail($actor->school_id);
        $lockedActor = User::query()->where('school_id', $actor->school_id)->lockForUpdate()->find($actor->id);
        abort_unless($lockedActor && ! $lockedActor->isExplicitlyInactive()
            && $lockedActor->hasAnyRole(['admin', 'super_admin', 'teaching_admin', 'studentstimetables_admin']), 403);

        return $lockedActor;
    }

    private function assertResetSnapshots(User $actor, Collection $runs, Collection $byRun, Collection $records, Collection $linkedUsers): void
    {
        $rows = $records->keyBy('student_code');
        $expectedState = $rows->map(fn (Import116 $record): array => $record->getRawOriginal())->all();
        foreach ($runs as $run) {
            foreach ($byRun->get($run->id, []) as $change) {
                $code = $change->student_code;
                $before = $change->before_snapshot;
                $after = $change->after_snapshot;
                abort_if(blank($code) || (int) $change->school_id !== (int) $actor->school_id
                    || (int) $change->schoolyear_id !== (int) $actor->schoolyear_id, 409, 'Das Importprotokoll passt nicht zum aktuellen Schuljahr.');
                foreach ([$before, $after] as $snapshot) {
                    if ($snapshot !== null) {
                        abort_if(($snapshot['student_code'] ?? $code) !== $code
                            || (int) ($snapshot['school_id'] ?? $actor->school_id) !== (int) $actor->school_id
                            || (int) ($snapshot['schoolyear_id'] ?? $actor->schoolyear_id) !== (int) $actor->schoolyear_id,
                            409, 'Das Importprotokoll enthält Daten außerhalb der Auswahl.');
                    }
                }

                $current = $expectedState[$code] ?? null;
                abort_unless($this->matchesResetSnapshot($current, $after), 409, 'Betroffene Schülerdaten wurden seit dem Import geändert.');
                $row = $rows->get($code);
                if (! empty($before['user_id'])) {
                    $user = $linkedUsers->get($before['user_id']);
                    abort_unless($user && ($user->import116_id === null || (int) $user->import116_id === $row?->id),
                        409, 'Die Zuordnung eines betroffenen Kontos wurde geändert.');
                }
                if ($before === null && $row) {
                    $this->assertNoResetReferences($row, $code, $after);
                }
                $expectedState[$code] = $before;
            }
        }
    }

    private function matchesResetSnapshot(?array $current, ?array $after): bool
    {
        if ($current === null || $after === null) {
            return $current === $after;
        }

        foreach (array_diff_key($after, array_flip(['id', 'import_date', 'exists_date', 'import_user_id'])) as $field => $expected) {
            $actual = $current[$field] ?? null;
            if ($field === 'birth_date' && $actual !== null) {
                $actual = substr((string) $actual, 0, 10);
            }
            if ($actual !== $expected && ($actual === null || $expected === null || (string) $actual !== (string) $expected)) {
                return false;
            }
        }

        return true;
    }

    public function destroyRun(Request $request, Import116Run $import116_run, ProfileSecurityConfirmation $security, UserService $accounts, Import116SourceQuarantine $sources): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureRunTrackingTables();
        $importId = (int) $import116_run->id;
        $source = [];
        $restoreScope = [];
        try {
            DB::transaction(function () use ($request, $auth_user, $importId, $security, $accounts, $sources, &$source, &$restoreScope): void {
                $actor = $this->lockResetScope($auth_user);
                $run = Import116Run::query()->withCount('changes')->withMax('changes', 'updated_at')->lockForUpdate()->findOrFail($importId);
                $this->assertRunInCurrentSchoolyear($run, (int) $actor->school_id, $actor->schoolyear_id);
                abort_unless($this->canDeleteHistory($run), 409, 'Dieser Import läuft noch.');
                $preview = $request->validate(['preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/']])['preview'];
                abort_unless(hash_equals($this->historyDeletePreview($actor, $run), $preview), 409,
                    'Das Importprotokoll wurde geändert. Laden Sie die Übersicht erneut.');
                $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::IMPORT116_HISTORY_DELETE,
                    $run->id, consume: true, context: ['preview' => $preview]);

                $restoreScope = [(int) $run->school_id, (int) $run->schoolyear_id, $run->id];
                $source = $sources->retainAfterHistoryDeletion($run);
                $accounts->recordSecurityEvent($actor, 'import116_history_deleted', $run->id,
                    ['schoolyear_id' => $run->schoolyear_id, 'status' => $run->status, 'changes' => (int) $run->changes_count],
                    ['deleted' => true, 'source' => $source]);
                abort_unless($run->delete(), 409, 'Das Importprotokoll konnte nicht gelöscht werden.');
            });
        } catch (Throwable $exception) {
            if (($source['state'] ?? null) === 'quarantined') {
                rescue(fn () => $sources->restore(...$restoreScope));
            }

            throw $exception;
        }

        return response()->json([
            'message' => "Import #{$importId} wurde gelöscht.",
            'source_status' => $source['state'],
        ], 200);
    }

    private function canDeleteHistory(Import116Run $run): bool
    {
        return $run->status !== 'running' || $run->started_at?->lt(now()->subMinutes(15));
    }

    private function historyDeletePreview(User $actor, Import116Run $run): string
    {
        return hash_hmac('sha256', json_encode([
            'delete-import116-history', $actor->id, $actor->school_id, $actor->schoolyear_id, $run->getRawOriginal(),
        ], JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    private function ensureRunTrackingTables(): void
    {
        if (! Schema::hasTable('import116_runs') || ! Schema::hasTable('import116_run_changes')) {
            abort(409, 'Import-Protokolle sind noch nicht verfügbar. Bitte Migration ausführen.');
        }
    }

    private function resetMaxRuns(): int
    {
        return max(1, (int) config('schooltool.import116_reset_max_runs', 3));
    }

    private function assertRunInCurrentSchoolyear(Import116Run $run, int $schoolId, ?int $schoolyearId): void
    {
        if ((int) $run->school_id !== $schoolId || (int) ($run->schoolyear_id ?? 0) !== (int) ($schoolyearId ?? 0)) {
            abort(404, 'Import nicht gefunden.');
        }
    }

    private function serializeRun(Import116Run $run, bool $withSummary = false): array
    {
        $counts = is_array($run->counts) ? $run->counts : [];
        $summary = is_array($run->report_summary) ? $run->report_summary : [];

        $payload = [
            'id' => (int) $run->id,
            'user_id' => $run->user_id ? (int) $run->user_id : null,
            'status' => (string) $run->status,
            'started_at' => optional($run->started_at)->toISOString(),
            'finished_at' => optional($run->finished_at)->toISOString(),
            'undone_at' => optional($run->undone_at)->toISOString(),
            'source_name' => $this->displayImportSourceName($run->source_path),
            'source_available' => $this->import116SourcePath($run) !== null,
            'counts' => [
                'inserted' => (int) ($counts['inserted'] ?? 0),
                'updated' => (int) ($counts['updated'] ?? 0),
                'deleted' => (int) ($counts['deleted'] ?? 0),
                'unchanged' => (int) ($counts['unchanged'] ?? 0),
                'changes_total' => (int) ($counts['changes_total'] ?? 0),
                'processed_rows' => (int) ($counts['processed_rows'] ?? 0),
                'seen_students' => (int) ($counts['seen_students'] ?? 0),
                'warning_rows' => (int) ($counts['warning_rows'] ?? 0),
            ],
            'error_message' => $run->error_message,
        ];

        if ($withSummary) {
            $payload['report_summary'] = $summary;
        } else {
            $payload['report_summary_preview'] = [
                'inserted' => array_slice(is_array($summary['inserted'] ?? null) ? $summary['inserted'] : [], 0, 5),
                'updated' => array_slice(is_array($summary['updated'] ?? null) ? $summary['updated'] : [], 0, 5),
                'deleted' => array_slice(is_array($summary['deleted'] ?? null) ? $summary['deleted'] : [], 0, 5),
                'warnings' => array_slice(is_array($summary['warnings'] ?? null) ? $summary['warnings'] : [], 0, 10),
            ];
        }

        return $payload;
    }

    private function displayImportSourceName(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($value));
        $basename = basename($normalized);

        $displayName = preg_replace('/^(?:[0-9A-Z]{26}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})--/i', '', $basename);

        return $displayName !== '' ? $displayName : $normalized;
    }

    private function import116SourcePath(Import116Run $run): ?string
    {
        return PrivateImportSourceFile::resolve(
            $run->source_path,
            "app/private/{$run->school_id}/import116-sources/{$run->schoolyear_id}",
        );
    }

    private function serializeRunChange(Import116RunChange $change): array
    {
        $summary = is_array($change->summary) ? $change->summary : [];

        return [
            'id' => (int) $change->id,
            'change_type' => (string) $change->change_type,
            'student_code' => (string) $change->student_code,
            'class' => $summary['class'] ?? null,
            'name' => $summary['name'] ?? '',
            'changed_fields' => array_values(array_filter((array) ($summary['changed_fields'] ?? []))),
        ];
    }

    private function rollbackInsertedStudent(Import116RunChange $change, ?array $afterSnapshot): void
    {
        $studentCode = trim((string) ($change->student_code ?? ($afterSnapshot['student_code'] ?? '')));
        if ($studentCode === '') {
            return;
        }

        $row = Import116::query()
            ->where('school_id', $change->school_id)
            ->where('schoolyear_id', $change->schoolyear_id)
            ->where('student_code', $studentCode)
            ->first();

        if (! $row) {
            return;
        }

        $this->assertNoResetReferences($row, $studentCode, $afterSnapshot);
        DB::table('users')->where('school_id', $change->school_id)->where('import116_id', $row->id)->update(['import116_id' => null]);
        $row->delete();
    }

    private function assertNoResetReferences(Import116 $row, string $studentCode, ?array $afterSnapshot): void
    {
        if (Schema::hasTable('teaching_course_students')
            && DB::table('teaching_course_students')
                ->where('import116_id', $row->id)
                ->whereNull('deleted_at')
                ->lockForUpdate()->value('id') !== null) {
            $label = trim(((string) ($afterSnapshot['last_name'] ?? '')).' '.((string) ($afterSnapshot['first_name'] ?? '')));
            abort(409, "Import kann nicht zurückgesetzt werden: Schüler {$label} ({$studentCode}) wird noch in Kursen verwendet.");
        }

        foreach (['matura_students' => ['matura_sessions', 'matura_session_id'],
            'matura_additional_students' => ['matura_additional_classes', 'matura_additional_class_id']] as $table => [$scope, $foreignKey]) {
            abort_if(Schema::hasTable($table) && Schema::hasTable($scope)
                && DB::table($table)->join($scope, "$scope.id", '=', "$table.$foreignKey")
                    ->where("$scope.school_id", $row->school_id)->where("$scope.schoolyear_id", $row->schoolyear_id)
                    ->where("$table.import116_id", $row->id)->lockForUpdate()->value("$table.id") !== null,
                409, 'Import kann nicht zurückgesetzt werden: Eine betroffene Person ist der Matura zugeordnet.');
        }

        abort_if(Schema::hasTable('restaurant_menu_plan_bookings')
            && DB::table('restaurant_menu_plan_bookings')->where('school_id', $row->school_id)
                ->where(fn ($query) => $query->where('import116_id', $row->id)
                    ->orWhereJsonContains('metadata->recipients', [['import116_id' => $row->id]])
                    ->orWhereJsonContains('metadata->recipients', [['import116_id' => (string) $row->id]]))
                ->lockForUpdate()->value('id') !== null,
            409, 'Import kann nicht zurückgesetzt werden: Eine betroffene Person ist mit einer Restaurantbuchung verknüpft.');
    }

    private function restoreImport116Snapshot(array $snapshot): void
    {
        $studentCode = trim((string) ($snapshot['student_code'] ?? ''));
        $schoolId = isset($snapshot['school_id']) ? (int) $snapshot['school_id'] : 0;
        if ($studentCode === '' || $schoolId <= 0) {
            return;
        }

        $payload = [
            'school_id' => $schoolId,
            'schoolyear_id' => isset($snapshot['schoolyear_id']) && $snapshot['schoolyear_id'] !== null ? (int) $snapshot['schoolyear_id'] : null,
            'class' => (string) ($snapshot['class'] ?? ''),
            'school_level' => $snapshot['school_level'] ?? null,
            'attendance_year' => $snapshot['attendance_year'] ?? null,
            'religion' => $snapshot['religion'] ?? null,
            'student_code' => $studentCode,
            'last_name' => (string) ($snapshot['last_name'] ?? ''),
            'first_name' => (string) ($snapshot['first_name'] ?? ''),
            'email' => $snapshot['email'] ?? null,
            'phone_1' => $snapshot['phone_1'] ?? null,
            'phone_2' => $snapshot['phone_2'] ?? null,
            'sex' => $snapshot['sex'] ?? null,
            'birth_date' => $snapshot['birth_date'] ?? null,
            'mother_name' => $snapshot['mother_name'] ?? null,
            'mother_email' => $snapshot['mother_email'] ?? null,
            'mother_phone_1' => $snapshot['mother_phone_1'] ?? null,
            'mother_phone_2' => $snapshot['mother_phone_2'] ?? null,
            'father_name' => $snapshot['father_name'] ?? null,
            'father_email' => $snapshot['father_email'] ?? null,
            'father_phone_1' => $snapshot['father_phone_1'] ?? null,
            'father_phone_2' => $snapshot['father_phone_2'] ?? null,
            'import_date' => $snapshot['import_date'] ?? now(),
            'exists_date' => $snapshot['exists_date'] ?? null,
            'import_user_id' => isset($snapshot['import_user_id']) && $snapshot['import_user_id'] !== null ? (int) $snapshot['import_user_id'] : null,
            'user_id' => isset($snapshot['user_id']) && $snapshot['user_id'] !== null ? (int) $snapshot['user_id'] : null,
        ];

        $row = Import116::query()->updateOrCreate(
            [
                'school_id' => $schoolId,
                'schoolyear_id' => isset($snapshot['schoolyear_id']) && $snapshot['schoolyear_id'] !== null ? (int) $snapshot['schoolyear_id'] : null,
                'student_code' => $studentCode,
            ],
            $payload
        );

        DB::table('users')->where('school_id', $schoolId)->where('import116_id', $row->id)
            ->when($payload['user_id'], fn ($query, int $userId) => $query->where('id', '!=', $userId))
            ->update(['import116_id' => null]);

        if ($payload['user_id']) {
            DB::table('users')
                ->where('id', $payload['user_id'])
                ->where('school_id', $schoolId)
                ->update(['import116_id' => $row->id]);
        }
    }
}

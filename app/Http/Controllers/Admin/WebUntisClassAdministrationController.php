<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AbsenceCorrespondence;
use App\Models\AbsenceCorrespondenceAttachment;
use App\Models\Import116;
use App\Models\Schoolyear;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Services\AbsenceEvidenceReview;
use App\Services\AccessScopeService;
use App\Services\LocalAbsenceWorkflow;
use App\Services\WebUntisAbsenceReasons;
use App\Services\WebUntisClassAdministration;
use App\Services\WebUntisInbox;
use App\Services\WebUntisOpenAbsenceImport;
use App\Support\LocalAbsenceStartDate;
use App\Support\LocalDevelopmentRequest;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WebUntisClassAdministrationController extends Controller
{
    public function __construct(
        private WebUntisClassAdministration $administration,
        private WebUntisAbsenceReasons $reasons,
    ) {}

    public function index(Request $request, WebUntisInbox $inbox, AbsenceEvidenceReview $evidence): JsonResponse
    {
        $user = $this->user($request);
        $headClasses = $this->administration->headClasses($user);
        $year = $this->administration->schoolyear($user);
        $teachingClasses = $this->administration->teachingClasses($user);
        $contactClasses = array_values(array_unique([...$headClasses, ...$teachingClasses]));
        $className = $request->query('class_name', $headClasses[0]);
        abort_unless(is_string($className) && in_array($className, $contactClasses, true), 404);

        $students = $this->administration->roster($user)->where('class', $className)
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'mother_name', 'mother_email', 'father_name', 'father_email'])
            ->map(fn (Import116 $student): array => $this->studentData($student));

        $ownHeadClass = in_array($className, $headClasses, true);
        $absences = $ownHeadClass
            ? WebUntisAbsence::query()->where($this->administration->schoolScope($user))->where('class_name', $className)
                ->orderByDesc('absence_date')->orderBy('starts_at')->orderBy('student_name')->orderBy('id')->get()
                ->map(fn (WebUntisAbsence $absence): array => $this->absenceData($absence))->all()
            : [];
        $schoolUrl = $this->administration->schoolUrl($user);
        $latestInbox = $schoolUrl === null ? null : $inbox->latest($user, $schoolUrl);
        $overviewAbsences = WebUntisAbsence::query()->where($this->administration->schoolScope($user))
            ->whereIn('class_name', $headClasses)
            ->where(fn ($query) => $query->whereNull('webuntis_open')->orWhere('webuntis_open', true)
                ->orWhereIn('status', ['excused', 'unexcused']))
            ->orderByDesc('absence_date')->orderBy('starts_at')->orderBy('id')->get();
        $reviews = $evidence->check($user, $overviewAbsences, $headClasses, $this->hasOutlookAccess($user) && ! app(ImpersonateManager::class)->isImpersonating());
        $overviewRows = $overviewAbsences->map(fn (WebUntisAbsence $absence): array => [
            ...$this->absenceData($absence),
            'evidence_review' => $reviews[$absence->id] ?? null,
            'review_status' => $absence->status === 'open'
                ? (($reviews[$absence->id]['coverage'] ?? null) === 'full' ? 'excused' : 'unclear')
                : $absence->status,
        ]);

        return $this->privateJson([
            'schoolyear' => ['name' => $year->name, 'from' => $year->from, 'until' => $year->until],
            'head_classes' => $headClasses,
            'contact_classes' => $contactClasses,
            'can_import' => LocalDevelopmentRequest::isLoopbackPhpServer($request),
            'can_queue_import' => $this->canQueueImport($request, $user),
            'last_download_at' => app(LocalAbsenceStartDate::class)->lastDownload($user),
            'review_date' => app(LocalAbsenceStartDate::class)->reviewDate($user),
            'class_name' => $className,
            'students' => $students->all(),
            'absences' => $absences,
            'webuntis_reasons' => $this->reasons->forSchool($user, $schoolUrl),
            'current_absences' => $overviewRows->filter(fn (array $absence): bool => $absence['webuntis_open'] !== false)->values()->all(),
            'completed_absences' => $overviewRows->filter(fn (array $absence): bool => in_array($absence['review_status'], ['excused', 'unexcused'], true))->values()->all(),
            'inbox' => $ownHeadClass ? $latestInbox : null,
            'inbox_status' => $latestInbox === null ? null : array_intersect_key($latestInbox, array_flip(['checked_at', 'since', 'next_since'])),
            'archived_messages' => $schoolUrl === null ? [] : $inbox->archivedMessages($user, $schoolUrl, $headClasses),
        ]);
    }

    public function evidenceAttachment(Request $request, AbsenceCorrespondence $message, AbsenceCorrespondenceAttachment $attachment): Response
    {
        $user = $this->user($request);
        $classes = $this->administration->headClasses($user);
        abort_unless(! app(ImpersonateManager::class)->isImpersonating()
            && (int) $message->user_id === (int) $user->id
            && (int) $message->school_id === (int) $user->school_id
            && (int) $message->schoolyear_id === (int) $user->schoolyear_id
            && (int) $attachment->correspondence_id === (int) $message->id
            && $attachment->available, 404);
        abort_unless(match ($message->source) {
            AbsenceCorrespondence::WEBUNTIS => in_array($message->class_name, $classes, true),
            AbsenceCorrespondence::OUTLOOK => $this->hasOutlookAccess($user),
            default => false,
        }, 404);

        $binary = base64_decode($attachment->content ?? '', true);
        abort_if($binary === false || $attachment->content === null, 404);
        $name = trim(preg_replace('/[\/\\\\\p{C}%]+/u', '_', $attachment->name) ?? '') ?: 'Anhang';
        $response = response($binary, headers: [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
            Str::ascii($name) ?: 'Anhang',
        ));

        return $response;
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($this->administration->isClassHead($user), 403);
        $validated = $request->validate([
            ...$this->absenceRules(),
            'student_id' => ['required', 'integer', 'min:1'],
            'request_id' => ['required', 'uuid'],
        ]);

        $absence = DB::transaction(function () use ($user, $validated): WebUntisAbsence {
            $year = $this->administration->schoolyear($user, lock: true);
            $student = $this->administration->roster($user)
                ->whereIn('class', $this->administration->headClasses($user))
                ->findOrFail($validated['student_id']);
            $attributes = $this->absenceAttributes($validated, $year);
            $absence = WebUntisAbsence::query()->firstOrCreate([
                ...$this->administration->schoolScope($user),
                'created_by' => $user->id,
                'request_id' => $validated['request_id'],
            ], [
                ...$attributes,
                'class_name' => $student->class,
                'student_code' => $student->student_code,
                'student_name' => trim($student->first_name.' '.$student->last_name),
                'updated_by' => $user->id,
            ]);
            abort_unless($absence->class_name === $student->class && $absence->student_code === $student->student_code, 409);

            return $absence;
        });

        return $this->privateJson(['absence' => $this->absenceData($absence)], $absence->wasRecentlyCreated ? 201 : 200);
    }

    public function importOpen(Request $request, WebUntisOpenAbsenceImport $import, LocalAbsenceWorkflow $workflow): JsonResponse|StreamedResponse
    {
        abort_unless(LocalDevelopmentRequest::isLoopbackPhpServer($request), 404);
        $user = $this->user($request);
        $ciphertext = ['required', 'string', 'size:344', 'regex:/\A[A-Za-z0-9+\/]{342}==\z/'];
        $validated = $request->validate([
            'class_name' => ['required', 'string', 'max:255'],
            'queued' => ['sometimes', 'boolean'],
            'all_classes' => ['sometimes', 'boolean'],
            'download_started' => ['sometimes', 'boolean'],
            'apply_decisions' => ['sometimes', 'boolean'],
            'login' => ['sometimes', 'array:id,encryptedUsername,encryptedPassword'],
            'login.id' => ['required_with:login', 'uuid'],
            'login.encryptedUsername' => ['required_with:login', 'array', 'list', 'min:1', 'max:13'],
            'login.encryptedUsername.*' => $ciphertext,
            'login.encryptedPassword' => ['required_with:login', 'array', 'list', 'min:1', 'max:13'],
            'login.encryptedPassword.*' => $ciphertext,
        ]);
        if (array_key_exists('login', $validated) && $validated['login'] === []) {
            throw ValidationException::withMessages(['login' => 'Die WebUntis-Anmeldung ist unvollständig.']);
        }

        $className = $validated['class_name'];
        abort_unless(in_array($className, $this->administration->headClasses($user), true), 403);
        $login = $validated['login'] ?? null;
        $queued = $validated['queued'] ?? false;
        $applyDecisions = $validated['apply_decisions'] ?? false;
        abort_if(($queued || $applyDecisions) && ! $this->canQueueImport($request, $user), 403);
        $classes = $queued && ($validated['all_classes'] ?? false) ? $this->administration->headClasses($user) : [$className];
        $includeOutlook = $queued && $this->hasOutlookAccess($user);
        $lastDownload = ! $applyDecisions && ($validated['download_started'] ?? false)
            ? app(LocalAbsenceStartDate::class)->recordDownload($user) : null;
        $run = static function (?\Closure $progress = null) use ($applyDecisions, $queued, $workflow, $import, $user, $className, $login, $classes, $includeOutlook, $lastDownload): array {
            if ($applyDecisions) {
                abort_if(in_array($workflow->status($user)['stage'] ?? null, ['queued', 'webuntis', 'outlook'], true), 409, 'Der Download läuft noch.');

                return $import->applyDecisions($user, $login, $progress);
            }
            $result = $queued
                ? $workflow->start($user, $className, $login, $progress, $classes, $includeOutlook)
                : $import->run($user, $className, $login, $progress);

            return $lastDownload === null ? $result : [...$result, 'last_download_at' => $lastDownload];
        };
        if (! in_array('application/x-ndjson', $request->getAcceptableContentTypes(), true)) {
            return $this->privateJson($run());
        }

        return response()->stream(function () use ($request, $run): void {
            $previous = ignore_user_abort(true);
            $emit = static function (string $type, array $data): void {
                echo json_encode(['type' => $type, 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                if (! app()->runningUnitTests()) {
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }
            };

            try {
                $result = $run(static fn (string $step) => $emit('progress', ['step' => $step]));
                $emit('result', $result);
            } catch (Throwable $exception) {
                $handler = app(ExceptionHandler::class);
                $handler->report($exception);
                $response = $handler->render($request, $exception);
                $message = $response instanceof JsonResponse && $response->getStatusCode() < 500
                    ? $response->getData(true)['message'] ?? null
                    : null;
                if ($exception instanceof HttpExceptionInterface && $exception->getMessage() !== '') {
                    $message = $exception->getMessage();
                }
                $emit('error', ['message' => $message ?: 'Die offenen Fehlzeiten konnten nicht aus WebUntis geladen werden.']);
            } finally {
                ignore_user_abort((bool) $previous);
            }
        }, headers: [
            'Content-Type' => 'application/x-ndjson',
            'Cache-Control' => 'private, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function workflowStatus(Request $request, LocalAbsenceWorkflow $workflow): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($this->canQueueImport($request, $user) && $this->administration->isClassHead($user), 403);
        $state = $workflow->status($user);
        abort_if($state !== null && array_diff($state['classes'] ?? [$state['class_name']], $this->administration->headClasses($user)) !== [], 403);
        if ($state !== null) {
            unset($state['mailboxes']);
        }

        return $this->privateJson(['workflow' => $state]);
    }

    private function canQueueImport(Request $request, User $user): bool
    {
        return (app()->isLocal() || (PHP_SAPI === 'cli' && app()->runningUnitTests()))
            && LocalDevelopmentRequest::isLoopbackPhpServer($request)
            && ! app(ImpersonateManager::class)->isImpersonating() && $this->administration->isClassHead($user);
    }

    private function hasOutlookAccess(User $user): bool
    {
        return PHP_OS_FAMILY === 'Windows' && $user->hasAnyRole(app(AccessScopeService::class)->roleNamesForScope('admin_or_super_admin_access'));
    }

    public function update(Request $request, int $absence, WebUntisOpenAbsenceImport $import): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($this->administration->isClassHead($user), 403);
        $record = $import->decisionLock($user)->get(fn () => $this->updateAbsence($request, $user, $absence));
        abort_unless($record instanceof WebUntisAbsence, 409, 'Die Abwesenheiten werden bereits aktualisiert.');

        return $this->privateJson(['absence' => $this->absenceData($record)]);
    }

    private function updateAbsence(Request $request, User $user, int $absence): WebUntisAbsence
    {
        return DB::transaction(function () use ($request, $user, $absence): WebUntisAbsence {
            $year = $this->administration->schoolyear($user, lock: true);
            $record = WebUntisAbsence::query()->where($this->administration->schoolScope($user))
                ->whereIn('class_name', $this->administration->headClasses($user))->lockForUpdate()->findOrFail($absence);
            $rules = $this->absenceRules();
            if ($record->webuntis_key !== null) {
                $rules = array_intersect_key($rules, array_flip(['status', 'note']));
            }
            $reasonOptions = collect($this->reasons->forSchool($user, $this->administration->schoolUrl($user)))->keyBy('id');
            $validated = $request->validate([
                ...$rules,
                'version' => ['required', 'integer', 'min:1'],
                'webuntis_reason_id' => ['sometimes', 'required', 'prohibited_if:status,open', 'string', Rule::in($reasonOptions->keys()->all())],
            ], ['webuntis_reason_id.*' => 'Wähle einen verfügbaren WebUntis-Grund.']);
            abort_unless($record->version === (int) $validated['version'], 409, 'Die Fehlzeit wurde inzwischen geändert.');

            $statusChanged = $validated['status'] !== $record->status;
            $reason = $reasonOptions->get($validated['webuntis_reason_id'] ?? '');
            $record->update([
                ...($record->webuntis_key === null ? $this->absenceAttributes($validated, $year) : [
                    'status' => $validated['status'],
                    'note' => $validated['note'] ?? null,
                ]),
                'webuntis_reason' => $reason ?? ($statusChanged ? null : $record->webuntis_reason),
                'decided_at' => $validated['status'] === 'open' ? null : (
                    $statusChanged || $reason !== null ? now() : $record->decided_at
                ),
                'updated_by' => $user->id,
                'version' => $record->version + 1,
            ]);

            return $record;
        });

    }

    public function destroy(Request $request, int $absence): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($this->administration->isClassHead($user), 403);
        $validated = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        DB::transaction(function () use ($user, $absence, $validated): void {
            $this->administration->schoolyear($user, lock: true);
            $record = WebUntisAbsence::query()->where($this->administration->schoolScope($user))
                ->whereIn('class_name', $this->administration->headClasses($user))
                ->whereNull('webuntis_key')->lockForUpdate()->findOrFail($absence);
            abort_unless($record->version === (int) $validated['version'], 409, 'Die Fehlzeit wurde inzwischen geändert.');
            $record->delete();
        });

        return $this->privateJson(['deleted' => true]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function absenceRules(): array
    {
        return [
            'absence_date' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['nullable', 'required_with:ends_at', 'date_format:H:i'],
            'ends_at' => ['nullable', 'required_with:starts_at', 'date_format:H:i', 'after:starts_at'],
            'status' => ['required', Rule::in(WebUntisAbsence::STATUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function absenceAttributes(array $validated, Schoolyear $year): array
    {
        $date = $validated['absence_date'];
        if (($year->from && $date < substr($year->from, 0, 10)) || ($year->until && $date > substr($year->until, 0, 10))) {
            throw ValidationException::withMessages(['absence_date' => 'Das Datum muss im ausgewählten Schuljahr liegen.']);
        }

        return [
            'absence_date' => $date,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'status' => $validated['status'],
            'note' => $validated['note'] ?? null,
        ];
    }

    private function studentData(Import116 $student): array
    {
        $contacts = [];
        foreach (['Mutter' => [$student->mother_name, $student->mother_email], 'Vater' => [$student->father_name, $student->father_email]] as $role => [$name, $email]) {
            $name = trim((string) $name);
            $email = trim((string) $email);
            if ($name !== '' || $email !== '') {
                $contacts[] = ['role' => $role, 'name' => $name ?: null, 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ?: null];
            }
        }

        return ['id' => $student->id, 'name' => trim($student->first_name.' '.$student->last_name), 'contacts' => $contacts];
    }

    private function absenceData(WebUntisAbsence $absence): array
    {
        $synced = $absence->webuntis_synced_version === $absence->version;

        return [
            'id' => $absence->id,
            'class_name' => $absence->class_name,
            'student_name' => $absence->student_name,
            'absence_date' => $absence->absence_date->format('Y-m-d'),
            'ends_on' => $absence->ends_on?->format('Y-m-d'),
            'starts_at' => $absence->starts_at === null ? null : substr($absence->starts_at, 0, 5),
            'ends_at' => $absence->ends_at === null ? null : substr($absence->ends_at, 0, 5),
            'status' => $absence->status,
            'note' => $absence->note,
            'version' => $absence->version,
            'webuntis_open' => $absence->webuntis_open,
            'webuntis_reason' => $absence->webuntis_reason,
            'decided_at' => $absence->decided_at?->toIso8601String(),
            'webuntis_synced' => $synced,
            'webuntis_imported_at' => $absence->webuntis_key === null ? null : $absence->created_at?->toIso8601String(),
            'webuntis_status' => $absence->webuntis_status ?? ($absence->webuntis_open === true ? 'open' : ($synced ? $absence->status : null)),
            'webuntis_parent_notification' => $absence->webuntis_parent_notification,
        ];
    }

    private function privateJson(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}

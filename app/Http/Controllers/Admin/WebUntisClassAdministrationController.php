<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Import116;
use App\Models\Schoolyear;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Services\WebUntisClassAdministration;
use App\Services\WebUntisInbox;
use App\Services\WebUntisOpenAbsenceImport;
use App\Support\LocalDevelopmentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebUntisClassAdministrationController extends Controller
{
    public function __construct(private WebUntisClassAdministration $administration) {}

    public function index(Request $request, WebUntisInbox $inbox): JsonResponse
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
        $schoolUrl = $ownHeadClass ? $this->administration->schoolUrl($user) : null;

        return $this->privateJson([
            'schoolyear' => ['name' => $year->name, 'from' => $year->from, 'until' => $year->until],
            'head_classes' => $headClasses,
            'contact_classes' => $contactClasses,
            'can_import' => LocalDevelopmentRequest::isLoopbackPhpServer($request),
            'class_name' => $className,
            'students' => $students->all(),
            'absences' => $absences,
            'inbox' => $schoolUrl === null ? null : $inbox->latest($user, $schoolUrl),
        ]);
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

    public function importOpen(Request $request, WebUntisOpenAbsenceImport $import): JsonResponse
    {
        abort_unless(LocalDevelopmentRequest::isLoopbackPhpServer($request), 404);
        $user = $this->user($request);
        $ciphertext = ['required', 'string', 'size:344', 'regex:/\A[A-Za-z0-9+\/]{342}==\z/'];
        $validated = $request->validate([
            'class_name' => ['required', 'string', 'max:255'],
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

        return $this->privateJson($import->run($user, $validated['class_name'], $validated['login'] ?? null));
    }

    public function update(Request $request, int $absence): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($this->administration->isClassHead($user), 403);
        $record = DB::transaction(function () use ($request, $user, $absence): WebUntisAbsence {
            $year = $this->administration->schoolyear($user, lock: true);
            $record = WebUntisAbsence::query()->where($this->administration->schoolScope($user))
                ->whereIn('class_name', $this->administration->headClasses($user))->lockForUpdate()->findOrFail($absence);
            $rules = $this->absenceRules();
            if ($record->webuntis_key !== null) {
                $rules = array_intersect_key($rules, array_flip(['status', 'note']));
            }
            $validated = $request->validate([...$rules, 'version' => ['required', 'integer', 'min:1']]);
            abort_unless($record->version === (int) $validated['version'], 409, 'Die Fehlzeit wurde inzwischen geändert.');

            $record->update([
                ...($record->webuntis_key === null ? $this->absenceAttributes($validated, $year) : [
                    'status' => $validated['status'],
                    'note' => $validated['note'] ?? null,
                ]),
                'updated_by' => $user->id,
                'version' => $record->version + 1,
            ]);

            return $record;
        });

        return $this->privateJson(['absence' => $this->absenceData($record)]);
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
        return [
            'id' => $absence->id,
            'student_name' => $absence->student_name,
            'absence_date' => $absence->absence_date->format('Y-m-d'),
            'ends_on' => $absence->ends_on?->format('Y-m-d'),
            'starts_at' => $absence->starts_at === null ? null : substr($absence->starts_at, 0, 5),
            'ends_at' => $absence->ends_at === null ? null : substr($absence->ends_at, 0, 5),
            'status' => $absence->status,
            'note' => $absence->note,
            'version' => $absence->version,
            'webuntis_open' => $absence->webuntis_open,
        ];
    }

    private function privateJson(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}

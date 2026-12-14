<?php

namespace App\Services;

use App\Jobs\Teaching\Import116Job;
use App\Mail\TeachingCourseStudentEntryNotificationMail;
use App\Models\Import116;
use App\Models\TeachingClassHead;
use App\Models\TeachingClassHeadEmail;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\TeachingEntryDefinition;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class TeachingCourseStudentEntryNotificationService
{
    public function __construct(private TeachingSokratesPdf $pdfs, private TeachingCourseService $courses) {}

    /**
     * @return array<int, array{
     *     key: string,
     *     notification_id: ?int,
     *     recipient_type: string,
     *     group_label: string,
     *     recipient_label: string,
     *     email: ?string,
     *     available: bool,
     *     informed_at: ?string,
     *     opened_at: ?string,
     *     confirmed_at: ?string,
     *     confirmation_method: ?string,
     *     confirmed_by: ?string,
     * }>
     */
    public function recipients(TeachingCourseStudentEntry $entry, User $actor): array
    {
        $course = $entry->teachingCourse;
        abort_unless($course, 422, 'Der Kurs für diesen Eintrag ist nicht verfügbar.');

        $student = $entry->user;
        abort_unless($student, 422, 'Die Schülerdaten für diesen Eintrag sind nicht verfügbar.');

        $this->authorizeRecipientAccess($course, $student);

        $definition = $this->notificationDefinition($course, $entry->type);
        if ($definition->sokratesEarlyWarning()) {
            return [];
        }
        $import = $this->recipientImport($course, $student);
        $mayAccessParents = $this->mayAccessParents($course, $actor, $import);
        $availableRecipients = collect($this->resolveRecipients(
            $course,
            $student,
            $this->configuredRecipientTypes($definition),
            $import,
            $mayAccessParents,
        ));
        $notifications = $entry->notifications()->with('confirmedBy:id,first_name,last_name,email')
            ->when(! $mayAccessParents, fn ($query) => $query->where('recipient_type', '!=', 'parents'))->get()->keyBy(
                fn (TeachingCourseStudentEntryNotification $notification): string => $this->recipientKey(
                    $notification->recipient_type,
                    $notification->email,
                )
            );

        $recipients = $availableRecipients
            ->map(function (array $recipient) use ($notifications): array {
                $notification = $notifications->get($recipient['key']);

                return $this->recipientPayload($recipient, $notification);
            });

        $availableKeys = $availableRecipients->pluck('key');
        $historicalRecipients = $notifications
            ->reject(fn (TeachingCourseStudentEntryNotification $notification): bool => $availableKeys->contains(
                $this->recipientKey($notification->recipient_type, $notification->email)
            ))
            ->map(fn (TeachingCourseStudentEntryNotification $notification): array => $this->recipientPayload([
                'key' => $this->recipientKey($notification->recipient_type, $notification->email),
                'recipient_type' => $notification->recipient_type,
                'group_label' => $this->groupLabel($notification->recipient_type),
                'recipient_label' => $notification->recipient_label,
                'email' => $notification->email,
                'available' => false,
            ], $notification));

        return $recipients
            ->concat($historicalRecipients)
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{
     *     key: string,
     *     notification_id: ?int,
     *     recipient_type: string,
     *     group_label: string,
     *     recipient_label: string,
     *     email: ?string,
     *     available: bool,
     *     informed_at: ?string,
     *     opened_at: ?string,
     *     confirmed_at: ?string,
     *     confirmation_method: ?string,
     *     confirmed_by: ?string,
     * }>
     */
    public function preview(TeachingCourse $course, User $student, string $type, User $actor): array
    {
        $this->authorizeRecipientAccess($course, $student);

        $definition = $this->notificationDefinition($course, $type);
        if ($definition->sokratesEarlyWarning()) {
            return [];
        }

        $import = $this->recipientImport($course, $student);

        return collect($this->resolveRecipients(
            $course,
            $student,
            $this->configuredRecipientTypes($definition),
            $import,
            $this->mayAccessParents($course, $actor, $import),
        ))
            ->map(fn (array $recipient): array => $this->recipientPayload($recipient, null))
            ->values()
            ->all();
    }

    /** @return array<int, array{key: string, recipient_type: string, group_label: string, recipient_label: string, email: ?string, available: bool}> */
    public function eduflowRecipients(TeachingCourse $course, User $student, User $actor): array
    {
        $this->authorizeRecipientAccess($course, $student);
        $import = $this->recipientImport($course, $student);

        return $this->resolveRecipients($course, $student, ['parents', 'class_teacher', 'student'], $import,
            $this->mayAccessParents($course, $actor, $import), includeRecipientDetails: true);
    }

    /** @param array<int, string> $recipientKeys */
    public function send(TeachingCourseStudentEntry $entry, array $recipientKeys, User $actor): array
    {
        $course = $entry->teachingCourse;
        abort_unless($course, 422, 'Der Kurs für diesen Eintrag ist nicht verfügbar.');

        $student = $entry->user;
        abort_unless($student, 422, 'Die Schülerdaten für diesen Eintrag sind nicht verfügbar.');

        $this->authorizeRecipientAccess($course, $student);

        $definition = $this->notificationDefinition($course, $entry->type);
        if ($definition->sokratesEarlyWarning()) {
            abort_unless($this->pdfs->hasStoredOriginal($entry), 409, 'Warten auf PDF-Datei.');
            abort(422, 'Für Frühwarnungen ist edu.FLOW vorgesehen.');
        }
        $import = $this->recipientImport($course, $student);
        $recipients = collect($this->resolveRecipients(
            $course,
            $student,
            $this->configuredRecipientTypes($definition),
            $import,
            $this->mayAccessParents($course, $actor, $import),
        ))
            ->where('available', true)
            ->whereIn('key', $recipientKeys)
            ->values();

        abort_if($recipients->count() !== count(array_unique($recipientKeys)), 422, 'Mindestens eine ausgewählte E-Mail-Adresse ist nicht mehr verfügbar.');

        foreach ($recipients as $recipient) {
            $notification = TeachingCourseStudentEntryNotification::query()->updateOrCreate([
                'teaching_course_student_entry_id' => $entry->id,
                'recipient_type' => $recipient['recipient_type'],
                'email' => $recipient['email'],
            ], [
                'recipient_label' => $recipient['recipient_label'],
            ]);

            Mail::to($notification->email)->send(new TeachingCourseStudentEntryNotificationMail(
                notification: $notification,
                entry: $entry,
                definition: $definition,
            ));

            $notification->forceFill(['informed_at' => now()])->save();
        }

        return $this->recipients($entry->fresh(), $actor);
    }

    /** @return array<int, array<string, mixed>> */
    public function confirmManually(
        TeachingCourseStudentEntry $entry,
        TeachingCourseStudentEntryNotification $notification,
        User $confirmedBy,
    ): array {
        abort_unless(
            (int) $notification->teaching_course_student_entry_id === (int) $entry->id,
            404,
        );
        $course = $entry->teachingCourse;
        abort_unless($course, 422, 'Der Kurs für diesen Eintrag ist nicht verfügbar.');

        $student = $entry->user;
        abort_unless($student, 422, 'Die Schülerdaten für diesen Eintrag sind nicht verfügbar.');

        $this->authorizeRecipientAccess($course, $student);
        if ($notification->recipient_type === 'parents') {
            abort_unless($this->mayAccessParents($course, $confirmedBy, $this->recipientImport($course, $student)), 403);
        }
        abort_unless($notification->informed_at, 422, 'Eine nicht versendete Verständigung kann nicht bestätigt werden.');

        if (! $notification->confirmed_at) {
            $notification->forceFill([
                'confirmed_at' => now(),
                'confirmation_method' => 'manual',
                'confirmed_by_user_id' => $confirmedBy->id,
                'confirmed_by_label' => $confirmedBy->full_name,
            ])->save();
        }

        return $this->recipients($entry, $confirmedBy);
    }

    /** @return array<int, string> */
    private function configuredRecipientTypes(TeachingEntryDefinition $definition): array
    {
        return collect($definition->notification_recipients ?? [])
            ->filter(fn (mixed $recipientType): bool => in_array($recipientType, ['class_teacher', 'parents', 'student'], true))
            ->values()
            ->all();
    }

    private function notificationDefinition(TeachingCourse $course, string $type): TeachingEntryDefinition
    {
        abort_unless($course->teaching_entry_area_id, 422, 'Für diesen Eintrag sind keine Verständigungen konfiguriert.');

        $definition = TeachingEntryDefinition::query()
            ->where('teaching_entry_area_id', $course->teaching_entry_area_id)
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->where('user_id', $course->user_id)
            ->where('short_name', $type)
            ->where('has_notifications', true)
            ->first();

        abort_unless($definition, 422, 'Für diesen Eintrag sind keine Verständigungen konfiguriert.');

        return $definition;
    }

    /**
     * @param  array<int, string>  $configuredTypes
     * @return array<int, array{
     *     key: string,
     *     recipient_type: string,
     *     group_label: string,
     *     recipient_label: string,
     *     email: ?string,
     *     available: bool,
     * }>
     */
    private function resolveRecipients(TeachingCourse $course, User $student, array $configuredTypes, ?Import116 $import, bool $mayAccessParents, bool $includeRecipientDetails = false): array
    {
        $recipients = [];

        foreach ($configuredTypes as $recipientType) {
            $resolvedForType = match ($recipientType) {
                'class_teacher' => $this->classTeacherRecipients($course, $student, $import, $includeRecipientDetails),
                'parents' => $mayAccessParents ? $this->parentRecipients($import, $includeRecipientDetails) : [],
                'student' => $this->studentRecipients($student, $import),
                default => [],
            };

            if ($resolvedForType === []) {
                $recipients[] = $this->missingRecipient($recipientType);

                continue;
            }

            array_push($recipients, ...$resolvedForType);
        }

        return collect($recipients)
            ->unique(fn (array $recipient): string => $recipient['key'])
            ->values()
            ->all();
    }

    private function recipientImport(TeachingCourse $course, User $student): ?Import116
    {
        $imports = Import116::query()->where('school_id', $course->school_id)->where('schoolyear_id', $course->schoolyear_id)
            ->whereNotNull('exists_date')
            ->where(fn ($query) => $query->where('user_id', $student->id)
                ->when($student->import116_id, fn ($query) => $query->orWhere(fn ($reverse) => $reverse
                    ->whereKey($student->import116_id)->whereNull('user_id'))))
            ->limit(2)->get();

        return $imports->count() === 1 ? $imports->first() : null;
    }

    private function mayAccessParents(TeachingCourse $course, User $actor, ?Import116 $import): bool
    {
        if ($actor->hasAnyRole(['admin', 'teaching_admin'])) {
            return true;
        }

        return $this->courses->mayReadRosterIdentityDetails($course, $import, $this->courses->officialClassHeadClasses($course, $actor));
    }

    private function authorizeRecipientAccess(TeachingCourse $course, User $student): void
    {
        abort_unless(
            $course->teachingCourseStudents()
                ->whereNull('canceled_at')
                ->forStudentAccount($student, $course->schoolyear_id)
                ->exists(),
            403,
            'Sie haben keine Berechtigung',
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function classTeacherRecipients(TeachingCourse $course, User $student, ?Import116 $import, bool $includeNames): array
    {
        $className = trim((string) ($import?->class ?: $student->schoolclass));
        if ($className === '') {
            return [];
        }

        $classHeadIds = TeachingClassHead::query()
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->where('class_name', $className)
            ->orderBy('id')
            ->pluck('user_id');

        if ($classHeadIds->isNotEmpty()) {
            $assignedIds = $classHeadIds->filter()->values();
            $teachers = User::teachers($course->school_id)
                ->where('is_active', true)
                ->whereIn('id', $assignedIds)
                ->get(['id', 'first_name', 'last_name', 'email'])
                ->keyBy('id');

            if (! $includeNames) {
                $assignedIds = $assignedIds->filter(fn (int $id): bool => $this->isUsableEmail($teachers->get($id)?->email))->values();
            }

            return $assignedIds->map(function (int $id, int $index) use ($teachers, $includeNames): array {
                $role = $index === 0 ? 'Klassenvorstand' : 'Klassenvorstand '.($index + 1);
                $teacher = $teachers->get($id);
                $label = $includeNames && $teacher ? ($teacher->full_name ?: $role) : $role;
                if (! $teacher || ! $this->isUsableEmail($teacher->email)) {
                    return $this->missingRecipient('class_teacher', $label, (string) $id);
                }

                return $this->availableRecipient('class_teacher', $label, $teacher->email);
            })
                ->all();
        }

        $classHeadEmail = TeachingClassHeadEmail::query()
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->where('user_id', $course->user_id)
            ->where('class_name', $className)
            ->first();
        if (! $classHeadEmail) {
            return [];
        }

        return collect([$classHeadEmail->email_1, $classHeadEmail->email_2])
            ->filter(fn (mixed $email): bool => $this->isUsableEmail($email))
            ->values()
            ->map(fn (string $email, int $index): array => $this->availableRecipient(
                'class_teacher',
                $index === 0 ? 'Klassenvorstand' : 'Klassenvorstand '.($index + 1),
                $email,
            ))
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function parentRecipients(?Import116 $import, bool $includeBothParents = false): array
    {
        if (! $import) {
            return [];
        }

        $parents = collect([
            'Mutter' => ['label' => trim((string) $import->mother_name) ?: 'Mutter', 'email' => $import->mother_email],
            'Vater' => ['label' => trim((string) $import->father_name) ?: 'Vater', 'email' => $import->father_email],
        ]);
        if ($includeBothParents) {
            return $parents->map(function (array $parent, string $role): array {
                if (! $this->isUsableEmail($parent['email'])) {
                    return $this->missingRecipient('parents', $parent['label'], $role);
                }

                $recipient = $this->availableRecipient('parents', $parent['label'], $parent['email']);
                $recipient['key'] = hash('sha256', $recipient['key']."|{$role}");

                return $recipient;
            })->values()->all();
        }

        return $parents
            ->filter(fn (array $parent): bool => $this->isUsableEmail($parent['email']))
            ->map(fn (array $parent): array => $this->availableRecipient('parents', $parent['label'], $parent['email']))
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function studentRecipients(User $student, ?Import116 $import): array
    {
        $email = $this->isUsableEmail($import?->email)
            ? $import?->email
            : $student->email;

        if (! $this->isUsableEmail($email) || Import116Job::isPlaceholderEmail((string) $email)) {
            return [];
        }

        return [$this->availableRecipient('student', trim("{$student->first_name} {$student->last_name}") ?: 'Schüler:in', $email)];
    }

    /** @return array{key: string, recipient_type: string, group_label: string, recipient_label: string, email: string, available: bool} */
    private function availableRecipient(string $recipientType, string $recipientLabel, string $email): array
    {
        $normalizedEmail = mb_strtolower(trim($email));

        return [
            'key' => $this->recipientKey($recipientType, $normalizedEmail),
            'recipient_type' => $recipientType,
            'group_label' => $this->groupLabel($recipientType),
            'recipient_label' => $recipientLabel,
            'email' => $normalizedEmail,
            'available' => true,
        ];
    }

    /** @return array{key: string, recipient_type: string, group_label: string, recipient_label: string, email: null, available: bool} */
    private function missingRecipient(string $recipientType, string $label = 'Keine E-Mail-Adresse vorhanden', string $identifier = ''): array
    {
        return [
            'key' => hash('sha256', "missing|{$recipientType}".($identifier === '' ? '' : "|{$identifier}")),
            'recipient_type' => $recipientType,
            'group_label' => $this->groupLabel($recipientType),
            'recipient_label' => $label,
            'email' => null,
            'available' => false,
        ];
    }

    private function groupLabel(string $recipientType): string
    {
        return match ($recipientType) {
            'class_teacher' => 'Klassenvorstand',
            'parents' => 'Eltern',
            'student' => 'Schüler:in',
            default => 'Empfänger:in',
        };
    }

    private function recipientKey(string $recipientType, string $email): string
    {
        return hash('sha256', $recipientType.'|'.mb_strtolower(trim($email)));
    }

    private function isUsableEmail(mixed $email): bool
    {
        return filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param  array{key: string, recipient_type: string, group_label: string, recipient_label: string, email: ?string, available: bool}  $recipient
     * @return array{key: string, notification_id: ?int, recipient_type: string, group_label: string, recipient_label: string, email: ?string, available: bool, informed_at: ?string, opened_at: ?string, confirmed_at: ?string, confirmation_method: ?string, confirmed_by: ?string}
     */
    private function recipientPayload(array $recipient, ?TeachingCourseStudentEntryNotification $notification): array
    {
        return [
            ...$recipient,
            'notification_id' => $notification?->id,
            'informed_at' => $notification?->informed_at?->toIso8601String(),
            'opened_at' => $notification?->opened_at?->toIso8601String(),
            'confirmed_at' => $notification?->confirmed_at?->toIso8601String(),
            'confirmation_method' => $notification?->confirmation_method,
            'confirmed_by' => $notification?->confirmed_by_label ?: match ($notification?->confirmation_method) {
                'email' => 'Über einen älteren E-Mail-Link',
                'account' => 'Nach Anmeldung',
                'manual' => $notification?->confirmedBy?->full_name,
                default => null,
            },
        ];
    }
}

<?php

namespace App\Services;

use App\Models\TeachingCourseWork;
use App\Models\User;

class TeachingWorkAssignmentMessage
{
    public const SCHOOL_REPLY_TO = 'guenther.kron@cdgym.at';

    public const SCHOOL_SIGNATURE = ['Freundliche Grüße', 'Dipl.-Ing. Günther Kron', 'Professor für Informatik',
        'Christian-Doppler-Gymnasium Salzburg', 'Abendgymnasium Salzburg'];

    public function __construct(private TeachingWorkStudentDistribution $distribution, private TeachingCourseWorkEntrySyncService $entries) {}

    /** @return array<string, mixed> */
    public function source(TeachingCourseWork $work, User $actor, ?string $date, string $transport): array
    {
        $course = $work->teachingCourse;
        abort_unless(! $actor->isExplicitlyInactive()
            && $course && (int) $course->user_id === (int) $actor->id
            && (int) $course->school_id === (int) $actor->school_id
            && $actor->hasAnyRole(['admin', 'teaching_admin', 'teacher', 'super_admin']), 403);
        $work->assertStudentReleaseOpen();
        abort_if($transport === 'postmark' && isset($work->status['local_test_copy']['source_work_id']), 422,
            'Für eine Testkopie ist ausschließlich der lokale Testversand möglich.');
        abort_if($transport === 'mailpit' && ! app()->environment('local', 'testing'), 422);

        $release = $work->status['student_distribution'] ?? [];
        $network = $work->networkTest;
        $network?->assertPrepared();
        $available = $network
            ? $network->statusAt(now()->timestamp) === 'running'
            : ! empty($release['published_at']) && empty($release['withdrawn_at']) && empty($release['deleted_at']);
        abort_unless($available, 409, 'Bitte zuerst die Arbeit im Schülerportal freigeben.');

        $defaultDate = $work->date_for_all_groups?->format('Y-m-d');
        $groups = collect($this->entries->groupsForWork($work));
        if ($date !== null) {
            $groups = $groups->filter(fn (array $group): bool => (($group['date'] ?? null) ?: $defaultDate) === $date);
        } else {
            abort_if($groups->pluck('date')->filter()->unique()->count() > 1, 422, 'Bitte den Durchführungstermin wählen.');
        }
        $assigned = $this->distribution->recipients($work, groups: $groups->all());
        $releasedIds = $network ? ($network->work_student_ids ?? $assigned) : ($release['student_ids'] ?? []);
        $recipientIds = array_intersect($assigned, array_map('intval', $releasedIds));
        $students = User::query()->role('student')->where('school_id', $course->school_id)
            ->whereKey(array_values($recipientIds))->orderBy('id')->get(['id', 'email', 'first_name', 'last_name', 'sex']);
        abort_if($students->isEmpty(), 422, 'Für diesen Termin sind keine Schüler:innen im Portal freigeschaltet.');

        $people = $students->map(fn (User $student): array => [
            'id' => (int) $student->id,
            'email' => strtolower(trim((string) $student->email)),
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'sex' => $student->sex,
        ]);
        $addresses = $people->pluck('email');
        abort_unless($addresses->unique()->count() === $people->count()
            && $addresses->every(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false),
            422, 'In der Prüfungsgruppe fehlt eine eindeutige E-Mail-Adresse. Bitte die Kurszuordnung prüfen.');

        $appUrl = rtrim((string) config('app.url'), '/');
        $shareable = $transport === 'mailpit' || (str_starts_with($appUrl, 'https://')
            && ! in_array(parse_url($appUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1', '[::1]'], true));

        return [
            'title' => $work->title,
            'actor_version' => $actor->auth_session_version,
            'people' => $people->all(),
            'portal_url' => $shareable ? $appUrl.'/student/overview?panel=tasks&course='.$course->id : null,
            'release' => $network ? $network->starts_at : $release['published_at'],
            ...self::deliveryIdentity($actor, (string) $course->school->long_name),
        ];
    }

    public static function deliveryIdentity(User $actor, string $schoolName): array
    {
        $reply = trim((string) $actor->email);
        $school = strcasecmp($reply, self::SCHOOL_REPLY_TO) === 0;
        abort_unless(filter_var($reply, FILTER_VALIDATE_EMAIL) && $actor->email_verified_at, 422, 'Die E-Mail-Adresse der Lehrkraft muss bestätigt sein.');
        $sender = $school ? config('services.postmark.work_test_sender') : config('mail.from.address');
        $senderName = $school ? config('services.postmark.work_test_sender_name') : config('mail.from.name');
        abort_unless(filter_var($sender, FILTER_VALIDATE_EMAIL) && filled($senderName), 422, 'Bitte einen gültigen Versandabsender einrichten.');

        return ['sender' => $sender, 'sender_name' => $senderName, 'reply_to' => $school ? self::SCHOOL_REPLY_TO : $reply,
            'signature' => $school ? self::SCHOOL_SIGNATURE : ['Mit freundlichen Grüßen', trim($actor->first_name.' '.$actor->last_name), $schoolName],
            'stream' => (string) (config('mail.mailers.postmark.message_stream_id') ?: 'outbound')];
    }

    /** @return array{subject:string,html:string,text:string,to:string} */
    public function render(array $source, array $person): array
    {
        $subject = 'Neue Arbeit im Schülerportal · '.$source['title'];
        $salutation = match (strtolower((string) $person['sex'])) {
            'm' => 'Sehr geehrter Herr '.$person['last_name'].',',
            'w', 'f' => 'Sehr geehrte Frau '.$person['last_name'].',',
            default => 'Guten Tag '.$person['first_name'].' '.$person['last_name'].',',
        };
        $paragraphs = ['Die Arbeit „'.$source['title'].'“ steht Ihnen in Schooltool im Schülerportal unter „Arbeiten“ zur Verfügung.'];
        $portalUrl = $source['portal_url'];
        $portalLabel = 'Arbeiten öffnen';
        $signature = $source['signature'];
        $text = implode("\n\n", array_filter([$salutation, ...$paragraphs, $portalUrl, implode("\n", $signature), 'Anhänge: keine']));
        $html = view('emails.schooltool-postmark-test', compact('subject', 'salutation', 'paragraphs', 'portalUrl', 'portalLabel', 'signature'))->render();

        return ['to' => $person['email'], 'subject' => $subject, 'html' => $html, 'text' => $text];
    }
}

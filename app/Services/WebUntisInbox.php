<?php

namespace App\Services;

use App\Models\AbsenceCorrespondence;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Models\WebUntisInboxCheck;
use App\Support\LocalAbsenceStartDate;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;

class WebUntisInbox
{
    public function __construct(private WebUntisClassAdministration $administration, private LocalAbsenceStartDate $startDate, private AbsenceEvidencePeriod $period) {}

    public function latest(User $user, string $url): ?array
    {
        $check = WebUntisInboxCheck::query()->where($this->scope($user, $url))->first();
        if ($check === null) {
            return null;
        }

        return [
            'checked_at' => $this->date($check?->checked_at)?->utc()->toISOString(),
            'since' => $check?->snapshot['since'] ?? null,
            'messages' => $check?->snapshot['messages'] ?? [],
            'next_since' => $check?->snapshot['next_since'] ?? null,
        ];
    }

    public function archivedMessages(User $user, string $url, array $headClasses): array
    {
        return AbsenceCorrespondence::query()
            ->where($this->scope($user, $url))
            ->where('schoolyear_id', $user->schoolyear_id)
            ->where('source', AbsenceCorrespondence::WEBUNTIS)
            ->whereIn('class_name', $headClasses)
            ->orderByDesc('message_at')->orderByDesc('id')
            ->get(['id', 'class_name', 'sender', 'subject', 'message_at'])
            ->map(fn (AbsenceCorrespondence $message): array => [
                'id' => $message->id,
                'class_name' => $message->class_name,
                'sender' => $message->sender,
                'subject' => $message->subject,
                'sent_at' => $message->message_at->toISOString(),
            ])->all();
    }

    public function recheckFrom(User $user, string $url, CarbonImmutable $from): void
    {
        DB::transaction(function () use ($user, $url, $from): void {
            $scope = $this->scope($user, $url);
            $check = WebUntisInboxCheck::query()->where($scope)->lockForUpdate()->first()
                ?? new WebUntisInboxCheck([...$scope, 'checked_at' => '']);
            $check->snapshot = [...($check->snapshot ?? []), 'next_since' => $from->utc()->toISOString()];
            $check->save();
        });
    }

    public function record(User $user, string $url, ?array $inbox): bool
    {
        $checkedAt = $this->date($inbox['checked_at'] ?? null);
        $items = $inbox['items'] ?? null;
        if ($checkedAt === null || ! is_array($items) || ! array_is_list($items)) {
            return false;
        }

        $scope = $this->scope($user, $url);
        $check = WebUntisInboxCheck::query()->where($scope)->lockForUpdate()->first();
        $previousCheck = $this->date($check?->checked_at);
        if ($previousCheck !== null && $checkedAt->lessThanOrEqualTo($previousCheck)) {
            return true;
        }

        $recheck = $this->date($check?->snapshot['next_since'] ?? null);
        $initialStart = $this->startDate->get();
        $archivedContent = ($check?->snapshot['content_archived'] ?? false) === true;
        $legacySince = $archivedContent ? null : $this->date($check?->snapshot['since'] ?? null);
        $review = $this->date($this->startDate->reviewDate($user));
        $since = $review ?? $recheck ?? $legacySince ?? $previousCheck ?? $initialStart ?? $checkedAt->subDays(7);
        $previousIds = $recheck === null && $archivedContent
            && ($review === null || $check?->snapshot['since'] === $since->utc()->toISOString())
            ? array_fill_keys($check?->snapshot['seen'] ?? [], true)
            : [];
        $seen = [];
        $messages = [];
        $archive = [];
        [$openStudents, $names, $classes] = $this->studentIndex($user);

        foreach ($items as $item) {
            $date = $this->date($item['sent_at'] ?? null);
            $id = $item['id'] ?? null;
            if ($date === null || ! is_string($id) || $id === '' || ! is_string($item['subject'] ?? null)
                || ! is_string($item['sender'] ?? null)) {
                return false;
            }

            $content = $item['content'] ?? null;
            $senderClass = $item['sender_class'] ?? null;
            if (($content !== null && ! is_string($content)) || ($senderClass !== null && ! is_string($senderClass))) {
                return false;
            }
            $student = $this->messageStudent(
                $item['subject'], $item['sender'], $senderClass, $content, $names, $classes,
            );
            if ($student === null || (! isset($openStudents[$student])
                && ! $this->isAdvanceNotice($item['subject'], $content ?? '', $date, $checkedAt, ! empty($item['attachments'])))) {
                continue;
            }

            $seen[$id] = true;
            if (! isset($previousIds[$id]) && $date->greaterThanOrEqualTo($since)) {
                if (! is_string($content)) {
                    return false;
                }
                $messages[$id] = [
                    'id' => $id,
                    'sender' => $item['sender'],
                    'subject' => $item['subject'],
                    'sent_at' => $date->utc()->toISOString(),
                ];
                [$class, $studentCode] = explode("\n", $student, 2);
                $archive[$id] = [
                    ...$messages[$id],
                    'message_at' => $messages[$id]['sent_at'],
                    'class_name' => $class,
                    'student_code' => $studentCode,
                    'content' => $content,
                    ...(is_array($item['attachments'] ?? null) ? ['attachments' => $item['attachments']] : []),
                ];
            }
        }

        AbsenceCorrespondence::storeMessages($user, AbsenceCorrespondence::WEBUNTIS, $user->email, $scope['mailbox_key'], $archive);
        $check ??= new WebUntisInboxCheck($scope);
        $check->fill([
            'checked_at' => $checkedAt->utc()->toISOString(),
            'snapshot' => [
                'content_archived' => true,
                'since' => $since->utc()->toISOString(),
                'messages' => collect($messages)->sortByDesc('sent_at')->values()->all(),
                'seen' => array_map('strval', array_keys($seen)),
            ],
        ])->save();

        return true;
    }

    private function studentIndex(User $user): array
    {
        $headClasses = $this->administration->headClasses($user);
        $openStudents = WebUntisAbsence::query()->where($this->administration->schoolScope($user))
            ->whereIn('class_name', $headClasses)->where('status', 'open')
            ->where(fn ($query) => $query->whereNull('webuntis_open')->orWhere('webuntis_open', true))
            ->get(['class_name', 'student_code'])
            ->mapWithKeys(fn (WebUntisAbsence $absence): array => [$absence->class_name."\n".$absence->student_code => true])->all();

        $roster = $this->administration->roster($user);
        $classes = (clone $roster)->whereNotNull('class')->distinct()->pluck('class')
            ->mapWithKeys(fn (string $class): array => [$this->label($class) => $class])->all();
        $names = [];
        $students = $roster->whereIn('class', $headClasses)->whereNotNull('student_code')
            ->get(['class', 'student_code', 'first_name', 'last_name']);

        foreach ($students as $student) {
            $class = $student->class;
            $key = $class."\n".$student->student_code;
            if (filled($student->first_name) && filled($student->last_name)) {
                $names[$this->label($student->first_name.' '.$student->last_name)][$key] = $class;
                $names[$this->label($student->last_name.' '.$student->first_name)][$key] = $class;
            }
        }

        return [$openStudents, $names, $classes];
    }

    private function isAdvanceNotice(string $subject, string $content, CarbonImmutable $sentAt, CarbonImmutable $checkedAt, bool $hasAttachments): bool
    {
        $sentAt = $sentAt->setTimezone('Europe/Vienna');
        $period = $this->period->interpret($subject, $content, $sentAt, $sentAt);
        $today = $checkedAt->setTimezone('Europe/Vienna')->toDateString();

        return $period['evidence'] && (($period['days'] === [] && $hasAttachments)
            || (! $period['date_unclear'] && array_any($period['days'], fn (string $day): bool => $day >= $today)));
    }

    private function messageStudent(string $subject, string $sender, ?string $senderClass, ?string $content, array $names, array $classes): ?string
    {
        $subject = ' '.$this->label($subject).' ';
        $sender = ' '.$this->label($sender).' ';
        $body = ' '.$this->label(html_entity_decode(preg_replace('/<[^>]*>/u', ' ', $content ?? '') ?? '')).' ';
        $mentionedClasses = array_filter($classes, fn (string $label): bool => $label !== '' && str_contains($subject, " $label "), ARRAY_FILTER_USE_KEY);
        $mentioned = [];
        $mentionedInBody = [];
        foreach ($names as $name => $students) {
            if ($name !== '' && (str_contains($subject, " $name ") || str_contains($sender, " $name "))) {
                $mentioned += $students;
            }
            if ($name !== '' && str_contains($body, " $name ")) {
                $mentionedInBody += $students;
            }
        }

        $candidates = $mentioned === [] ? $mentionedInBody : $mentioned;
        if ($mentionedClasses !== []) {
            $candidates = array_intersect($candidates, $mentionedClasses);
        }
        if (filled($senderClass)) {
            $candidates = array_filter($candidates, fn (string $class): bool => $this->label($class) === $this->label($senderClass));
        }

        return count($candidates) === 1 ? array_key_first($candidates) : null;
    }

    private function label(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    private function scope(User $user, string $url): array
    {
        return [
            'school_id' => $user->school_id,
            'user_id' => $user->id,
            'mailbox_key' => hash('sha256', $url."\n".$user->email),
        ];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, 'Europe/Vienna');
        } catch (InvalidFormatException) {
            return null;
        }
    }
}

<?php

namespace App\Services;

use App\Models\AbsenceCorrespondence;
use App\Models\AbsenceCorrespondenceAttachment;
use App\Models\Import116;
use App\Models\User;
use App\Models\WebUntisAbsence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AbsenceEvidenceReview
{
    public function __construct(private AbsenceEvidencePeriod $period, private WebUntisClassAdministration $administration) {}

    public function check(User $owner, Collection $absences, array $classes, bool $includeOutlook): array
    {
        $open = $absences->filter(fn (WebUntisAbsence $absence): bool => $absence->status === 'open' && $absence->webuntis_open !== false);
        if ($open->isEmpty()) {
            return [];
        }
        $students = $this->administration->roster($owner)->whereIn('class', $classes)
            ->get(['class', 'student_code', 'first_name', 'last_name', 'mother_email', 'father_email'])
            ->keyBy(fn (Import116 $student): string => $student->class."\n".$student->student_code);
        $knownParents = [];
        foreach ($students as $key => $student) {
            foreach ($this->parentAddresses($student) as $address) {
                $knownParents[$address][] = $key;
            }
        }

        $archive = AbsenceCorrespondence::query()->where('school_id', $owner->school_id)->where('user_id', $owner->id)
            ->whereIn('source', $includeOutlook ? [AbsenceCorrespondence::WEBUNTIS, AbsenceCorrespondence::OUTLOOK] : [AbsenceCorrespondence::WEBUNTIS])
            ->orderByDesc('message_at')->orderByDesc('id')
            ->with('attachments:id,correspondence_id,name,size,available,original_url')->get();
        $entries = $archive->map(function (AbsenceCorrespondence $message) use ($students, $knownParents): array {
            $reference = $message->message_at->setTimezone('Europe/Vienna');
            $sentAt = $message->sent_at?->setTimezone('Europe/Vienna') ?? ($message->source === AbsenceCorrespondence::WEBUNTIS ? $reference : null);
            $period = $this->period->interpret($message->subject, $message->content, $reference, $sentAt);
            $terms = ' '.$this->normalize($period['text']).' ';
            $mentions = [];
            foreach ($students as $key => $student) {
                if ($this->mentionsFullName($student, $terms)) {
                    $mentions[] = $key;
                }
            }

            return [
                'message' => $message,
                'period' => $period,
                'mentions' => $mentions,
                'parents' => $knownParents[mb_strtolower(trim($message->sender))] ?? [],
                'terms' => $terms,
            ];
        });
        $checkedAt = now('UTC')->toISOString();
        $schoolOrigin = $this->schoolOrigin($this->administration->schoolUrl($owner));

        return $open->mapWithKeys(fn (WebUntisAbsence $absence): array => [
            $absence->id => $this->result($absence, $students->get($absence->class_name."\n".$absence->student_code), $entries, $checkedAt, $schoolOrigin),
        ])->all();
    }

    private function result(WebUntisAbsence $absence, ?Import116 $student, Collection $entries, string $checkedAt, ?string $schoolOrigin): array
    {
        $day = $absence->absence_date->toDateString();
        $lastDay = $absence->ends_on?->toDateString() ?? $day;
        $targetStart = CarbonImmutable::parse($day.' '.($absence->starts_at ?? '00:00'), 'Europe/Vienna')->timestamp;
        $targetEnd = $absence->ends_at === null
            ? CarbonImmutable::parse($lastDay, 'Europe/Vienna')->addDay()->timestamp
            : CarbonImmutable::parse($lastDay.' '.$absence->ends_at, 'Europe/Vienna')->timestamp;
        $key = $absence->class_name."\n".$absence->student_code;
        $intervals = [];
        $proof = [];
        $candidates = [];
        $latestCorrection = null;
        $latestProof = null;
        foreach ($entries as ['message' => $message, 'period' => $period, 'mentions' => $mentions, 'parents' => $parents, 'terms' => $terms]) {
            $namesStudent = in_array($key, $mentions, true);
            $linked = $message->source === AbsenceCorrespondence::WEBUNTIS
                && filled($absence->student_code) && $message->student_code === $absence->student_code
                && ($message->class_name === $absence->class_name
                    || ($namesStudent && (int) $message->schoolyear_id !== (int) $absence->schoolyear_id));
            $parent = in_array($key, $parents, true);
            if ($mentions !== [] && ! $namesStudent && ! $linked) {
                continue;
            }
            if (! $linked && ! $namesStudent && ! $parent
                && ($student === null || ! $this->mentionsNamePart($student, $terms))) {
                continue;
            }
            if (! $period['evidence'] && $message->attachments->isEmpty()) {
                continue;
            }

            $days = $period['days'];
            if ($days !== [] && ! $this->overlapsDates($day, $lastDay, $days, $period['continuous'])) {
                continue;
            }
            if ($days === [] && (int) $message->schoolyear_id !== (int) $absence->schoolyear_id) {
                continue;
            }
            $authorized = $linked || ($message->source === AbsenceCorrespondence::OUTLOOK
                && $parent && (count($parents) === 1 || ($namesStudent && count($mentions) === 1)));
            if ($linked && $mentions !== [] && (! $namesStudent || count($mentions) > 1)) {
                $authorized = false;
            }
            $covered = $period['evidence'] && $authorized ? array_values(array_filter($this->coveredIntervals($period),
                fn (array $interval): bool => $interval[1] > $targetStart && $interval[0] < $targetEnd)) : [];
            $reason = match (true) {
                ! $authorized => 'Kind oder berechtigter Absender noch nicht eindeutig.',
                $period['conditional'] => 'Ankündigung, Änderung oder bedingte Formulierung prüfen.',
                $days === [] || $period['date_unclear'] => 'Datum oder Datumsbereich noch nicht eindeutig.',
                $this->coveredIntervals($period) === [] => 'Ganzer Tag oder belegte Uhrzeiten noch nicht eindeutig.',
                default => 'Belegter Zeitraum überschneidet die Fehlzeit nicht.',
            };
            if ($covered === []) {
                $candidates[] = $this->messageData($message, $period['text'], $reason, $schoolOrigin);
                if ($authorized && $period['correction'] && $days !== []) {
                    $latestCorrection = max($latestCorrection ?? 0, $message->message_at->timestamp);
                }

                continue;
            }
            $clipped = array_map(fn (array $interval): array => [max($interval[0], $targetStart), min($interval[1], $targetEnd)], $covered);
            array_push($intervals, ...$clipped);
            $latestProof = max($latestProof ?? 0, $message->message_at->timestamp);
            $proof[] = [
                ...$this->messageData($message, $period['text'],
                    $period['all_day'] ? 'Ganztägige Entschuldigung' : 'Entschuldigung mit Uhrzeiten', $schoolOrigin),
                'covered_intervals' => array_map($this->formatInterval(...), $clipped),
            ];
        }

        sort($intervals);
        $through = $targetStart;
        $uncovered = [];
        foreach ($intervals as [$start, $end]) {
            if ($start > $through) {
                $uncovered[] = $this->formatInterval([$through, $start]);
            }
            $through = max($through, $end);
        }
        if ($through < $targetEnd) {
            $uncovered[] = $this->formatInterval([$through, $targetEnd]);
        }
        $conflict = $latestCorrection !== null && ($latestProof === null || $latestCorrection >= $latestProof);
        $coverage = $conflict || $intervals === [] ? 'unclear' : ($uncovered === [] ? 'full' : 'partial');

        return [
            'checked_at' => $checkedAt,
            'coverage' => $coverage,
            'webuntis_status' => $absence->webuntis_open === true ? 'open' : null,
            'reason' => match (true) {
                $conflict => 'Mindestens eine passende Meldung enthält eine mögliche Änderung oder einen Widerspruch.',
                $coverage === 'full' => 'Das gesamte Originalintervall ist belegt.',
                $coverage === 'partial' => 'Ein Teil des Originalintervalls ist belegt.',
                $candidates !== [] => 'Die möglichen Belege müssen geprüft werden.',
                default => 'Im gespeicherten Nachrichtenbestand liegt kein eindeutiger Beleg vor.',
            },
            'evidence' => $proof,
            'candidates' => $coverage === 'full' ? [] : $candidates,
            'uncovered_intervals' => $coverage === 'partial' ? $uncovered : [],
        ];
    }

    private function overlapsDates(string $first, string $last, array $days, bool $continuous): bool
    {
        if ($continuous) {
            return $days[0] <= $last && end($days) >= $first;
        }

        return array_any($days, fn (string $day): bool => $day >= $first && $day <= $last);
    }

    private function coveredIntervals(array $period): array
    {
        if ($period['conditional'] || $period['date_unclear'] || $period['days'] === []) {
            return [];
        }
        $days = $period['days'];
        $from = CarbonImmutable::parse($days[0], 'Europe/Vienna');
        if ($period['all_day']) {
            return [[$from->timestamp, CarbonImmutable::parse(end($days), 'Europe/Vienna')->addDay()->timestamp]];
        }
        if (count($days) === 1) {
            return array_map(fn (array $time): array => [$from->addMinutes($time[0])->timestamp, $from->addMinutes($time[1])->timestamp], $period['times']);
        }

        return [];
    }

    private function formatInterval(array $time): array
    {
        return [
            'from' => CarbonImmutable::createFromTimestamp($time[0])->toISOString(),
            'until' => CarbonImmutable::createFromTimestamp($time[1])->toISOString(),
        ];
    }

    private function parentAddresses(Import116 $student): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (?string $value): string => mb_strtolower(trim($value ?? '')),
            [$student->mother_email, $student->father_email],
        ), fn (string $value): bool => filter_var($value, FILTER_VALIDATE_EMAIL) !== false)));
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }

    private function mentionsFullName(Import116 $student, string $terms): bool
    {
        return filled($student->first_name) && filled($student->last_name)
            && (str_contains($terms, ' '.$this->normalize($student->first_name.' '.$student->last_name).' ')
                || str_contains($terms, ' '.$this->normalize($student->last_name.' '.$student->first_name).' '));
    }

    private function mentionsNamePart(Import116 $student, string $terms): bool
    {
        return array_any([$student->first_name, $student->last_name], function (?string $name) use ($terms): bool {
            $normalized = $this->normalize($name ?? '');

            return mb_strlen($normalized) >= 3 && str_contains($terms, " $normalized ");
        });
    }

    private function schoolOrigin(?string $url): ?string
    {
        $parts = $url === null ? null : parse_url($url);

        return ($parts['scheme'] ?? null) === 'https' && isset($parts['host']) ? 'https://'.$parts['host'] : null;
    }

    private function messageData(AbsenceCorrespondence $message, string $text, string $reason, ?string $schoolOrigin): array
    {
        return [
            'id' => $message->id,
            'source' => $message->source,
            'sender' => $message->sender,
            'subject' => $message->subject,
            'text' => $text,
            'date' => $message->message_at->toISOString(),
            'reason' => $reason,
            'attachments_checked' => $message->attachments_checked === true,
            'original_url' => $message->source === AbsenceCorrespondence::OUTLOOK
                ? 'https://outlook.cloud.microsoft/mail/0/inbox/' : ($schoolOrigin === null ? null : $schoolOrigin.'/messages/inbox'),
            'attachments' => $message->attachments->map(fn (AbsenceCorrespondenceAttachment $attachment): array => [
                'id' => $attachment->id,
                'name' => $attachment->name,
                'url' => $attachment->available
                    ? route('admin.administration.webuntis.evidence-attachment', [$message, $attachment], false)
                    : $this->attachmentUrl($attachment->original_url, $schoolOrigin),
            ])->all(),
        ];
    }

    private function attachmentUrl(?string $url, ?string $schoolOrigin): ?string
    {
        return $schoolOrigin !== null && $this->schoolOrigin($url) === $schoolOrigin
            && preg_match('/attachment|download|storage|blob/i', (string) parse_url($url, PHP_URL_PATH))
            ? $url : null;
    }
}

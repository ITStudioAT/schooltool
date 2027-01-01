<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class AbsenceEvidencePeriod
{
    private const ABSENCE = '/\b(?:entschuldig\p{L}*|krank\p{L}*|fehlzeit\p{L}*|fernbleib\p{L}*|abwesend\p{L}*|verspät\p{L}*|arzttermin\p{L}*|attest\p{L}*|abgeholt|fehlen|fehlt)\b|\bnicht\s+(?:am Unterricht teilnehmen|in die Schule kommen|zur Schule kommen)/iu';

    private const FULL_DAY = '/\b(?:ganztägig|den ganzen Tag|den gesamten Tag|ganzen Schultag|alle Unterrichtsstunden)\b|\bnicht\s+(?:am Unterricht teilnehmen|in die Schule kommen|zur Schule kommen)/iu';

    private const CONDITIONAL = '/\b(?:vielleicht|eventuell|womöglich|gegebenenfalls|falls|sofern|voraussichtlich|vorerst|oder (?:ganztägig|gar nicht|später|erst)|doch nicht|nicht ganztägig)\b|\b(?:kommt|kommt sie|kommt er)\s+doch\b/iu';

    private const CORRECTION = '/\b(?:doch nicht|nicht ganztägig|nicht entschuldigen|keine Entschuldigung|nicht mehr abwesend|kommt doch|Korrektur)\b/iu';

    private const MONTHS = [
        'januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6,
        'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12,
    ];

    public function interpret(string $subject, string $body, CarbonImmutable $reference, ?CarbonImmutable $sentAt): array
    {
        $body = $this->plainText($body);
        $text = trim($subject."\n".$body);
        [$days, $continuous, $unresolved] = $this->days($body, $reference, $sentAt);
        if ($days === [] && ! $unresolved) {
            [$days, $continuous, $unresolved] = $this->days($subject, $reference, $sentAt);
        }

        $evidenceText = preg_match(self::ABSENCE, $body) ? $body : $text;
        $evidence = preg_match(self::ABSENCE, $evidenceText) === 1;
        $correction = preg_match(self::CORRECTION, $evidenceText) === 1;
        $conditional = $correction || preg_match(self::CONDITIONAL, $evidenceText) === 1;
        $times = $this->timeRanges($evidenceText);
        $allDay = $times === [] && preg_match(self::FULL_DAY, $evidenceText) === 1
            && preg_match('/\b\d{1,2}(?=:\d{2}|\h*Uhr\b)/iu', $evidenceText) !== 1;

        return [
            'text' => $text,
            'evidence' => $evidence,
            'days' => $days,
            'continuous' => $continuous,
            'conditional' => $conditional,
            'correction' => $correction,
            'date_unclear' => $unresolved || (count($days) > 1 && ! $continuous),
            'all_day' => $allDay,
            'times' => $times,
        ];
    }

    private function plainText(string $body): string
    {
        $body = preg_replace('/<blockquote\b[^>]*>.*?<\/blockquote>/isu', '', $body) ?? $body;
        $body = preg_replace('/<(?:br\s*\/?|\/(?:p|div|li))>/iu', "\n", $body) ?? $body;
        $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body = preg_split('/^\s*(?:[-_]{3,}|Von\s*:|From\s*:|Am .+ schrieb .+:)/imu', $body, 2)[0] ?? $body;

        return trim(preg_replace('/^\h*>.*$/mu', '', $body) ?? $body);
    }

    private function days(string $text, CarbonImmutable $reference, ?CarbonImmutable $sentAt): array
    {
        $months = implode('|', array_keys(self::MONTHS));
        $datePattern = '/(?<![\d:])(?:\d{4}-\d{2}-\d{2}|\d{1,2}\.\h*(?:'.$months.')(?:\h*(?:\d{4}|\d{2}))?|\d{1,2}\.\h*\d{1,2}(?:\.\h*(?:\d{4}|\d{2})|\.)?)(?![\d\p{L}]|\h*Uhr\b)/iu';
        preg_match_all($datePattern, $text, $absolute, PREG_OFFSET_CAPTURE);
        preg_match_all('/(?<!guten )(?<!heute )(?<!gestern )\b(?:vorgestern|übermorgen|uebermorgen|gestern|heute|morgen)\b/iu', $text, $relative, PREG_OFFSET_CAPTURE);
        $dates = [];
        $unresolved = false;
        foreach ($absolute[0] as [$token, $offset]) {
            $date = $this->absoluteDate($token, $reference);
            if ($date === null) {
                $unresolved = true;
            } else {
                $dates[$offset] = [$token, $date];
            }
        }
        foreach ($relative[0] as [$token, $offset]) {
            if ($sentAt === null) {
                $unresolved = true;

                continue;
            }
            $shift = match (mb_strtolower($token)) {
                'vorgestern' => -2, 'gestern' => -1, 'morgen' => 1, 'übermorgen', 'uebermorgen' => 2, default => 0,
            };
            $dates[$offset] = [$token, $sentAt->addDays($shift)->toDateString()];
        }
        ksort($dates);
        $days = array_values(array_unique(array_column($dates, 1)));
        $continuous = false;
        if (count($dates) === 2 && count($days) === 2 && $days[0] < $days[1]) {
            $offsets = array_keys($dates);
            $afterFirst = $offsets[0] + strlen($dates[$offsets[0]][0]);
            $separator = substr($text, $afterFirst, $offsets[1] - $afterFirst);
            $continuous = preg_match('/\A\s*(?:bis(?:\s+(?:zum|einschließlich))?|[-–—])\s*\z/iu', $separator) === 1;
        }
        sort($days);

        return [$days, $continuous, $unresolved];
    }

    private function absoluteDate(string $token, CarbonImmutable $reference): ?string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $token, $parts)) {
            return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $token : null;
        }
        if (preg_match('/\A(\d{1,2})\.\h*(\p{L}+)(?:\h*(\d{4}|\d{2}))?\z/u', mb_strtolower($token), $parts)) {
            $parts[2] = self::MONTHS[$parts[2]] ?? 0;
        } elseif (! preg_match('/\A(\d{1,2})\.\h*(\d{1,2})(?:\.\h*(\d{4}|\d{2})|\.)?\z/', $token, $parts)) {
            return null;
        }
        $years = [$reference->year - 1, $reference->year, $reference->year + 1];
        if (isset($parts[3])) {
            $year = (int) $parts[3];
            if (strlen($parts[3]) === 2) {
                $year += intdiv($reference->year, 100) * 100;
                $year -= $year > $reference->year + 50 ? 100 : 0;
            }
            $years = [$year];
        }
        $dates = [];
        foreach ($years as $year) {
            if (checkdate((int) $parts[2], (int) $parts[1], $year)) {
                $date = $reference->setDate($year, (int) $parts[2], (int) $parts[1])->startOfDay();
                $dates[$date->toDateString()] = abs($date->getTimestamp() - $reference->getTimestamp());
            }
        }
        asort($dates);

        return array_key_first($dates);
    }

    private function timeRanges(string $text): array
    {
        preg_match_all('/(?<![\d:])([01]?\d|2[0-4])(?::([0-5]\d))?\h*(Uhr)?\h*(?:bis|[-–—])\h*([01]?\d|2[0-4])(?::([0-5]\d))?\h*(Uhr)?(?![\d.:])/iu',
            $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $ranges = [];
        foreach ($matches as $match) {
            if ($match[2] === null && $match[3] === null && $match[5] === null && $match[6] === null) {
                continue;
            }
            $start = (int) $match[1] * 60 + (int) $match[2];
            $end = (int) $match[4] * 60 + (int) $match[5];
            if ($start < $end && $end <= 1440) {
                $ranges[] = [$start, $end];
            }
        }

        return $ranges;
    }
}

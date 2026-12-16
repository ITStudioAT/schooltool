<?php

namespace App\Services\StudentsTimetables;

use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\SchoolToolModuleStatusService;
use Carbon\CarbonImmutable;

class StudentTimetableV4WeekCycle
{
    private const FORTNIGHTLY_LABEL = '/\b2\s*-\s*wöchig(?:\s*·\s*(?:[AB]-Woche|Startwoche fehlt|A\/B unklar)|\s+[AB](?:-Woche)?)?\b/iu';

    private ?CarbonImmutable $firstMonday;

    private ?CarbonImmutable $yearStart;

    private ?CarbonImmutable $yearEnd;

    private ?string $firstWeek;

    /** @var array<string, ?string> */
    private array $weekByDate = [];

    public function __construct(public readonly ?Schoolyear $schoolyear = null)
    {
        $this->yearStart = self::date($schoolyear?->from);
        $this->yearEnd = self::date($schoolyear?->until);
        $configuredMonday = self::date($schoolyear?->sepp_first_week_monday);
        $this->firstMonday = $configuredMonday ?? $this->yearStart?->startOfWeek(CarbonImmutable::MONDAY);
        $firstWeek = $schoolyear?->sepp_first_week;
        $this->firstWeek = in_array($firstWeek, ['A', 'B'], true)
            && $configuredMonday !== null
            && $this->validMonday($configuredMonday->toDateString()) ? $firstWeek : null;
    }

    public static function forUser(User $user): self
    {
        $schoolyearId = $user->schoolyear_id
            ?? SchoolTool::query()->where('school_id', $user->school_id)->value('active_schoolyear_id');

        return new self(Schoolyear::query()
            ->where('school_id', $user->school_id)
            ->find($schoolyearId));
    }

    public static function forV4User(User $user): ?self
    {
        return app(SchoolToolModuleStatusService::class)->versionFourFeatures()['admin_design']
            ? self::forUser($user)
            : null;
    }

    public static function presentForUser(User $user, array $payload): array
    {
        return self::forV4User($user)?->present($payload) ?? $payload;
    }

    /** @return array{schoolyear_id: int|null, schoolyear: string|null, monday: ?string, sunday: ?string, first_week: ?string, earliest_monday: ?string, latest_monday: ?string} */
    public function settings(): array
    {
        return [
            'schoolyear_id' => $this->schoolyear?->id,
            'schoolyear' => $this->schoolyear?->name,
            'monday' => $this->firstMonday?->toDateString(),
            'sunday' => $this->firstMonday?->addDays(6)->toDateString(),
            'first_week' => $this->firstWeek,
            'earliest_monday' => $this->yearStart?->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
            'latest_monday' => $this->yearEnd?->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
        ];
    }

    public function validMonday(string $value): bool
    {
        $date = self::date($value);

        return $date !== null && $date->dayOfWeekIso === 1
            && $this->yearStart !== null && $this->yearEnd !== null
            && $date->addDays(6)->greaterThanOrEqualTo($this->yearStart)
            && $date->lessThanOrEqualTo($this->yearEnd);
    }

    public function weekOf(string $value): ?string
    {
        if (array_key_exists($value, $this->weekByDate)) {
            return $this->weekByDate[$value];
        }

        $date = preg_match('/\A(\d{1,2})\.(\d{1,2})\.(\d{4})\z/', $value, $parts)
            ? self::date(sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]))
            : self::date($value);
        if ($this->firstWeek === null || $date === null || $date->lt($this->firstMonday)
            || $date->lt($this->yearStart) || $date->gt($this->yearEnd)) {
            return $this->weekByDate[$value] = null;
        }

        $monday = $date->startOfWeek(CarbonImmutable::MONDAY);
        $elapsedWeeks = intdiv((int) $this->firstMonday->diffInDays($monday), 7);

        return $this->weekByDate[$value] = $elapsedWeeks % 2 === 0
            ? $this->firstWeek
            : ($this->firstWeek === 'A' ? 'B' : 'A');
    }

    public function weekForDates(array $dates): ?string
    {
        $week = null;
        foreach ($dates as $date) {
            $currentWeek = is_string($date) ? $this->weekOf($date) : null;
            if ($currentWeek === null || ($week !== null && $currentWeek !== $week)) {
                return null;
            }
            $week = $currentWeek;
        }

        return $week;
    }

    public function isFortnightly(array $course): bool
    {
        $interval = (int) ($course['recurrence_interval'] ?? 0);

        return $interval > 0
            ? $interval === 2
            : preg_match('/\b2\s*-\s*wöchig\b/iu', (string) ($course['recurrence_label'] ?? $course['details'] ?? '')) === 1;
    }

    public function label(?string $week): string
    {
        return match ($this->unassignedReason($week)) {
            'start_week_missing' => '2-wöchig · Startwoche fehlt',
            'unclear_dates' => '2-wöchig · A/B unklar',
            default => "2-wöchig · {$week}-Woche",
        };
    }

    private function unassignedReason(?string $week): ?string
    {
        return match (true) {
            $week !== null => null,
            $this->firstWeek === null => 'start_week_missing',
            default => 'unclear_dates',
        };
    }

    public function formatDetails(array $course): string
    {
        $details = (string) ($course['details'] ?? '');
        if (! $this->isFortnightly($course)) {
            return $details;
        }

        $label = $this->label($this->weekForDates((array) ($course['dates'] ?? [])));
        $display = preg_replace(self::FORTNIGHTLY_LABEL, $label, $details, 1, $matches);

        return $matches > 0 ? ($display ?? $details) : implode(' · ', array_filter([$label, $details]));
    }

    /**
     * Add the current labels to a response after planning, storage and cache access.
     * Course keys, recurrence intervals and exact dates remain the inputs for scheduling.
     */
    public function present(array $payload): array
    {
        foreach ($payload as &$value) {
            if (is_array($value)) {
                $value = $this->present($value);
            }
        }
        unset($value);

        if ($this->isFortnightly($payload)) {
            if (array_key_exists('details', $payload)) {
                $payload['details'] = $this->formatDetails($payload);
            }
            $payload['sepp_week'] = $this->weekForDates((array) ($payload['dates'] ?? []));
            $payload['sepp_week_problem'] = $this->unassignedReason($payload['sepp_week']);
            $payload['recurrence_label'] = $this->label($payload['sepp_week']);
        }

        if (! empty($payload['display_schedule_rows']) && ! empty($payload['timetable_entries'])) {
            $labels = array_column($payload['timetable_entries'], 'recurrence_label', 'key');
            foreach ($payload['display_schedule_rows'] as &$row) {
                $entryKey = $row['entry_keys'][0] ?? null;
                if (isset($labels[$entryKey])) {
                    $row['label'] = preg_replace(self::FORTNIGHTLY_LABEL, $labels[$entryKey], $row['label'], 1) ?? $row['label'];
                }
            }
            unset($row);
            $payload['display_schedule_labels'] = array_column($payload['display_schedule_rows'], 'label');
        }

        return $payload;
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createMidnightDate((int) $parts[1], (int) $parts[2], (int) $parts[3], 'UTC');
    }
}

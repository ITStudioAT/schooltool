<?php

namespace App\Services\StudentsTimetables;

use App\Models\User;
use App\Services\SchoolHourService;
use App\Services\SchoolToolModuleStatusService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StudentTimetableV4Availability
{
    public const BLOCKED_MESSAGE = 'Mindestens ein Unterricht überschneidet sich mit einer gesperrten Zeit.';

    public function __construct(
        private SchoolToolModuleStatusService $modules,
        private SchoolHourService $schoolHours,
        private StudentTimetableOverviewService $overview,
        private StudentTimetableRememberedTtEntryService $remembered,
    ) {}

    public function enabled(): bool
    {
        return $this->modules->versionFourFeatures()['admin_design'];
    }

    /** @return array{closed_days: list<int>, closed_slots: list<string>} */
    public function settings(?array $state): array
    {
        return $state['weeklyAvailability'] ?? [
            'closed_days' => ($state['moduleSelection']['options']['includeSaturday'] ?? true) === false ? [6] : [],
            'closed_slots' => [],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function courseGroups(User $user): array
    {
        return $this->remembered->activeCourseGroupsForUser($user, $this->overview->courseGroupsForUser($user, includeMeetingTimes: true));
    }

    /** @return array<int, array<int, list<array{from: string, until: string}>>> */
    public function grid(User $user, array $groups): array
    {
        $configured = [];
        foreach ($this->schoolHours->listForUser($user) as $hour) {
            $range = $this->range($hour->from, $hour->until);
            if ($range !== null) {
                $configured[(int) $hour->hour][] = $range;
            }
        }

        $grid = array_fill_keys(StudentTimetableV3TimetableService::CALCULATION_WEEKDAYS, $configured);
        foreach ($groups as $group) {
            $weekday = (int) $group['weekday'];
            $hour = (int) $group['hour'];
            if (! isset($grid[$weekday]) || $hour < 1 || $hour > 30 || isset($configured[$hour])) {
                continue;
            }

            foreach ($this->meetingRanges($group) as $range) {
                if ($range !== null && ! in_array($range, $grid[$weekday][$hour] ?? [], true)) {
                    $grid[$weekday][$hour][] = $range;
                }
            }
        }

        foreach ($grid as &$hours) {
            ksort($hours, SORT_NUMERIC);
        }

        return $grid;
    }

    public function view(User $user, ?array $state): array
    {
        $settings = $this->settings($state);
        $importedGroups = $this->overview->courseGroupsForUser($user, includeMeetingTimes: true);
        $groups = $this->remembered->activeCourseGroupsForUser($user, $importedGroups);
        $grid = $this->grid($user, $groups);

        return [
            'settings' => $settings,
            'grid' => $grid,
            'blocked_course_keys' => $this->blockedGroupKeys($groups, $settings, $grid),
            'course_schedule_adjustments' => (object) $this->courseScheduleAdjustments($user, $importedGroups, $groups),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $importedGroups
     * @param  list<array<string, mixed>>  $activeGroups
     * @return array<string, array<string, mixed>|null>
     */
    private function courseScheduleAdjustments(User $user, array $importedGroups, array $activeGroups): array
    {
        $activeGroupsByKey = array_column($activeGroups, null, 'key');
        $adjustments = [];
        $weekCycle = null;

        foreach ($importedGroups as $group) {
            $key = $group['key'];
            $active = $activeGroupsByKey[$key] ?? null;
            if ($active === null) {
                $adjustments[$key] = null;

                continue;
            }

            if (($group['dates'] ?? []) !== ($active['dates'] ?? [])) {
                $weekCycle ??= StudentTimetableV4WeekCycle::forUser($user);
                $details = $weekCycle->present($active);
                $adjustments[$key] = [
                    'dates' => $details['dates'],
                    'recurrence_label' => $details['recurrence_label'],
                ];
            }

            foreach ($group['meeting_times'] ?? [] as $meeting) {
                if ($meeting['from'] !== $group['starts_at'] || $meeting['until'] !== $group['ends_at']) {
                    $adjustments[$key]['meeting_times'] = $group['meeting_times'];

                    break;
                }
            }
        }

        return $adjustments;
    }

    public function normalizedSettings(array $settings): array
    {
        $validated = Validator::make(['availability' => $settings], [
            'availability' => ['array:closed_days,closed_slots'],
            'availability.closed_days' => ['present', 'array', 'list', 'max:6'],
            'availability.closed_days.*' => ['integer:strict', 'between:1,6', 'distinct'],
            'availability.closed_slots' => ['present', 'array', 'list', 'max:180'],
            'availability.closed_slots.*' => ['string', 'regex:/\A[1-6]-(?:[1-9]|[12][0-9]|30)\z/', 'distinct'],
        ])->validate()['availability'];
        sort($validated['closed_days'], SORT_NUMERIC);
        sort($validated['closed_slots'], SORT_STRING);

        return $validated;
    }

    /** @return list<string> */
    public function blockedGroupKeys(array $groups, array $settings, array $grid): array
    {
        $blocked = [];
        $slotsByDay = $this->blockedHoursByDay($settings);
        foreach ($groups as $group) {
            $weekday = (int) $group['weekday'];
            if (in_array($weekday, $settings['closed_days'], true)) {
                $blocked[] = $group['key'];

                continue;
            }

            $hours = $slotsByDay[$weekday] ?? [];
            if ($hours === []) {
                continue;
            }

            $ranges = $this->meetingRanges($group);
            foreach ($hours as $hour) {
                if ($this->overlapsSlot((int) $group['hour'], $ranges, $hour, $grid[$weekday][$hour] ?? [])) {
                    $blocked[] = $group['key'];
                    break;
                }
            }
        }
        sort($blocked, SORT_STRING);

        return $blocked;
    }

    public function validateNewDraftCourses(User $user, array $state, ?array $previous): void
    {
        $selected = $this->draftCourseKeys($state);
        $newKeys = array_diff($selected, $this->draftCourseKeys($previous));
        if ($newKeys === []) {
            return;
        }

        $groups = $this->courseGroups($user);
        if (array_diff($newKeys, array_column($groups, 'key')) !== []) {
            throw ValidationException::withMessages(['availability' => 'Der ausgewählte Unterricht ist nicht mehr verfügbar.']);
        }

        $blocked = $this->blockedGroupKeys($groups, $this->settings($state), $this->grid($user, $groups));
        if (array_intersect($newKeys, $blocked) !== []) {
            $this->rejectBlocked();
        }
    }

    public function validatePublication(User $user, array $timetable, array $state): void
    {
        $settings = $this->settings($state);
        $groups = $this->courseGroups($user);
        $grid = $this->grid($user, $groups);
        $blockedKeys = $this->blockedGroupKeys($groups, $settings, $grid);
        if (array_intersect($this->draftCourseKeys($state), $blockedKeys) !== []) {
            $this->rejectBlocked();
        }

        $slotsByDay = $this->blockedHoursByDay($settings);
        foreach ($timetable['semesters'] as $semester) {
            foreach ($semester['weeks'] as $week) {
                foreach ($week['hours'] as $row) {
                    foreach (array_values($row['cells']) as $index => $cell) {
                        $weekday = $this->publicationWeekday($timetable['weekdays'][$index]['label'] ?? '');
                        foreach ($cell['courses'] ?? [] as $course) {
                            $range = $this->range($course['time_from'] ?? null, $course['time_until'] ?? null);
                            if ($weekday === null
                                || in_array($weekday, $settings['closed_days'], true)
                                || in_array($course['course_group_key'] ?? '', $blockedKeys, true)) {
                                $this->rejectBlocked();
                            }
                            foreach ($slotsByDay[$weekday] ?? [] as $hour) {
                                if ($this->overlapsSlot((int) $row['hour'], $range === null ? [] : [$range], $hour, $grid[$weekday][$hour] ?? [])) {
                                    $this->rejectBlocked();
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /** @return list<string> */
    private function draftCourseKeys(?array $state): array
    {
        return Validator::make(['course_keys' => $state['manualTimetableDraft']['selectedCourseKeys'] ?? []], [
            'course_keys' => ['array', 'list', 'max:500'],
            'course_keys.*' => ['string', 'max:255'],
        ])->validate()['course_keys'];
    }

    /** @return array<int, list<int>> */
    private function blockedHoursByDay(array $settings): array
    {
        $hours = [];
        foreach ($settings['closed_slots'] as $slot) {
            [$day, $hour] = explode('-', $slot);
            $hours[(int) $day][] = (int) $hour;
        }

        return $hours;
    }

    /** @return list<array{from: string, until: string}|null> */
    private function meetingRanges(array $group): array
    {
        $ranges = [];
        $meetings = $group['meeting_times'] ?? [[
            'date' => null,
            'from' => $group['starts_at'] ?? null,
            'until' => $group['ends_at'] ?? null,
        ]];
        foreach ($meetings as $meeting) {
            if ($meeting['date'] !== null && ! in_array($meeting['date'], $group['dates'] ?? [], true)) {
                continue;
            }
            $ranges[] = $this->range($meeting['from'], $meeting['until']);
        }

        return $ranges;
    }

    /** @return array{from: string, until: string}|null */
    private function range(?string $from, ?string $until): ?array
    {
        $from = $this->normalizedTime($from);
        $until = $this->normalizedTime($until);

        return $from !== null && $until !== null && $from < $until ? ['from' => $from, 'until' => $until] : null;
    }

    private function normalizedTime(?string $value): ?string
    {
        return preg_match('/\A([01]?[0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?\z/', trim($value ?? ''), $matches)
            ? sprintf('%02d:%s:%s', (int) $matches[1], $matches[2], $matches[3] ?? '00')
            : null;
    }

    private function overlapsSlot(int $period, array $meetings, int $blockedPeriod, array $blockedRanges): bool
    {
        if ($meetings === [] || $blockedRanges === []) {
            return $period === $blockedPeriod;
        }

        foreach ($meetings as $meeting) {
            if ($meeting === null) {
                if ($period === $blockedPeriod) {
                    return true;
                }

                continue;
            }
            foreach ($blockedRanges as $blocked) {
                if ($meeting['from'] < $blocked['until'] && $blocked['from'] < $meeting['until']) {
                    return true;
                }
            }
        }

        return false;
    }

    private function publicationWeekday(string $label): ?int
    {
        return match (mb_strtolower(trim($label), 'UTF-8')) {
            'mo', 'montag' => 1,
            'di', 'dienstag' => 2,
            'mi', 'mittwoch' => 3,
            'do', 'donnerstag' => 4,
            'fr', 'freitag' => 5,
            'sa', 'samstag' => 6,
            default => null,
        };
    }

    private function rejectBlocked(): never
    {
        throw ValidationException::withMessages(['availability' => self::BLOCKED_MESSAGE]);
    }
}

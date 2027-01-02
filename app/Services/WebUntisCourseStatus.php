<?php

namespace App\Services;

use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingSchoolHour;
use App\Models\User;
use App\Support\WebUntisTopic;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WebUntisCourseStatus
{
    private const STATUSES = [null, 'entered', 'missing', 'partial'];

    public function __construct(private WebUntisStoffService $browser, private WebUntisClassAdministration $webUntis) {}

    public function sync(User $user, TeachingCourse $course, #[\SensitiveParameter] ?array $login = null): array
    {
        abort_unless(
            (int) $course->user_id === (int) $user->id
            && (int) $course->school_id === (int) $user->school_id
            && (int) $course->schoolyear_id === (int) $user->schoolyear_id,
            403,
        );

        return $this->syncCourses($user, [$course], $login, includeOpenEntries: false);
    }

    public function syncOpenEntries(User $user, #[\SensitiveParameter] ?array $login = null): array
    {
        $courses = TeachingCourse::query()
            ->where('user_id', $user->id)
            ->where('school_id', $user->school_id)
            ->where('schoolyear_id', $user->schoolyear_id)
            ->orderBy('id')->get()->all();

        return $this->syncCourses($user, $courses, $login, includeOpenEntries: true);
    }

    /** @param list<TeachingCourse> $courses */
    private function syncCourses(User $user, array $courses, #[\SensitiveParameter] ?array $login, bool $includeOpenEntries): array
    {
        $url = $this->webUntis->schoolUrl($user);
        abort_if($url === null, 422, 'Für diese Schule ist kein WebUntis-Zugang eingerichtet.');
        $lock = Cache::store('file')->lock("webuntis-course-status:{$user->id}:{$user->school_id}:{$user->schoolyear_id}", 180);
        abort_unless($lock->get(), 409, 'Eine WebUntis-Abfrage für diese Kurse läuft bereits.');

        try {
            $through = now('Europe/Vienna')->toDateString();
            $scopes = array_values(array_filter(
                array_map(fn (TeachingCourse $course): array => $this->scope($course, $through, $includeOpenEntries), $courses),
                fn (array $scope): bool => $scope['dates'] !== [],
            ));
            abort_if(! $includeOpenEntries && $scopes === [], 422, 'Dieser Kurs hat bis heute keine regulären Unterrichtstermine.');
            $result = $this->browser->readCourseStatus($user, $url, $scopes, $login, $includeOpenEntries);
            if (! $result['ok']) {
                return $result;
            }

            $summary = $this->persistStatuses($scopes, $through, $includeOpenEntries, $result['statuses']);

            return ['ok' => true, ...$summary, ...($includeOpenEntries ? $result['openEntries'] : ['courseId' => (int) $courses[0]->id])];
        } finally {
            $lock->release();
        }
    }

    private function persistStatuses(array $scopes, string $through, bool $includeOpenEntries, array $results): array
    {
        return DB::transaction(function () use ($scopes, $through, $includeOpenEntries, $results): array {
            $checked = array_sum(array_map(fn (array $scope): int => count($scope['dates']), $scopes));
            $statuses = collect($results)->keyBy('id');
            abort_unless($statuses->count() === $checked, 502, 'WebUntis hat unvollständige Kursdaten geliefert.');
            $checkedAt = now();
            $topicChecked = 0;
            $attendanceChecked = 0;
            $differences = [];

            foreach ($scopes as $scope) {
                $current = TeachingCourse::query()->lockForUpdate()->findOrFail($scope['course']);
                $dates = $current->teachingCourseDates()->lockForUpdate()->get()->keyBy('id');
                abort_unless($this->scope($current, $through, $includeOpenEntries, $dates->all()) === $scope, 409, 'Die Kursdaten wurden während der Abfrage geändert. Bitte erneut abfragen.');

                foreach ($scope['dates'] as $item) {
                    $status = $statuses->get($item['id']);
                    $hashes = $status['topicHashes'] ?? null;
                    abort_unless(
                        is_array($status) && array_key_exists('topic', $status) && array_key_exists('attendance', $status)
                            && in_array($status['topic'], self::STATUSES, true) && in_array($status['attendance'], self::STATUSES, true)
                            && is_array($hashes) && array_is_list($hashes)
                            && collect($hashes)->every(fn ($hash): bool => is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1),
                        502,
                        'WebUntis hat einen ungültigen Terminstatus geliefert.',
                    );
                    /** @var TeachingCourseDate $date */
                    $date = $dates->get($item['id']);
                    $date->forceFill([
                        'webuntis_topic_status' => $status['topic'],
                        'webuntis_topic_hashes' => $hashes,
                        'webuntis_attendance_status' => $status['attendance'],
                        'webuntis_checked_at' => $checkedAt,
                        'webuntis_schedule_key' => $date->webUntisScheduleKey($current),
                    ])->save();
                    $topicChecked += (int) ($status['topic'] !== null);
                    $attendanceChecked += (int) ($status['attendance'] !== null);
                    if ($includeOpenEntries && $date->webUntisStatus($current)['webuntis_topic_status'] === 'differs') {
                        $variants = $status['topicVariants'] ?? null;
                        abort_unless(is_array($variants) && $variants !== [], 502, 'WebUntis hat keine lesbare Stoffabweichung geliefert.');
                        $differences[] = [
                            'courseId' => $current->id,
                            'course' => $current->title,
                            'date' => $item['date'],
                            'schooltoolTopic' => WebUntisTopic::plainText($date->content),
                            'webUntisTopics' => $variants,
                        ];
                    }
                }
            }

            usort($differences, fn (array $first, array $second): int => [$first['date'], $first['course']] <=> [$second['date'], $second['course']]);

            return compact('checked', 'topicChecked', 'attendanceChecked', 'differences');
        });
    }

    /** @param array<TeachingCourseDate>|null $dates */
    private function scope(TeachingCourse $course, string $through, bool $includeOpenEntries, ?array $dates = null): array
    {
        $times = TeachingSchoolHour::query()
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->get(['hour', 'from', 'until'])->groupBy('hour');
        $dates ??= $course->teachingCourseDates()->get()->all();
        $items = [];
        foreach ($dates as $date) {
            $hours = $date->activeHours();
            if ($hours === [] || $date->date === null || $date->date->toDateString() > $through) {
                continue;
            }

            $periods = [];
            foreach ($hours as $hour) {
                $matches = $times->get($hour);
                if ($matches?->count() !== 1) {
                    $periods = [];
                    break;
                }
                $period = $matches->first();
                $periods[] = ['hour' => $hour, 'start' => substr($period->from, 0, 5), 'end' => substr($period->until, 0, 5)];
            }
            $items[$date->id] = ['id' => (int) $date->id, 'date' => $date->date->toDateString(), 'periods' => $periods];
            if ($includeOpenEntries) {
                $items[$date->id]['schooltoolHash'] = WebUntisTopic::fingerprint($date->content);
            }
        }
        ksort($items);

        return [
            'course' => (int) $course->id,
            'user' => (int) $course->user_id,
            'school' => (int) $course->school_id,
            'schoolyear' => (int) $course->schoolyear_id,
            'title' => (string) $course->title,
            'classes' => $course->classes ?? [],
            'dates' => array_values($items),
        ];
    }
}

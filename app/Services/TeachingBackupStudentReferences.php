<?php

namespace App\Services;

use App\Models\UserGroupMember;
use Illuminate\Validation\ValidationException;

class TeachingBackupStudentReferences
{
    /**
     * The attendance format uses the primary course membership ID, which can come from either ID space.
     * Work groups use account IDs. Old import aliases are usable only when the archive relates them to an account.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     * @param  array<int, int>  $userIds
     * @param  array<int, int>  $importIds
     * @param  array<int, int>  $importUsers
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function remap(array $tables, array $userIds, array $importIds, array $importUsers): array
    {
        $attendance = [];
        $courseUsers = [];
        $courseImportUsers = [];
        $workUsers = [];
        $attendanceTargets = [];
        foreach ($tables['teaching_course_students'] ?? [] as $student) {
            $course = (int) $student['teaching_course_id'];
            $user = (int) ($student['user_id'] ?? 0);
            $import = (int) ($student['import116_id'] ?? 0);
            if ($user > 0) {
                $attendance[$course][$user]['user'] = $userIds[$user] ?? null;
                $courseUsers[$course][$user] = true;
            } elseif ($import > 0) {
                $attendance[$course][$import]['import'] = $importIds[$import] ?? null;
                if (isset($importUsers[$import])) {
                    $courseImportUsers[$course][$import] = $importUsers[$import];
                    $courseUsers[$course][$importUsers[$import]] = true;
                }
            }
        }
        foreach ($attendance as $course => $sources) {
            foreach ($sources as $candidates) {
                foreach ($candidates as $target) {
                    if ($target !== null) {
                        $attendanceTargets[$course][$target] = ($attendanceTargets[$course][$target] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($tables['teaching_course_work_group_students'] ?? [] as $student) {
            $workUsers[$student['teaching_course_work_id']][$student['user_id']] = true;
        }

        foreach ($tables['teaching_course_dates'] ?? [] as $index => $date) {
            $course = (int) $date['teaching_course_id'];
            $tables['teaching_course_dates'][$index] = $this->remapDate($date, $attendance[$course] ?? [], $attendanceTargets[$course] ?? []);
        }
        foreach ($tables['teaching_course_works'] ?? [] as $index => $work) {
            $course = (int) $work['teaching_course_id'];
            $accounts = ($workUsers[$work['id']] ?? []) + ($courseUsers[$course] ?? []);
            $importAccounts = $courseImportUsers[$course] ?? [];
            $tables['teaching_course_works'][$index] = $this->remapWork($work, $accounts, $importAccounts, $userIds);
        }

        return $tables;
    }

    private function remapDate(array $date, array $attendance, array $attendanceTargets): array
    {
        $resolve = function (int $source) use ($attendance, $attendanceTargets, $date): int {
            $candidates = $attendance[$source] ?? [];
            $target = count($candidates) === 1 ? reset($candidates) : null;
            if ($target === null || $attendanceTargets[$target] !== 1) {
                $this->invalid((int) $date['teaching_course_id'], 'Anwesenheit');
            }

            return $target;
        };

        if (isset($date['attendance'])) {
            $remapped = [];
            foreach ($this->decode($date['attendance']) as $key => $state) {
                if (! preg_match('/\A(s_)?([1-9][0-9]*)\z/', (string) $key, $matches)) {
                    $this->invalid((int) $date['teaching_course_id'], 'Anwesenheit');
                }
                $remapped[$matches[1].$resolve((int) $matches[2])] = $state;
            }
            $date['attendance'] = json_encode($remapped, JSON_THROW_ON_ERROR);
        }
        if (isset($date['status'])) {
            $status = $this->decode($date['status']);
            foreach ($status as &$item) {
                if (is_string($item) && str_starts_with($item, 'att:')) {
                    if (! preg_match('/\Aatt:(s_)?([1-9][0-9]*):(.*)\z/', $item, $matches)) {
                        $this->invalid((int) $date['teaching_course_id'], 'Anwesenheit');
                    }
                    $item = 'att:'.$matches[1].$resolve((int) $matches[2]).':'.$matches[3];
                }
            }
            unset($item);
            $date['status'] = json_encode($status, JSON_THROW_ON_ERROR);
        }

        return $date;
    }

    private function remapWork(array $work, array $accounts, array $importAccounts, array $userIds): array
    {
        if (! isset($work['groups'])) {
            return $work;
        }
        $targets = [];
        $resolve = function (mixed $reference, bool $explicitUser = false) use ($accounts, $importAccounts, $userIds, $work, &$targets): int {
            $id = filter_var($reference, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $this->invalid((int) $work['teaching_course_id'], 'Arbeitsgruppen');
            }
            $direct = isset($accounts[$id]) ? $id : null;
            $import = $explicitUser ? null : ($importAccounts[$id] ?? null);
            if ($direct !== null && $import !== null && $direct !== $import) {
                $this->invalid((int) $work['teaching_course_id'], 'Arbeitsgruppen');
            }
            $account = $direct ?? $import;
            $target = $userIds[$account] ?? null;
            if ($target === null || (isset($targets[$target]) && $targets[$target] !== $account)) {
                $this->invalid((int) $work['teaching_course_id'], 'Arbeitsgruppen');
            }
            $targets[$target] = $account;

            return $target;
        };

        $groups = $this->decode($work['groups']);
        foreach ($groups as &$group) {
            if (! is_array($group)) {
                $this->invalid((int) $work['teaching_course_id'], 'Arbeitsgruppen');
            }
            foreach (['student_ids', 'students'] as $field) {
                foreach ($group[$field] ?? [] as $index => $student) {
                    if (is_array($student)) {
                        foreach (['id', 'student_id', 'user_id'] as $key) {
                            if (isset($student[$key])) {
                                $group[$field][$index][$key] = $resolve($student[$key], $key === 'user_id');
                            }
                        }
                    } else {
                        $group[$field][$index] = $resolve($student);
                    }
                }
            }
            foreach (['grades', 'comments', 'points'] as $field) {
                foreach ($group[$field] ?? [] as $index => $value) {
                    if (isset($value['student_id'])) {
                        $group[$field][$index]['student_id'] = $resolve($value['student_id']);
                    }
                }
            }
        }
        unset($group);
        $work['groups'] = json_encode($groups, JSON_THROW_ON_ERROR);

        return $work;
    }

    public function groupMember(array $member, array $userIds, array $importIds): array
    {
        [$map, $prefix, $column] = match ($member['member_provider'] ?? null) {
            UserGroupMember::PROVIDER_USER => [$userIds, 'user:', 'user_id'],
            UserGroupMember::PROVIDER_IMPORT116_STUDENT => [$importIds, 'import116.student:', 'import116_id'],
            default => [null, '', null],
        };
        if (($member['member_provider'] ?? null) === UserGroupMember::PROVIDER_IMPORT116_PARENT_CONTACT
            && ctype_digit((string) ($member['member_ref'] ?? ''))) {
            $map = $importIds;
            $column = 'import116_id';
        }
        if ($map === null) {
            return $member;
        }
        $ref = (string) ($member['member_ref'] ?? '');
        $hasPrefix = $prefix !== '' && str_starts_with($ref, $prefix);
        $id = $hasPrefix ? substr($ref, strlen($prefix)) : $ref;
        $meta = $this->decode($member['meta'] ?? []);
        if (! ctype_digit($id) || ! isset($map[$id]) || (isset($meta[$column]) && (int) $meta[$column] !== (int) $id)) {
            throw ValidationException::withMessages(['backup' => 'Eine gespeicherte Kursgruppe enthält eine fehlende oder widersprüchliche Zuordnung.']);
        }
        $target = $map[$id];
        $member['member_ref'] = ($hasPrefix ? $prefix : '').$target;
        if (isset($meta[$column])) {
            $meta[$column] = $target;
            $member['meta'] = json_encode($meta, JSON_THROW_ON_ERROR);
        }

        return $member;
    }

    private function decode(mixed $value): array
    {
        return is_array($value) ? $value : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    private function invalid(int $course, string $area): never
    {
        throw ValidationException::withMessages(['backup' => "{$area} im Kurs {$course}: Eine gespeicherte Schülerzuordnung fehlt oder ist mehrdeutig."]);
    }
}

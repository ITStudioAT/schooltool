<?php

namespace App\Services;

use App\Models\TeachingCourse;

class TeachingWorkGroupRoster
{
    public function __construct(private TeachingCourseStudentActivity $studentActivity) {}

    /**
     * @return array{names: array<string, string>, active: array<string, string>, source_ids: array<int, string>}
     */
    public function forCourse(TeachingCourse $course): array
    {
        $names = [];
        $activeNames = [];
        $registeredIds = [];
        $importIds = [];
        $course->loadMissing(['teachingCourseStudents.user', 'teachingCourseStudents.import116.user']);
        foreach ($course->teachingCourseStudents as $membership) {
            $user = $this->studentActivity->resolve($membership, $course);
            $import = $membership->import116;
            $validImport = $import && (int) $import->school_id === (int) $course->school_id
                && (int) $import->schoolyear_id === (int) $course->schoolyear_id;
            if (! $user && ! $validImport) {
                continue;
            }

            $person = $user ?? $import;
            $personKey = $user ? "user:{$user->id}" : "import:{$import->id}";
            $name = implode(', ', array_filter([trim((string) $person->last_name), trim((string) $person->first_name)]));
            $names[$personKey] = $name !== '' ? $name : 'Schüler:in ohne Namen';
            if ($membership->canceled_at === null && ($user?->is_active === null || (bool) $user->is_active)) {
                $activeNames[$personKey] = $names[$personKey];
            }
            if ($user) {
                $registeredIds[$user->id] = $personKey;
            }
            if ($validImport) {
                $importIds[$import->id] = $personKey;
            }
        }

        return ['names' => $names, 'active' => $activeNames, 'source_ids' => $registeredIds + $importIds];
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<int, string>  $sourceIds
     * @param  array<string, string>  $names
     * @return array<string, string>
     */
    public function members(array $group, array $sourceIds, array $names): array
    {
        $memberIds = array_intersect_key($sourceIds, array_fill_keys($group['student_ids'] ?? [], true));

        return array_intersect_key($names, array_fill_keys($memberIds, true));
    }
}

<?php

namespace App\Services\Teaching;

use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryDefinition;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class TeachingEntryDefinitionBinding
{
    public static function definitionIdForCourse(int $courseId, ?string $shortName, bool $gradingOnly): ?int
    {
        if ($courseId <= 0 || $shortName === null || $shortName === '') {
            return null;
        }

        $matches = self::courseDefinitions($gradingOnly)->where('course.id', $courseId)
            ->where('definition.short_name', $shortName)->limit(2)
            ->get(['definition.id', 'definition.short_name']);

        return $matches->count() === 1 && $matches->first()->short_name === $shortName
            ? (int) $matches->first()->id
            : null;
    }

    public static function bind(TeachingCourseWork|TeachingCourseStudentEntry $assessment): void
    {
        if (! $assessment->exists || $assessment->isDirty(['teaching_course_id', 'type'])) {
            $assessment->teaching_entry_definition_id = self::definitionIdForCourse(
                (int) $assessment->teaching_course_id, $assessment->type, $assessment instanceof TeachingCourseWork,
            );
        }
    }

    public static function rebindCourse(int $courseId): void
    {
        foreach (['teaching_course_works', 'teaching_course_student_entries'] as $table) {
            $definitionId = self::courseDefinitions($table === 'teaching_course_works')
                ->whereColumn('course.id', "$table.teaching_course_id")
                ->whereColumn('definition.short_name', "$table.type")
                ->selectRaw('case when count(*) = 1 then min(definition.id) end');

            DB::table($table)->where('teaching_course_id', $courseId)
                ->update(['teaching_entry_definition_id' => $definitionId]);
        }
    }

    /**
     * Keep the legacy type column usable for existing clients and export formats.
     * Only unbound rows can join by the old code; an existing ID always takes precedence.
     *
     * @return array{works: int, entries: int}
     */
    public static function retag(TeachingEntryDefinition $definition, string $previousCode): array
    {
        $counts = ['works' => 0, 'entries' => 0];
        foreach (self::references($definition, $previousCode) as $kind => $references) {
            $counts[$kind] = $references->update([
                'type' => $definition->short_name,
                'teaching_entry_definition_id' => $definition->id,
            ]);
        }

        return $counts;
    }

    public static function detach(TeachingEntryDefinition $definition): void
    {
        foreach (self::references($definition, $definition->short_name) as $references) {
            $references->where('teaching_entry_definition_id', $definition->id)
                ->update(['teaching_entry_definition_id' => null]);
        }
    }

    /** @return array<string, Builder> */
    private static function references(TeachingEntryDefinition $definition, string $code): array
    {
        $courses = TeachingCourse::query()->select('id')
            ->where('teaching_entry_area_id', $definition->teaching_entry_area_id)
            ->where('school_id', $definition->school_id)
            ->where('schoolyear_id', $definition->schoolyear_id)
            ->where('user_id', $definition->user_id);
        $tables = ['entries' => 'teaching_course_student_entries'];
        if ($definition->category === 'Benotung') {
            $tables = ['works' => 'teaching_course_works', ...$tables];
        }

        return array_map(fn (string $table): Builder => DB::table($table)
            ->whereIn('teaching_course_id', $courses)
            ->where(fn (Builder $query) => $query->where('teaching_entry_definition_id', $definition->id)
                ->orWhere(fn (Builder $query) => $query->whereNull('teaching_entry_definition_id')->where('type', $code))), $tables);
    }

    private static function courseDefinitions(bool $gradingOnly): Builder
    {
        return DB::table('teaching_entry_definitions as definition')
            ->join('teaching_courses as course', function (JoinClause $join): void {
                $join->on('definition.teaching_entry_area_id', '=', 'course.teaching_entry_area_id')
                    ->on('definition.user_id', '=', 'course.user_id')
                    ->on('definition.school_id', '=', 'course.school_id')
                    ->on('definition.schoolyear_id', '=', 'course.schoolyear_id');
            })
            ->when($gradingOnly, fn (Builder $query) => $query->where('definition.category', 'Benotung'));
    }
}

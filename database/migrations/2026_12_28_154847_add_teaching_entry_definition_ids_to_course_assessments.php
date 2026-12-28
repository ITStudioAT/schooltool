<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->tables() as $name => $foreignKey) {
            Schema::table($name, function (Blueprint $table) use ($foreignKey): void {
                $table->foreignId('teaching_entry_definition_id')->nullable()
                    ->constrained('teaching_entry_definitions', indexName: $foreignKey)->nullOnDelete();
            });

            $definitionId = DB::table('teaching_entry_definitions as definition')
                ->join('teaching_courses as course', function (JoinClause $join): void {
                    $join->on('definition.teaching_entry_area_id', '=', 'course.teaching_entry_area_id')
                        ->on('definition.user_id', '=', 'course.user_id')
                        ->on('definition.school_id', '=', 'course.school_id')
                        ->on('definition.schoolyear_id', '=', 'course.schoolyear_id');
                })
                ->whereColumn('course.id', "$name.teaching_course_id")
                ->whereColumn('definition.short_name', "$name.type")
                ->when($name === 'teaching_course_works', fn (Builder $query) => $query->where('definition.category', 'Benotung'))
                ->selectRaw('case when count(*) = 1 then min(definition.id) end');

            DB::table($name)->whereNotNull('type')->update(['teaching_entry_definition_id' => $definitionId]);
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $name => $foreignKey) {
            Schema::table($name, function (Blueprint $table) use ($foreignKey): void {
                $table->dropForeign($foreignKey);
                $table->dropColumn('teaching_entry_definition_id');
            });
        }
    }

    /** @return array<string, string> */
    private function tables(): array
    {
        return [
            'teaching_course_works' => 'teaching_course_works_definition_fk',
            'teaching_course_student_entries' => 'teaching_student_entries_definition_fk',
        ];
    }
};

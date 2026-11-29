<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_tests', function (Blueprint $table): void {
            $table->foreignId('teaching_course_work_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->json('work_student_ids')->nullable();
            $table->string('room_plan_mode', 10)->default('fixed');
        });

        Schema::table('network_test_attempts', function (Blueprint $table): void {
            $table->json('room_layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_test_attempts', function (Blueprint $table): void {
            $table->dropColumn('room_layout');
        });

        Schema::table('network_tests', function (Blueprint $table): void {
            $table->dropForeign(['teaching_course_work_id']);
            $table->dropUnique(['teaching_course_work_id']);
            $table->dropColumn(['teaching_course_work_id', 'work_student_ids', 'room_plan_mode']);
        });
    }
};

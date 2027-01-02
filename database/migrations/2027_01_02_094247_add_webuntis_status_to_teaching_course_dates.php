<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('teaching_course_dates', function (Blueprint $table) {
            $table->string('webuntis_topic_status', 8)->nullable();
            $table->string('webuntis_attendance_status', 8)->nullable();
            $table->timestamp('webuntis_checked_at')->nullable();
            $table->string('webuntis_schedule_key', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teaching_course_dates', function (Blueprint $table) {
            $table->dropColumn(['webuntis_topic_status', 'webuntis_attendance_status', 'webuntis_checked_at', 'webuntis_schedule_key']);
        });
    }
};

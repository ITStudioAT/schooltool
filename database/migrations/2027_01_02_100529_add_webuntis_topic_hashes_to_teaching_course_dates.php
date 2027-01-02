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
            $table->json('webuntis_topic_hashes')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teaching_course_dates', function (Blueprint $table) {
            $table->dropColumn('webuntis_topic_hashes');
        });
    }
};

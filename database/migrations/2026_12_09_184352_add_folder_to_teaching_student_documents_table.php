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
        Schema::table('teaching_student_documents', function (Blueprint $table) {
            $table->string('folder', 24)->nullable();
            $table->unsignedBigInteger('teaching_course_id')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teaching_student_documents', function (Blueprint $table) {
            $table->dropColumn(['folder', 'teaching_course_id']);
        });
    }
};

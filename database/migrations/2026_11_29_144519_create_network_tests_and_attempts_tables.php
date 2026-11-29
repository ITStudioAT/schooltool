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
        Schema::create('network_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teaching_course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->unsignedSmallInteger('room_plan');
            $table->json('question_pools');
            $table->json('question_counts');
            $table->json('points');
            $table->string('start_mode', 10);
            $table->unsignedInteger('duration_minutes');
            $table->unsignedBigInteger('starts_at')->nullable();
            $table->unsignedBigInteger('ends_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('network_test_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('network_test_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->json('questions');
            $table->json('answers');
            $table->json('room_plan_state')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedBigInteger('completed_at')->nullable();
            $table->string('completion_reason', 10)->nullable();
            $table->unique(['network_test_id', 'student_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('network_test_attempts');
        Schema::dropIfExists('network_tests');
    }
};

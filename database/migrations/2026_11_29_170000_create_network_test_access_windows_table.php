<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_test_access_windows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('network_test_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->string('start_mode', 10);
            $table->unsignedInteger('duration_minutes');
            $table->unsignedBigInteger('starts_at')->nullable();
            $table->unsignedBigInteger('ends_at')->nullable();
            $table->timestamps();
            $table->unique(['network_test_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('network_test_access_windows');
    }
};

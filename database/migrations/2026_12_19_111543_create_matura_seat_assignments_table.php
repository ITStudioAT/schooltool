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
        Schema::create('matura_seat_assignments', function (Blueprint $table): void {
            $table->foreignId('matura_student_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('matura_room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('matura_room_preset_id')->constrained()->cascadeOnDelete();
            $table->string('position', 5);
            $table->unique(['matura_room_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('matura_seat_assignments');
    }
};

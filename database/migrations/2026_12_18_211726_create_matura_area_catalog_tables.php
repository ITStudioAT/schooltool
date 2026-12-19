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
        Schema::create('matura_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
            $table->unique(['school_id', 'name']);
        });

        Schema::create('matura_toilets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();
        });

        Schema::create('matura_area_room', function (Blueprint $table): void {
            $table->foreignId('matura_area_id')->constrained()->cascadeOnDelete();
            $table->foreignId('matura_room_preset_id')->unique()->constrained()->cascadeOnDelete();
        });

        Schema::create('matura_area_toilet', function (Blueprint $table): void {
            $table->foreignId('matura_area_id')->constrained()->cascadeOnDelete();
            $table->foreignId('matura_toilet_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->primary(['matura_area_id', 'matura_toilet_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('matura_area_toilet');
        Schema::dropIfExists('matura_area_room');
        Schema::dropIfExists('matura_toilets');
        Schema::dropIfExists('matura_areas');
    }
};

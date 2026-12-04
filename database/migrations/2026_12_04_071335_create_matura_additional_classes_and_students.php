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
        Schema::create('matura_additional_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained();
            $table->foreignId('schoolyear_id')->constrained();
            $table->string('name', 80);
            $table->string('name_key', 80);
            $table->unique(['school_id', 'schoolyear_id', 'name_key'], 'matura_additional_classes_scope_unique');
            $table->timestamps();
        });
        Schema::create('matura_additional_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matura_additional_class_id')->constrained();
            $table->unsignedBigInteger('import116_id')->nullable()->unique();
            $table->string('first_name', 80)->nullable();
            $table->string('last_name', 80)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('matura_additional_students');
        Schema::dropIfExists('matura_additional_classes');
    }
};

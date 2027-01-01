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
        Schema::create('web_untis_absences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('schoolyear_id')->constrained('schoolyears')->cascadeOnDelete();
            $table->string('class_name');
            $table->string('student_code');
            $table->string('student_name', 512);
            $table->date('absence_date');
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->string('status', 16);
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('request_id');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['school_id', 'schoolyear_id', 'class_name', 'absence_date'], 'web_untis_absence_class_date');
            $table->unique(['school_id', 'schoolyear_id', 'created_by', 'request_id'], 'web_untis_absence_request');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('web_untis_absences');
    }
};

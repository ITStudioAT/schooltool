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
        Schema::table('teaching_course_student_entries', function (Blueprint $table): void {
            $table->string('sokrates_pdf_disk', 32)->nullable();
        });

        Schema::create('teaching_student_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('school_id')->constrained();
            $table->string('owner_key', 72);
            $table->string('name', 220);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('storage_disk', 32);
            $table->timestamp('created_at');
            $table->index(['school_id', 'owner_key']);
        });

        Schema::create('teaching_student_file_moves', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('school_id')->index();
            $table->string('kind', 12);
            $table->unsignedBigInteger('record_id');
            $table->uuid('receipt_id')->nullable();
            $table->string('source_disk', 32);
            $table->text('source_path');
            $table->string('target_disk', 32);
            $table->string('target_path');
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->timestamp('removed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teaching_student_file_moves');
        Schema::dropIfExists('teaching_student_documents');
        Schema::table('teaching_course_student_entries', function (Blueprint $table): void {
            $table->dropColumn('sokrates_pdf_disk');
        });
    }
};

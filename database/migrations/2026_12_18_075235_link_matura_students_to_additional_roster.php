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
        Schema::table('matura_students', function (Blueprint $table): void {
            $table->foreignId('matura_additional_student_id')->nullable()->constrained()->nullOnDelete();
            $table->unique(['matura_session_id', 'matura_additional_student_id'], 'matura_students_session_additional_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('matura_students', function (Blueprint $table): void {
            $table->dropUnique('matura_students_session_additional_unique');
            $table->dropConstrainedForeignId('matura_additional_student_id');
        });
    }
};

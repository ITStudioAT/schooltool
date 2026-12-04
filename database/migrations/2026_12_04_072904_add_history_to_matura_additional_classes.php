<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('matura_additional_classes', function (Blueprint $table) {
            $table->json('previous_names')->nullable();
            $table->softDeletes();
        });
        Schema::table('matura_additional_students', function (Blueprint $table) {
            $table->unique(['matura_additional_class_id', 'import116_id'], 'matura_additional_students_class_import_unique');
            $table->dropUnique(['import116_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('matura_additional_classes')->whereNotNull('previous_names')->orWhereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Class history must be preserved before rolling back.');
        }
        Schema::table('matura_additional_students', function (Blueprint $table) {
            $table->unique('import116_id');
            $table->dropUnique('matura_additional_students_class_import_unique');
        });
        Schema::table('matura_additional_classes', function (Blueprint $table) {
            $table->dropColumn('previous_names');
            $table->dropSoftDeletes();
        });
    }
};

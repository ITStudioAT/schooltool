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
        Schema::table('teaching_entry_grading_parts', function (Blueprint $table) {
            $table->boolean('is_direct_grading')->default(false);
        });

        Schema::table('teaching_entry_areas', function (Blueprint $table) {
            $table->boolean('exclude_unassigned_from_grade')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teaching_entry_grading_parts', function (Blueprint $table) {
            $table->dropColumn('is_direct_grading');
        });

        Schema::table('teaching_entry_areas', function (Blueprint $table) {
            $table->dropColumn('exclude_unassigned_from_grade');
        });
    }
};

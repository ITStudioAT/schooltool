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
        Schema::table('web_untis_absences', function (Blueprint $table) {
            $table->date('ends_on')->nullable();
            $table->string('webuntis_key', 64)->nullable();
            $table->boolean('webuntis_open')->nullable();
            $table->unique(['school_id', 'schoolyear_id', 'class_name', 'webuntis_key'], 'web_untis_absence_source');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table) {
            $table->dropUnique('web_untis_absence_source');
            $table->dropColumn(['ends_on', 'webuntis_key', 'webuntis_open']);
        });
    }
};

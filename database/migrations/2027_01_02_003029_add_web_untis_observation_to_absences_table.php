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
            $table->string('webuntis_status', 16)->nullable();
            $table->json('webuntis_parent_notification')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table) {
            $table->dropColumn(['webuntis_status', 'webuntis_parent_notification']);
        });
    }
};

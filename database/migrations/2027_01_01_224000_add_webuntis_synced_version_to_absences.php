<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table): void {
            $table->unsignedInteger('webuntis_synced_version')->nullable();
            $table->string('webuntis_interval_id', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table): void {
            $table->dropColumn(['webuntis_synced_version', 'webuntis_interval_id']);
        });
    }
};

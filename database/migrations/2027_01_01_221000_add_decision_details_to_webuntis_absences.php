<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table): void {
            $table->json('webuntis_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_untis_absences', function (Blueprint $table): void {
            $table->dropColumn(['webuntis_reason', 'decided_at']);
        });
    }
};

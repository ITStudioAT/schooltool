<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_tests', function (Blueprint $table): void {
            $table->unsignedBigInteger('paused_at')->nullable();
            $table->unsignedBigInteger('stopped_at')->nullable();
            $table->unsignedInteger('clock_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('network_tests', function (Blueprint $table): void {
            $table->dropColumn(['paused_at', 'stopped_at', 'clock_version']);
        });
    }
};

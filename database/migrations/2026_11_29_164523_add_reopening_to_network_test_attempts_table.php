<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_test_attempts', function (Blueprint $table): void {
            $table->json('reopening')->nullable();
            $table->unsignedBigInteger('reopened_starts_at')->nullable();
            $table->unsignedBigInteger('reopened_ends_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('network_test_attempts', function (Blueprint $table): void {
            $table->dropIndex(['reopened_ends_at']);
            $table->dropColumn(['reopening', 'reopened_starts_at', 'reopened_ends_at']);
        });
    }
};

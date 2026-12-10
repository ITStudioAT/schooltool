<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('windows_explorer_access', function (Blueprint $table): void {
            $table->string('device_key', 344)->nullable();
            $table->string('device_name', 64)->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->char('previous_access_hash', 64)->nullable()->unique();
            $table->timestamp('previous_access_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('windows_explorer_access', function (Blueprint $table): void {
            $table->dropUnique(['previous_access_hash']);
            $table->dropColumn(['device_key', 'device_name', 'access_expires_at', 'previous_access_hash', 'previous_access_expires_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mc_attempts', function (Blueprint $table): void {
            $table->timestamp('access_link_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mc_attempts', function (Blueprint $table): void {
            $table->dropColumn('access_link_expires_at');
        });
    }
};

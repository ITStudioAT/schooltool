<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('network_tests', function (Blueprint $table): void {
            $table->json('dropbox_setup')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('network_tests', function (Blueprint $table): void {
            $table->dropColumn('dropbox_setup');
        });
    }
};

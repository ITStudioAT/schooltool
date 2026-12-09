<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('windows_explorer_access', function (Blueprint $table): void {
            $table->char('credential_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('windows_explorer_access', function (Blueprint $table): void {
            $table->dropColumn('credential_hash');
        });
    }
};

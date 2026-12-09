<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('windows_explorer_access', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('approval_code', 12)->nullable()->unique();
            $table->char('device_hash', 64)->nullable();
            $table->char('root_hash', 64)->nullable();
            $table->char('access_hash', 64)->nullable()->unique();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('windows_explorer_access');
    }
};

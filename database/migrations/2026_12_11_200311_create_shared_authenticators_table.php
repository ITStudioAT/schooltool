<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_authenticators', function (Blueprint $table) {
            $table->id();
            $table->string('installation', 64);
            $table->text('two_factor_secret');
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('shared_authenticator_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('shared_authenticator_id')->exists()) {
            throw new RuntimeException('Separate the shared authenticators before rolling back this migration.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shared_authenticator_id');
        });

        Schema::dropIfExists('shared_authenticators');
    }
};

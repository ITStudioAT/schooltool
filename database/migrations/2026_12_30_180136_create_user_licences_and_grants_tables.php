<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('user_licences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('licence_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->json('role_names');
            $table->timestamps();
        });

        Schema::create('user_licence_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_licence_id')->constrained()->restrictOnDelete();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->date('valid_until');
            $table->timestamps();

            $table->unique(['user_licence_id', 'school_id', 'user_id'], 'user_licence_grants_account_unique');
            $table->index(['user_id', 'school_id'], 'user_licence_grants_account_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_licence_grants');
        Schema::dropIfExists('user_licences');
    }
};

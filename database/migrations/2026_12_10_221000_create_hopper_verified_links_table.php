<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hopper_verified_links', function (Blueprint $table): void {
            $table->foreignId('first_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('second_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('first_credentials', 64);
            $table->string('second_credentials', 64);
            $table->timestamp('verified_at');
            $table->primary(['first_user_id', 'second_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hopper_verified_links');
    }
};

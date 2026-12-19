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
        Schema::create('sepp_usage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('context', 12);
            $table->string('action', 32);
            $table->dateTime('occurred_at');
            $table->uuid('request_id')->nullable();
            $table->unique(['user_id', 'request_id']);
            $table->index(['school_id', 'user_id', 'context', 'action', 'occurred_at'], 'sepp_usage_report_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sepp_usage_events');
    }
};

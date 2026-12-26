<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('peer_tutoring_contacts', function (Blueprint $table): void {
            $table->timestamp('provider_confirmed_at')->nullable();
            $table->timestamp('requester_confirmed_at')->nullable();
            $table->json('feedback_tags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('peer_tutoring_contacts', function (Blueprint $table): void {
            $table->dropColumn(['provider_confirmed_at', 'requester_confirmed_at', 'feedback_tags']);
        });
    }
};

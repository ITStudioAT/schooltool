<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('peer_tutoring_settings', function (Blueprint $table): void {
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->primary('school_id');
            $table->boolean('enabled')->default(false);
            $table->boolean('login_required')->default(true);
            $table->timestamps();
        });

        Schema::create('peer_tutoring_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject', 64);
            $table->text('description');
            $table->json('grades');
            $table->decimal('price', 5, 2);
            $table->string('availability', 180);
            $table->timestamp('expires_at');
            $table->timestamp('hidden_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['school_id', 'hidden_at', 'closed_at', 'expires_at'], 'peer_visible_offers');
        });

        Schema::create('peer_tutoring_contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('peer_tutoring_offers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('pending');
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedTinyInteger('offer_rating')->nullable();
            $table->unsignedTinyInteger('provider_rating')->nullable();
            $table->timestamps();
            $table->unique(['offer_id', 'user_id']);
        });

        Schema::create('peer_tutoring_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained('peer_tutoring_contacts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_id')->nullable();
            $table->text('body');
            $table->timestamps();
            $table->index(['contact_id', 'id']);
            $table->unique(['contact_id', 'user_id', 'client_id'], 'peer_message_retry');
        });

        Schema::create('peer_tutoring_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained('peer_tutoring_offers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 500);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['offer_id', 'user_id']);
            $table->index(['school_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peer_tutoring_reports');
        Schema::dropIfExists('peer_tutoring_messages');
        Schema::dropIfExists('peer_tutoring_contacts');
        Schema::dropIfExists('peer_tutoring_offers');
        Schema::dropIfExists('peer_tutoring_settings');
    }
};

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
        Schema::table('absence_correspondence', function (Blueprint $table) {
            $table->dateTime('sent_at', 3)->nullable();
            $table->boolean('attachments_checked')->nullable();
        });

        Schema::create('absence_correspondence_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('correspondence_id')->constrained('absence_correspondence')->cascadeOnDelete();
            $table->char('attachment_key', 64);
            $table->text('name');
            $table->unsignedBigInteger('size')->nullable();
            $table->boolean('available')->default(false);
            $table->text('original_url')->nullable();
            $table->longText('content')->nullable();
            $table->unique(['correspondence_id', 'attachment_key'], 'absence_correspondence_attachment_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('absence_correspondence_attachments');
        Schema::table('absence_correspondence', function (Blueprint $table) {
            $table->dropColumn(['sent_at', 'attachments_checked']);
        });
    }
};

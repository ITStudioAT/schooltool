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
        Schema::create('absence_correspondence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('schoolyear_id')->constrained('schoolyears')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 16);
            $table->char('mailbox_key', 64);
            $table->char('message_key', 64);
            $table->string('class_name')->nullable();
            $table->string('student_code')->nullable();
            $table->dateTime('message_at', 3);
            $table->text('mailbox');
            $table->text('sender');
            $table->text('subject');
            $table->longText('content');
            $table->timestamps();

            $table->unique(['school_id', 'schoolyear_id', 'user_id', 'source', 'mailbox_key', 'message_key'], 'absence_correspondence_source_message');
            $table->index(['school_id', 'schoolyear_id', 'user_id', 'message_at'], 'absence_correspondence_scope_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('absence_correspondence');
    }
};

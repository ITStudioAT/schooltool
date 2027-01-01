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
        Schema::create('web_untis_inbox_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mailbox_key', 64);
            $table->string('checked_at', 40);
            $table->longText('snapshot');
            $table->timestamps();

            $table->unique(['school_id', 'user_id', 'mailbox_key'], 'web_untis_inbox_check_scope');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('web_untis_inbox_checks');
    }
};

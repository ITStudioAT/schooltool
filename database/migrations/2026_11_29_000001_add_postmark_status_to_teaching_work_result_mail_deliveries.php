<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teaching_work_result_mail_deliveries', function (Blueprint $table): void {
            $table->char('postmark_recipient_binding', 64)->nullable();
            $table->string('postmark_status', 12)->nullable();
            $table->timestamp('postmark_event_at')->nullable();
            $table->timestamp('postmark_checked_at')->nullable();
            $table->timestamp('postmark_next_check_at')->nullable();
            $table->index(['transport', 'state', 'postmark_next_check_at'], 'result_mail_postmark_due');
        });
    }

    public function down(): void
    {
        Schema::table('teaching_work_result_mail_deliveries', function (Blueprint $table): void {
            $table->dropIndex('result_mail_postmark_due');
            $table->dropColumn(['postmark_recipient_binding', 'postmark_status', 'postmark_event_at', 'postmark_checked_at', 'postmark_next_check_at']);
        });
    }
};

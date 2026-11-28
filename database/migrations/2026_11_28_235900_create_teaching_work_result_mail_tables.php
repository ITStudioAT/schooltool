<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teaching_work_result_mail_drafts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('work_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('slot', 10);
            $table->string('transport', 10);
            $table->longText('content');
            $table->timestamp('prepared_at');
            $table->unique(['work_id', 'actor_id', 'slot', 'transport'], 'result_mail_current_draft');
        });

        Schema::create('teaching_work_result_mail_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('work_id');
            $table->unsignedBigInteger('student_id');
            $table->uuid('draft_id')->index();
            $table->char('revision', 64);
            $table->string('transport', 10);
            $table->string('state', 12);
            $table->string('provider_id', 80)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('updated_at');
            $table->unique(['work_id', 'student_id', 'revision', 'transport'], 'result_mail_one_delivery_per_result');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_work_result_mail_deliveries');
        Schema::dropIfExists('teaching_work_result_mail_drafts');
    }
};

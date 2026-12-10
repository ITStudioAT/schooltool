<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_user_change_audits', function (Blueprint $table): void {
            $table->string('event', 80)->default('account_changed');
            $table->timestamp('archived_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('admin_user_change_audits', function (Blueprint $table): void {
            $table->dropIndex(['archived_at']);
            $table->dropColumn(['event', 'archived_at']);
        });
    }
};

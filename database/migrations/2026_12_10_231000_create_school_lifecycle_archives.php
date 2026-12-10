<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table): void {
            $table->softDeletes()->index();
        });

        Schema::create('school_lifecycle_archives', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('archived_by');
            $table->unsignedBigInteger('restored_by')->nullable();
            $table->longText('restore_state');
            $table->timestamp('archived_at');
            $table->timestamp('restored_at')->nullable();
            $table->index(['school_id', 'restored_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('schools', 'deleted_at') && DB::table('schools')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Restore archived schools before rolling back their lifecycle tables.');
        }

        Schema::dropIfExists('school_lifecycle_archives');
        Schema::table('schools', function (Blueprint $table): void {
            $table->dropIndex(['deleted_at']);
            $table->dropSoftDeletes();
        });
    }
};

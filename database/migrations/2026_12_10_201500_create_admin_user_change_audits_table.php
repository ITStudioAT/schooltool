<?php

use App\Policies\TeachingBackupPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_user_change_audits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->index();
            $table->unsignedBigInteger('actor_id')->index();
            $table->unsignedBigInteger('target_id')->index();
            $table->text('before');
            $table->text('after');
            $table->timestamp('created_at');
        });

        Permission::findOrCreate(TeachingBackupPolicy::DELETE_PERMISSION, 'web');
        Permission::findOrCreate(TeachingBackupPolicy::RESTORE_PERMISSION, 'web');
    }

    public function down(): void
    {
        Permission::query()->where('guard_name', 'web')->whereIn('name', [
            TeachingBackupPolicy::DELETE_PERMISSION,
            TeachingBackupPolicy::RESTORE_PERMISSION,
        ])->get()->each->delete();

        Schema::dropIfExists('admin_user_change_audits');
    }
};

<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Role::query()->firstOrCreate(
            ['name' => 'tutoring_admin', 'guard_name' => 'web'],
            ['is_admin' => true],
        );
    }

    public function down(): void
    {
        // Keep pre-existing roles and any assignments made after migration.
    }
};

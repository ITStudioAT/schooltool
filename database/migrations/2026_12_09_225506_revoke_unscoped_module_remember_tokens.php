<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Existing sessions and remember cookies carry no proof of their login source.
        DB::table('users')->whereIn('id', function ($query): void {
            $query->select('assignments.model_id')
                ->from('model_has_roles as assignments')
                ->join('roles', 'roles.id', '=', 'assignments.role_id')
                ->where('assignments.model_type', 'App\\Models\\User')
                ->where('roles.guard_name', 'web')
                ->whereIn('roles.name', ['student', 'lunch_user']);
        })->update([
            'auth_session_version' => (string) Str::uuid(),
            'remember_token' => null,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Revoked browser credentials are intentionally never restored.
    }
};

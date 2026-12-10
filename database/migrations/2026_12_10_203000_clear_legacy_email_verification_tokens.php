<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('uuid')->whereRaw('LENGTH(uuid) <> 64')
            ->update(['uuid' => null, 'uuid_at' => null]);
    }

    public function down(): void
    {
        // Expired links can be reissued by their account holders.
    }
};

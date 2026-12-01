<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('matura_students', function (Blueprint $table) {
            $table->foreignId('matura_room_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('matura_students')->whereNull('matura_room_id')->exists()) {
            throw new RuntimeException('Unassigned Matura students must be assigned before rolling back.');
        }

        Schema::table('matura_students', function (Blueprint $table) {
            $table->foreignId('matura_room_id')->nullable(false)->change();
        });
    }
};

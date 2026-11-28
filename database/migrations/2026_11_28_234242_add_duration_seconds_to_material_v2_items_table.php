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
        Schema::table('material_v2_items', function (Blueprint $table): void {
            $table->unsignedInteger('duration_seconds')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('material_v2_items', function (Blueprint $table): void {
            $table->dropColumn('duration_seconds');
        });
    }
};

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
        Schema::table('material_v2_items', function (Blueprint $table) {
            $table->string('todo_priority', 10)->nullable();
            $table->timestamp('todo_completed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('material_v2_items', function (Blueprint $table) {
            $table->dropColumn(['todo_priority', 'todo_completed_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('max_bookings_per_user')->default(1);
        });
        Schema::table('restaurant_sepa_mandates', function (Blueprint $table): void {
            $table->unsignedTinyInteger('confirmation_attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('registers', fn (Blueprint $table) => $table->dropColumn('max_bookings_per_user'));
        Schema::table('restaurant_sepa_mandates', fn (Blueprint $table) => $table->dropColumn('confirmation_attempts'));
    }
};

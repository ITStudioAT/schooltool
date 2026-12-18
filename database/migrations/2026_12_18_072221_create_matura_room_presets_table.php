<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('matura_room_presets')) {
            Schema::create('matura_room_presets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->char('name_key', 64);
                $table->string('name', 80);
                $table->unsignedSmallInteger('capacity')->nullable();
                $table->timestamps();
                $table->unique(['school_id', 'name_key']);
            });
        }

        $now = now();
        $rooms = DB::table('matura_rooms')->join('matura_sessions', 'matura_sessions.id', '=', 'matura_rooms.matura_session_id')
            ->select('matura_rooms.id', 'matura_sessions.school_id', 'matura_rooms.name', 'matura_rooms.capacity');
        $rooms->chunkById(500, function ($rooms) use ($now): void {
            $presets = [];
            foreach ($rooms as $room) {
                $name = trim($room->name);
                $nameKey = hash('sha256', Str::lower($name));
                $presets[$room->school_id.':'.$nameKey] = [
                    'school_id' => $room->school_id, 'name_key' => $nameKey, 'name' => $name,
                    'capacity' => $room->capacity, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('matura_room_presets')->upsert(array_values($presets), ['school_id', 'name_key'], ['name', 'capacity', 'updated_at']);
        }, 'matura_rooms.id', 'id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('matura_room_presets');
    }
};

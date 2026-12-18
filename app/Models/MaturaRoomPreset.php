<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class MaturaRoomPreset extends Model
{
    protected $fillable = ['school_id', 'name_key', 'name', 'capacity', 'desk_layout'];

    protected function casts(): array
    {
        return ['capacity' => 'integer', 'desk_layout' => 'array'];
    }

    public static function nameKey(string $name): string
    {
        return hash('sha256', Str::lower(trim($name)));
    }
}

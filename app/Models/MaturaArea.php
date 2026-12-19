<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MaturaArea extends Model
{
    public const MAX_TOILETS = 1000;

    protected $fillable = ['school_id', 'name'];

    public function rooms(): BelongsToMany
    {
        return $this->belongsToMany(MaturaRoomPreset::class, 'matura_area_room');
    }

    public function toilets(): BelongsToMany
    {
        return $this->belongsToMany(MaturaToilet::class, 'matura_area_toilet')->withPivot('position')->orderByPivot('position');
    }
}

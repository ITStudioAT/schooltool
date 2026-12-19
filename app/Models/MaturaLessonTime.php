<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MaturaLessonTime extends Model
{
    protected $fillable = ['school_id', 'number', 'starts_at', 'ends_at'];
}

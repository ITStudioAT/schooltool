<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaturaRoom extends Model
{
    public const MAX_IMPORTED_STUDENTS = 500;

    public const MAX_MANUAL_STUDENTS = 200;

    public const MAX_CAPACITY = self::MAX_IMPORTED_STUDENTS + self::MAX_MANUAL_STUDENTS;

    protected $fillable = ['matura_session_id', 'name', 'supervisor_access_id', 'capacity'];

    protected function casts(): array
    {
        return ['capacity' => 'integer'];
    }

    public function students(): HasMany
    {
        return $this->hasMany(MaturaStudent::class);
    }
}

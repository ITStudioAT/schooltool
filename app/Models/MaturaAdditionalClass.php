<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MaturaAdditionalClass extends Model
{
    use SoftDeletes;

    protected $fillable = ['school_id', 'schoolyear_id', 'name', 'name_key', 'previous_names'];

    protected function casts(): array
    {
        return ['previous_names' => 'array'];
    }

    /** @param Builder<self> $query */
    public function scopeForSchoolyear(Builder $query, int $schoolId, int $schoolyearId): void
    {
        $query->where('school_id', $schoolId)->where('schoolyear_id', $schoolyearId);
    }

    public function students(): HasMany
    {
        return $this->hasMany(MaturaAdditionalStudent::class);
    }
}

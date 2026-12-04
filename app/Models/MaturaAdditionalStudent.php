<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaturaAdditionalStudent extends Model
{
    protected $fillable = ['matura_additional_class_id', 'import116_id', 'first_name', 'last_name'];

    public function additionalClass(): BelongsTo
    {
        return $this->belongsTo(MaturaAdditionalClass::class, 'matura_additional_class_id');
    }
}

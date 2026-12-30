<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UserLicence extends Model
{
    protected $fillable = ['licence_id', 'name', 'role_names'];

    protected function casts(): array
    {
        return ['role_names' => 'array'];
    }

    public function licence(): BelongsTo
    {
        return $this->belongsTo(Licence::class);
    }

    public function grants(): HasMany
    {
        return $this->hasMany(UserLicenceGrant::class);
    }
}

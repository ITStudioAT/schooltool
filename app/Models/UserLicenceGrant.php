<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserLicenceGrant extends Model
{
    protected $fillable = ['user_licence_id', 'school_id', 'user_id', 'valid_from', 'valid_until'];

    public function userLicence(): BelongsTo
    {
        return $this->belongsTo(UserLicence::class);
    }
}

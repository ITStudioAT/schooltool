<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeachingExplanationGuestLink extends Model
{
    protected $fillable = ['school_id', 'user_id', 'token_digest', 'explanation_keys', 'expires_at'];

    protected $hidden = ['token_digest'];

    protected function casts(): array
    {
        return ['explanation_keys' => 'array', 'expires_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

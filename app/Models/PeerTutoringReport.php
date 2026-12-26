<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PeerTutoringReport extends Model
{
    protected $fillable = ['school_id', 'offer_id', 'user_id', 'reason', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PeerTutoringOffer::class, 'offer_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PeerTutoringOffer extends Model
{
    protected $fillable = [
        'school_id', 'user_id', 'subject', 'description', 'grades', 'price',
        'availability', 'expires_at', 'hidden_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'grades' => 'array',
            'price' => 'float',
            'expires_at' => 'datetime',
            'hidden_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(PeerTutoringContact::class, 'offer_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(PeerTutoringReport::class, 'offer_id');
    }

    public function scopeAtSchool(Builder $query, int $schoolId): void
    {
        $query->where('school_id', $schoolId)
            ->whereHas('provider', fn (Builder $provider) => $provider
                ->bySchoolAndRole($schoolId, 'student')->where('is_active', true));
    }

    public function scopeVisible(Builder $query): void
    {
        $query->whereNull('hidden_at')->whereNull('closed_at')->where('expires_at', '>', now());
    }

    public function status(): string
    {
        return match (true) {
            $this->hidden_at !== null => 'hidden',
            $this->closed_at !== null => 'closed',
            ! $this->expires_at->isFuture() => 'expired',
            default => 'active',
        };
    }
}

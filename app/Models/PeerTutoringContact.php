<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PeerTutoringContact extends Model
{
    public const FEEDBACK_TAGS = ['clear', 'patient', 'prepared', 'motivating'];

    protected $fillable = [
        'offer_id', 'user_id', 'status', 'accepted_at', 'offer_rating', 'provider_rating',
        'provider_confirmed_at', 'requester_confirmed_at', 'feedback_tags',
    ];

    protected function casts(): array
    {
        return [
            'offer_id' => 'integer',
            'accepted_at' => 'datetime',
            'provider_confirmed_at' => 'datetime',
            'requester_confirmed_at' => 'datetime',
            'feedback_tags' => 'array',
            'offer_rating' => 'integer',
            'provider_rating' => 'integer',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PeerTutoringOffer::class, 'offer_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(PeerTutoringMessage::class, 'contact_id');
    }

    public function scopeForParticipant(Builder $query, User $student): void
    {
        $query->whereHas('offer', fn (Builder $offer) => $offer
            ->atSchool($student->school_id)
            ->whereNull('hidden_at'))
            ->whereHas('requester', fn (Builder $requester) => $requester
                ->bySchoolAndRole($student->school_id, 'student')->where('is_active', true))
            ->where(fn (Builder $party) => $party->where('user_id', $student->id)
                ->orWhereHas('offer', fn (Builder $offer) => $offer->where('user_id', $student->id)));
    }

    public function hasOpenChat(): bool
    {
        return $this->status === 'accepted' && $this->accepted_at !== null;
    }

    public function wasAccepted(): bool
    {
        return $this->accepted_at !== null && in_array($this->status, ['accepted', 'closed'], true);
    }

    public function canReview(User $student): bool
    {
        return (int) $this->user_id === $student->id
            && $this->wasAccepted()
            && $this->requester_confirmed_at !== null
            && $this->offer_rating === null;
    }
}

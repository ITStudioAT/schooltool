<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NetworkTest extends Model
{
    protected $fillable = [
        'teaching_course_id', 'owner_id', 'title', 'room_plan', 'question_pools', 'question_counts',
        'points', 'start_mode', 'duration_minutes', 'starts_at', 'ends_at',
    ];

    protected $hidden = ['question_pools'];

    protected function casts(): array
    {
        return [
            'room_plan' => 'integer', 'question_pools' => 'array', 'question_counts' => 'array', 'points' => 'array',
            'duration_minutes' => 'integer', 'starts_at' => 'integer', 'ends_at' => 'integer',
        ];
    }

    public function teachingCourse(): BelongsTo
    {
        return $this->belongsTo(TeachingCourse::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(NetworkTestAttempt::class);
    }

    public function statusAt(int $now): string
    {
        return match (true) {
            $this->starts_at === null => 'waiting',
            $now < $this->starts_at => 'scheduled',
            $now >= $this->ends_at => 'ended',
            default => 'running',
        };
    }

    public static function displayTime(?int $timestamp): ?string
    {
        return $timestamp === null ? null : CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'))->toIso8601String();
    }
}

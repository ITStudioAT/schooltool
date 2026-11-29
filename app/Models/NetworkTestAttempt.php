<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NetworkTestAttempt extends Model
{
    protected $fillable = ['student_id', 'questions', 'answers', 'room_plan_state', 'room_layout', 'revision', 'completed_at', 'completion_reason'];

    protected $attributes = ['revision' => 0];

    protected function casts(): array
    {
        return ['questions' => 'array', 'answers' => 'array', 'room_plan_state' => 'array', 'room_layout' => 'array',
            'revision' => 'integer', 'completed_at' => 'integer', 'reopening' => 'array',
            'reopened_starts_at' => 'integer', 'reopened_ends_at' => 'integer'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reopeningStatusAt(int $now): ?string
    {
        return match (true) {
            $this->reopening === null => null,
            $this->completed_at !== null => 'ended',
            $this->reopened_starts_at === null => 'waiting',
            $now < $this->reopened_starts_at => 'scheduled',
            $now >= $this->reopened_ends_at => 'ended',
            default => 'running',
        };
    }

    public function reviewCompletion(NetworkTest $test, int $now): array
    {
        $status = $this->reopeningStatusAt($now);
        $time = $this->completed_at;
        $reason = $this->completion_reason;
        if ($status === 'waiting' || $status === 'scheduled') {
            $time = $this->reopening['previous_completed_at'];
            $reason = $this->reopening['previous_completion_reason'];
        } elseif ($status === 'ended' && $time === null) {
            $time = $this->reopened_ends_at;
            $reason = 'timeout';
        } elseif ($status === null && $time === null && $test->statusAt($now) === 'ended') {
            $time = $test->effectiveEnd();
            $reason = $test->stopped_at === null ? 'timeout' : 'stopped';
        }

        return ['completed_at' => NetworkTest::displayTime($time), 'completion_reason' => $reason];
    }

    public function reopeningWindow(): ?array
    {
        return $this->reopening === null ? null : [
            'start_mode' => $this->reopening['start_mode'],
            'duration_minutes' => $this->reopening['duration_minutes'],
            'starts_at' => NetworkTest::displayTime($this->reopened_starts_at),
            'ends_at' => NetworkTest::displayTime($this->reopened_ends_at),
        ];
    }

    public function complete(int $timestamp, string $reason): void
    {
        $this->fill(['completed_at' => $timestamp, 'completion_reason' => $reason])->save();
    }
}

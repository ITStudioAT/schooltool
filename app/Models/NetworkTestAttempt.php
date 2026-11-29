<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NetworkTestAttempt extends Model
{
    protected $fillable = ['student_id', 'questions', 'answers', 'room_plan_state', 'revision', 'completed_at', 'completion_reason'];

    protected $attributes = ['revision' => 0];

    protected function casts(): array
    {
        return ['questions' => 'array', 'answers' => 'array', 'room_plan_state' => 'array', 'revision' => 'integer', 'completed_at' => 'integer'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function complete(int $timestamp, string $reason): void
    {
        $this->fill(['completed_at' => $timestamp, 'completion_reason' => $reason])->save();
    }
}

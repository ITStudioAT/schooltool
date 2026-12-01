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
        'teaching_course_work_id', 'work_student_ids', 'room_plan_mode',
    ];

    protected $hidden = ['question_pools', 'work_student_ids', 'dropbox_setup', 'question_scoring'];

    protected $attributes = ['room_plan_mode' => 'fixed', 'clock_version' => 0];

    protected function casts(): array
    {
        return [
            'room_plan' => 'integer', 'question_pools' => 'array', 'question_counts' => 'array', 'points' => 'array',
            'duration_minutes' => 'integer', 'starts_at' => 'integer', 'ends_at' => 'integer', 'work_student_ids' => 'array',
            'paused_at' => 'integer', 'stopped_at' => 'integer', 'clock_version' => 'integer', 'dropbox_setup' => 'array',
            'question_scoring' => 'array',
        ];
    }

    public function teachingCourse(): BelongsTo
    {
        return $this->belongsTo(TeachingCourse::class);
    }

    public function teachingCourseWork(): BelongsTo
    {
        return $this->belongsTo(TeachingCourseWork::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(NetworkTestAttempt::class);
    }

    public function accessWindows(): HasMany
    {
        return $this->hasMany(NetworkTestAccessWindow::class);
    }

    public function statusAt(int $now): string
    {
        return match (true) {
            $this->stopped_at !== null => 'ended',
            $this->starts_at === null => 'waiting',
            $now < $this->starts_at => 'scheduled',
            $this->paused_at !== null => 'paused',
            $now >= $this->ends_at => 'ended',
            default => 'running',
        };
    }

    public function preparationBlocked(int $now): bool
    {
        if ($this->teaching_course_work_id === null
            || ! in_array($this->dropbox_setup['status'] ?? null, ['pending', 'failed'], true)) {
            return false;
        }
        if ($this->dropbox_setup['required_for_work'] ?? false) {
            return true;
        }

        // Tests already in use before the preparation gate must remain accessible.
        return ! $this->hasStarted($now) || ($this->start_mode !== 'manual' && $this->paused_at === null
            && $this->stopped_at === null && ! $this->attempts()->exists());
    }

    public function hasStarted(int $now): bool
    {
        return in_array($this->statusAt($now), ['running', 'paused', 'ended'], true);
    }

    public function assertPrepared(): void
    {
        abort_if($this->preparationBlocked(now()->timestamp), 409,
            'Bitte zuerst die Vorbereitung des Netzwerktests abschließen.');
    }

    public function assertWorkTestStarted(): void
    {
        $this->assertPrepared();
        abort_if($this->teaching_course_work_id !== null && ! $this->hasStarted(now()->timestamp), 409,
            'Diese Aktion ist erst nach dem Start des Netzwerktests verfügbar.');
    }

    public function effectiveEnd(): ?int
    {
        return $this->stopped_at ?? ($this->paused_at === null ? $this->ends_at : null);
    }

    public function remainingAt(int $timestamp): ?int
    {
        return match ($this->statusAt($timestamp)) {
            'paused' => $this->ends_at - $this->paused_at,
            'running' => $this->ends_at - $timestamp,
            'ended' => 0,
            default => null,
        };
    }

    public static function displayTime(?int $timestamp): ?string
    {
        return $timestamp === null ? null : CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'))->toIso8601String();
    }
}

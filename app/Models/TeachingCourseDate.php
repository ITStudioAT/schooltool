<?php

namespace App\Models;

use App\Support\SafeHtml;
use App\Support\WebUntisTopic;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property string $content */
class TeachingCourseDate extends Model
{
    use HasFactory;

    protected $fillable = [
        'teaching_course_id',
        'date',
        'hours',
        'content',
        'status',
        'attendance',
        'attendance_checked',
    ];

    protected $casts = [
        'date' => 'date',
        'hours' => 'array',
        'games' => 'array',
        'status' => 'array',
        'attendance' => 'array',
        'attendance_checked' => 'boolean',
        'webuntis_checked_at' => 'datetime',
        'webuntis_topic_hashes' => 'array',
    ];

    /** @return BelongsTo<TeachingCourse, $this> */
    public function teachingCourse(): BelongsTo
    {
        return $this->belongsTo(TeachingCourse::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(TeachingCourseDateMaterial::class);
    }

    /** @return list<int> */
    public function cancelledHours(): array
    {
        $hours = array_values(array_unique(array_map('intval', $this->hours ?? [])));
        $status = $this->status ?? [];
        if (in_array('free', $status, true) || in_array('entfaellt', $status, true)) {
            return $hours;
        }

        return array_values(array_filter($hours, fn (int $hour): bool => in_array('cancelled_hour:'.$hour, $status, true)));
    }

    /** @return list<int> */
    public function activeHours(): array
    {
        $hours = array_values(array_unique(array_diff(array_map('intval', $this->hours ?? []), $this->cancelledHours())));
        sort($hours);

        return $hours;
    }

    public function webUntisScheduleKey(TeachingCourse $course): string
    {
        return hash('sha256', json_encode([
            $course->id, $course->school_id, $course->schoolyear_id, $course->user_id, $course->title, $course->classes,
            $this->date?->toDateString(), $this->activeHours(),
        ], JSON_THROW_ON_ERROR));
    }

    public function webUntisStatus(?TeachingCourse $course): array
    {
        $key = $this->attributes['webuntis_schedule_key'] ?? null;
        $checkedAt = $this->webuntis_checked_at;
        $current = $key !== null && $course && $this->date && $checkedAt
            && $checkedAt->copy()->setTimezone('Europe/Vienna')->toDateString() >= $this->date->toDateString()
            && hash_equals($key, $this->webUntisScheduleKey($course));
        $topic = $current ? $this->webuntis_topic_status : null;
        $hashes = $current ? ($this->webuntis_topic_hashes ?? []) : [];
        if ($topic !== null && $hashes !== [] && array_diff($hashes, WebUntisTopic::fingerprints($this->content)) !== []) {
            $topic = 'differs';
        }

        return [
            'webuntis_topic_status' => $topic,
            'webuntis_attendance_status' => $current ? $this->webuntis_attendance_status : null,
            'webuntis_checked_at' => $current ? $checkedAt->toISOString() : null,
        ];
    }

    protected function content(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): string => app(SafeHtml::class)->sanitize($value),
            set: fn (?string $value): string => app(SafeHtml::class)->sanitize($value),
        );
    }
}

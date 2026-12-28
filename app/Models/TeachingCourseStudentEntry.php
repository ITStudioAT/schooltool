<?php

namespace App\Models;

use App\Services\Teaching\TeachingEntryDefinitionBinding;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeachingCourseStudentEntry extends Model
{
    use HasFactory;

    protected $hidden = ['sokrates_pdf_path', 'sokrates_pdf_disk'];

    protected $appends = ['has_sokrates_pdf'];

    protected $fillable = [
        'teaching_course_id',
        'user_id',
        'teaching_course_work_id',
        'date',
        'description',
        'type',
        'grade',
        'eduflow_info',
        'status',
        'source',
    ];

    protected $casts = [
        'teaching_entry_definition_id' => 'integer',
        'date' => 'date',
        'eduflow_info' => 'boolean',
        'has_pending_notification_confirmation' => 'boolean',
        'status' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(TeachingEntryDefinitionBinding::bind(...));
    }

    /** @return BelongsTo<TeachingEntryDefinition, $this> */
    public function teachingEntryDefinition(): BelongsTo
    {
        return $this->belongsTo(TeachingEntryDefinition::class);
    }

    public function getHasSokratesPdfAttribute(): bool
    {
        return filled($this->attributes['sokrates_pdf_path'] ?? null);
    }

    public function teachingCourse(): BelongsTo
    {
        return $this->belongsTo(TeachingCourse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function teachingCourseWork(): BelongsTo
    {
        return $this->belongsTo(TeachingCourseWork::class);
    }

    public function visibleInStudentResults(): bool
    {
        if ($this->teaching_course_work_id === null) {
            return true;
        }

        $work = $this->teachingCourseWork;

        return $work && (int) $work->teaching_course_id === (int) $this->teaching_course_id
            && $work->gradesVisibleToStudents();
    }

    public function descriptionForPrint(bool $detailed = false): string
    {
        $description = trim((string) $this->description);
        if ($detailed || $this->source === 'course_work'
            || TeachingEntryDefinition::sokratesEarlyWarningFor('Weitere', (string) $this->type) === null) {
            return $description;
        }

        if (! str_contains($description, 'Eltern-Kenntnisnahme')
            || ! preg_match('/(?:^|\R)\h*edu\.FLOW-Versand\b/iu', $description, $heading, PREG_OFFSET_CAPTURE)) {
            return $description;
        }

        $journalStart = $heading[0][1];
        $journal = substr($description, $journalStart);
        $summary = 'edu.FLOW-Vermerk vorhanden.';
        if (preg_match('/\bZur Kenntnis genommen\h*:\h*ja\b/iu', $journal)) {
            $summary .= ' Kenntnisnahme bestätigt.';
        }

        return trim(substr($description, 0, $journalStart)."\n".$summary);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(TeachingCourseStudentEntryNotification::class);
    }
}

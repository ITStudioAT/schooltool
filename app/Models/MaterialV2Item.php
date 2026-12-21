<?php

namespace App\Models;

use Database\Factories\MaterialV2ItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Searchable;

class MaterialV2Item extends Model
{
    /** @use HasFactory<MaterialV2ItemFactory> */
    use HasFactory;

    use Searchable;
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    public const MAX_VIDEO_DURATION_SECONDS = 2147483647;

    public const DEFAULT_TODO_PRIORITY = 'normal';

    public const TODO_PRIORITIES = [self::DEFAULT_TODO_PRIORITY, 'high', 'very_high'];

    protected $fillable = [
        'school_id',
        'user_id',
        'material_v2_cluster_id',
        'title',
        'category',
        'system_category',
        'description',
        'reminder_date',
        'reminder_time',
        'reminder_end_time',
        'todo_priority',
        'todo_completed_at',
        'link_url',
        'duration_seconds',
        'user_keywords',
        'generated_keywords',
        'search_text',
        'processing_status',
        'processing_error',
        'processing_started_at',
        'processed_at',
    ];

    protected $attributes = [
        'processing_status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'user_keywords' => 'array',
            'generated_keywords' => 'array',
            'reminder_date' => 'date:Y-m-d',
            'appointment_completed_at' => 'datetime',
            'todo_completed_at' => 'datetime',
            'duration_seconds' => 'integer',
            'processing_started_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[SearchUsingFullText(['title', 'description', 'search_text'])]
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'school_id' => $this->school_id,
            'user_id' => $this->user_id,
            'title' => $this->title,
            'category' => $this->category,
            'system_category' => $this->system_category,
            'description' => $this->description,
            'reminder_date' => $this->reminder_date?->format('Y-m-d'),
            'link_url' => $this->link_url,
            'user_keywords' => $this->user_keywords,
            'generated_keywords' => $this->generated_keywords,
            'search_text' => $this->search_text,
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function isTodo(): bool
    {
        return $this->todo_priority !== null;
    }

    public function todoPriorityForDisplay(): ?string
    {
        return $this->todo_priority === 'low' ? self::DEFAULT_TODO_PRIORITY : $this->todo_priority;
    }

    public function setTodoCompleted(bool $completed): void
    {
        $this->todo_completed_at = $completed ? ($this->todo_completed_at ?? now()) : null;
    }

    public function scopeWhereReminderKind(Builder $query, string $kind): Builder
    {
        if (in_array($kind, ['appointment', 'all_appointments', 'completed_appointment'], true)) {
            $query->whereNotNull('reminder_date')->whereNull('todo_priority');
        }

        return match ($kind) {
            'all_appointments' => $query,
            'completed_appointment' => $query->whereNotNull('appointment_completed_at'),
            'todo' => $query->whereNotNull('todo_priority')->whereNull('reminder_date'),
            default => $query->whereNull('appointment_completed_at'),
        };
    }

    public function scopeOrderReminderList(Builder $query, string $kind = '', string $order = ''): Builder
    {
        if ($kind === 'todo') {
            return $query
                ->orderByRaw('CASE WHEN todo_completed_at IS NULL THEN 0 ELSE 1 END')
                ->orderByRaw("CASE WHEN todo_completed_at IS NULL THEN
                    CASE todo_priority WHEN 'very_high' THEN 0 WHEN 'high' THEN 1 ELSE 2 END END")
                ->orderByDesc('todo_completed_at')
                ->orderByDesc('id');
        }

        if (in_array($order, ['asc', 'desc'], true)) {
            return $query->orderBy('reminder_date', $order)->orderBy('reminder_time', $order)->orderByDesc('id');
        }

        if ($kind === 'completed_appointment') {
            return $query->orderByDesc('appointment_completed_at')->orderByDesc('id');
        }

        $now = now('Europe/Vienna');
        $today = $now->toDateString();
        $upcoming = '(reminder_date > ? OR (reminder_date = ? AND (reminder_time IS NULL OR reminder_time >= ?)))';
        $bindings = [$today, $today, $now->format('H:i')];

        return $query
            ->orderByRaw("CASE WHEN {$upcoming} THEN 0 WHEN reminder_date IS NOT NULL THEN 1 ELSE 2 END", $bindings)
            ->orderByRaw("CASE WHEN {$upcoming} THEN reminder_date END ASC", $bindings)
            ->orderByRaw("CASE WHEN {$upcoming} THEN reminder_time END ASC", $bindings)
            ->orderByRaw("CASE WHEN NOT {$upcoming} THEN reminder_date END DESC", $bindings)
            ->orderByRaw("CASE WHEN NOT {$upcoming} THEN reminder_time END DESC", $bindings)
            ->orderByDesc('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(MaterialV2Cluster::class, 'material_v2_cluster_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MaterialV2Attachment::class)->latest('id');
    }

    public function automaticTagSuggestions(): HasMany
    {
        return $this->hasMany(MaterialV2TagSuggestion::class)
            ->whereNull('dismissed_at')
            ->orderByDesc('final_score')
            ->orderBy('rank');
    }
}

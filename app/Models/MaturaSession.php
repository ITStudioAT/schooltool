<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaturaSession extends Model
{
    protected $fillable = ['school_id', 'schoolyear_id', 'created_by', 'name', 'exam_date', 'waiting_places', 'status', 'station_access_id'];

    protected function casts(): array
    {
        return ['exam_date' => 'date', 'waiting_places' => 'integer'];
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(MaturaRoom::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(MaturaStudent::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(MaturaVisit::class);
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(MaturaAccess::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaturaEvent::class);
    }

    /**
     * Configuration snapshots use the existing audit log, including on installations without a schema update.
     *
     * @return array{selected_classes: list<string>, toilet_places: int, exam_start_time: ?string, exam_end_time: ?string}
     */
    public function setupConfiguration(): array
    {
        $details = $this->events()->whereIn('action', ['configured', 'configuration_changed'])
            ->latest('id')->first()?->details ?? [];

        return [
            'selected_classes' => $details['selected_classes'] ?? $this->students()
                ->whereNotNull('import116_id')->whereNotNull('class_name')->distinct()->pluck('class_name')->all(),
            'toilet_places' => (int) ($details['toilet_places'] ?? 1),
            'exam_start_time' => $details['exam_start_time'] ?? null,
            'exam_end_time' => $details['exam_end_time'] ?? null,
        ];
    }
}

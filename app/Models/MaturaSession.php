<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    public function assignedStudents(): HasMany
    {
        return $this->students()->whereNotNull('matura_room_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(MaturaVisit::class);
    }

    public function accesses(): HasMany
    {
        return $this->hasMany(MaturaAccess::class);
    }

    public function canEditSetup(): bool
    {
        return $this->status === 'draft' && ! $this->accesses()->exists();
    }

    public function events(): HasMany
    {
        return $this->hasMany(MaturaEvent::class);
    }

    public function latestSetupConfiguration(): HasOne
    {
        return $this->hasOne(MaturaEvent::class)->ofMany(['id' => 'max'], function (Builder $query): void {
            $query->whereIn('action', ['configured', 'configuration_changed']);
        });
    }

    /**
     * Configuration snapshots use the existing audit log, including on installations without a schema update.
     *
     * @return array{selected_classes: list<string>, toilet_places: int, exam_start_time: ?string, exam_end_time: ?string}
     */
    public function setupConfiguration(): array
    {
        $snapshot = $this->relationLoaded('latestSetupConfiguration')
            ? $this->latestSetupConfiguration
            : $this->latestSetupConfiguration()->first();
        $details = $snapshot?->details ?? [];

        $classes = $details['selected_classes'] ?? $this->students()
            ->whereNotNull('import116_id')->whereNotNull('class_name')->distinct()->pluck('class_name')->all();

        return [
            'selected_classes' => $this->resolveClassNames($classes),
            'toilet_places' => (int) ($details['toilet_places'] ?? 1),
            'exam_start_time' => $details['exam_start_time'] ?? null,
            'exam_end_time' => $details['exam_end_time'] ?? null,
        ];
    }

    /**
     * Resolve previous labels without rewriting existing configuration events.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function resolveClassNames(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $renamed = MaturaAdditionalClass::withTrashed()->forSchoolyear($this->school_id, $this->schoolyear_id)
            ->whereNotNull('previous_names')->get(['name', 'previous_names']);
        $aliases = [];
        foreach ($renamed as $class) {
            $aliases += array_fill_keys($class->previous_names, $class->name);
        }

        return array_values(array_unique(array_map(fn (string $name): string => $aliases[$name] ?? $name, $names)));
    }
}

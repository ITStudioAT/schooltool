<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NetworkTestAccessWindow extends Model
{
    protected $fillable = ['student_id', 'start_mode', 'duration_minutes', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['duration_minutes' => 'integer', 'starts_at' => 'integer', 'ends_at' => 'integer'];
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

    public function window(): array
    {
        return [
            'start_mode' => $this->start_mode,
            'duration_minutes' => $this->duration_minutes,
            'starts_at' => NetworkTest::displayTime($this->starts_at),
            'ends_at' => NetworkTest::displayTime($this->ends_at),
        ];
    }
}

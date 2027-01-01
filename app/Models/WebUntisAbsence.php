<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebUntisAbsence extends Model
{
    public const STATUSES = ['open', 'excused', 'unexcused'];

    protected $fillable = [
        'school_id', 'schoolyear_id', 'class_name', 'student_code', 'student_name', 'absence_date',
        'starts_at', 'ends_on', 'ends_at', 'status', 'note', 'created_by', 'updated_by', 'request_id', 'version',
        'webuntis_key', 'webuntis_open', 'webuntis_reason', 'decided_at', 'webuntis_status',
    ];

    protected $attributes = ['version' => 1];

    protected $casts = [
        'absence_date' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'note' => 'encrypted',
        'version' => 'integer', 'webuntis_open' => 'boolean',
        'webuntis_reason' => 'array', 'decided_at' => 'datetime', 'webuntis_synced_version' => 'integer',
        'webuntis_parent_notification' => 'array',
    ];

    protected $hidden = ['note'];
}

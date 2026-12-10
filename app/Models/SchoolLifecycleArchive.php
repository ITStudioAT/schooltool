<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SchoolLifecycleArchive extends Model
{
    public $timestamps = false;

    protected $fillable = ['school_id', 'archived_by', 'archived_at', 'restore_state', 'restored_by', 'restored_at'];

    protected $hidden = ['restore_state'];

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'restored_at' => 'immutable_datetime',
            'restore_state' => 'encrypted:array',
        ];
    }
}

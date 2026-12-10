<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminUserChangeAudit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['school_id', 'actor_id', 'target_id', 'event', 'before', 'after'];

    protected $hidden = ['before', 'after'];

    protected function casts(): array
    {
        return [
            'before' => 'encrypted:array',
            'after' => 'encrypted:array',
            'archived_at' => 'immutable_datetime',
        ];
    }
}

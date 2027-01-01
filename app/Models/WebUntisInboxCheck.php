<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebUntisInboxCheck extends Model
{
    protected $fillable = ['school_id', 'user_id', 'mailbox_key', 'checked_at', 'snapshot'];

    protected $casts = ['snapshot' => 'encrypted:array'];

    protected $hidden = ['snapshot'];
}

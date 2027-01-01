<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AbsenceCorrespondenceAttachment extends Model
{
    public $timestamps = false;

    protected $fillable = ['attachment_key', 'name', 'size', 'available', 'original_url', 'content'];

    protected $casts = ['name' => 'encrypted', 'original_url' => 'encrypted', 'content' => 'encrypted', 'available' => 'boolean'];

    protected $hidden = ['content', 'original_url'];
}

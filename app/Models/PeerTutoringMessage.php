<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PeerTutoringMessage extends Model
{
    protected $fillable = ['contact_id', 'user_id', 'client_id', 'body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted'];
    }
}

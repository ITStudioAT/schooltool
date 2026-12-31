<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicenceModule extends Model
{
    public const PEER_TUTORING = 'Nachhilfetool';

    public const KEYS = ['Anmeldetool', 'Lehrertool', 'Materialientool', 'Restaurant', 'ABA', 'StudentsTimetables', self::PEER_TUTORING];

    protected $primaryKey = 'module_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['module_key', 'licence_id'];

    public function licence(): BelongsTo
    {
        return $this->belongsTo(Licence::class);
    }
}

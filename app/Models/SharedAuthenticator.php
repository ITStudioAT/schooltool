<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SharedAuthenticator extends Model
{
    public $timestamps = false;

    protected $hidden = ['two_factor_secret', 'two_factor_recovery_codes'];

    protected function casts(): array
    {
        return ['two_factor_confirmed_at' => 'datetime'];
    }

    public static function installation(): string
    {
        return hash('sha256', rtrim((string) config('app.url'), '/'));
    }

    public function belongsToInstallation(): bool
    {
        return hash_equals($this->installation, self::installation());
    }
}

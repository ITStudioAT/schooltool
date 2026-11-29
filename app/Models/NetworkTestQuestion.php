<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class NetworkTestQuestion extends Model
{
    protected $fillable = ['school_id', 'user_id', 'question', 'answer'];

    protected $attributes = ['revision' => 0];

    protected $visible = ['id', 'question', 'answer', 'revision'];

    /** @param Builder<NetworkTestQuestion> $query */
    #[Scope]
    protected function forPool(Builder $query, User $teacher, bool $device): void
    {
        $query->where('school_id', $teacher->school_id)
            ->where('user_id', $device ? null : $teacher->id);
    }

    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }
}

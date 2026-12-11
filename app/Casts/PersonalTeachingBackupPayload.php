<?php

namespace App\Casts;

use App\Services\PersonalTeachingBackupEncryption;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/** @implements CastsAttributes<array<string, mixed>, array<string, mixed>> */
final class PersonalTeachingBackupPayload implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        return app(PersonalTeachingBackupEncryption::class)->decrypt($value, PersonalTeachingBackupEncryption::PAYLOAD);
    }

    public function set(Model $model, string $key, #[SensitiveParameter] mixed $value, array $attributes): string
    {
        return app(PersonalTeachingBackupEncryption::class)->encrypt($value, PersonalTeachingBackupEncryption::PAYLOAD);
    }
}

<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PasswordHashLength implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && config('hashing.driver') === 'bcrypt' && strlen($value) > 72) {
            $fail('Das Kennwort darf bei bcrypt höchstens 72 Byte lang sein. Sonderzeichen können mehrere Byte belegen.');
        }
    }
}

<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use RuntimeException;

class NotCommonPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        static $blocked = null;
        if ($blocked === null) {
            $lines = file(resource_path('password-blocklist.sha256'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                throw new RuntimeException('The local password blocklist could not be loaded.');
            }
            $blocked = array_fill_keys(preg_grep('/^[0-9a-f]{64}$/D', $lines), true);
            if ($blocked === []) {
                throw new RuntimeException('The local password blocklist is empty.');
            }
        }

        if (is_string($value) && isset($blocked[hash('sha256', $value)])) {
            $fail('Dieses Passwort ist aus einem Datenleck bekannt. Bitte wählen Sie ein anderes.');
        }
    }
}

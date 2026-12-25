<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class GenerateDatabaseWorkshopSamplesRequest extends FormRequest
{
    public const KINDS = [
        'first_name', 'last_name', 'name', 'email', 'street', 'postcode', 'city', 'company',
        'word', 'sentence', 'integer', 'decimal', 'boolean', 'date', 'time', 'datetime', 'year', 'hex',
    ];

    private const RANGE_KINDS = ['integer', 'decimal', 'year'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string|Rule>>
     */
    public function rules(): array
    {
        return [
            'count' => ['required', 'integer', 'between:1,100'],
            'locale' => ['required', 'string', Rule::in(['de_DE', 'de_AT', 'en_US'])],
            'profiles' => ['required', 'array', 'list', 'min:1', 'max:64'],
            'profiles.*' => ['required', 'array:kind,limit,min,max'],
            'profiles.*.kind' => ['required', 'string', 'min:1', 'max:240', Rule::in(self::KINDS)],
            'profiles.*.limit' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'profiles.*.min' => ['sometimes', 'nullable', 'integer', 'between:-2147483647,2147483647'],
            'profiles.*.max' => ['sometimes', 'nullable', 'integer', 'between:-2147483647,2147483647'],
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    public static function defaultRange(string $kind): array
    {
        if ($kind === 'year') {
            return [2000, (int) date('Y')];
        }

        return [0, 1000];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $data = $validator->getData();

                if (array_diff(array_keys($data), ['count', 'locale', 'profiles']) !== []) {
                    $validator->errors()->add('payload', 'Die Anfrage enthält nicht erlaubte Felder.');
                }

                $profiles = $data['profiles'] ?? null;

                if (! is_array($profiles)) {
                    return;
                }

                foreach ($profiles as $index => $profile) {
                    if (! is_array($profile)) {
                        continue;
                    }

                    $kind = $profile['kind'] ?? null;

                    if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
                        continue;
                    }

                    $min = $profile['min'] ?? null;
                    $max = $profile['max'] ?? null;

                    if (! in_array($kind, self::RANGE_KINDS, true)) {
                        if ($min !== null) {
                            $validator->errors()->add("profiles.$index.min", 'Min/Max ist nur für Zahlenprofile erlaubt.');
                        }

                        if ($max !== null) {
                            $validator->errors()->add("profiles.$index.max", 'Min/Max ist nur für Zahlenprofile erlaubt.');
                        }

                        continue;
                    }

                    if (($min !== null && ! is_numeric($min)) || ($max !== null && ! is_numeric($max))) {
                        continue;
                    }

                    [$defaultMin, $defaultMax] = self::defaultRange($kind);
                    $effectiveMin = $min !== null ? (int) $min : $defaultMin;
                    $effectiveMax = $max !== null ? (int) $max : $defaultMax;

                    if ($effectiveMin > $effectiveMax) {
                        $validator->errors()->add("profiles.$index.max", 'Der Maximalwert muss größer oder gleich dem Minimalwert sein.');
                    }
                }
            },
        ];
    }
}

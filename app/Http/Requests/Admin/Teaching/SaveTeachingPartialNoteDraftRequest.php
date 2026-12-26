<?php

namespace App\Http\Requests\Admin\Teaching;

use App\Models\TeachingEntryArea;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveTeachingPartialNoteDraftRequest extends FormRequest
{
    public const MODES = ['at_50', 'over_50', 'custom_percent', 'custom_points', 'sign_grade', 'sign_adjust'];

    public const CUSTOM_MODES = ['custom_percent', 'custom_points'];

    public const SIGN_MODES = ['sign_grade', 'sign_adjust'];

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function authorize(): bool
    {
        $user = $this->user();
        $area = $this->route('entryArea');

        return $user !== null
            && $user->schoolyear_id !== null
            && $user->hasAnyRole(['admin', 'teaching_admin', 'teacher'])
            && $area instanceof TeachingEntryArea
            && $area->user_id === $user->id
            && $area->school_id === $user->school_id
            && $area->schoolyear_id === $user->schoolyear_id;
    }

    public function rules(): array
    {
        $isCustomMode = in_array($this->input('mode'), self::CUSTOM_MODES, true);

        return [
            'id' => ['sometimes', 'nullable', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            'entry_definition_ids' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'entry_definition_ids.*' => ['required', 'integer', 'distinct'],
            'mode' => ['required', 'string', Rule::in(self::MODES)],
            'thresholds' => [
                $isCustomMode ? 'required' : 'sometimes',
                'array',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (! in_array($this->input('mode'), self::CUSTOM_MODES, true)) {
                    return;
                }

                $thresholds = $this->input('thresholds');
                if (! is_array($thresholds)) {
                    $validator->errors()->add('thresholds', 'Bitte die Untergrenzen für alle vier Noten angeben.');

                    return;
                }

                $keys = array_map(fn (int|string $key): string => (string) $key, array_keys($thresholds));
                sort($keys, SORT_STRING);
                if ($keys !== ['1', '2', '3', '4']) {
                    $validator->errors()->add('thresholds', 'Bitte genau die Untergrenzen für die Noten 1 bis 4 angeben.');

                    return;
                }

                $values = [];
                foreach (['1', '2', '3', '4'] as $grade) {
                    $value = $thresholds[$grade];
                    if (is_bool($value) || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
                        $validator->errors()->add('thresholds', 'Die Untergrenzen müssen endliche positive Zahlen sein.');

                        return;
                    }
                    $values[] = (float) $value;
                }

                [$first, $second, $third, $fourth] = $values;
                if ($first <= $second || $second <= $third || $third <= $fourth) {
                    $validator->errors()->add('thresholds', 'Die Untergrenzen müssen streng absteigend sein: Note 1 > Note 2 > Note 3 > Note 4.');

                    return;
                }

                if ($this->input('mode') === 'custom_percent' && $first > 100) {
                    $validator->errors()->add('thresholds', 'Prozent-Untergrenzen dürfen 100 % nicht überschreiten.');
                }
            },
        ];
    }
}

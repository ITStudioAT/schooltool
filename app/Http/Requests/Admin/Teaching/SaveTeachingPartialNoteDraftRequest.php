<?php

namespace App\Http\Requests\Admin\Teaching;

use App\Models\TeachingEntryArea;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveTeachingPartialNoteDraftRequest extends FormRequest
{
    public const POINT_GRADE_MODES = ['at_50', 'over_50', 'custom_percent', 'custom_points'];

    public const OWN_GRADE_MODES = [...self::POINT_GRADE_MODES, 'sign_grade', 'direct_grade'];

    public const MODES = [...self::OWN_GRADE_MODES, 'sign_adjust'];

    public const THRESHOLD_MODES = ['custom_percent', 'custom_points', 'sign_grade'];

    public const SIGN_MODES = ['sign_grade', 'sign_adjust'];

    public const EARNED_POINTS_PERCENT = 'earned_points_percent';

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
        $requiresThresholds = in_array($this->input('mode'), self::THRESHOLD_MODES, true);

        return [
            'id' => ['sometimes', 'nullable', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            'entry_definition_ids' => ['required', 'array', 'list', $this->input('mode') === 'direct_grade' ? 'size:1' : 'min:1', 'max:1000'],
            'entry_definition_ids.*' => ['required', 'integer', 'distinct'],
            'mode' => ['required', 'string', Rule::in(self::MODES)],
            'target_partial_note_id' => ['exclude_unless:mode,sign_adjust', 'required', 'uuid'],
            'adjustment_method' => ['exclude_unless:mode,sign_adjust', 'required', 'string', Rule::in([self::EARNED_POINTS_PERCENT])],
            'adjustment_percent' => ['exclude_unless:adjustment_method,'.self::EARNED_POINTS_PERCENT, 'exclude_unless:mode,sign_adjust', 'required', 'numeric', 'decimal:0,4', 'between:0.0001,100'],
            'thresholds' => [
                $requiresThresholds ? 'required' : 'sometimes',
                'array',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'target_partial_note_id.required' => 'Wähle die Teilnote aus, die beeinflusst werden soll.',
            'target_partial_note_id.uuid' => 'Wähle eine gültige Teilnote aus.',
            'adjustment_method.required' => 'Wähle eine Anpassungsart.',
            'adjustment_method.in' => 'Wähle eine gültige Anpassungsart.',
            'adjustment_percent.*' => 'Gib mehr als 0 und höchstens 100 Prozentpunkte pro Saldopunkt mit bis zu vier Nachkommastellen ein.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $mode = $this->input('mode');
                if (! in_array($mode, self::THRESHOLD_MODES, true)) {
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
                    if ($mode === 'sign_grade') {
                        if ((! is_int($value) && (! is_string($value) || preg_match('/^[+-]?\d+$/D', $value) !== 1))
                            || abs((float) $value) > 9007199254740991) {
                            $validator->errors()->add('thresholds', 'Die Saldo-Grenzen müssen sicher darstellbare ganze Zahlen sein.');

                            return;
                        }
                        $values[] = (int) $value;

                        continue;
                    }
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

                if ($mode === 'custom_percent' && $first > 100) {
                    $validator->errors()->add('thresholds', 'Prozent-Untergrenzen dürfen 100 % nicht überschreiten.');
                }
            },
        ];
    }
}

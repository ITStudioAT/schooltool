<?php

namespace App\Http\Requests\Admin\Teaching;

use App\Models\TeachingEntryDefinition;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UpdateTeachingEntryDefinitionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->exists('property_evaluations')) {
            $this->merge(['property_evaluations' => UpdateTeachingEntryCalculationSettingsRequest::normalizeEvaluations($this->input('property_evaluations'))]);
        }

        if ($this->exists('sign_scale') && is_array($this->input('sign_scale'))) {
            $this->merge(['sign_scale' => self::normalizeSignScaleInput($this->input('sign_scale'))]);
        }

        $fixedProperties = collect($this->input('fixed_properties', []))
            ->map(fn (mixed $property): string => trim((string) $property))
            ->all();
        $notificationRecipients = $this->input('notification_recipients', []);

        if (is_array($notificationRecipients)) {
            $notificationRecipients = collect($notificationRecipients)
                ->map(fn (mixed $recipient): string => trim((string) $recipient))
                ->all();
        }

        $tableMarkingColor = $this->input('table_marking_color');

        if (is_string($tableMarkingColor)) {
            $tableMarkingColor = Str::of($tableMarkingColor)->trim()->lower()->toString() ?: null;
        }

        $description = $this->input('description');

        if (is_string($description)) {
            $description = Str::of($description)->trim()->toString() ?: null;
        }

        $this->merge([
            'teaching_entry_area_id' => (int) $this->input('teaching_entry_area_id'),
            'short_name' => Str::of((string) $this->input('short_name'))->trim()->upper()->toString(),
            'name' => Str::of((string) $this->input('name'))->trim()->toString(),
            'description' => $description,
            'fixed_properties' => $fixedProperties,
            'has_properties' => $this->input('category') === 'Benotung',
            'has_notifications' => $this->input('has_notifications', false),
            'notification_recipients' => $notificationRecipients,
            'has_table_marking' => $this->input('has_table_marking', false),
            'table_marking_color' => $tableMarkingColor,
        ]);
    }

    public function authorize(): bool
    {
        $user = $this->user();
        $entryDefinition = $this->route('entryDefinition');

        return $user !== null
            && $user->schoolyear_id !== null
            && $user->hasAnyRole(['admin', 'teaching_admin', 'teacher'])
            && $entryDefinition instanceof TeachingEntryDefinition
            && $entryDefinition->user_id === $user->id
            && $entryDefinition->school_id === $user->school_id
            && $entryDefinition->schoolyear_id === $user->schoolyear_id;
    }

    /** @return array<string, mixed> */
    public static function normalizeSignScaleInput(array $signScale): array
    {
        foreach ($signScale as &$item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['property']) && is_string($item['property'])) {
                $item['property'] = trim($item['property']);
            }
            if (isset($item['evaluation']) && is_string($item['evaluation'])) {
                $item['evaluation'] = str_replace(',', '.', trim($item['evaluation']));
            }
        }
        unset($item);

        return $signScale;
    }

    /** @return array<string, array<mixed>> */
    public static function signScaleRules(bool $supported, array $scaleInput = []): array
    {
        if (! $supported) {
            return ['sign_scale' => ['missing']];
        }

        return [
            'sign_scale' => ['sometimes', 'array', 'list', 'max:20'],
            'sign_scale.*' => ['required', 'array:property,evaluation'],
            'sign_scale.*.property' => [
                'required',
                'string',
                'max:50',
                function (string $attribute, mixed $value, Closure $fail) use ($scaleInput): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    $upper = mb_strtoupper($value);
                    if (in_array($upper, TeachingEntryDefinition::SpecialProperties, true)) {
                        $fail('NA, VL und F sind reserviert und immer zusätzlich gültig.');

                        return;
                    }

                    if ($value === '+' || $value === '-' || $value === '−') {
                        $fail('Plus (+) und Minus (- oder −) sind feste Anker mit +1 bzw. -1.');

                        return;
                    }

                    preg_match('/\Asign_scale\.(\d+)\.property\z/', $attribute, $matches);
                    $index = (int) ($matches[1] ?? 0);
                    foreach ($scaleInput as $otherIndex => $other) {
                        if (! is_array($other) || (int) $otherIndex >= $index) {
                            continue;
                        }
                        $otherProperty = $other['property'] ?? null;
                        if (is_string($otherProperty) && mb_strtoupper(trim($otherProperty)) === $upper) {
                            $fail('Dieses Kürzel ist in der Auswahlliste doppelt vorhanden.');

                            return;
                        }
                    }
                },
            ],
            'sign_scale.*.evaluation' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $numeric = null;
                    $hasValidPrecision = false;

                    if (is_int($value)) {
                        $numeric = $value;
                        $hasValidPrecision = true;
                    } elseif (is_float($value)) {
                        if (is_finite($value)) {
                            $numeric = $value;
                            $hasValidPrecision = abs($value - round($value, 6)) < 1e-12;
                        }
                    } elseif (is_string($value) && preg_match('/\A[+-]?(?:\d+(?:\.\d{1,6})?|\.\d{1,6})\z/', $value) === 1 && is_finite((float) $value)) {
                        $numeric = $value + 0;
                        $hasValidPrecision = true;
                    }

                    if ($numeric === null || ! $hasValidPrecision) {
                        $fail('Bitte einen endlichen Dezimalwert mit höchstens 6 Nachkommastellen eingeben.');

                        return;
                    }

                    $number = (float) $numeric;
                    if ($number < -2 || $number > 2) {
                        $fail('Der Wert muss zwischen -2 und 2 liegen (einschließlich).');
                    }
                },
            ],
        ];
    }

    /** @return array<string, string> */
    public static function signScaleMessages(): array
    {
        return [
            'sign_scale.missing' => 'Eine feste Auswahlliste ist nur für Benotungsarten mit Plus/Minus verfügbar.',
            'sign_scale.array' => 'Bitte eine Liste von Zwischenstufen übergeben.',
            'sign_scale.list' => 'Die Zwischenstufen müssen eine Liste bilden.',
            'sign_scale.max' => 'Es sind höchstens 20 eigene Kürzel erlaubt.',
            'sign_scale.*.array' => 'Jede Zwischenstufe benötigt Kürzel und Wert.',
            'sign_scale.*.property.required' => 'Bitte ein Kürzel eingeben.',
            'sign_scale.*.property.string' => 'Das Kürzel muss ein Text sein.',
            'sign_scale.*.property.max' => 'Ein Kürzel darf höchstens 50 Zeichen lang sein.',
            'sign_scale.*.evaluation.required' => 'Bitte einen Wert für das Kürzel eingeben.',
        ];
    }

    public static function standardGradeOccurrenceRules(bool $supported, string $field = 'standard_grade_occurrences'): array
    {
        return [
            $field => ['sometimes', 'nullable', 'array:mode,count,mean', 'required_array_keys:mode', Rule::prohibitedIf(! $supported), function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value) || ! is_array($value['mean'] ?? null) || ! is_array($value['mean']['weights'] ?? null)) {
                    return;
                }
                $weights = $value['mean']['weights'];
                if (count($weights) !== (int) ($value['count'] ?? 0)) {
                    $fail('Bitte für jede vorgesehene Arbeit genau ein Prozentgewicht eingeben.');
                }
                if (collect($weights)->every(fn (mixed $weight): bool => is_numeric($weight) && is_finite((float) $weight))
                    && array_sum(array_map(fn (mixed $weight): int => (int) round((float) $weight * 1000), $weights)) !== 100000) {
                    $fail('Die Gewichte der Arbeiten müssen zusammen genau 100 % ergeben.');
                }
            }],
            $field.'.mode' => ['required_with:'.$field, Rule::in(['single', 'fixed', 'unlimited'])],
            $field.'.count' => ['required_if:'.$field.'.mode,fixed', 'nullable', 'integer', 'min:2', 'max:9007199254740991', 'prohibited_unless:'.$field.'.mode,fixed'],
            $field.'.mean' => ['sometimes', 'array:mode,weights', 'required_array_keys:mode', 'prohibited_unless:'.$field.'.mode,fixed'],
            $field.'.mean.mode' => ['required_with:'.$field.'.mean', Rule::in(['equal', 'weighted'])],
            $field.'.mean.weights' => ['required_if:'.$field.'.mean.mode,weighted', 'array', 'list', 'max:1000'],
            $field.'.mean.weights.*' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    $fail('Bitte einen endlichen Prozentwert von 0 bis 100 eingeben.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'standard_grade_occurrences.count.required_if' => 'Bitte die feste Anzahl der Leistungsfeststellungen eingeben.',
            'standard_grade_occurrences.count.integer' => 'Bitte eine ganze Anzahl eingeben.',
            'standard_grade_occurrences.count.min' => 'Die feste Anzahl muss mindestens 2 sein.',
            'standard_grade_occurrences.prohibited' => 'Die Anzahl ist nur für Standardnoten verfügbar.',
            ...self::signScaleMessages(),
        ];
    }

    public function rules(): array
    {
        $entryDefinition = $this->route('entryDefinition');

        return [
            ...self::standardGradeOccurrenceRules((new TeachingEntryDefinition($this->only(['category', 'has_properties', 'properties_mode', 'fixed_properties'])))->calculation_mode === 'grades'),
            ...self::signScaleRules(
                $this->input('category') === 'Benotung' && $this->input('properties_mode') === 'plus_minus',
                is_array($this->input('sign_scale')) ? $this->input('sign_scale') : [],
            ),
            ...UpdateTeachingEntryCalculationSettingsRequest::definitionEvaluationRules($this->input('category'), $this->input('properties_mode'), $this->input('fixed_properties', []), TeachingEntryDefinition::SpecialProperties),
            'teaching_entry_area_id' => [
                'required',
                'integer',
                Rule::exists('teaching_entry_areas', 'id')->where(fn ($query) => $query
                    ->where('user_id', Auth::id())
                    ->where('school_id', Auth::user()?->school_id)
                    ->where('schoolyear_id', Auth::user()?->schoolyear_id)),
            ],
            'short_name' => [
                'required',
                'string',
                'max:5',
                'regex:/^[\pL\pN]+$/u',
                Rule::unique('teaching_entry_definitions', 'short_name')
                    ->where(fn ($query) => $query
                        ->where('user_id', Auth::id())
                        ->where('schoolyear_id', Auth::user()?->schoolyear_id)
                        ->where('teaching_entry_area_id', $this->input('teaching_entry_area_id')))
                    ->ignore($entryDefinition),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1024'],
            'category' => ['required', 'string', Rule::in(['Benotung', 'Verhalten', 'Weitere'])],
            'has_properties' => ['required', 'boolean'],
            'enabled_special_properties' => ['sometimes', 'array', 'list', 'max:3'],
            'enabled_special_properties.*' => ['required', 'string', Rule::in(TeachingEntryDefinition::SpecialProperties), 'distinct:strict'],
            'properties_mode' => ['required', 'string', Rule::in(['fixed', 'free', 'plus', 'plus_minus', 'points'])],
            'maximum_points' => [
                Rule::requiredIf(fn (): bool => $this->boolean('has_properties') && $this->input('properties_mode') === 'points'),
                'nullable', 'numeric', 'gt:0',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_numeric($value) || ! is_finite((float) $value)) {
                        $fail('Bitte eine endliche positive maximale Punktzahl eingeben.');
                    }
                },
            ],
            'fixed_properties' => [
                Rule::requiredIf(fn () => $this->boolean('has_properties') && $this->input('properties_mode') === 'fixed'),
                'array',
                'max:20',
            ],
            'fixed_properties.*' => ['required', 'string', 'max:50', 'distinct:strict'],
            'has_notifications' => ['required', 'boolean'],
            'eduflow_info' => ['sometimes', 'boolean'],
            'notification_recipients' => ['array', 'max:3'],
            'notification_recipients.*' => [
                'required',
                'string',
                Rule::in(['class_teacher', 'parents', 'student']),
                'distinct:strict',
            ],
            'has_table_marking' => ['required', 'boolean'],
            'table_marking_color' => [
                Rule::requiredIf(fn () => $this->input('category') === 'Benotung' && $this->boolean('has_table_marking')),
                'nullable',
                'string',
                Rule::in(TeachingEntryDefinition::TableMarkingColors),
            ],
        ];
    }
}

<?php

namespace App\Http\Requests\Admin\Restaurant;

use Illuminate\Foundation\Http\FormRequest;

class PreviewRestaurantBillingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'weeks' => ['required_without_all:date_from,date_to', 'prohibits:date_from,date_to', 'array', 'min:1'],
            'date_from' => ['required_with:date_to', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_with:date_from', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'weeks.*' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'weeks.required_without_all' => 'Bitte wählen Sie Kalenderwochen oder einen Zeitraum aus.',
            'weeks.prohibits' => 'Bitte wählen Sie entweder Kalenderwochen oder einen Datumsbereich aus.',
            'date_from.required_with' => 'Bitte geben Sie das Anfangsdatum an.',
            'date_to.required_with' => 'Bitte geben Sie das Enddatum an.',
            'date_from.date_format' => 'Das Anfangsdatum ist ungültig.',
            'date_to.date_format' => 'Das Enddatum ist ungültig.',
            'date_to.after_or_equal' => 'Das Enddatum muss am oder nach dem Anfangsdatum liegen.',
            'weeks.array' => 'Die ausgewählten Kalenderwochen sind ungültig.',
            'weeks.min' => 'Bitte wählen Sie mindestens eine Kalenderwoche aus.',
            'weeks.*.date_format' => 'Mindestens eine Kalenderwoche ist ungültig.',
        ];
    }
}

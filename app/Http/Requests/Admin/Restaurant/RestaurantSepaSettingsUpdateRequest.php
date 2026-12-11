<?php

namespace App\Http\Requests\Admin\Restaurant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class RestaurantSepaSettingsUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    public function rules(): array
    {
        return self::settingsRules('data');
    }

    public static function settingsRules(string $prefix): array
    {
        return [
            $prefix => ['required', 'array:restaurant_sepa_online_enabled,restaurant_sepa_payee,restaurant_sepa_mandate_text'],
            $prefix.'.restaurant_sepa_online_enabled' => ['required', 'boolean'],
            $prefix.'.restaurant_sepa_payee' => ['nullable', 'string', 'max:5000'],
            $prefix.'.restaurant_sepa_mandate_text' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public static function confirmationContext(array $settings): array
    {
        return [
            'restaurant_sepa_online_enabled' => (bool) $settings['restaurant_sepa_online_enabled'],
            'restaurant_sepa_payee' => $settings['restaurant_sepa_payee'] ?? null,
            'restaurant_sepa_mandate_text' => $settings['restaurant_sepa_mandate_text'] ?? null,
        ];
    }

    public function messages(): array
    {
        return [
            'data.restaurant_sepa_payee.max' => 'Der Zahlungsempfänger darf höchstens 5000 Zeichen lang sein.',
            'data.restaurant_sepa_mandate_text.max' => 'Die SEPA-Ermächtigung darf höchstens 10000 Zeichen lang sein.',
        ];
    }
}

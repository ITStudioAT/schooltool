<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class LoginStep3Request extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {

        return [
            'data.step' => 'required|in:LOGIN_ENTER_TOKEN',
            'data.email' => 'required|email|max:255',
            'data.password' => 'required|string|min:8|max:255',
            'data.token_2fa' => 'required|string|size:6',
            'data.remember' => 'sometimes|boolean',
            'data.school' => 'required|array',
            'data.school.id' => 'required|integer|min:1',
            'data.school.long_name' => 'sometimes|nullable|string|max:255',
        ];
    }
}

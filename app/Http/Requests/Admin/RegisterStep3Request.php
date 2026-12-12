<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterStep3Request extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return (bool) config('spa.register_admin_allowed');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {

        return [
            'data.step' => 'required|in:REGISTER_ENTER_FIELDS',
            'data.email' => 'required|email|max:255',
            'data.school_id' => 'required|integer|min:1',
            'data.token_2fa' => 'required|string|size:6',
            'data.last_name' => 'required|string|max:255',
            'data.first_name' => 'nullable|string|max:255',
            'data.password' => ['required', 'string', 'max:255', Password::default()],
            'data.password_repeat' => 'required|string|max:255|same:data.password',
        ];
    }
}

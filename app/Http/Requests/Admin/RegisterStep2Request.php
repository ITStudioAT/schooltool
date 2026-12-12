<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RegisterStep2Request extends FormRequest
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
            'data.step' => 'required|in:REGISTER_ENTER_TOKEN',
            'data.email' => 'required|email|max:255',
            'data.school_id' => 'required|integer|min:1',
            'data.token_2fa' => 'required|string|size:6',
        ];
    }
}

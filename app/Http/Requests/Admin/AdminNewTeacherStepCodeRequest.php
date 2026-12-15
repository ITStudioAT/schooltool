<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class AdminNewTeacherStepCodeRequest extends FormRequest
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
            'email' => 'required|email|max:255',
            'step' => 'required|string|in:NEW_TEACHER_INPUT_CODE',
            'school_id' => 'required|integer|min:1',
            'token' => 'required|digits:6',
            'password' => ['nullable', 'string', Password::default(), 'max:255'],
            'activation_code' => ['nullable', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
        ];
    }
}

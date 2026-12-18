<?php

namespace App\Http\Requests\Homepage;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class RestaurantChangePasswordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Auth::check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'data' => ['required', 'array'],
            'data.school_id' => ['required', 'integer', 'exists:schools,id'],
            'data.code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
            'data.new_password' => ['required', 'string', 'max:255', Password::default()],
            'data.confirm_password' => ['required', 'string', 'max:255', 'same:data.new_password'],
        ];
    }
}

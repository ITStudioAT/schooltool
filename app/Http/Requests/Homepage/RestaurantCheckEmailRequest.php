<?php

namespace App\Http\Requests\Homepage;

use Illuminate\Foundation\Http\FormRequest;

class RestaurantCheckEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => ['array'],
            'data.school_id' => ['required', 'integer', 'exists:schools,id'],
            'data.email' => ['required', 'string', 'email', 'max:255'],
            'data.code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
            'data.login_after_verification' => ['sometimes', 'boolean'],
        ];
    }
}

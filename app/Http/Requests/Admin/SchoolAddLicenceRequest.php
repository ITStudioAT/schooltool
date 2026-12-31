<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class SchoolAddLicenceRequest extends FormRequest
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
            'data.school_id' => ['nullable', 'integer', 'exists:schools,id'],
            'data.licence_id' => ['required', 'integer', 'exists:licences,id'],
            'data.valid_until' => ['nullable', 'date'],
            'data.only_unassigned' => ['sometimes', 'boolean'],
            'data.school_licence_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ];
    }
}

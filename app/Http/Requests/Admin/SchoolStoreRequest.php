<?php

namespace App\Http\Requests\Admin;

use App\Support\SchoolSecurityChange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class SchoolStoreRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = SchoolSecurityChange::createSchoolRules();
        $rules['long_name'][] = 'unique:schools,long_name';
        $rules['email'][] = 'unique:schools,email';

        return $rules;
    }
}

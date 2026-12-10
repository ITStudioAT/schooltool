<?php

namespace App\Http\Requests\Admin;

use App\Support\SchoolSecurityChange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class SchoolDeleteAdminRequest extends FormRequest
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
        return SchoolSecurityChange::removeAdminRules() + [
            'admin_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:revoke,delete'],
        ];
    }
}

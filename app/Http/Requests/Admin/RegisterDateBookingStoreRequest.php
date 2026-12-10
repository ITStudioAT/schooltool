<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class RegisterDateBookingStoreRequest extends FormRequest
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
            'register_date_id' => ['required', 'integer', Rule::exists('register_dates', 'id')
                ->where('school_id', $this->user()?->school_id)
                ->where('schoolyear_id', $this->user()?->schoolyear_id)
                ->where('register_id', $this->user()?->register_id)],
            'email' => ['required', 'email', 'max:255', Rule::exists('users', 'email')->where('school_id', $this->user()?->school_id)],
            'student_last_name' => 'required|max:255',
            'student_first_name' => 'nullable|max:255',
            'student_birthdate' => 'nullable|date',
            'note' => 'nullable|max:255',
            'is_notify' => 'boolean',
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use App\Models\School;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SynchronizeCloudwaysSchoolRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app()->environment(['local', 'testing'])
            && (bool) $this->user()?->hasRole('super_admin');
    }

    public function rules(): array
    {
        $school = $this->route('school');
        $schoolName = $school instanceof School ? (string) $school->long_name : '';

        return [
            'confirmation' => ['required', 'string', Rule::in([$schoolName])],
            'copy_structure' => ['required', 'accepted'],
            'copy_personal_data' => ['prohibited'],
            'copy_plan' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirmation.in' => 'Zur Bestätigung muss der vollständige Schulname eingegeben werden.',
            'copy_structure.accepted' => 'Bitte bestätigen Sie die lokale Ergänzung der Schulstruktur.',
            'copy_personal_data.prohibited' => 'In dieser Funktion sind ausschließlich Schulstrukturen verfügbar.',
            'copy_plan.required' => 'Öffnen Sie zuerst eine aktuelle Vorschau der Schulstruktur.',
        ];
    }
}

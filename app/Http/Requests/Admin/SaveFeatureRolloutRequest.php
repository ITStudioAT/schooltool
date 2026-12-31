<?php

namespace App\Http\Requests\Admin;

use App\Services\FeatureRolloutService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveFeatureRolloutRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(FeatureRolloutService $rollouts): bool
    {
        return $rollouts->canManage($this->user());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(FeatureRolloutService::MODES)],
            'audience' => ['sometimes', 'required', 'string', Rule::in(FeatureRolloutService::AUDIENCES)],
            'revision' => ['required', 'integer', 'min:0'],
            'role_names' => ['sometimes', 'array', 'list', 'max:50'],
            'role_names.*' => ['required', 'string', 'max:100', 'distinct'],
            'pilot_user_ids' => ['required_if:mode,pilot', 'array', 'list', 'max:100'],
            'pilot_user_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }
}

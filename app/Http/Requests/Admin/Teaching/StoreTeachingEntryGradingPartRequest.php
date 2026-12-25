<?php

namespace App\Http\Requests\Admin\Teaching;

use App\Models\TeachingEntryGradingPart;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreTeachingEntryGradingPartRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->input('direct_entry_definition_id') === null) {
            $this->merge(['name' => Str::of((string) $this->input('name'))->trim()->toString()]);
        }
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->schoolyear_id !== null
            && $user->hasAnyRole(['admin', 'teaching_admin', 'teacher']);
    }

    public function rules(): array
    {
        $user = $this->user();
        $areaId = $this->integer('teaching_entry_area_id');

        $areaRules = [
            'required',
            'integer',
            Rule::exists('teaching_entry_areas', 'id')->where(fn ($query) => $query
                ->where('user_id', $user?->id)
                ->where('school_id', $user?->school_id)
                ->where('schoolyear_id', $user?->schoolyear_id)),
        ];

        if ($this->input('direct_entry_definition_id') !== null) {
            return [
                'teaching_entry_area_id' => $areaRules,
                'direct_entry_definition_id' => [
                    'required',
                    'integer',
                    Rule::exists('teaching_entry_definitions', 'id')->where(fn ($query) => $query
                        ->where('user_id', $user?->id)
                        ->where('school_id', $user?->school_id)
                        ->where('schoolyear_id', $user?->schoolyear_id)
                        ->where('teaching_entry_area_id', $areaId)
                        ->where('category', 'Benotung')
                        ->whereNull('teaching_entry_grading_part_id')),
                ],
            ];
        }

        return [
            ...UpdateTeachingEntryGradingPartRequest::overallThresholdRules(0, $this->input('allowed_entry_types', 'all') === 'points', false),
            'allowed_entry_types' => ['sometimes', 'required', Rule::in(TeachingEntryGradingPart::allowedEntryTypeOptions())],
            'individual_points_weighting_mode' => ['sometimes', 'required', Rule::in(['points', 'weighted']), Rule::prohibitedIf($this->input('allowed_entry_types', 'all') !== 'points' || $this->input('points_assessment_mode', 'individual') !== 'individual')],
            'points_assessment_mode' => ['sometimes', 'required', Rule::in($this->input('allowed_entry_types', 'all') === 'points' ? ['overall', 'individual', 'sum_percent', 'plus_minus'] : ['individual', 'sum_percent', 'plus_minus'])],
            'weight' => ['sometimes', 'required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:9999999.999'],
            'is_required' => ['sometimes', 'required', 'boolean'],
            'fixed_percentage' => ['sometimes', 'nullable', 'numeric', 'decimal:0,3', 'min:0.001', 'max:100'],
            'teaching_entry_area_id' => $areaRules,
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('teaching_entry_grading_parts', 'name')->where(fn ($query) => $query
                    ->where('user_id', $user?->id)
                    ->where('schoolyear_id', $user?->schoolyear_id)
                    ->where('teaching_entry_area_id', $areaId)),
            ],
        ];
    }
}

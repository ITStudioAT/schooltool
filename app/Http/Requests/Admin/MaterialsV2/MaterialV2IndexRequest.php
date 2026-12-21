<?php

namespace App\Http\Requests\Admin\MaterialsV2;

use App\Models\MaterialV2Cluster;
use App\Services\MaterialsV2\MaterialV2CategoryService;
use App\Services\MaterialsV2\MaterialV2ReadScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MaterialV2IndexRequest extends FormRequest
{
    private ?MaterialV2ReadScope $readScope = null;

    public function readScope(): MaterialV2ReadScope
    {
        return $this->readScope ??= MaterialV2ReadScope::includingHopperAccounts($this->user());
    }

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'system_category' => ['nullable', 'string', 'prohibits:system_categories', Rule::in(MaterialV2CategoryService::DEFAULT_CATEGORIES)],
            'system_categories' => ['sometimes', 'array', 'list', 'min:1', 'max:'.count(MaterialV2CategoryService::DEFAULT_CATEGORIES)],
            'system_categories.*' => ['required', 'string', 'distinct', Rule::in(MaterialV2CategoryService::DEFAULT_CATEGORIES)],
            'custom_category' => ['nullable', 'string', 'max:255'],
            'source_school_id' => ['nullable', 'integer', 'min:1'],
            'cluster_id' => [
                'nullable',
                'integer',
                Rule::exists(MaterialV2Cluster::class, 'id')->where(
                    fn ($query) => $this->readScope()->constrain($query),
                ),
            ],
            'reminder_from' => ['nullable', 'date_format:Y-m-d'],
            'reminder_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:reminder_from'],
            'reminder_order' => ['nullable', 'in:asc,desc'],
            'reminder_kind' => ['nullable', Rule::in(['appointment', 'all_appointments', 'completed_appointment', 'todo'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:6', 'max:48'],
        ];
    }
}

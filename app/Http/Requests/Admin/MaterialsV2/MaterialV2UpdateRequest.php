<?php

namespace App\Http\Requests\Admin\MaterialsV2;

use App\Models\MaterialV2Item;
use App\Services\MaterialsV2\MaterialV2CategoryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MaterialV2UpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $item = $this->route('materialV2Item');
        $user = $this->user();

        return $user !== null && $item instanceof MaterialV2Item
            && (int) $item->user_id === (int) $user->id
            && (int) $item->school_id === (int) $user->school_id;
    }

    public function rules(): array
    {
        $categories = app(MaterialV2CategoryService::class);
        $inputCategory = $this->input('system_category');
        $category = is_string($inputCategory) ? $inputCategory : null;
        $isVideo = $categories->isVideoCategory($category);
        $item = $this->route('materialV2Item');
        $isTodo = $item instanceof MaterialV2Item && $item->isTodo();
        $isLegacyVideo = $item instanceof MaterialV2Item
            && $categories->isVideoCategory($categories->systemCategory($item))
            && blank($item->link_url);
        $requiresLink = $categories->usesLinkUrl($category)
            && ! ($isLegacyVideo && $isVideo);
        $isNote = $categories->isNoteCategory($category);

        return [
            'title' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'system_category' => ['nullable', 'string', Rule::in(MaterialV2CategoryService::DEFAULT_CATEGORIES)],
            'custom_category' => ['nullable', 'string', 'max:255'],
            'force_new_category' => ['sometimes', 'boolean'],
            'cluster_name' => ['nullable', 'string', 'max:255'],
            'force_new_cluster' => ['sometimes', 'boolean'],
            'description' => $isNote
                ? ['required', 'string', 'max:10000']
                : ['nullable', 'string', 'max:10000'],
            'reminder_date' => ['nullable', 'required_with:reminder_time', 'date_format:Y-m-d'],
            'reminder_time' => ['nullable', 'required_with:reminder_end_time', 'date_format:H:i'],
            'reminder_end_time' => $isTodo ? ['prohibited'] : ['nullable', 'date_format:H:i', 'after:reminder_time'],
            'todo_priority' => $isTodo
                ? ['sometimes', 'required', Rule::in(MaterialV2Item::TODO_PRIORITIES)]
                : ['prohibited'],
            'completed' => $isTodo ? ['sometimes', 'boolean'] : ['prohibited'],
            'link_url' => $requiresLink
                ? ['required', 'string', 'max:2048', 'url:http,https']
                : ['nullable', 'string', 'max:2048', 'url:http,https'],
            'duration_seconds' => $isVideo
                ? ['nullable', 'integer', 'min:1', 'max:'.MaterialV2Item::MAX_VIDEO_DURATION_SECONDS]
                : ['prohibited'],
            'user_keywords' => ['nullable', 'array', 'max:20'],
            'user_keywords.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $item = $this->route('materialV2Item');

        if ($item instanceof MaterialV2Item && $this->authorize()) {
            $this->merge(app(MaterialV2CategoryService::class)->classificationInput($this->all(), $item));
            $this->mergeIfMissing([
                'description' => $item->description,
                'link_url' => $item->link_url,
                'reminder_date' => $item->reminder_date?->format('Y-m-d'),
                'reminder_time' => $item->reminder_time ? substr((string) $item->reminder_time, 0, 5) : null,
                'reminder_end_time' => $item->reminder_end_time ? substr((string) $item->reminder_end_time, 0, 5) : null,
            ]);
        }
    }
}

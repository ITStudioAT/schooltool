<?php

namespace App\Http\Requests\Admin\MaterialsV2;

use App\Models\MaterialV2Item;
use App\Services\MaterialsV2\MaterialV2CategoryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class MaterialV2StoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $category = $this->input('system_category');
        $categories = app(MaterialV2CategoryService::class);
        $category = is_string($category) ? $category : null;
        $isScreenshot = $categories->isScreenshotCategory($category);
        $usesLinkUrl = $categories->usesLinkUrl($category);
        $isFile = $categories->isFileCategory($category);
        $isNote = $categories->isNoteCategory($category);
        $isTodo = $this->input('reminder_kind') === 'todo';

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
            'reminder_date' => $isTodo ? ['prohibited'] : ['nullable', 'required_with:reminder_time', 'date_format:Y-m-d'],
            'reminder_time' => $isTodo ? ['prohibited'] : ['nullable', 'required_with:reminder_end_time', 'date_format:H:i'],
            'reminder_end_time' => $isTodo ? ['prohibited'] : ['nullable', 'date_format:H:i', 'after:reminder_time'],
            'reminder_kind' => ['nullable', 'in:appointment,todo'],
            'todo_priority' => ['nullable', Rule::in(MaterialV2Item::TODO_PRIORITIES)],
            'link_url' => $usesLinkUrl
                ? ['required', 'string', 'max:2048', 'url:http,https']
                : ['nullable', 'string', 'max:2048', 'url:http,https'],
            'duration_seconds' => $categories->isVideoCategory($category)
                ? ['nullable', 'integer', 'min:1', 'max:'.MaterialV2Item::MAX_VIDEO_DURATION_SECONDS]
                : ['prohibited'],
            'user_keywords' => ['nullable', 'array', 'max:20'],
            'user_keywords.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'attachments' => match (true) {
                $isNote => ['prohibited'],
                $isScreenshot => ['required', 'array', 'size:1'],
                $isFile => ['required', 'array', 'min:1', 'max:10'],
                default => ['nullable', 'array', 'max:10'],
            },
            'attachments.*' => ['required', $isScreenshot ? $this->screenshotFileRule() : $this->fileRule()],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(app(MaterialV2CategoryService::class)->classificationInput($this->all()));
        $keywords = $this->input('user_keywords');
        if (! is_string($keywords)) {
            return;
        }

        $this->merge([
            'user_keywords' => preg_split('/[,;\n]+/u', $keywords) ?: [],
        ]);
    }

    private function fileRule(): File
    {
        return File::types([
            'csv', 'doc', 'docx', 'gif', 'htm', 'html', 'jpeg', 'jpg', 'md', 'odp', 'ods', 'odt', 'pdf',
            'png', 'ppt', 'pptx', 'rtf', 'txt', 'webp', 'xls', 'xlsx',
        ])->max("{$this->maxUploadSizeKb()}kb");
    }

    private function screenshotFileRule(): File
    {
        return File::types(['gif', 'jpeg', 'jpg', 'png', 'webp'])
            ->max("{$this->maxUploadSizeKb()}kb");
    }

    private function maxUploadSizeKb(): int
    {
        $configuredSize = (int) ($this->user()?->selectedSchool?->schoolTool?->material_max_file_upload_size ?? 0);

        return $configuredSize > 0 ? $configuredSize : 20480;
    }
}

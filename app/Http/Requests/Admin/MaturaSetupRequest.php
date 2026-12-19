<?php

namespace App\Http\Requests\Admin;

use App\Models\MaturaRoom;
use App\Services\Matura\MaturaAccessService;
use Illuminate\Foundation\Http\FormRequest;

class MaturaSetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active && $this->user()->hasAnyRole(MaturaAccessService::PLANNER_ROLES);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $creating = $this->route('matura') === null;
        $basicsOnly = $creating && ! $this->hasAny(['rooms', 'waiting_places', 'toilet_places', 'selected_classes']);

        return [
            'schoolyear_id' => ['required', 'integer'],
            ...self::basicRules(),
            'waiting_places' => [$basicsOnly ? 'sometimes' : 'required', 'integer', 'between:0,10'],
            'toilet_places' => ['sometimes', 'integer', 'between:1,10'],
            'selected_classes' => ['sometimes', 'array', 'max:500'],
            'selected_classes.*' => ['required', 'string', 'max:80', 'distinct'],
            'rooms' => $creating
                ? [$basicsOnly ? 'sometimes' : 'required', 'array', 'min:1', 'max:40']
                : ['present', 'array', 'max:40'],
            'rooms.*.name' => ['required', 'string', 'max:80', 'distinct'],
            'rooms.*.room_id' => $creating ? ['missing'] : ['sometimes', 'nullable', 'integer', 'min:1'],
            'rooms.*.student_ids' => ['present', 'array', 'max:'.MaturaRoom::MAX_IMPORTED_STUDENTS],
            'rooms.*.student_ids.*' => ['integer', 'distinct'],
            'rooms.*.manual_students' => ['present', 'array', 'max:'.MaturaRoom::MAX_MANUAL_STUDENTS],
            'rooms.*.manual_students.*.name' => ['required', 'string', 'max:180'],
            'rooms.*.manual_students.*.class_name' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function basicRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'exam_date' => ['required', 'date_format:Y-m-d'],
            'exam_start_time' => ['nullable', 'required_with:exam_end_time', 'date_format:H:i'],
            'exam_end_time' => ['nullable', 'required_with:exam_start_time', 'date_format:H:i', 'after:exam_start_time'],
        ];
    }
}

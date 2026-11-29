<?php

namespace App\Http\Requests;

use App\Services\ParentStudentAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveNetworkTestAttemptRequest extends FormRequest
{
    public function authorize(ParentStudentAccessService $access): bool
    {
        return $access->authenticatedStudent() !== null;
    }

    public function rules(): array
    {
        $rules = [
            'revision' => ['required', 'integer', 'min:0', 'max:4294967294'],
            'clock_version' => ['sometimes', 'required', 'integer', 'min:0', 'max:4294967295'],
            'answers' => ['present', 'array', 'list'],
            'answers.*' => ['required', 'array:question_id,answer'],
            'answers.*.question_id' => ['required', 'integer', 'min:1', 'distinct'],
            'answers.*.answer' => ['present', 'nullable', 'string', 'max:4000'],
            'room_plan_state' => ['present', 'nullable', 'array:floorLayoutVersion,placements,connections,zoom',
                'required_array_keys:floorLayoutVersion,placements,connections,zoom'],
            'room_plan_state.floorLayoutVersion' => ['required_with:room_plan_state', 'integer', 'min:1'],
            'room_plan_state.zoom' => ['required_with:room_plan_state', 'integer', 'between:50,200'],
            'room_plan_state.placements' => ['sometimes', 'array', 'list', 'max:400'],
            'room_plan_state.placements.*' => ['required', 'array:id,deviceId,rotation,x,y,wallId,channelId,channelPosition,rackModules,rackPatchConnections,rackId,deviceNumber'],
            'room_plan_state.placements.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'room_plan_state.placements.*.deviceId' => ['required', 'string', 'max:50'],
            'room_plan_state.placements.*.rotation' => ['required', 'integer', Rule::in([0, 90, 180, 270])],
            'room_plan_state.placements.*.wallId' => ['sometimes', 'string', 'max:100'],
            'room_plan_state.placements.*.rackModules' => ['sometimes', 'array', 'list', 'max:24'],
            'room_plan_state.placements.*.rackModules.*' => ['nullable', 'string', 'max:32'],
            'room_plan_state.placements.*.rackPatchConnections' => ['sometimes', 'array', 'list', 'max:200'],
            'room_plan_state.placements.*.rackPatchConnections.*' => ['required', 'array:start,end'],
            'room_plan_state.connections' => ['sometimes', 'array', 'list', 'max:400'],
            'room_plan_state.connections.*' => ['required', 'array:id,start,end,rackPort'],
            'room_plan_state.connections.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'room_plan_state.connections.*.rackPort' => ['sometimes', 'integer', 'min:0'],
        ];

        foreach (['x', 'y', 'channelPosition'] as $field) {
            $rules["room_plan_state.placements.*.$field"] = ['sometimes', 'numeric', 'between:0,1'];
        }
        foreach (['channelId', 'rackId', 'deviceNumber'] as $field) {
            $rules["room_plan_state.placements.*.$field"] = ['sometimes', 'integer', 'min:1'];
        }
        foreach (['start', 'end'] as $end) {
            $floor = "room_plan_state.connections.*.$end";
            $rack = "room_plan_state.placements.*.rackPatchConnections.*.$end";
            $rules[$floor] = ['required', 'array:placementId,index'];
            $rules["$floor.placementId"] = ['required', 'integer', 'min:1'];
            $rules["$floor.index"] = ['required', 'integer', 'min:0'];
            $rules[$rack] = ['required', 'array:slot,port'];
            $rules["$rack.slot"] = ['required', 'integer', 'min:0'];
            $rules["$rack.port"] = ['required', 'integer', 'min:0'];
        }

        return $rules;
    }
}

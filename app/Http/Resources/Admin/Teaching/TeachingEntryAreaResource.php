<?php

namespace App\Http\Resources\Admin\Teaching;

use App\Models\TeachingEntryArea;
use App\Support\TeachingGradingAdjustmentStructure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeachingEntryAreaResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $adjustmentContexts = TeachingGradingAdjustmentStructure::contexts($this->resource->gradingParts
            ->where('user_id', $this->user_id)->where('school_id', $this->school_id)->where('schoolyear_id', $this->schoolyear_id)->toArray());
        $groupIds = collect($this->grading_part_groups ?? [])->pluck('id')->all();
        $expected = collect($this->grading_part_groups ?? [])->filter(fn (array $group): bool => ! isset($group['parent_group_id']))->pluck('id')->map(fn (string $id): string => 'group:'.$id)
            ->merge($this->resource->gradingParts->filter(fn ($part): bool => ! in_array($part->grading_group_id, $groupIds, true))
                ->pluck('id')->map(fn (int $id): string => 'part:'.$id))->sort()->values()->all();
        $levelWeights = in_array('root', $adjustmentContexts, true) ? null : $this->grading_level_weights;
        if ($levelWeights !== null) {
            $levelWeights = array_map(fn (array $item): array => [
                ...(isset($item['grading_group_id']) ? ['group_id' => $item['grading_group_id']] : ['part_id' => $item['teaching_entry_grading_part_id']]), 'weight' => $item['weight'],
            ], $levelWeights);
            $actual = collect($levelWeights)->map(fn (array $item): string => isset($item['group_id']) ? 'group:'.$item['group_id'] : 'part:'.$item['part_id'])->sort()->values()->all();
            if ($actual !== $expected) {
                $levelWeights = null;
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'grading_level_weights' => $levelWeights,
            'grading_part_groups' => collect($this->grading_part_groups ?? [])->map(function (array $group) use ($adjustmentContexts): array {
                if (in_array($group['id'], $adjustmentContexts, true)) {
                    unset($group['weights']);
                }
                $group['part_ids'] = $this->resource->gradingParts->where('grading_group_id', $group['id'])->pluck('id')->all();
                $group['child_group_ids'] = collect($this->grading_part_groups ?? [])->filter(fn (array $item): bool => ($item['parent_group_id'] ?? null) === $group['id'])->pluck('id')->all();
                if (isset($group['weights'])) {
                    $group['weights'] = array_map(fn (array $item): array => [
                        ...(isset($item['grading_group_id']) ? ['group_id' => $item['grading_group_id']] : ['part_id' => $item['teaching_entry_grading_part_id']]), 'weight' => $item['weight'],
                    ], $group['weights']);
                }
                $expectedChildren = collect($group['part_ids'])->map(fn (int $id): string => 'part:'.$id)
                    ->merge(collect($group['child_group_ids'])->map(fn (string $id): string => 'group:'.$id))->sort()->values()->all();
                if (isset($group['weights']) && collect($group['weights'])->map(fn (array $item): string => isset($item['group_id']) ? 'group:'.$item['group_id'] : 'part:'.$item['part_id'])->sort()->values()->all() !== $expectedChildren) {
                    unset($group['weights']);
                }
                if (isset($group['custom_grade_thresholds'])) {
                    $group['custom_grade_thresholds'] = (object) $group['custom_grade_thresholds'];
                }

                return $group;
            })->all(),
            'semester_count' => $this->semester_count,
            'semester_1_weight' => $this->semester_1_weight,
            'semester_2_weight' => $this->semester_2_weight,
            'exclude_unassigned_from_grade' => (bool) $this->exclude_unassigned_from_grade,
            'entry_count' => (int) ($this->entry_definitions_count ?? 0),
            'partial_note_drafts' => collect(is_array($this->partial_note_drafts) ? $this->partial_note_drafts : [])
                ->filter(fn (mixed $draft): bool => is_array($draft)
                    && isset($draft['id'], $draft['name'], $draft['mode'])
                    && is_array($draft['entry_definition_ids'] ?? null))
                ->map(function (array $draft): array {
                    $item = [
                        'id' => (string) $draft['id'],
                        'name' => (string) $draft['name'],
                        'entry_definition_ids' => array_values(array_map('intval', $draft['entry_definition_ids'])),
                        'mode' => (string) $draft['mode'],
                    ];
                    if ($item['mode'] !== 'sign_adjust' && is_numeric($draft['weight'] ?? null)
                        && (float) $draft['weight'] > 0 && (float) $draft['weight'] <= 1000) {
                        $item['weight'] = (float) $draft['weight'];
                    }
                    if ($item['mode'] === TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE) {
                        $item['member_ids'] = array_values(array_filter((array) ($draft['member_ids'] ?? []), 'is_string'));
                    }
                    if ($item['mode'] === 'sign_adjust' && is_string($draft['target_partial_note_id'] ?? null)) {
                        $item['target_partial_note_id'] = $draft['target_partial_note_id'];
                        if (is_string($draft['adjustment_method'] ?? null) && is_numeric($draft['adjustment_percent'] ?? null)) {
                            $item['adjustment_method'] = $draft['adjustment_method'];
                            $item['adjustment_percent'] = (float) $draft['adjustment_percent'];
                        }
                    }
                    if (in_array($item['mode'], ['custom_percent', 'custom_points', 'sign_grade'], true)
                        && is_array($draft['thresholds'] ?? null)
                        && isset($draft['thresholds']['1'], $draft['thresholds']['2'], $draft['thresholds']['3'], $draft['thresholds']['4'])) {
                        $thresholds = array_intersect_key($draft['thresholds'], array_flip([1, 2, 3, 4]));
                        $item['thresholds'] = (object) array_map(
                            fn (mixed $value): int|float => $item['mode'] === 'sign_grade' ? (int) $value : (float) $value,
                            $thresholds,
                        );
                    }

                    return $item;
                })
                ->values()
                ->all(),
        ];
    }
}

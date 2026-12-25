<?php

namespace App\Support;

use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use Illuminate\Validation\ValidationException;

class TeachingGradingGroupTypes
{
    private const AdjustmentModes = ['sign_adjust', 'sign_points'];

    /**
     * @param  list<array{id: string, parent_group_id?: ?string, part_ids?: list<int>}>|null  $groups
     * @param  array{id: int, points_assessment_mode: string}|null  $partModeChange
     * @param  array{id: int, part_id: ?int, type: ?string}|null  $entryChange
     * @param  array<string, array<int, string>>|null  $before
     */
    public static function assertChange(
        TeachingEntryArea $area,
        string $field,
        ?array $groups = null,
        ?array $partModeChange = null,
        ?array $entryChange = null,
        ?array $before = null,
    ): void {
        $currentGroups = $area->grading_part_groups ?? [];
        $nextGroups = $groups ?? $currentGroups;
        if ($currentGroups === [] && $nextGroups === []) {
            return;
        }

        $state = self::currentState($area);
        $before ??= self::leaves($currentGroups, $state['partGroups'], $state['partModes'], $state['entries']);

        $partGroupsAfter = $state['partGroups'];
        if ($groups !== null) {
            $assignments = [];
            foreach ($groups as $group) {
                foreach ($group['part_ids'] ?? [] as $partId) {
                    $assignments[(int) $partId] = (string) $group['id'];
                }
            }
            foreach ($partGroupsAfter as $partId => $groupId) {
                $partGroupsAfter[$partId] = $assignments[$partId] ?? null;
            }
        }

        $partModesAfter = $state['partModes'];
        if ($partModeChange !== null) {
            $partModesAfter[(int) $partModeChange['id']] = $partModeChange['points_assessment_mode'];
        }

        $entriesAfter = $state['entries'];
        if ($entryChange !== null) {
            $entriesAfter[(int) $entryChange['id']] = [
                'part_id' => $entryChange['part_id'],
                'type' => $entryChange['type'],
            ];
        }

        $after = self::leaves($nextGroups, $partGroupsAfter, $partModesAfter, $entriesAfter);
        foreach ($after as $groupId => $leaves) {
            if (count(array_unique(array_values($leaves))) <= 1) {
                continue;
            }
            if (array_diff_assoc($leaves, $before[$groupId] ?? []) !== []) {
                throw ValidationException::withMessages([
                    $field => 'Eine Gruppe muss im Leistungsartentyp einheitlich bleiben. Gemischte Bestandsgruppen dürfen unverändert bleiben oder durch Wegfall bereinigt werden, aber keine neuen oder veränderten Beiträge erhalten, solange sie gemischt bleiben.',
                ]);
            }
        }
    }

    /** @return array<string, array<int, string>> */
    public static function snapshot(TeachingEntryArea $area): array
    {
        $state = self::currentState($area);

        return self::leaves($area->grading_part_groups ?? [], $state['partGroups'], $state['partModes'], $state['entries']);
    }

    /** @return array{partGroups: array<int, string|null>, partModes: array<int, string>, entries: array<int, array{part_id: ?int, type: ?string}>} */
    private static function currentState(TeachingEntryArea $area): array
    {
        $parts = $area->gradingParts()->where('user_id', $area->user_id)
            ->where('school_id', $area->school_id)->where('schoolyear_id', $area->schoolyear_id)
            ->lockForUpdate()->get(['id', 'grading_group_id', 'points_assessment_mode', 'allowed_entry_types']);

        $entries = TeachingEntryDefinition::query()
            ->where('teaching_entry_area_id', $area->id)
            ->where('user_id', $area->user_id)
            ->where('school_id', $area->school_id)
            ->where('schoolyear_id', $area->schoolyear_id)
            ->where('category', 'Benotung')
            ->whereNotNull('teaching_entry_grading_part_id')
            ->lockForUpdate()
            ->get(['id', 'teaching_entry_grading_part_id', 'properties_mode', 'fixed_properties']);

        return [
            'partGroups' => $parts->mapWithKeys(fn (TeachingEntryGradingPart $part): array => [
                (int) $part->id => $part->grading_group_id !== null ? (string) $part->grading_group_id : null,
            ])->all(),
            'partModes' => $parts->mapWithKeys(fn (TeachingEntryGradingPart $part): array => [
                (int) $part->id => $part->points_assessment_mode,
            ])->all(),
            'entries' => $entries->mapWithKeys(fn (TeachingEntryDefinition $entry): array => [
                (int) $entry->id => [
                    'part_id' => (int) $entry->teaching_entry_grading_part_id,
                    'type' => TeachingEntryGradingPart::entryTypeGroup($entry),
                ],
            ])->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  array<int, string|null>  $partGroups
     * @param  array<int, string>  $partModes
     * @param  array<int, array{part_id: ?int, type: ?string}>  $entries
     * @return array<string, array<int, string>>
     */
    private static function leaves(array $groups, array $partGroups, array $partModes, array $entries): array
    {
        $groupIds = [];
        $children = [];
        foreach ($groups as $group) {
            $id = $group['id'] ?? null;
            if (! is_string($id) || $id === '' || isset($groupIds[$id])) {
                continue;
            }
            $groupIds[$id] = true;
            $parentId = $group['parent_group_id'] ?? null;
            if (is_string($parentId)) {
                $children[$parentId][] = $id;
            }
        }

        $partsByGroup = [];
        foreach ($partGroups as $partId => $groupId) {
            if ($groupId !== null && isset($groupIds[$groupId]) && ! in_array($partModes[$partId] ?? null, self::AdjustmentModes, true)) {
                $partsByGroup[$groupId][] = (int) $partId;
            }
        }

        $entriesByPart = [];
        foreach ($entries as $entryId => $entry) {
            if ($entry['part_id'] !== null && $entry['type'] !== null) {
                $entriesByPart[$entry['part_id']][(int) $entryId] = $entry['type'];
            }
        }

        $result = [];
        foreach (array_keys($groupIds) as $rootId) {
            $map = [];
            $visitedGroups = [];
            $visitedParts = [];
            $stack = [$rootId];
            while ($stack !== []) {
                $currentId = array_pop($stack);
                if (isset($visitedGroups[$currentId])) {
                    continue;
                }
                $visitedGroups[$currentId] = true;

                foreach ($partsByGroup[$currentId] ?? [] as $partId) {
                    if (isset($visitedParts[$partId])) {
                        continue;
                    }
                    $visitedParts[$partId] = true;
                    foreach ($entriesByPart[$partId] ?? [] as $entryId => $type) {
                        $map[$entryId] = $type;
                    }
                }

                foreach ($children[$currentId] ?? [] as $childId) {
                    if (! isset($visitedGroups[$childId])) {
                        $stack[] = $childId;
                    }
                }
            }
            $result[$rootId] = $map;
        }

        return $result;
    }
}

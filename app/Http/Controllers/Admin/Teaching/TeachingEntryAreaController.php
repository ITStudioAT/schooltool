<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Teaching\SaveTeachingPartialNoteDraftRequest;
use App\Http\Requests\Admin\Teaching\StoreTeachingEntryAreaRequest;
use App\Http\Requests\Admin\Teaching\UpdateTeachingEntryAreaRequest;
use App\Http\Resources\Admin\Teaching\TeachingEntryAreaResource;
use App\Http\Resources\Admin\Teaching\TeachingEntryDefinitionResource;
use App\Http\Resources\Admin\Teaching\TeachingEntryGradingPartResource;
use App\Models\Schoolyear;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use App\Support\TeachingGradingAdjustmentStructure;
use App\Support\TeachingGradingGroupTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeachingEntryAreaController extends Controller
{
    private const MAX_PARTIAL_NOTE_DRAFTS = 100;

    public function index(): AnonymousResourceCollection
    {
        $user = $this->authorizedUser();

        $areas = TeachingEntryArea::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->where('schoolyear_id', $user->schoolyear_id)
            ->withCount('entryDefinitions')
            ->with('gradingParts')
            ->orderBy('name')
            ->get();

        return TeachingEntryAreaResource::collection($areas)->additional([
            'meta' => [
                'previous_year_import' => $areas->isEmpty()
                    ? $this->previousYearImportOffer($user)
                    : null,
            ],
        ]);
    }

    public function store(StoreTeachingEntryAreaRequest $request): JsonResponse
    {
        $user = $this->authorizedUser();
        $area = TeachingEntryArea::query()->create([
            'school_id' => $user->school_id,
            'schoolyear_id' => $user->schoolyear_id,
            'user_id' => $user->id,
            'name' => $request->validated('name'),
        ]);
        $area->setAttribute('entry_definitions_count', 0);
        $gradingPart = $area->createInitialGradingPart();

        return (new TeachingEntryAreaResource($area))
            ->additional([
                'grading_part' => (new TeachingEntryGradingPartResource($gradingPart))->resolve(),
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateTeachingEntryAreaRequest $request, TeachingEntryArea $entryArea): TeachingEntryAreaResource
    {
        $user = $this->authorizedUser();
        $this->ensureAreaBelongsToUser($entryArea, $user);
        if ($request->has('partial_note_group')) {
            $this->savePartialNoteGroup($entryArea, $user, $request->validated('partial_note_group'));

            return new TeachingEntryAreaResource($entryArea->refresh()->loadCount('entryDefinitions'));
        }
        if ($request->has('partial_note_weights')) {
            $this->savePartialNoteWeights($entryArea, $user, $request->validated('partial_note_weights'));

            return new TeachingEntryAreaResource($entryArea->refresh()->loadCount('entryDefinitions'));
        }

        $createdParts = [];
        $createdEntryIds = [];
        DB::transaction(function () use ($request, $entryArea, $user, &$createdParts, &$createdEntryIds): void {
            $area = TeachingEntryArea::query()->whereKey($entryArea->id)->lockForUpdate()->firstOrFail();
            $payload = $request->validated();
            $affectedContexts = [];
            if (array_key_exists('grading_level_weights', $payload) && (array_key_exists('grading_part_groups', $payload) || array_key_exists('grading_group_weights', $payload))) {
                throw ValidationException::withMessages(['grading_level_weights' => 'Die Gewichtungsebenen bitte getrennt speichern.']);
            }
            if (array_key_exists('grading_part_groups', $payload)) {
                abort_unless(Schema::hasColumn('teaching_entry_areas', 'grading_part_groups'), 409, 'Die Gruppenverwaltung ist noch nicht eingerichtet.');
                $parts = $area->gradingParts()->where('user_id', $area->user_id)
                    ->where('school_id', $area->school_id)->where('schoolyear_id', $area->schoolyear_id)
                    ->lockForUpdate()->get();
                $previousMemberships = $parts->pluck('grading_group_id', 'id')->all();
                $previousAdjustmentParts = $parts->map(fn (TeachingEntryGradingPart $part): array => [
                    'id' => (int) $part->id,
                    'grading_group_id' => $part->grading_group_id,
                    'points_assessment_mode' => $part->points_assessment_mode,
                ])->values()->all();
                $beforeTypes = null;
                $createdPartIds = [];

                if (collect($payload['grading_part_groups'])->contains(fn (array $group): bool => ($group['direct_entry_definition_ids'] ?? []) !== [])) {
                    $beforeTypes = TeachingGradingGroupTypes::snapshot($area);
                    $allDraftIds = [];
                    foreach ($payload['grading_part_groups'] as $group) {
                        foreach ($group['direct_entry_definition_ids'] ?? [] as $entryId) {
                            $allDraftIds[] = (int) $entryId;
                        }
                    }
                    if (count(array_unique($allDraftIds)) !== count($allDraftIds)) {
                        throw ValidationException::withMessages(['grading_part_groups' => 'Jede ausgewählte Leistungsart darf nur einmal aufgenommen werden.']);
                    }
                    $draftEntries = TeachingEntryDefinition::query()
                        ->whereIn('id', $allDraftIds)
                        ->where('user_id', $area->user_id)
                        ->where('school_id', $area->school_id)
                        ->where('schoolyear_id', $area->schoolyear_id)
                        ->where('teaching_entry_area_id', $area->id)
                        ->where('category', 'Benotung')
                        ->whereNull('teaching_entry_grading_part_id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');
                    if ($draftEntries->count() !== count($allDraftIds)) {
                        throw ValidationException::withMessages(['grading_part_groups' => 'Nur aktuell unzugeordnete Leistungsarten aus der Benotung dieses Bereichs können aufgenommen werden.']);
                    }

                    foreach ($payload['grading_part_groups'] as $index => $group) {
                        $groupPartIds = array_map(fn (mixed $id): int => (int) $id, $group['part_ids']);
                        foreach ($group['direct_entry_definition_ids'] ?? [] as $entryId) {
                            $entryDefinition = $draftEntries->get((int) $entryId);
                            $gradingPart = TeachingEntryGradingPart::query()->create([
                                'school_id' => $area->school_id,
                                'schoolyear_id' => $area->schoolyear_id,
                                'user_id' => $area->user_id,
                                'teaching_entry_area_id' => $area->id,
                                'grading_group_id' => $group['id'],
                                'name' => TeachingEntryGradingPartController::uniqueDirectPartName($user, $area, $entryDefinition),
                                'allowed_entry_types' => TeachingEntryGradingPart::entryTypeGroup($entryDefinition),
                                'is_direct_grading' => true,
                            ]);
                            $entryDefinition->update(['teaching_entry_grading_part_id' => $gradingPart->id]);
                            $groupPartIds[] = (int) $gradingPart->id;
                            $createdPartIds[(int) $gradingPart->id] = true;
                            $createdParts[] = $gradingPart;
                            $createdEntryIds[] = (int) $entryDefinition->id;
                        }
                        $payload['grading_part_groups'][$index]['part_ids'] = $groupPartIds;
                        if (($group['direct_entry_definition_ids'] ?? []) !== []) {
                            $affectedContexts[] = $group['id'];
                        }
                    }
                    if ($createdParts !== []) {
                        $payload['exclude_unassigned_from_grade'] = true;
                    }
                }

                $assignments = [];
                foreach ($payload['grading_part_groups'] as $group) {
                    $children = collect($group['part_ids'])->map(fn (mixed $id): string => 'part:'.(int) $id)
                        ->merge(collect($payload['grading_part_groups'])->filter(fn (array $item): bool => ($item['parent_group_id'] ?? null) === $group['id'])->pluck('id')->map(fn (string $id): string => 'group:'.$id))->sort()->values()->all();
                    if (count($children) < 2) {
                        $saved = collect($area->grading_part_groups ?? [])->firstWhere('id', $group['id']);
                        $previous = $parts->where('grading_group_id', $group['id'])->pluck('id')->map(fn (int $id): string => 'part:'.$id)
                            ->merge(collect($area->grading_part_groups ?? [])->filter(fn (array $item): bool => ($item['parent_group_id'] ?? null) === $group['id'])->pluck('id')->map(fn (string $id): string => 'group:'.$id))->sort()->values()->all();
                        if ($saved === null || $previous !== $children) {
                            throw ValidationException::withMessages(['grading_part_groups' => 'Eine Gruppe braucht mindestens zwei direkte Bausteine.']);
                        }
                    }
                    foreach ($group['part_ids'] as $partId) {
                        if ((! $parts->contains('id', $partId) && ! isset($createdPartIds[(int) $partId])) || array_key_exists($partId, $assignments)) {
                            throw ValidationException::withMessages(['grading_part_groups' => 'Jeder Benotungsteil muss zu diesem Bereich gehören und darf nur einer Gruppe zugeordnet sein.']);
                        }
                        $assignments[$partId] = $group['id'];
                    }
                }
                TeachingGradingAdjustmentStructure::assertChange(
                    $area,
                    'grading_part_groups',
                    $payload['grading_part_groups'],
                    previousParts: $createdParts !== [] ? $previousAdjustmentParts : null,
                );
                TeachingGradingGroupTypes::assertChange($area, 'grading_part_groups', groups: $payload['grading_part_groups'], before: $beforeTypes);
                foreach ($previousMemberships as $partId => $previousParent) {
                    if ($previousParent !== ($assignments[$partId] ?? null)) {
                        $affectedContexts[] = $previousParent ?? 'root';
                        $affectedContexts[] = $assignments[$partId] ?? 'root';
                    }
                }
                foreach ($payload['grading_part_groups'] as $group) {
                    $previous = collect($area->grading_part_groups ?? [])->firstWhere('id', $group['id']);
                    if ($previous === null || ($previous['parent_group_id'] ?? null) !== ($group['parent_group_id'] ?? null) || $previous['name'] !== $group['name']) {
                        $affectedContexts[] = $previous['parent_group_id'] ?? 'root';
                        $affectedContexts[] = $group['parent_group_id'] ?? 'root';
                        $affectedContexts[] = $group['id'];
                    }
                }
                foreach ($area->grading_part_groups ?? [] as $previous) {
                    if (! collect($payload['grading_part_groups'])->contains('id', $previous['id'])) {
                        $affectedContexts[] = $previous['parent_group_id'] ?? 'root';
                    }
                }
                foreach ($parts as $part) {
                    $part->update(['grading_group_id' => $assignments[$part->id] ?? null]);
                }
                $newGroups = $payload['grading_part_groups'];
                $payload['grading_part_groups'] = array_map(function (array $group) use ($area, $previousMemberships, $newGroups): array {
                    $saved = collect($area->grading_part_groups ?? [])->firstWhere('id', $group['id']);
                    $stored = ['id' => $group['id'], 'name' => trim($group['name'])];
                    if (isset($group['parent_group_id'])) {
                        $stored['parent_group_id'] = $group['parent_group_id'];
                    }
                    $oldIds = collect($previousMemberships)->filter(fn (?string $id): bool => $id === $group['id'])->keys()->sort()->values()->all();
                    $newIds = collect($group['part_ids'])->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
                    $oldChildren = collect($area->grading_part_groups ?? [])->filter(fn (array $item): bool => ($item['parent_group_id'] ?? null) === $group['id'])->pluck('id')->sort()->values()->all();
                    $newChildren = collect($newGroups)->filter(fn (array $item): bool => ($item['parent_group_id'] ?? null) === $group['id'])->pluck('id')->sort()->values()->all();
                    if (isset($saved['weights']) && $oldIds === $newIds && $oldChildren === $newChildren) {
                        $stored['weights'] = $saved['weights'];
                    }
                    if (array_key_exists('calculation_type', $group)) {
                        $stored['calculation_type'] = $group['calculation_type'];
                    } elseif (isset($saved['calculation_type'])) {
                        $stored['calculation_type'] = $saved['calculation_type'];
                    }
                    if (array_key_exists('preset_pass_threshold', $group)) {
                        $stored['preset_pass_threshold'] = $group['preset_pass_threshold'];
                    } elseif (isset($saved['preset_pass_threshold'])) {
                        $stored['preset_pass_threshold'] = $saved['preset_pass_threshold'];
                    }
                    if (array_key_exists('custom_grade_thresholds', $group)) {
                        $thresholds = $group['custom_grade_thresholds'];
                        $stored['custom_grade_thresholds'] = [
                            '1' => (float) $thresholds['1'],
                            '2' => (float) $thresholds['2'],
                            '3' => (float) $thresholds['3'],
                            '4' => (float) $thresholds['4'],
                        ];
                    } elseif (isset($saved['custom_grade_thresholds'])) {
                        $stored['custom_grade_thresholds'] = $saved['custom_grade_thresholds'];
                    }

                    return $stored;
                }, $payload['grading_part_groups']);
                if (Schema::hasColumn('teaching_entry_areas', 'grading_level_weights')) {
                    $oldLevel = collect($area->grading_part_groups ?? [])->filter(fn (array $group): bool => ! isset($group['parent_group_id']))->pluck('id')->map(fn (string $id): string => 'group:'.$id)
                        ->merge(collect($previousMemberships)->filter(fn (?string $id): bool => $id === null)->keys()->map(fn (int $id): string => 'part:'.$id))->sort()->values()->all();
                    $newLevel = collect($payload['grading_part_groups'])->filter(fn (array $group): bool => ! isset($group['parent_group_id']))->pluck('id')->map(fn (string $id): string => 'group:'.$id)
                        ->merge($parts->filter(fn ($part): bool => ! isset($assignments[$part->id]))->pluck('id')->map(fn (int $id): string => 'part:'.$id))->sort()->values()->all();
                    if ($oldLevel !== $newLevel) {
                        $payload['grading_level_weights'] = null;
                    }
                }
            }
            if (array_key_exists('grading_group_weights', $payload)) {
                if (array_key_exists('grading_part_groups', $payload)) {
                    throw ValidationException::withMessages(['grading_group_weights' => 'Gruppen und Gewichtungen bitte getrennt speichern.']);
                }
                $configuration = $payload['grading_group_weights'];
                $groups = $area->grading_part_groups ?? [];
                $index = array_search($configuration['group_id'], array_column($groups, 'id'), true);
                if ($index === false) {
                    throw ValidationException::withMessages(['grading_group_weights' => 'Die Gruppe gehört nicht zu diesem Bereich.']);
                }
                $memberIds = $area->gradingParts()->where('grading_group_id', $configuration['group_id'])
                    ->where('user_id', $area->user_id)->where('school_id', $area->school_id)->where('schoolyear_id', $area->schoolyear_id)
                    ->lockForUpdate()->pluck('id')->sort()->values()->all();
                $expectedChildren = collect($memberIds)->map(fn (int $id): string => 'part:'.$id)
                    ->merge(collect($groups)->filter(fn (array $group): bool => ($group['parent_group_id'] ?? null) === $configuration['group_id'])->pluck('id')->map(fn (string $id): string => 'group:'.$id))->sort()->values()->all();
                $weights = $configuration['weights'];
                if ($weights !== null) {
                    if (TeachingGradingAdjustmentStructure::hasAdjustment($area, $configuration['group_id'])) {
                        throw ValidationException::withMessages(['grading_group_weights' => 'Diese Ebene verwendet eine Notenanpassung und wird nicht gewichtet.']);
                    }
                    $submittedIds = collect($weights)->map(fn (array $item): string => isset($item['group_id']) ? 'group:'.$item['group_id'] : 'part:'.(int) $item['part_id'])->sort()->values()->all();
                    if ($expectedChildren !== $submittedIds) {
                        throw ValidationException::withMessages(['grading_group_weights' => 'Bitte ausschließlich alle aktuellen Mitglieder dieser Gruppe gewichten.']);
                    }
                    $groups[$index]['weights'] = array_map(fn (array $item): array => [
                        ...(isset($item['group_id']) ? ['grading_group_id' => $item['group_id']] : ['teaching_entry_grading_part_id' => (int) $item['part_id']]), 'weight' => (float) $item['weight'],
                    ], $weights);
                } else {
                    unset($groups[$index]['weights']);
                }
                unset($payload['grading_group_weights']);
                $payload['grading_part_groups'] = $groups;
            }
            if ($request->exists('grading_level_weights')) {
                abort_unless(Schema::hasColumn('teaching_entry_areas', 'grading_level_weights'), 409, 'Die äußere Gewichtung ist noch nicht eingerichtet.');
                $weights = $payload['grading_level_weights'];
                if ($weights !== null) {
                    if (TeachingGradingAdjustmentStructure::hasAdjustment($area)) {
                        throw ValidationException::withMessages(['grading_level_weights' => 'Diese Ebene verwendet eine Notenanpassung und wird nicht gewichtet.']);
                    }
                    $parts = $area->gradingParts()->where('user_id', $area->user_id)->where('school_id', $area->school_id)
                        ->where('schoolyear_id', $area->schoolyear_id)->lockForUpdate()->get();
                    $groupIds = collect($area->grading_part_groups ?? [])->pluck('id')->all();
                    $expected = collect($area->grading_part_groups ?? [])->filter(fn (array $group): bool => ! isset($group['parent_group_id']))->pluck('id')->map(fn (string $id): string => 'group:'.$id)
                        ->merge($parts->filter(fn ($part): bool => ! in_array($part->grading_group_id, $groupIds, true))->pluck('id')->map(fn (int $id): string => 'part:'.$id))->sort()->values()->all();
                    $submitted = collect($weights)->map(fn (array $item): string => isset($item['group_id']) ? 'group:'.$item['group_id'] : 'part:'.(int) $item['part_id'])->sort()->values()->all();
                    if ($expected !== $submitted) {
                        throw ValidationException::withMessages(['grading_level_weights' => 'Bitte ausschließlich alle aktuellen Bausteine dieser äußeren Ebene gewichten.']);
                    }
                    $payload['grading_level_weights'] = array_map(fn (array $item): array => [
                        ...(isset($item['group_id']) ? ['grading_group_id' => $item['group_id']] : ['teaching_entry_grading_part_id' => (int) $item['part_id']]), 'weight' => (float) $item['weight'],
                    ], $weights);
                }
            }
            $area->update($payload);
            TeachingGradingAdjustmentStructure::clearContextWeights($area, $affectedContexts);
        });

        $resource = new TeachingEntryAreaResource($entryArea->refresh()->loadCount('entryDefinitions'));
        if ($createdParts !== []) {
            $resource->additional([
                'grading_parts' => TeachingEntryGradingPartResource::collection(
                    TeachingEntryGradingPart::query()->whereIn('id', collect($createdParts)->pluck('id'))->orderBy('id')->get()
                )->resolve(),
                'entry_definitions' => TeachingEntryDefinitionResource::collection(
                    TeachingEntryDefinition::query()->whereIn('id', $createdEntryIds)->orderBy('id')->get()
                )->resolve(),
            ]);
        }

        return $resource;
    }

    /** @param list<array{id: string, weight: int|float|string}> $weights */
    private function savePartialNoteWeights(TeachingEntryArea $entryArea, User $user, array $weights): void
    {
        abort_unless(Schema::hasColumn('teaching_entry_areas', 'partial_note_drafts'), 409, 'Der Speicher für Teilnoten-Entwürfe ist noch nicht eingerichtet.');

        DB::transaction(function () use ($entryArea, $user, $weights): void {
            $area = TeachingEntryArea::query()->whereKey($entryArea->id)->lockForUpdate()->firstOrFail();
            $this->ensureAreaBelongsToUser($area, $user);
            $drafts = $area->partial_note_drafts ?? [];
            $byId = array_column($weights, 'weight', 'id');
            $expectedIds = collect($drafts)
                ->filter(fn (mixed $draft): bool => is_array($draft) && is_string($draft['id'] ?? null)
                    && in_array($draft['mode'] ?? null, [...SaveTeachingPartialNoteDraftRequest::OWN_GRADE_MODES, TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE], true))
                ->pluck('id')
                ->sort(SORT_STRING)
                ->values()
                ->all();

            $submittedIds = array_keys($byId);
            sort($submittedIds, SORT_STRING);
            if ($expectedIds !== $submittedIds) {
                throw ValidationException::withMessages([
                    'partial_note_weights' => 'Bitte gewichte ausschließlich alle aktuellen eigenen Teilnoten und Gruppennoten dieses Bereichs.',
                ]);
            }

            $area->update(['partial_note_drafts' => array_map(
                fn (mixed $draft): mixed => is_array($draft) && is_string($draft['id'] ?? null) && isset($byId[$draft['id']])
                    ? [...$draft, 'weight' => (float) $byId[$draft['id']]]
                    : $draft,
                $drafts,
            )]);
        });
    }

    /** @param array{id?: string, name?: string, member_ids: list<string>} $configuration */
    private function savePartialNoteGroup(TeachingEntryArea $entryArea, User $user, array $configuration): void
    {
        abort_unless(Schema::hasColumn('teaching_entry_areas', 'partial_note_drafts'), 409, 'Der Speicher für Teilnoten-Entwürfe ist noch nicht eingerichtet.');

        DB::transaction(function () use ($entryArea, $user, $configuration): void {
            $area = TeachingEntryArea::query()->whereKey($entryArea->id)->lockForUpdate()->firstOrFail();
            $this->ensureAreaBelongsToUser($area, $user);
            $drafts = $area->partial_note_drafts ?? [];
            $groupId = $configuration['id'] ?? null;
            $groupIndex = $groupId === null ? null : array_find_key(
                $drafts,
                fn (mixed $draft): bool => is_array($draft) && ($draft['mode'] ?? null) === TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE
                    && ($draft['id'] ?? null) === $groupId,
            );
            abort_if($groupId !== null && $groupIndex === null, 404);

            $memberIds = $configuration['member_ids'];
            if ($memberIds === []) {
                unset($drafts[$groupIndex]);
                $area->update(['partial_note_drafts' => array_values($drafts)]);

                return;
            }

            $ownedDraftIds = collect($drafts)
                ->filter(fn (mixed $draft): bool => is_array($draft)
                    && in_array($draft['mode'] ?? null, SaveTeachingPartialNoteDraftRequest::OWN_GRADE_MODES, true))
                ->pluck('id')
                ->all();
            $occupiedIds = collect($drafts)
                ->filter(fn (mixed $draft): bool => is_array($draft) && ($draft['mode'] ?? null) === TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE
                    && ($draft['id'] ?? null) !== $groupId)
                ->flatMap(fn (array $draft): array => (array) ($draft['member_ids'] ?? []))
                ->all();
            if (count($memberIds) < 2 || array_diff($memberIds, $ownedDraftIds) !== [] || array_intersect($memberIds, $occupiedIds) !== []) {
                throw ValidationException::withMessages([
                    'partial_note_group.member_ids' => 'Wähle mindestens zwei eigene Teilnoten aus diesem Bereich, die keiner anderen Gruppe angehören.',
                ]);
            }
            if ($groupIndex === null && count($drafts) >= self::MAX_PARTIAL_NOTE_DRAFTS) {
                throw ValidationException::withMessages([
                    'partial_note_group' => 'In diesem Bereich können höchstens 100 Teilnoten und Gruppennoten gespeichert werden.',
                ]);
            }

            $group = [
                'id' => $groupId ?? (string) Str::uuid(),
                'name' => $configuration['name'],
                'entry_definition_ids' => [],
                'mode' => TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE,
                'member_ids' => $memberIds,
                'weight' => $groupIndex !== null ? ($drafts[$groupIndex]['weight'] ?? 1) : 1,
            ];
            if ($groupIndex === null) {
                $drafts[] = $group;
            } else {
                $drafts[$groupIndex] = $group;
            }
            $area->update(['partial_note_drafts' => array_values($drafts)]);
        });
    }

    public function savePartialNoteDraft(SaveTeachingPartialNoteDraftRequest $request, TeachingEntryArea $entryArea): TeachingEntryAreaResource
    {
        $user = $this->authorizedUser();
        $this->ensureAreaBelongsToUser($entryArea, $user);
        abort_unless(Schema::hasColumn('teaching_entry_areas', 'partial_note_drafts'), 409, 'Der Speicher für Teilnoten-Entwürfe ist noch nicht eingerichtet.');

        $payload = $request->safe()->only([
            'id', 'name', 'entry_definition_ids', 'mode', 'thresholds',
            'target_partial_note_id', 'adjustment_method', 'adjustment_percent',
        ]);

        DB::transaction(function () use ($entryArea, $user, $payload): void {
            $area = TeachingEntryArea::query()->whereKey($entryArea->id)->lockForUpdate()->firstOrFail();
            $this->ensureAreaBelongsToUser($area, $user);

            $drafts = collect(is_array($area->partial_note_drafts) ? $area->partial_note_drafts : [])
                ->filter(fn (mixed $draft): bool => is_array($draft) && isset($draft['id']))
                ->values()
                ->all();

            $submittedIds = collect($payload['entry_definition_ids'])
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort(SORT_NUMERIC)
                ->values()
                ->all();

            $name = trim((string) $payload['name']);
            $mode = (string) $payload['mode'];
            $expectedEntryTypeGroup = $this->partialNoteEntryTypeGroup($mode);
            $thresholds = in_array($mode, SaveTeachingPartialNoteDraftRequest::THRESHOLD_MODES, true)
                ? array_map(fn (mixed $value): int|float => $mode === 'sign_grade' ? (int) $value : (float) $value, $payload['thresholds'])
                : null;

            $draftId = isset($payload['id']) && is_string($payload['id']) && $payload['id'] !== '' ? $payload['id'] : null;
            $targetIndex = null;
            if ($draftId !== null) {
                foreach ($drafts as $index => $draft) {
                    if (($draft['id'] ?? null) === $draftId) {
                        $targetIndex = $index;
                        break;
                    }
                }
                if ($targetIndex === null) {
                    abort(404);
                }
            } else {
                foreach ($drafts as $index => $draft) {
                    $existingIds = collect($draft['entry_definition_ids'] ?? [])
                        ->map(fn (mixed $id): int => (int) $id)
                        ->sort(SORT_NUMERIC)
                        ->values()
                        ->all();
                    if ($existingIds === $submittedIds) {
                        $targetIndex = $index;
                        break;
                    }
                }
            }

            if ($targetIndex !== null) {
                $existingDraftTypeGroup = $this->partialNoteEntryTypeGroup($drafts[$targetIndex]['mode'] ?? '');
                if ($existingDraftTypeGroup !== $expectedEntryTypeGroup) {
                    throw ValidationException::withMessages([
                        'entry_definition_ids' => 'Der Leistungsartentyp eines bestehenden Teilnoten-Entwurfs kann nicht geändert werden.',
                    ]);
                }
            }

            $storedIds = $targetIndex !== null
                ? collect($drafts[$targetIndex]['entry_definition_ids'] ?? [])
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all()
                : [];
            $newIds = array_values(array_diff($submittedIds, $storedIds));

            $entries = TeachingEntryDefinition::query()
                ->whereIn('id', $submittedIds)
                ->where('user_id', $area->user_id)
                ->where('school_id', $area->school_id)
                ->where('schoolyear_id', $area->schoolyear_id)
                ->where('teaching_entry_area_id', $area->id)
                ->where('category', 'Benotung')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($entries->count() !== count($submittedIds)
                || ! $entries->every(fn (TeachingEntryDefinition $entry): bool => $mode === 'direct_grade'
                    ? TeachingEntryGradingPart::isStandardGradeType($entry)
                    : TeachingEntryGradingPart::entryTypeGroup($entry) === $expectedEntryTypeGroup)) {
                throw ValidationException::withMessages([
                    'entry_definition_ids' => match ($expectedEntryTypeGroup) {
                        'signs' => 'Nur Plus-/Minus-Leistungsarten der Benotung aus diesem Bereich können für diesen Modus verwendet werden.',
                        'grades' => 'Wähle eine Leistungsart mit Standardnoten von 1 bis 5 aus diesem Bereich.',
                        default => 'Nur Punkte-Leistungsarten der Benotung aus diesem Bereich können verwendet werden.',
                    },
                ]);
            }

            if ($newIds !== []) {
                $areaPartIds = TeachingEntryGradingPart::query()
                    ->where('teaching_entry_area_id', $area->id)
                    ->where('user_id', $area->user_id)
                    ->where('school_id', $area->school_id)
                    ->where('schoolyear_id', $area->schoolyear_id)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                foreach ($newIds as $entryId) {
                    $partId = $entries->get($entryId)?->teaching_entry_grading_part_id;
                    if ($partId !== null && in_array((int) $partId, $areaPartIds, true)) {
                        throw ValidationException::withMessages([
                            'entry_definition_ids' => $expectedEntryTypeGroup === 'signs'
                                ? 'Nur keinem Benotungsteil dieses Bereichs zugeordnete Plus-/Minus-Typen können aufgenommen werden.'
                                : 'Nur keinem Benotungsteil dieses Bereichs zugeordnete Punktetypen können aufgenommen werden.',
                        ]);
                    }
                }
            }

            foreach ($drafts as $index => $existingDraft) {
                if ($index === $targetIndex) {
                    continue;
                }
                $otherIds = collect($existingDraft['entry_definition_ids'] ?? [])
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();
                if (array_intersect($otherIds, $submittedIds) !== []) {
                    throw ValidationException::withMessages([
                        'entry_definition_ids' => 'Mindestens eine ausgewählte Leistungsart gehört bereits zu einem anderen Teilnoten-Entwurf.',
                    ]);
                }
            }

            if ($targetIndex === null && count($drafts) >= self::MAX_PARTIAL_NOTE_DRAFTS) {
                throw ValidationException::withMessages([
                    'partial_note_drafts' => 'Es können höchstens '.self::MAX_PARTIAL_NOTE_DRAFTS.' Teilnoten-Entwürfe je Bereich gespeichert werden.',
                ]);
            }

            if ($mode === 'custom_points') {
                $maximumSum = 0.0;
                $hasCompleteMaximum = true;
                foreach ($submittedIds as $entryId) {
                    $maximum = $entries->get($entryId)?->maximum_points;
                    if ($maximum === null || ! is_finite((float) $maximum) || (float) $maximum <= 0) {
                        $hasCompleteMaximum = false;
                        break;
                    }
                    $maximumSum += (float) $maximum;
                }
                if ($hasCompleteMaximum) {
                    $maximumSum = (float) sprintf('%.15g', $maximumSum);
                    foreach ($thresholds ?? [] as $threshold) {
                        if ($threshold > $maximumSum) {
                            throw ValidationException::withMessages([
                                'thresholds' => 'Die Punkte-Untergrenzen dürfen die maximale Punktzahl der Auswahl nicht überschreiten.',
                            ]);
                        }
                    }
                }
            }

            $editedDraftId = $targetIndex !== null ? (string) $drafts[$targetIndex]['id'] : null;
            $targetPartialNoteId = $payload['target_partial_note_id'] ?? null;
            if ($targetPartialNoteId !== null) {
                $targetDraft = collect($drafts)->first(fn (array $draft): bool => $draft['id'] === $targetPartialNoteId);
                if ($targetPartialNoteId === $editedDraftId || ! in_array($targetDraft['mode'] ?? null, SaveTeachingPartialNoteDraftRequest::OWN_GRADE_MODES, true)) {
                    throw ValidationException::withMessages([
                        'target_partial_note_id' => 'Wähle eine andere Teilnote mit eigener Note aus diesem Bereich.',
                    ]);
                }

                if ($payload['adjustment_method'] === SaveTeachingPartialNoteDraftRequest::EARNED_POINTS_PERCENT
                    && ! in_array($targetDraft['mode'], SaveTeachingPartialNoteDraftRequest::POINT_GRADE_MODES, true)) {
                    throw ValidationException::withMessages([
                        'adjustment_method' => 'Diese Anpassung braucht eine Teilnote mit Punkten als Ziel.',
                    ]);
                }

                if ($editedDraftId !== null && collect($drafts)->contains(
                    fn (array $draft): bool => ($draft['mode'] ?? null) === 'sign_adjust'
                        && ($draft['target_partial_note_id'] ?? null) === $editedDraftId
                )) {
                    throw ValidationException::withMessages([
                        'mode' => 'Diese Teilnote wird bereits von einer anderen Teilnote beeinflusst und muss eine eigene Note bleiben.',
                    ]);
                }
                if ($editedDraftId !== null && collect($drafts)->contains(
                    fn (array $draft): bool => ($draft['mode'] ?? null) === TeachingEntryArea::PARTIAL_NOTE_GROUP_MODE
                        && in_array($editedDraftId, (array) ($draft['member_ids'] ?? []), true)
                )) {
                    throw ValidationException::withMessages([
                        'mode' => 'Diese Teilnote gehört zu einer Gruppennote. Entferne sie zuerst aus der Gruppe.',
                    ]);
                }
            }

            $draft = [
                'id' => $editedDraftId ?? (string) Str::uuid(),
                'name' => $name,
                'entry_definition_ids' => $submittedIds,
                'mode' => $mode,
            ];
            if ($thresholds !== null) {
                $draft['thresholds'] = $thresholds;
            }
            if ($targetPartialNoteId !== null) {
                $draft['target_partial_note_id'] = $targetPartialNoteId;
                $draft['adjustment_method'] = $payload['adjustment_method'];
                $draft['adjustment_percent'] = (float) $payload['adjustment_percent'];
            } elseif ($targetIndex !== null && isset($drafts[$targetIndex]['weight'])) {
                $draft['weight'] = $drafts[$targetIndex]['weight'];
            }

            if ($targetIndex !== null) {
                $drafts[$targetIndex] = $draft;
            } else {
                $drafts[] = $draft;
            }

            $area->update(['partial_note_drafts' => array_values($drafts)]);
        });

        return new TeachingEntryAreaResource($entryArea->refresh()->loadCount('entryDefinitions'));
    }

    private function partialNoteEntryTypeGroup(string $mode): ?string
    {
        return match ($mode) {
            'direct_grade' => 'grades',
            'sign_grade', 'sign_adjust' => 'signs',
            'at_50', 'over_50', 'custom_percent', 'custom_points' => 'points',
            default => null,
        };
    }

    public function destroy(TeachingEntryArea $entryArea): JsonResponse|Response
    {
        $this->ensureAreaBelongsToUser($entryArea, $this->authorizedUser());
        $entryCount = $entryArea->entryDefinitions()->count();

        if ($entryCount > 0) {
            return response()->json([
                'message' => 'Dieser Bereich enthält noch Einträge und kann nicht gelöscht werden.',
                'entry_count' => $entryCount,
            ], 409);
        }

        $courseCount = $entryArea->teachingCourses()->count();

        if ($courseCount > 0) {
            return response()->json([
                'message' => 'Dieser Bereich wird noch als Benotungsschema verwendet und kann nicht gelöscht werden.',
                'course_count' => $courseCount,
            ], 409);
        }

        $entryArea->delete();

        return response()->noContent();
    }

    private function authorizedUser(): User
    {
        if (! $user = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $user->schoolyear_id) {
            abort(409, 'Es ist kein Schuljahr ausgewählt.');
        }

        return $user;
    }

    private function ensureAreaBelongsToUser(TeachingEntryArea $area, User $user): void
    {
        if ($area->user_id !== $user->id
            || $area->school_id !== $user->school_id
            || $area->schoolyear_id !== $user->schoolyear_id) {
            abort(403, 'Sie haben keine Berechtigung');
        }
    }

    /**
     * @return array{
     *     schoolyear: array{id: int, label: string},
     *     area_count: int,
     *     entry_count: int,
     * }|null
     */
    private function previousYearImportOffer(User $user): ?array
    {
        $previousSchoolyear = $this->previousSchoolyearForImport($user->selectedSchoolyear);

        if (! $previousSchoolyear) {
            return null;
        }

        $sourceAreas = TeachingEntryArea::query()
            ->whereBelongsTo($user)
            ->where('school_id', $user->school_id)
            ->where('schoolyear_id', $previousSchoolyear->id)
            ->withCount('entryDefinitions')
            ->get();

        if ($sourceAreas->isEmpty()) {
            return null;
        }

        return [
            'schoolyear' => [
                'id' => (int) $previousSchoolyear->id,
                'label' => (string) ($previousSchoolyear->concerns ?: $previousSchoolyear->name),
            ],
            'area_count' => $sourceAreas->count(),
            'entry_count' => (int) $sourceAreas->sum('entry_definitions_count'),
        ];
    }

    private function previousSchoolyearForImport(?Schoolyear $schoolyear): ?Schoolyear
    {
        if (! $schoolyear) {
            return null;
        }

        $previousConcern = $this->previousSchoolyearConcern($schoolyear->concerns);

        if ($previousConcern === null) {
            return null;
        }

        return Schoolyear::query()
            ->where('school_id', $schoolyear->school_id)
            ->get()
            ->first(fn (Schoolyear $candidate): bool => $this->normalizeSchoolyearConcern($candidate->concerns) === $previousConcern);
    }

    private function previousSchoolyearConcern(?string $value): ?string
    {
        $normalizedValue = $this->normalizeSchoolyearConcern($value);

        if (! preg_match('/^(\d{4})\/(\d{2})$/', $normalizedValue, $matches)) {
            return null;
        }

        $startYear = (int) $matches[1];
        $endYear = (int) substr((string) ($startYear + 1), -2);

        return sprintf('%d/%02d', $startYear - 1, $endYear - 1);
    }

    private function normalizeSchoolyearConcern(?string $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        preg_match('/(\d{4})\/(\d{2}|\d{4})/', $value, $matches);

        if ($matches === []) {
            return '';
        }

        return sprintf('%s/%s', $matches[1], substr($matches[2], -2));
    }
}

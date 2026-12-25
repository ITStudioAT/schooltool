<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Teaching\StoreTeachingEntryGradingPartEntryRequest;
use App\Http\Resources\Admin\Teaching\TeachingEntryDefinitionResource;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use App\Support\TeachingGradingAdjustmentStructure;
use App\Support\TeachingGradingGroupTypes;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeachingEntryGradingPartEntryController extends Controller
{
    public function store(
        StoreTeachingEntryGradingPartEntryRequest $request,
        TeachingEntryGradingPart $entryGradingPart
    ): TeachingEntryDefinitionResource {
        $user = $this->authorizedUser();
        $this->ensureGradingPartBelongsToUser($entryGradingPart, $user);

        return DB::transaction(function () use ($request, $entryGradingPart, $user): TeachingEntryDefinitionResource {
            $area = TeachingEntryArea::query()
                ->whereKey($entryGradingPart->teaching_entry_area_id)
                ->whereBelongsTo($user)
                ->where('school_id', $user->school_id)
                ->where('schoolyear_id', $user->schoolyear_id)
                ->lockForUpdate()
                ->firstOrFail();
            $part = TeachingEntryGradingPart::query()->whereKey($entryGradingPart->id)->lockForUpdate()->firstOrFail();
            $this->ensureGradingPartBelongsToUser($part, $user);

            if ($part->is_direct_grading) {
                throw ValidationException::withMessages([
                    'teaching_entry_definition_id' => 'Direkte Benotungsteile enthalten genau eine fest zugeordnete Leistungsart.',
                ]);
            }

            $entryDefinition = TeachingEntryDefinition::query()
                ->whereKey($request->integer('teaching_entry_definition_id'))
                ->whereBelongsTo($user)
                ->where('school_id', $user->school_id)
                ->where('schoolyear_id', $user->schoolyear_id)
                ->where('teaching_entry_area_id', $part->teaching_entry_area_id)
                ->where('category', 'Benotung')
                ->whereNull('teaching_entry_grading_part_id')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $part->allowsEntry($entryDefinition)) {
                throw ValidationException::withMessages(['teaching_entry_definition_id' => 'Dieser Eintragstyp ist für die gewählten Typengruppen nicht zulässig.']);
            }

            TeachingGradingGroupTypes::assertChange($area, 'teaching_entry_definition_id', entryChange: [
                'id' => (int) $entryDefinition->id,
                'part_id' => (int) $part->id,
                'type' => TeachingEntryGradingPart::entryTypeGroup($entryDefinition),
            ]);

            $entryDefinition->update([
                'teaching_entry_grading_part_id' => $part->id,
            ]);

            return new TeachingEntryDefinitionResource($entryDefinition->refresh());
        });
    }

    public function destroy(
        TeachingEntryGradingPart $entryGradingPart,
        TeachingEntryDefinition $entryDefinition
    ): Response {
        $user = $this->authorizedUser();
        $this->ensureGradingPartBelongsToUser($entryGradingPart, $user);
        $this->ensureEntryBelongsToUser($entryDefinition, $user);

        return DB::transaction(function () use ($entryGradingPart, $entryDefinition, $user): Response {
            $area = TeachingEntryArea::query()
                ->whereKey($entryGradingPart->teaching_entry_area_id)
                ->whereBelongsTo($user)
                ->where('school_id', $user->school_id)
                ->where('schoolyear_id', $user->schoolyear_id)
                ->lockForUpdate()
                ->firstOrFail();
            $part = TeachingEntryGradingPart::query()->whereKey($entryGradingPart->id)->lockForUpdate()->firstOrFail();
            $entry = TeachingEntryDefinition::query()->whereKey($entryDefinition->id)->lockForUpdate()->firstOrFail();

            $this->ensureGradingPartBelongsToUser($part, $user);
            $this->ensureEntryBelongsToUser($entry, $user);

            if ($entry->teaching_entry_grading_part_id !== $part->id) {
                abort(404);
            }

            $entry->update(['teaching_entry_grading_part_id' => null]);

            if ($part->is_direct_grading && ! $part->entryDefinitions()->exists()) {
                $changes = [];
                $groups = $area->grading_part_groups ?? [];
                foreach ($groups as $index => $group) {
                    if (collect($group['weights'] ?? [])->contains('teaching_entry_grading_part_id', $part->id)) {
                        unset($groups[$index]['weights']);
                        $changes['grading_part_groups'] = $groups;
                    }
                }
                if (collect($area->grading_level_weights ?? [])->contains('teaching_entry_grading_part_id', $part->id)) {
                    $remainingWeights = array_values(array_filter(
                        $area->grading_level_weights,
                        fn (array $row): bool => (int) ($row['teaching_entry_grading_part_id'] ?? 0) !== (int) $part->id,
                    ));
                    $changes['grading_level_weights'] = $remainingWeights === [] ? null : $remainingWeights;
                }
                if ($changes !== []) {
                    $area->update($changes);
                }
                $part->delete();
                TeachingGradingAdjustmentStructure::clearContextWeights($area, [$part->grading_group_id ?? 'root']);
            }

            return response()->noContent();
        });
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

    private function ensureGradingPartBelongsToUser(TeachingEntryGradingPart $gradingPart, User $user): void
    {
        if ($gradingPart->user_id !== $user->id
            || $gradingPart->school_id !== $user->school_id
            || $gradingPart->schoolyear_id !== $user->schoolyear_id) {
            abort(403, 'Sie haben keine Berechtigung');
        }
    }

    private function ensureEntryBelongsToUser(TeachingEntryDefinition $entryDefinition, User $user): void
    {
        if ($entryDefinition->user_id !== $user->id
            || $entryDefinition->school_id !== $user->school_id
            || $entryDefinition->schoolyear_id !== $user->schoolyear_id) {
            abort(403, 'Sie haben keine Berechtigung');
        }
    }
}

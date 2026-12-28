<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Teaching\StoreTeachingEntryDefinitionRequest;
use App\Http\Requests\Admin\Teaching\UpdateTeachingEntryDefinitionRequest;
use App\Http\Resources\Admin\Teaching\TeachingEntryDefinitionResource;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use App\Services\Teaching\TeachingEntryDefinitionBinding;
use App\Services\TeachingCourseStudentEntryService;
use App\Support\TeachingGradingGroupTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeachingEntryDefinitionController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $authUser = $this->authorizedUser();

        $entryDefinitions = TeachingEntryDefinition::query()
            ->whereBelongsTo($authUser)
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $authUser->schoolyear_id)
            ->withIsInUse()
            ->orderBy('teaching_entry_area_id')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        return TeachingEntryDefinitionResource::collection($entryDefinitions);
    }

    public function store(StoreTeachingEntryDefinitionRequest $request): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $entryDefinition = TeachingEntryDefinition::query()->create([
            ...$this->entryPayload($request->validated()),
            'school_id' => $authUser->school_id,
            'schoolyear_id' => $authUser->schoolyear_id,
            'user_id' => $authUser->id,
        ]);
        $entryDefinition->setAttribute('is_in_use', $entryDefinition->isInUse());

        return (new TeachingEntryDefinitionResource($entryDefinition))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        UpdateTeachingEntryDefinitionRequest $request,
        TeachingEntryDefinition $entryDefinition
    ): TeachingEntryDefinitionResource {
        $authUser = $this->authorizedUser();

        return DB::transaction(function () use ($request, $entryDefinition, $authUser): TeachingEntryDefinitionResource {
            $area = TeachingEntryArea::query()
                ->whereKey($entryDefinition->teaching_entry_area_id)
                ->whereBelongsTo($authUser)
                ->where('school_id', $authUser->school_id)
                ->where('schoolyear_id', $authUser->schoolyear_id)
                ->lockForUpdate()
                ->firstOrFail();
            $entryDefinition = TeachingEntryDefinition::query()->whereKey($entryDefinition->id)->lockForUpdate()->firstOrFail();
            $this->ensureEntryBelongsToUser($entryDefinition, $authUser);

            $payload = $this->entryPayload($request->validated(), $entryDefinition);
            if (! in_array($entryDefinition->grading_part_other_assessment_mode, TeachingEntryDefinition::allowedOtherAssessmentModes($payload['properties_mode']), true)) {
                $payload['grading_part_other_assessment_mode'] = null;
            }
            if ($entryDefinition->gradingPart && ! $entryDefinition->gradingPart->allowsEntry(new TeachingEntryDefinition($payload))) {
                throw ValidationException::withMessages(['properties_mode' => 'Dieser Eintragstyp ist für den zugeordneten Benotungsteil nicht zulässig. Bitte zuerst die Zuordnung entfernen.']);
            }
            if ($payload['properties_mode'] !== 'points'
                || collect($entryDefinition->points_grade_thresholds ?? [])->contains(fn (mixed $threshold): bool => $threshold > $payload['maximum_points'])) {
                $payload['points_grade_thresholds'] = null;
            }
            if (! (new TeachingEntryDefinition($payload))->supportsFreeGrading()) {
                $payload['free_grading_mode'] = null;
                $payload['free_deficit_grade_thresholds'] = null;
                $payload['free_points_grade_thresholds'] = null;
            }
            if ($payload['properties_mode'] !== 'plus') {
                $payload['allows_maximum_plus'] = false;
                $payload['sum_plus_evaluations'] = false;
                $payload['maximum_plus_grading_mode'] = null;
                $payload['maximum_plus_grade_thresholds'] = null;
            }
            $hasFreeProperties = $payload['has_properties'] && $payload['properties_mode'] === 'free';
            $propertyPattern = $payload['has_properties'] ? TeachingCourseStudentEntryService::propertyPattern($payload['properties_mode']) : null;
            $specialProperties = TeachingEntryDefinition::SpecialProperties;
            if (! $payload['has_properties']) {
                $payload['calculation_mode'] = 'individual';
            }

            $hasConfiguredSignScale = $payload['has_properties'] && $payload['properties_mode'] === 'plus_minus'
                && in_array('+', $payload['fixed_properties'], true)
                && in_array('-', $payload['fixed_properties'], true);

            $payload['property_evaluations'] = collect($payload['property_evaluations'] ?? $entryDefinition->property_evaluations ?? [])
                ->filter(fn (array $evaluation): bool => ($payload['has_properties'] && in_array($evaluation['property'], $specialProperties, true)) || $hasFreeProperties || ($hasConfiguredSignScale && in_array($evaluation['property'], $payload['fixed_properties'], true)) || ($propertyPattern !== null
                    ? preg_match($propertyPattern, $evaluation['property']) === 1
                    : in_array($evaluation['property'], $payload['fixed_properties'], true)))
                ->values()
                ->all();

            if ($entryDefinition->teaching_entry_grading_part_id !== null
                && ($payload['category'] !== 'Benotung'
                    || $payload['teaching_entry_area_id'] !== $entryDefinition->teaching_entry_area_id)) {
                $payload['teaching_entry_grading_part_id'] = null;
            }

            $this->ensureSignScalePreservesRecordedValues($entryDefinition, $payload);

            $scopeChanged = (int) $payload['teaching_entry_area_id'] !== (int) $entryDefinition->teaching_entry_area_id
                || $payload['category'] !== $entryDefinition->category;

            $nextPartId = array_key_exists('teaching_entry_grading_part_id', $payload)
                ? $payload['teaching_entry_grading_part_id']
                : $entryDefinition->teaching_entry_grading_part_id;
            TeachingGradingGroupTypes::assertChange($area, 'properties_mode', entryChange: [
                'id' => (int) $entryDefinition->id,
                'part_id' => $nextPartId !== null ? (int) $nextPartId : null,
                'type' => $payload['category'] === 'Benotung'
                    ? TeachingEntryGradingPart::entryTypeGroup(new TeachingEntryDefinition($payload))
                    : null,
            ]);

            $previousCode = $entryDefinition->short_name;
            if ($scopeChanged) {
                TeachingEntryDefinitionBinding::detach($entryDefinition);
            }
            $entryDefinition->update($payload);
            if ($scopeChanged) {
                TeachingEntryDefinitionBinding::retag($entryDefinition, $entryDefinition->short_name);
            } elseif ($entryDefinition->short_name !== $previousCode) {
                TeachingEntryDefinitionBinding::retag($entryDefinition, $previousCode);
            }
            $entryDefinition->refresh();
            $entryDefinition->setAttribute('is_in_use', $entryDefinition->isInUse());

            return new TeachingEntryDefinitionResource($entryDefinition);
        });
    }

    public function destroy(TeachingEntryDefinition $entryDefinition): JsonResponse|Response
    {
        $authUser = $this->authorizedUser();
        $this->ensureEntryBelongsToUser($entryDefinition, $authUser);

        if ($entryDefinition->isInUse()) {
            return response()->json([
                'message' => 'Diese Leistungsart wird in diesem Schuljahr bereits verwendet und kann nicht gelöscht werden.',
            ], 409);
        }

        $entryDefinition->delete();

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{
     *     teaching_entry_area_id: int,
     *     short_name: string,
     *     name: string,
     *     description: ?string,
     *     category: string,
     *     has_properties: bool,
     *     properties_mode: string,
     *     fixed_properties: array<int, string>,
     *     has_notifications: bool,
     *     notification_recipients: array<int, string>,
     *     eduflow_info?: bool,
     *     has_table_marking: bool,
     *     table_marking_color: ?string
     * }
     */
    private function entryPayload(array $validated, ?TeachingEntryDefinition $existing = null): array
    {
        $isGradingEntry = $validated['category'] === 'Benotung';
        $hasProperties = $isGradingEntry && (bool) $validated['has_properties'];
        $propertiesMode = $hasProperties ? $validated['properties_mode'] : 'free';
        $fixedProperties = $hasProperties && in_array($propertiesMode, ['fixed', 'free'], true)
            ? collect($validated['fixed_properties'] ?? [])
                ->map(fn (string $property): string => trim($property))
                ->filter(fn (string $property): bool => $property !== '')
                ->unique()
                ->values()
                ->all()
            : [];
        $propertyEvaluationsPayload = array_key_exists('property_evaluations', $validated)
            ? ['property_evaluations' => $validated['property_evaluations']]
            : [];

        if ($hasProperties && $propertiesMode === 'plus_minus') {
            if (array_key_exists('sign_scale', $validated) && is_array($validated['sign_scale'])) {
                $scale = $this->normalizeSignScale($validated['sign_scale']);
                $fixedProperties = ['+', '-'];
                foreach ($scale as $item) {
                    $fixedProperties[] = $item['property'];
                }
                $fixedProperties = array_values(array_unique($fixedProperties));
                sort($fixedProperties, SORT_STRING);

                $replaceCodes = array_merge(
                    array_column($scale, 'property'),
                    $existing?->signScale() !== null ? array_diff($existing->fixed_properties ?? [], ['+', '-']) : [],
                );
                $propertyEvaluations = [];
                foreach ($existing?->property_evaluations ?? [] as $evaluation) {
                    if (! is_array($evaluation) || ! isset($evaluation['property']) || ! is_string($evaluation['property'])) {
                        continue;
                    }
                    if (in_array($evaluation['property'], $replaceCodes, true)) {
                        continue;
                    }
                    $propertyEvaluations[] = $evaluation;
                }
                foreach ($scale as $item) {
                    $propertyEvaluations[] = ['property' => $item['property'], 'evaluation' => $item['evaluation']];
                }
                $propertyEvaluationsPayload = ['property_evaluations' => $propertyEvaluations];
            } elseif ($existing?->signScale() !== null) {
                $fixedProperties = $existing->fixed_properties ?? ['+', '-'];
                sort($fixedProperties, SORT_STRING);
                $propertyEvaluationsPayload = ['property_evaluations' => $existing->property_evaluations ?? []];
            }
        }
        $shortName = Str::of($validated['short_name'])->trim()->upper()->toString();
        $hasNotifications = ! $isGradingEntry
            && ! TeachingEntryDefinition::sokratesEarlyWarningFor($validated['category'], $shortName)
            && (bool) $validated['has_notifications'];
        $notificationRecipients = $hasNotifications
            ? collect($validated['notification_recipients'] ?? [])
                ->unique()
                ->values()
                ->all()
            : [];
        $hasTableMarking = $isGradingEntry && (bool) $validated['has_table_marking'];
        $tableMarkingColor = $hasTableMarking ? $validated['table_marking_color'] : null;

        return [
            ...$propertyEvaluationsPayload,
            ...(array_key_exists('standard_grade_occurrences', $validated) ? ['standard_grade_occurrences' => TeachingEntryDefinition::normalizeStandardGradeOccurrences($validated['standard_grade_occurrences'])] : []),
            ...(! $isGradingEntry && array_key_exists('enabled_special_properties', $validated) ? ['enabled_special_properties' => $validated['enabled_special_properties']] : []),
            'teaching_entry_area_id' => (int) $validated['teaching_entry_area_id'],
            'short_name' => $shortName,
            'name' => Str::of($validated['name'])->trim()->toString(),
            'description' => $validated['description'] ?? null,
            'category' => $validated['category'],
            'has_properties' => $hasProperties,
            'properties_mode' => $propertiesMode,
            'maximum_points' => $propertiesMode === 'points' ? (float) $validated['maximum_points'] : null,
            'fixed_properties' => $fixedProperties,
            'has_notifications' => $hasNotifications,
            'notification_recipients' => $notificationRecipients,
            ...($isGradingEntry || array_key_exists('eduflow_info', $validated)
                ? ['eduflow_info' => ! $isGradingEntry && (bool) $validated['eduflow_info']]
                : []),
            'has_table_marking' => $hasTableMarking,
            'table_marking_color' => $tableMarkingColor,
        ];
    }

    /** @return list<array{property: string, evaluation: int|float}> */
    private function normalizeSignScale(array $signScale): array
    {
        $normalized = [];
        foreach ($signScale as $item) {
            if (! is_array($item)) {
                continue;
            }
            $value = $item['evaluation'] ?? 0;
            $normalized[] = [
                'property' => trim((string) ($item['property'] ?? '')),
                'evaluation' => is_int($value) || is_float($value) ? $value : $value + 0,
            ];
        }

        return $normalized;
    }

    private function ensureSignScalePreservesRecordedValues(TeachingEntryDefinition $entryDefinition, array $payload): void
    {
        $currentScale = $entryDefinition->signScale();
        $nextScale = (new TeachingEntryDefinition($payload))->signScale();

        if ($currentScale === null && $nextScale === null) {
            return;
        }

        $identityChanged = (int) $payload['teaching_entry_area_id'] !== (int) $entryDefinition->teaching_entry_area_id
            || $payload['category'] !== $entryDefinition->category
            || $payload['properties_mode'] !== $entryDefinition->properties_mode
            || ($payload['short_name'] !== $entryDefinition->short_name && $nextScale !== $currentScale);

        if ($identityChanged) {
            if ($this->hasScopedStudentEntries($entryDefinition) || $this->hasScopedWorkGrades($entryDefinition)) {
                throw ValidationException::withMessages([
                    'sign_scale' => 'Bei bereits vorhandenen Bewertungen kann eine feste Auswahlliste nicht über eine Änderung von Kürzel, Kursbereich oder Modus eingeführt oder entfernt werden.',
                ]);
            }

            return;
        }

        if ($nextScale === null) {
            return;
        }

        $currentValues = [];
        foreach ($currentScale ?? [] as $item) {
            $currentValues[$item['property']] = (float) $item['evaluation'];
        }

        $nextValues = [];
        foreach ($nextScale as $item) {
            $nextValues[$item['property']] = (float) $item['evaluation'];
        }

        $protectedCodes = [];
        foreach ($nextValues as $property => $nextValue) {
            $property = (string) $property;
            if (array_key_exists($property, $currentValues)) {
                if (abs($nextValue - $currentValues[$property]) > 1e-9) {
                    $protectedCodes[] = $property;
                }

                continue;
            }

            $historicalValue = $entryDefinition->historicalSignValue($property);
            if ($historicalValue === null || abs($nextValue - (float) $historicalValue) > 1e-9) {
                $protectedCodes[] = $property;
            }
        }

        foreach ($currentValues as $property => $currentValue) {
            $property = (string) $property;
            if (array_key_exists($property, $nextValues)) {
                continue;
            }

            $historicalValue = $entryDefinition->historicalSignValue($property);
            if ($historicalValue === null || abs($currentValue - (float) $historicalValue) > 1e-9) {
                $protectedCodes[] = $property;
            }
        }

        $protectedCodes = array_values(array_unique($protectedCodes));
        if ($protectedCodes === []) {
            return;
        }

        if ($this->hasScopedStudentEntries($entryDefinition, $protectedCodes) || $this->hasScopedWorkGrades($entryDefinition, $protectedCodes)) {
            throw ValidationException::withMessages([
                'sign_scale' => 'Bereits verwendete Kürzel der festen Auswahlliste können nur dann entfernt oder neu belegt werden, wenn der bisherige oder historische Wert erhalten bleibt.',
            ]);
        }
    }

    /** @param list<string>|null $grades */
    private function hasScopedWorkGrades(TeachingEntryDefinition $entryDefinition, ?array $grades = null): bool
    {
        $scopedCourses = TeachingCourse::query()
            ->select('id')
            ->where('teaching_entry_area_id', $entryDefinition->teaching_entry_area_id)
            ->where('school_id', $entryDefinition->school_id)
            ->where('schoolyear_id', $entryDefinition->schoolyear_id)
            ->where('user_id', $entryDefinition->user_id);

        $works = TeachingCourseWork::query()
            ->select('groups')
            ->where(fn (Builder $query) => $query->where('teaching_entry_definition_id', $entryDefinition->id)
                ->orWhere(fn (Builder $query) => $query->whereNull('teaching_entry_definition_id')->where('type', $entryDefinition->short_name)))
            ->whereIn('teaching_course_id', $scopedCourses)
            ->cursor();

        $matches = fn (mixed $grade): bool => is_string($grade) && ($grades === null
            ? $grade !== ''
            : in_array($grade, $grades, true));

        foreach ($works as $work) {
            foreach (is_array($work->groups) ? $work->groups : [] as $group) {
                if (! is_array($group)) {
                    continue;
                }
                if ($matches($group['grade'] ?? null)) {
                    return true;
                }
                foreach (is_array($group['grades'] ?? null) ? $group['grades'] : [] as $gradeItem) {
                    if (is_array($gradeItem) && $matches($gradeItem['grade'] ?? null)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @param list<string>|null $grades */
    private function hasScopedStudentEntries(TeachingEntryDefinition $entryDefinition, ?array $grades = null): bool
    {
        return $entryDefinition->teachingCourses()
            ->where('teaching_courses.school_id', $entryDefinition->school_id)
            ->where('teaching_courses.schoolyear_id', $entryDefinition->schoolyear_id)
            ->where('teaching_courses.user_id', $entryDefinition->user_id)
            ->whereHas('teachingCourseStudentEntries', fn (Builder $query): Builder => $query
                ->where(fn (Builder $query) => $query->where('teaching_entry_definition_id', $entryDefinition->id)
                    ->orWhere(fn (Builder $query) => $query->whereNull('teaching_entry_definition_id')->where('type', $entryDefinition->short_name)))
                ->whereNotNull('grade')
                ->when($grades !== null, fn (Builder $query): Builder => $query->whereIn('grade', $grades)))
            ->exists();
    }

    private function authorizedUser(): User
    {
        if (! $authUser = $this->userHasRole(['admin', 'teaching_admin', 'teacher'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $authUser->schoolyear_id) {
            abort(409, 'Es ist kein Schuljahr ausgewählt.');
        }

        return $authUser;
    }

    private function ensureEntryBelongsToUser(TeachingEntryDefinition $entryDefinition, User $user): void
    {
        if (
            $entryDefinition->user_id !== $user->id
            || $entryDefinition->school_id !== $user->school_id
            || $entryDefinition->schoolyear_id !== $user->schoolyear_id
        ) {
            abort(403, 'Sie haben keine Berechtigung');
        }
    }
}

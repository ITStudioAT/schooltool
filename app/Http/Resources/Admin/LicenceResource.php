<?php

namespace App\Http\Resources\Admin;

use App\Models\Licence;
use App\Models\LicenceModule;
use App\Services\AdminNavigationService;
use App\Services\LicenceService;
use App\Services\StudentsTimetablesStudentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LicenceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $service = app(LicenceService::class);
        $licenceModel = $this->pivot?->licence_model ?? $service->editableLicenceConfiguration($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'long_name' => $this->long_name,
            'valid_until' => $this->pivot?->valid_until,
            'price_per_year' => $this->normalizedPricePerYear(),
            'start_day_month' => $this->formattedDayMonth($this->start_day_month),
            'end_day_month' => $this->formattedDayMonth($this->end_day_month),
            'school_licence_id' => $this->pivot?->id,
            'licence_model' => $licenceModel,
            'module_admin_role_names' => $this->whenLoaded(
                'moduleBinding',
                fn (LicenceModule $binding): array => app(AdminNavigationService::class)->dashboardRolesForLicenceModule($binding->module_key),
            ),
            'module_user_access' => $this->whenLoaded(
                'moduleBinding',
                fn (LicenceModule $binding): ?array => $this->moduleUserAccess($binding->module_key),
            ),
            'licence_schema_version' => $this->licence_schema_version,
            'is_selectable' => $this->is_selectable ? true : false,
            'licence_type' => $this->resource->configuredLicenceType(),
            'school_licence_assignable' => $this->whenHas('school_assignments_exists', fn (): bool => $service->isAssignableSchoolLicence($this->resource)),
            'licence_type_display' => $this->whenHas('school_assignments_exists', fn (): ?string => $this->displayedLicenceType($licenceModel)),
            'licence_type_locked' => $this->whenHas('school_assignments_exists', fn (): bool => $this->school_assignments_exists
                || ($this->school_user_licences_exists ?? false)
                || ($this->direct_user_grants_exists ?? false)),
            'has_school_assignments' => $this->whenHas('schools_exists', fn (): bool => $this->schools_exists),
            'schools_count' => $this->whenCounted('schools'),
            'is_in_use' => $this->whenHas('school_assignments_exists', fn (): bool => $this->school_assignments_exists
                || ($this->direct_user_licences_exists ?? false)
                || ($this->module_binding_exists ?? false)),
        ];
    }

    /** @return array{role_names: list<string>, note: ?string}|null */
    private function moduleUserAccess(string $moduleKey): ?array
    {
        return match ($moduleKey) {
            'Anmeldetool' => ['role_names' => ['register_user'], 'note' => null],
            'Lehrertool' => [
                'role_names' => ['student'],
                'note' => 'Elternzugang mit E-Mail-Code',
            ],
            'Restaurant' => [
                'role_names' => ['lunch_user'],
                'note' => 'Speiseplan auch ohne Anmeldung',
            ],
            'StudentsTimetables' => ['role_names' => [StudentsTimetablesStudentService::ROLE_NAME], 'note' => null],
            'ABA', 'Materialientool' => ['role_names' => [], 'note' => 'Kein eigener Nutzerbereich'],
            LicenceModule::PEER_TUTORING => [
                'role_names' => ['student'],
                'note' => 'Gastansicht nur lesend, wenn die Schule sie erlaubt',
            ],
            default => null,
        };
    }

    private function displayedLicenceType(array $licenceModel): ?string
    {
        $type = $this->resource->configuredLicenceType();
        if ($type !== null) {
            return $type;
        }

        $hasSchoolAssignment = $this->school_assignments_exists && ($licenceModel['school_licence_enabled'] ?? true);
        $hasUserAssignment = ($this->direct_user_grants_exists ?? false)
            || ($this->school_user_licences_exists ?? false)
            || ($this->school_assignments_exists && (($licenceModel['user_licence_enabled'] ?? false) || ($licenceModel['admin_licence_enabled'] ?? false)));

        return match (true) {
            $hasSchoolAssignment && $hasUserAssignment => 'mixed',
            $hasSchoolAssignment => Licence::TYPE_SCHOOL,
            $hasUserAssignment => Licence::TYPE_USER,
            default => null,
        };
    }

    protected function normalizedPricePerYear(): int|string|null
    {
        if ($this->price_per_year === null) {
            return null;
        }

        $normalized = trim((string) $this->price_per_year);

        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^[1-9][0-9]*[.,]0+$/', $normalized) === 1) {
            return (int) strtok(str_replace(',', '.', $normalized), '.');
        }

        if (preg_match('/^[1-9][0-9]*$/', $normalized) === 1) {
            return (int) $normalized;
        }

        return $normalized;
    }

    protected function formattedDayMonth(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/', $normalized, $matches) === 1) {
            return sprintf('%s.%s.', $matches[2], $matches[1]);
        }

        return $normalized;
    }
}

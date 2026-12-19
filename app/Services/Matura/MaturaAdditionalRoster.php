<?php

namespace App\Services\Matura;

use App\Models\Import116;
use App\Models\MaturaAdditionalClass;
use App\Models\MaturaAdditionalStudent;
use App\Models\MaturaSession;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourseStudent;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MaturaAdditionalRoster
{
    /** @return Builder<MaturaAdditionalClass> */
    public function classes(int $schoolId, int $schoolyearId): Builder
    {
        return MaturaAdditionalClass::query()->forSchoolyear($schoolId, $schoolyearId);
    }

    /** @return Builder<MaturaAdditionalStudent> */
    public function members(MaturaSession $session, bool $includingArchived = false): Builder
    {
        $classes = $this->classes($session->school_id, $session->schoolyear_id)->withTrashed($includingArchived);

        return MaturaAdditionalStudent::query()->whereIn('matura_additional_class_id', $classes->select('id'));
    }

    /** @return Builder<Import116> */
    public function imports(int $schoolId, int $schoolyearId, ?User $viewer = null): Builder
    {
        $imports = Import116::query()->where('school_id', $schoolId)->where('schoolyear_id', $schoolyearId)->whereNotNull('exists_date');
        if ($viewer === null || MaturaAccessService::hasSchoolRosterAccess($viewer)) {
            return $imports;
        }

        $enrolments = TeachingCourseStudent::query()->whereNull('canceled_at')
            ->whereHas('teachingCourse', fn (Builder $course) => $course->where('user_id', $viewer->id)
                ->where('school_id', $schoolId)->where('schoolyear_id', $schoolyearId));

        return $imports->where(fn (Builder $query) => $query
            ->whereIn('id', (clone $enrolments)->whereNotNull('import116_id')->select('import116_id'))
            ->orWhereIn('user_id', $enrolments->whereNotNull('user_id')->select('user_id')));
    }

    public function addClass(MaturaSession $existing, string $input): void
    {
        $this->edit($existing, function (MaturaSession $session) use ($input): void {
            $name = $this->availableClassName($session, $input);
            $this->classes($session->school_id, $session->schoolyear_id)->create([
                'school_id' => $session->school_id, 'schoolyear_id' => $session->schoolyear_id, 'name' => $name, 'name_key' => Str::lower($name),
            ]);
        });
    }

    public function renameClass(MaturaSession $existing, int $classId, string $observedName, string $input): void
    {
        $this->edit($existing, function (MaturaSession $session) use ($classId, $observedName, $input): void {
            $class = $this->editableClass($session, $classId, $observedName);
            $name = Str::squish($input);
            if ($name === $class->name) {
                return;
            }
            $name = $this->availableClassName($session, $name, $class);
            $previous = array_values(array_diff(array_unique([...($class->previous_names ?? []), $class->name]), [$name]));
            $class->update(['name' => $name, 'name_key' => Str::lower($name), 'previous_names' => $previous]);
        });
    }

    public function archiveClass(MaturaSession $existing, int $classId, string $observedName): void
    {
        $this->edit($existing, fn (MaturaSession $session) => $this->editableClass($session, $classId, $observedName)->delete());
    }

    private function editableClass(MaturaSession $session, int $classId, string $observedName): MaturaAdditionalClass
    {
        $class = $this->classes($session->school_id, $session->schoolyear_id)->withTrashed()->findOrFail($classId);
        abort_if($class->trashed() || $class->name !== $observedName, 409, 'Die Zusatzklasse wurde zwischenzeitlich geändert. Bitte lade die Klassenauswahl erneut.');

        return $class;
    }

    private function availableClassName(MaturaSession $session, string $input, ?MaturaAdditionalClass $current = null): string
    {
        $name = Str::squish($input);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Bitte eine Klassenbezeichnung eingeben.']);
        }
        $key = Str::lower($name);
        $regular = $this->imports($session->school_id, $session->schoolyear_id)->distinct()->pluck('class');
        $selected = collect($session->setupConfiguration()['selected_classes'])->reject(fn (string $item): bool => $item === $current?->name);
        $others = $this->classes($session->school_id, $session->schoolyear_id)->withTrashed()
            ->when($current, fn (Builder $builder) => $builder->whereKeyNot($current->id));
        $previous = (clone $others)->whereNotNull('previous_names')->get(['previous_names'])->pluck('previous_names')->collapse();
        if ((clone $others)->where('name_key', $key)->exists() || $regular->concat($selected)->concat($previous)
            ->filter()->contains(fn (string $item): bool => Str::lower(Str::squish($item)) === $key)) {
            throw ValidationException::withMessages(['name' => 'Diese Klassenbezeichnung ist in diesem Schuljahr bereits vergeben.']);
        }

        return $name;
    }

    /** @return list<array{id: int, first_name: string, last_name: string, class: string}> */
    public function importOptions(MaturaSession $session, string $query, User $viewer): array
    {
        abort_unless($session->canEditSetup(), 409);
        $imports = $this->imports($session->school_id, $session->schoolyear_id, $viewer)
            ->whereNotIn('id', $this->members($session)->whereNotNull('import116_id')->select('import116_id'));
        foreach (explode(' ', Str::squish($query)) as $part) {
            $term = '%'.addcslashes($part, '\\%_').'%';
            $imports->where(fn (Builder $builder) => $builder->whereLike('last_name', $term)->orWhereLike('first_name', $term));
        }

        return $imports->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(20)
            ->get(['id', 'first_name', 'last_name', 'class'])->toArray();
    }

    /** @param array{class_id: int, import116_id?: int, first_name?: string, last_name?: string, sex?: ?string} $data */
    public function saveMember(MaturaSession $existing, array $data, User $viewer, ?int $memberId = null): void
    {
        $this->edit($existing, function (MaturaSession $session) use ($data, $memberId, $viewer): void {
            $targetClass = $this->classes($session->school_id, $session->schoolyear_id)->findOrFail($data['class_id']);
            $member = $memberId === null ? new MaturaAdditionalStudent : $this->members($session)->findOrFail($memberId);

            if (! $member->exists && isset($data['import116_id'])) {
                $source = $this->imports($session->school_id, $session->schoolyear_id, $viewer)->findOrFail($data['import116_id']);
                $member->import116_id = $source->id;
            }
            if ($member->exists && $member->import116_id !== null) {
                $this->imports($session->school_id, $session->schoolyear_id, $viewer)->findOrFail($member->import116_id);
            }
            if ($member->import116_id !== null && $this->members($session)->where('import116_id', $member->import116_id)
                ->when($member->exists, fn (Builder $query) => $query->whereKeyNot($member->id))->exists()) {
                throw ValidationException::withMessages(['import116_id' => 'Diese Person ist bereits einer Zusatzklasse zugeordnet.']);
            }
            if ($member->import116_id === null) {
                if (! isset($data['first_name'], $data['last_name'])) {
                    throw ValidationException::withMessages(['first_name' => 'Bitte Vorname und Nachname eingeben.']);
                }
                $member->first_name = Str::squish($data['first_name']);
                $member->last_name = Str::squish($data['last_name']);
                if ($member->first_name === '' || $member->last_name === '') {
                    throw ValidationException::withMessages(['first_name' => 'Bitte Vorname und Nachname eingeben.']);
                }
                if (array_key_exists('sex', $data)) {
                    $member->sex = $data['sex'];
                }
            } elseif (isset($data['first_name']) || isset($data['last_name'])) {
                throw ValidationException::withMessages(['first_name' => 'Namen aus dem Schülerimport bleiben bei der Zuordnung unverändert.']);
            } elseif (array_key_exists('sex', $data)) {
                throw ValidationException::withMessages(['sex' => 'Bei importierten Schülern gilt das Geschlecht aus dem Schülerimport.']);
            }
            $member->matura_additional_class_id = $targetClass->id;
            $member->save();
        });
    }

    public function removeMember(MaturaSession $existing, int $memberId, User $viewer): void
    {
        $this->edit($existing, function (MaturaSession $session) use ($memberId, $viewer): void {
            $member = $this->members($session)->findOrFail($memberId);
            if ($member->import116_id !== null) {
                $this->imports($session->school_id, $session->schoolyear_id, $viewer)->findOrFail($member->import116_id);
            }
            $member->delete();
        });
    }

    private function edit(MaturaSession $existing, Closure $change): void
    {
        DB::transaction(function () use ($existing, $change): void {
            School::query()->lockForUpdate()->findOrFail($existing->school_id);
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            abort_unless($session->canEditSetup(), 409, 'Diese Matura ist bereits schreibgeschützt.');
            Schoolyear::query()->where('school_id', $session->school_id)->lockForUpdate()->findOrFail($session->schoolyear_id);
            $change($session);
        }, 3);
    }
}

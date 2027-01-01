<?php

namespace App\Services;

use App\Models\Import116;
use App\Models\Schoolyear;
use App\Models\TeachingClassHead;
use App\Models\TeachingCourse;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lab404\Impersonate\Services\ImpersonateManager;

class WebUntisClassAdministration
{
    public function __construct(private ImpersonateManager $impersonation) {}

    public function isClassHead(User $user): bool
    {
        return $this->canSeeSchoolData($user) && $this->headAssignments($user)->exists();
    }

    /** @return list<string> */
    public function headClasses(User $user): array
    {
        abort_unless($this->canSeeSchoolData($user), 403);
        $classes = $this->classNames($this->headAssignments($user)->pluck('class_name'));
        abort_if($classes === [], 403);

        return $classes;
    }

    /** @return list<string> */
    public function teachingClasses(User $user): array
    {
        $courses = TeachingCourse::query()->where($this->schoolScope($user))
            ->where('user_id', $user->id)->get(['classes']);

        return $this->classNames($courses->flatMap(fn (TeachingCourse $course): array => $course->classes ?? []));
    }

    /** @return array{school_id: int, schoolyear_id: int} */
    public function schoolScope(User $user): array
    {
        return ['school_id' => (int) $user->school_id, 'schoolyear_id' => (int) $user->schoolyear_id];
    }

    public function schoolyear(User $user, bool $lock = false): Schoolyear
    {
        return Schoolyear::query()->where('school_id', $user->school_id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->findOrFail($user->schoolyear_id);
    }

    public function schoolUrl(User $user): ?string
    {
        $school = mb_strtolower(trim((string) $user->selectedSchool?->short_name));
        $url = config('services.webuntis.schools', [])[$school] ?? null;

        return is_string($url) ? $url : null;
    }

    /** @return Builder<Import116> */
    public function roster(User $user): Builder
    {
        return Import116::query()->where($this->schoolScope($user))->whereNotNull('exists_date');
    }

    /** @return Builder<TeachingClassHead> */
    private function headAssignments(User $user): Builder
    {
        return TeachingClassHead::query()->where($this->schoolScope($user))->where('user_id', $user->id);
    }

    /** @return list<string> */
    private function classNames(Collection $values): array
    {
        return $values->filter(fn (mixed $name): bool => is_string($name) && trim($name) !== '')
            ->map(fn (string $name): string => trim($name))->uniqueStrict()->sort()->values()->all();
    }

    private function canSeeSchoolData(User $user): bool
    {
        return $user->id && $user->school_id && $user->schoolyear_id
            && ! $user->isExplicitlyInactive() && ! $this->impersonation->isImpersonating();
    }
}

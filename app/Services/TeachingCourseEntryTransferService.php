<?php

namespace App\Services;

use App\Models\TeachingCourse;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeachingCourseEntryTransferService
{
    /** @return array<int, int> */
    public function targetUserIds(Request $request, TeachingCourse $course, ?int $sourceUserId, ?CarbonInterface $sourceDate, bool $earlyWarning = false): array
    {
        $validated = $request->validate([
            'course_date_id' => [$earlyWarning ? 'nullable' : 'required', 'integer'],
            'user_ids' => ['required', 'array', 'min:1', 'max:500'],
            'user_ids.*' => ['required', 'integer', 'distinct', Rule::notIn([$sourceUserId])],
        ]);

        if ($earlyWarning) {
            if (! $sourceDate) {
                throw ValidationException::withMessages(['date' => 'Für diese Frühwarnung fehlt der Stichtag.']);
            }
        } else {
            $courseDate = $course->teachingCourseDates()->lockForUpdate()->find($validated['course_date_id']);
            if (! $courseDate || ! $sourceDate || $courseDate->date?->toDateString() !== $sourceDate->toDateString()
                || array_intersect(['free', 'entfaellt'], $courseDate->status ?? [])) {
                throw ValidationException::withMessages(['course_date_id' => 'Der Eintrag kann nur am selben Unterrichtstermin übertragen werden.']);
            }
        }

        $userIds = array_map('intval', $validated['user_ids']);
        $requiredUserIds = [...$userIds, (int) $sourceUserId];
        $query = $course->teachingCourseStudents()->whereNull('canceled_at');
        if ($earlyWarning) {
            $activity = app(TeachingCourseStudentActivity::class);
            $members = $query->where(fn (Builder $query) => $query->whereIn('user_id', $requiredUserIds)
                ->orWhereHas('import116', fn (Builder $import) => $import->whereIn('user_id', $requiredUserIds)))
                ->with(['user', 'import116.user'])->lockForUpdate()->get()
                ->map(fn ($membership): ?int => $activity->resolve($membership, $course)?->id)
                ->filter()->all();
        } else {
            $members = $query->whereIn('user_id', $requiredUserIds)
                ->whereHas('user', fn (Builder $query): Builder => $query->where('school_id', $course->school_id))
                ->lockForUpdate()
                ->pluck('user_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        if (array_diff($requiredUserIds, $members)) {
            throw ValidationException::withMessages(['user_ids' => 'Bitte nur aktive Schülerinnen und Schüler dieses Kurses auswählen.']);
        }

        return $userIds;
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MaturaLessonTime;
use App\Models\School;
use App\Models\User;
use App\Services\Matura\MaturaAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MaturaLessonTimeController extends Controller
{
    public function __construct(private MaturaAccessService $access) {}

    public function index(Request $request): JsonResponse
    {
        $planner = $this->access->planner($request);
        $this->ensureAvailable();

        return $this->schedule($planner);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $lessonTime): JsonResponse
    {
        return $this->save($request, $lessonTime);
    }

    public function saveBatch(Request $request): JsonResponse
    {
        $manager = $this->access->roomCatalogManager($request);
        $this->ensureAvailable();
        $data = $request->validate([
            'times' => ['required', 'array', 'list'],
            'times.*' => ['required', 'array:number,starts_at,ends_at'],
            'times.*.number' => ['required', 'integer', 'between:1,4294967295', 'distinct'],
            'times.*.starts_at' => ['required', 'date_format:H:i'],
            'times.*.ends_at' => ['required', 'date_format:H:i', 'after:times.*.starts_at'],
        ], ['times.*.ends_at.after' => 'Das Ende muss nach dem Beginn liegen.']);

        DB::transaction(function () use ($manager, $data): void {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            MaturaLessonTime::query()->upsert(
                array_map(fn (array $time): array => $time + ['school_id' => $manager->school_id], $data['times']),
                ['school_id', 'number'],
                ['starts_at', 'ends_at'],
            );
        }, 3);

        return $this->schedule($manager);
    }

    private function save(Request $request, ?int $lessonTimeId): JsonResponse
    {
        $manager = $this->access->roomCatalogManager($request);
        $this->ensureAvailable();
        $data = $request->validate([
            'number' => ['required', 'integer', 'between:1,4294967295'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
        ], ['ends_at.after' => 'Das Ende muss nach dem Beginn liegen.']);

        DB::transaction(function () use ($manager, $lessonTimeId, $data): void {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            $times = MaturaLessonTime::query()->where('school_id', $manager->school_id);
            $time = $lessonTimeId === null
                ? new MaturaLessonTime(['school_id' => $manager->school_id])
                : (clone $times)->findOrFail($lessonTimeId);
            if ((clone $times)->where('number', $data['number'])->when($time->exists, fn ($query) => $query->whereKeyNot($time->id))->exists()) {
                throw ValidationException::withMessages(['number' => 'Für diese Stunde ist bereits eine Zeit eingetragen.']);
            }
            $time->fill($data)->save();
        }, 3);

        return $this->schedule($manager, $lessonTimeId === null ? 201 : 200);
    }

    private function schedule(User $user, int $status = 200): JsonResponse
    {
        $times = MaturaLessonTime::query()->where('school_id', $user->school_id)->orderBy('number')
            ->get(['id', 'number', 'starts_at', 'ends_at']);

        return response()->json([
            'times' => $times->map(fn (MaturaLessonTime $time): array => [
                'id' => $time->id,
                'number' => $time->number,
                'starts_at' => substr($time->starts_at, 0, 5),
                'ends_at' => substr($time->ends_at, 0, 5),
            ]),
            'can_manage' => MaturaAccessService::hasSchoolRosterAccess($user),
        ], $status)->header('Cache-Control', 'no-store');
    }

    private function ensureAvailable(): void
    {
        abort_unless(Schema::hasTable('matura_lesson_times'), 503, 'Die Stundenzeiten sind noch nicht verfügbar.');
    }
}

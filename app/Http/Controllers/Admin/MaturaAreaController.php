<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MaturaArea;
use App\Models\MaturaRoomPreset;
use App\Models\MaturaToilet;
use App\Models\School;
use App\Models\User;
use App\Services\Matura\MaturaAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MaturaAreaController extends Controller
{
    public function __construct(private MaturaAccessService $access) {}

    public function index(Request $request): JsonResponse
    {
        $planner = $this->access->planner($request);
        $this->ensureAvailable();

        return $this->catalog($planner);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $area): JsonResponse
    {
        return $this->save($request, $area);
    }

    private function save(Request $request, ?int $areaId): JsonResponse
    {
        $manager = $this->access->roomCatalogManager($request);
        $this->ensureAvailable();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'room_ids' => ['present', 'array', 'list'],
            'room_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'toilets' => ['present', 'array', 'list', 'max:'.MaturaArea::MAX_TOILETS],
            'toilets.*' => ['required', 'array:id,name'],
            'toilets.*.id' => ['sometimes', 'required', 'integer', 'min:1', 'distinct'],
            'toilets.*.name' => ['required_without:toilets.*.id', 'string', 'max:80'],
        ]);

        DB::transaction(function () use ($manager, $areaId, $data): void {
            School::query()->lockForUpdate()->findOrFail($manager->school_id);
            $areas = MaturaArea::query()->where('school_id', $manager->school_id);
            $area = $areaId === null ? new MaturaArea(['school_id' => $manager->school_id]) : (clone $areas)->findOrFail($areaId);
            $name = trim($data['name']);
            if ((clone $areas)->where('name', $name)->when($area->exists, fn ($query) => $query->whereKeyNot($area->id))->exists()) {
                throw ValidationException::withMessages(['name' => 'Ein Bereich mit diesem Namen ist bereits vorhanden.']);
            }

            $roomIds = $data['room_ids'];
            if (MaturaRoomPreset::query()->where('school_id', $manager->school_id)->whereKey($roomIds)->count() !== count($roomIds)) {
                throw ValidationException::withMessages(['room_ids' => 'Bitte wähle vorhandene Räume dieser Schule.']);
            }
            $takenRooms = DB::table('matura_area_room')->whereIn('matura_room_preset_id', $roomIds)
                ->when($area->exists, fn ($query) => $query->where('matura_area_id', '<>', $area->id));
            if ($takenRooms->exists()) {
                throw ValidationException::withMessages(['room_ids' => 'Mindestens ein Raum gehört bereits zu einem anderen Bereich.']);
            }

            $toiletIds = array_column($data['toilets'], 'id');
            $existingToilets = MaturaToilet::query()->where('school_id', $manager->school_id)->whereKey($toiletIds)->get()->keyBy('id');
            if ($existingToilets->count() !== count($toiletIds)) {
                throw ValidationException::withMessages(['toilets' => 'Bitte wähle vorhandene Toiletten dieser Schule.']);
            }

            $area->name = $name;
            $area->save();
            $area->rooms()->sync($roomIds);
            $toiletOrder = [];
            foreach ($data['toilets'] as $position => $entry) {
                $toilet = isset($entry['id']) ? $existingToilets->get($entry['id']) : new MaturaToilet(['school_id' => $manager->school_id]);
                if (isset($entry['name'])) {
                    $toilet->name = trim($entry['name']);
                    $toilet->save();
                }
                $toiletOrder[$toilet->id] = ['position' => $position];
            }
            $area->toilets()->sync($toiletOrder);
        }, 3);

        return $this->catalog($manager, $areaId === null ? 201 : 200);
    }

    private function catalog(User $user, int $status = 200): JsonResponse
    {
        $areas = MaturaArea::query()->where('school_id', $user->school_id)->orderBy('name')
            ->with(['rooms:id', 'toilets:id'])->get();

        return response()->json([
            'areas' => $areas->map(fn (MaturaArea $area): array => [
                'id' => $area->id,
                'name' => $area->name,
                'room_ids' => $area->rooms->modelKeys(),
                'toilet_ids' => $area->toilets->modelKeys(),
            ]),
            'rooms' => MaturaRoomPreset::query()->where('school_id', $user->school_id)->orderBy('name')->get(['id', 'name']),
            'toilets' => MaturaToilet::query()->where('school_id', $user->school_id)->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'max_toilets' => MaturaArea::MAX_TOILETS,
            'can_manage' => MaturaAccessService::hasSchoolRosterAccess($user),
        ], $status)->header('Cache-Control', 'no-store');
    }

    private function ensureAvailable(): void
    {
        abort_unless(Schema::hasTable('matura_area_toilet'), 503, 'Die Bereichsverwaltung ist noch nicht verfügbar.');
    }
}

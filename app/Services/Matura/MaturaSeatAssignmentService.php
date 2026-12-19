<?php

namespace App\Services\Matura;

use App\Models\MaturaRoom;
use App\Models\MaturaRoomPreset;
use App\Models\MaturaSession;
use App\Models\MaturaStudent;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MaturaSeatAssignmentService
{
    private const TABLE = 'matura_seat_assignments';

    public function __construct(private MaturaSetupService $setup) {}

    /** @return array{rooms: list<array<string, mixed>>} */
    public function show(MaturaSession $session, User $manager): array
    {
        $this->ensureAvailable();

        return ['rooms' => $this->rooms($session, $manager)->values()->all()];
    }

    /** @param list<array{room_id: int, revision: string, seats: list<array{student_id: int, position: string}>}> $changes */
    public function save(MaturaSession $existing, User $manager, array $changes): void
    {
        $this->ensureAvailable();

        DB::transaction(function () use ($existing, $manager, $changes): void {
            School::query()->lockForUpdate()->findOrFail($existing->school_id);
            $session = MaturaSession::query()->lockForUpdate()->findOrFail($existing->id);
            $rooms = $this->rooms($session, $manager, array_column($changes, 'room_id'));

            foreach ($changes as $change) {
                $room = $rooms->get($change['room_id']);
                abort_if($room === null, 422, 'Der ausgewählte Raum gehört nicht zu dieser Matura.');
                $this->replaceRoomSeats($room, $change['revision'], $change['seats']);
            }
        }, 3);
    }

    /**
     * @param  Collection<int, MaturaSession>  $sessions
     * @return array<int, true>
     */
    public function seatedStudents(Collection $sessions, int $schoolId): array
    {
        if ($sessions->isEmpty() || ! Schema::hasTable(self::TABLE)) {
            return [];
        }

        $rooms = $sessions->flatMap(fn (MaturaSession $session) => $session->rooms);
        $presets = $this->presets($rooms, $schoolId);

        return array_fill_keys($this->validSeats($rooms, $presets)->flatten(1)->pluck('matura_student_id')->all(), true);
    }

    /** @param list<int> $studentIds */
    public static function clearMovedStudents(array $studentIds): void
    {
        if ($studentIds !== [] && Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->whereIn('matura_student_id', $studentIds)->delete();
        }
    }

    /** @param array<string, mixed> $layout */
    public static function clearRemovedSeats(MaturaRoomPreset $preset, array $layout): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('matura_room_preset_id', $preset->id)
                ->whereNotIn('position', MaturaDeskLayout::usableSeatPositions($layout))->delete();
        }
    }

    /**
     * @param  list<int>|null  $roomIds
     * @return Collection<int, array<string, mixed>>
     */
    private function rooms(MaturaSession $session, User $manager, ?array $roomIds = null): Collection
    {
        $rooms = $session->rooms()->when($roomIds !== null, fn ($query) => $query->whereIn('id', $roomIds))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'capacity']);
        $presets = $this->presets($rooms, $session->school_id);
        $students = collect($this->setup->roomAssignmentStudents($session, $manager))->where('assignable', true)
            ->pluck('student')->whereNotNull('matura_room_id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->groupBy('matura_room_id');
        $saved = $this->validSeats($rooms, $presets);

        return $rooms->mapWithKeys(function (MaturaRoom $room) use ($presets, $students, $saved): array {
            $preset = $presets->get(MaturaRoomPreset::nameKey($room->name));
            $layout = $preset?->desk_layout === null ? null : MaturaDeskLayout::orderedFields($preset->desk_layout);
            $people = $students->get($room->id, collect());
            $studentIds = $people->pluck('id')->all();
            $seats = $saved->get($room->id, collect())
                ->filter(fn (object $seat): bool => in_array((int) $seat->matura_student_id, $studentIds, true))
                ->map(fn (object $seat): array => ['student_id' => (int) $seat->matura_student_id, 'position' => $seat->position])
                ->values()->all();

            return [$room->id => [
                'id' => $room->id,
                'name' => $room->name,
                'capacity' => $room->capacity,
                'preset_id' => $preset?->id,
                'layout' => $layout,
                'students' => $people->map(fn (MaturaStudent $student): array => $student->only(['id', 'name', 'class_name']))->all(),
                'seats' => $seats,
                'revision' => MaturaDeskLayout::revision([$preset?->id, $room->capacity, $layout, $studentIds, $seats]),
            ]];
        });
    }

    /**
     * @param  Collection<int, MaturaRoom>  $rooms
     * @return Collection<string, MaturaRoomPreset>
     */
    private function presets(Collection $rooms, int $schoolId): Collection
    {
        return MaturaRoomPreset::query()->where('school_id', $schoolId)
            ->whereIn('name_key', $rooms->map(fn (MaturaRoom $room): string => MaturaRoomPreset::nameKey($room->name)))
            ->get(['id', 'name_key', 'desk_layout'])->keyBy('name_key');
    }

    /**
     * @param  Collection<int, MaturaRoom>  $rooms
     * @param  Collection<string, MaturaRoomPreset>  $presets
     * @return Collection<int, Collection<int, object>>
     */
    private function validSeats(Collection $rooms, Collection $presets): Collection
    {
        $roomPlans = $rooms->mapWithKeys(function (MaturaRoom $room) use ($presets): array {
            $preset = $presets->get(MaturaRoomPreset::nameKey($room->name));

            return [$room->id => ['preset' => $preset?->id, 'positions' => MaturaDeskLayout::usableSeatPositions($preset?->desk_layout)]];
        });

        return DB::table(self::TABLE.' as seats')
            ->join('matura_students as students', 'students.id', '=', 'seats.matura_student_id')
            ->whereColumn('students.matura_room_id', 'seats.matura_room_id')
            ->whereIn('seats.matura_room_id', $roomPlans->keys())->orderBy('seats.matura_student_id')->get('seats.*')
            ->filter(fn (object $seat): bool => (int) $seat->matura_room_preset_id === $roomPlans[$seat->matura_room_id]['preset']
                && in_array($seat->position, $roomPlans[$seat->matura_room_id]['positions'], true))->groupBy('matura_room_id');
    }

    /**
     * @param  array<string, mixed>  $room
     * @param  list<array{student_id: int, position: string}>  $seats
     */
    private function replaceRoomSeats(array $room, string $revision, array $seats): void
    {
        $seats = array_map(fn (array $seat): array => ['student_id' => $seat['student_id'], 'position' => $seat['position']], $seats);
        usort($seats, fn (array $first, array $second): int => $first['student_id'] <=> $second['student_id']);
        if ($seats === $room['seats']) {
            return;
        }
        abort_unless($room['revision'] === $revision, 409,
            'Die Sitzplatzzuordnung, Raumbelegung oder Tischordnung wurde inzwischen geändert. Öffne den Dialog erneut.');

        $studentIds = array_column($seats, 'student_id');
        $positions = array_column($seats, 'position');
        abort_if(count($studentIds) !== count(array_unique($studentIds)) || count($positions) !== count(array_unique($positions)),
            422, 'Jeder Schüler und jeder Sitzplatz darf nur einmal zugeordnet werden.');
        abort_unless(array_diff($studentIds, array_column($room['students'], 'id')) === [],
            422, 'Bitte wähle nur Schüler, die diesem Raum zugeordnet sind.');
        abort_unless(array_diff($positions, MaturaDeskLayout::usableSeatPositions($room['layout'])) === [],
            422, 'Bitte wähle nur belegbare Sitzplätze aus der Tischordnung.');
        abort_if($room['capacity'] !== null && count($seats) > $room['capacity'], 422, 'Die maximale Belegung des Raums ist überschritten.');

        DB::table(self::TABLE)->where('matura_room_id', $room['id'])->delete();
        if ($seats !== []) {
            DB::table(self::TABLE)->insert(array_map(fn (array $seat): array => [
                'matura_student_id' => $seat['student_id'],
                'matura_room_id' => $room['id'],
                'matura_room_preset_id' => $room['preset_id'],
                'position' => $seat['position'],
            ], $seats));
        }
    }

    private function ensureAvailable(): void
    {
        abort_unless(Schema::hasTable(self::TABLE), 503, 'Die Sitzplatzzuordnung ist noch nicht verfügbar.');
    }
}
